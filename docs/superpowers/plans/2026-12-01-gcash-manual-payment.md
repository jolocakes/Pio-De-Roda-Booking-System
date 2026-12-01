# GCash Manual Payment Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the Xendit invoice integration with a self-contained GCash QR + proof-upload + staff-review payment flow.

**Architecture:** The customer scans the restaurant's GCash QR, pays, and submits a reference number plus a screenshot. The row lands in `payments` as `provider='gcash', status='For Review'`. Staff approve or reject it from the existing payment page; approval runs the existing `pdrRecomputeReservationPayment()` ledger helper, so totals, receipts, and booking status update through the same code path as manual payments. Xendit code, config, UI, and deployment references are removed.

**Tech Stack:** PHP 8.1+, PDO/MySQL, vanilla JS, Apache with `.htaccess`, PHPUnit 10.5.

**Spec:** `docs/superpowers/specs/2026-12-01-gcash-manual-payment-design.md`

## Global Constraints

- PHP >= 8.1, PDO MySQL, vanilla JS. No new Composer/npm dependencies.
- `payments.provider` values: `gcash` (new submissions), `manual` (staff-recorded cash/GCash), `xendit` (historical only).
- `payments.status` enum: `Pending`, `Verified`, `Rejected`, `For Review`.
- Deposit = 50% of `estimated_total`; full = remaining balance. Amounts are server-computed; the client never sends an amount.
- Proof: JPEG/PNG/WebP only, max 5 * 1024 * 1024 bytes, max 6000 px per side.
- GCash reference: trimmed, spaces and dashes stripped, uppercased, then `^[A-Z0-9]{6,32}$`.
- Proof storage: `uploads/payment_proofs/`, random 32-hex filename, `0644`; `uploads/.htaccess` denies all direct access.
- Public endpoint auth: reservation ID + booking PIN + `pdrLookupGuard()`. Admin endpoints: session + `manage_payments` + `X-CSRF-Token`.
- All new review queries are scoped to `provider='gcash'`. Historical `xendit` rows are never modified.
- Currency PHP, 2 decimals. Dates/times in `Asia/Manila` (already set by `config/db.php`).

## Review Focus

The spec implies these inputs/conditions; no single task's happy-path test covers them, so each is pinned to a test in the owning task.

1. **Client-supplied amount tampering** — a request that includes `amount=1` must still be charged the server-computed amount. Task 4.
2. **Duplicate GCash reference** — a second submission with the same reference must not create a second row; a retry after rejection must reuse the rejected row. Task 4.
3. **Non-image file disguised as `.jpg`** — a text/PHP payload renamed to `.jpg` must be rejected by MIME sniffing. Task 1.
4. **Proof path traversal / direct URL** — `../config/db.php` and `/uploads/payment_proofs/x.png` must not return the file. Tasks 1 and 6.
5. **Double approval** — two staff approving the same proof must not double-count it; the second gets `NOT_REVIEWABLE`. Task 5.

---

### Task 1: GCash pure helpers and unit tests

**Files:**
- Create: `config/gcash.php`
- Create: `lib/GcashPayment.php`
- Create: `tests/GcashPaymentTest.php`
- Modify: `tests/bootstrap.php`

**Interfaces:**
- Consumes: nothing.
- Produces:
  - `pdrGcashConfig(): array` — keys `account_name`, `account_number`, `qr_image`, `demo_mode`, `deposit_percent`, `max_proof_bytes`.
  - `pdrGcashAmounts(float $total, float $paid, int $percent): array` — keys `balance`, `deposit`, `full` (floats).
  - `pdrGcashPayableAmount(array $amounts, string $paymentType): float`.
  - `pdrGcashNormalizeReference(string $reference): string`.
  - `pdrGcashReferenceError(string $reference): ?string` — `'REQUIRED'`, `'INVALID'`, or `null`.
  - `pdrGcashExtensionForMime(string $mime): ?string` — `'jpg'`, `'png'`, `'webp'`, or `null`.
  - `pdrGcashProofError(array $file, int $maxBytes): ?string` — `'INVALID_FILE'`, `'FILE_TOO_LARGE'`, or `null`.
  - `pdrGcashProofPath(string $relative, string $baseDir): ?string` — absolute path or `null` when outside `$baseDir`.
  - `pdrGcashReviewNote(?string $rawResponse): ?string`.

- [ ] **Step 1: Write the failing tests**

Create `tests/GcashPaymentTest.php`:

```php
<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GcashPaymentTest extends TestCase
{
    #[DataProvider('amounts')]
    public function testAmounts(float $total, float $paid, int $pct, float $balance, float $deposit, float $full): void
    {
        $a = pdrGcashAmounts($total, $paid, $pct);
        self::assertSame($balance, $a['balance']);
        self::assertSame($deposit, $a['deposit']);
        self::assertSame($full, $a['full']);
    }

    public static function amounts(): array
    {
        return [
            'unpaid' => [1000.0, 0.0, 50, 1000.0, 500.0, 1000.0],
            'deposit already paid' => [1000.0, 500.0, 50, 500.0, 500.0, 500.0],
            'balance below deposit' => [1000.0, 900.0, 50, 100.0, 100.0, 100.0],
            'fully paid' => [1000.0, 1000.0, 50, 0.0, 0.0, 0.0],
            'no estimate' => [0.0, 0.0, 50, 0.0, 0.0, 0.0],
            'tiny balance' => [0.50, 0.0, 50, 0.50, 0.50, 0.50],
            'percent below range defaults to 50' => [1000.0, 0.0, 0, 1000.0, 500.0, 1000.0],
        ];
    }

    #[DataProvider('references')]
    public function testReference(string $raw, string $normalized, ?string $error): void
    {
        self::assertSame($normalized, pdrGcashNormalizeReference($raw));
        self::assertSame($error, pdrGcashReferenceError($raw));
    }

    public static function references(): array
    {
        return [
            'spaces and dashes are stripped' => [' 123 456-789 ', '123456789', null],
            'letters allowed' => ['abc123', 'ABC123', null],
            'empty' => ['', '', 'REQUIRED'],
            'too short' => ['12345', '12345', 'INVALID'],
            'too long' => [str_repeat('9', 33), str_repeat('9', 33), 'INVALID'],
            'punctuation rejected' => ['123!456', '123!456', 'INVALID'],
        ];
    }

    public function testPayableAmount(): void
    {
        $a = ['balance' => 500.0, 'deposit' => 250.0, 'full' => 500.0];
        self::assertSame(250.0, pdrGcashPayableAmount($a, 'deposit'));
        self::assertSame(500.0, pdrGcashPayableAmount($a, 'FULL'));
        self::assertSame(0.0, pdrGcashPayableAmount($a, 'other'));
    }

    public function testMimeExtension(): void
    {
        self::assertSame('jpg', pdrGcashExtensionForMime('image/jpeg'));
        self::assertSame('png', pdrGcashExtensionForMime('image/png'));
        self::assertSame('webp', pdrGcashExtensionForMime('image/webp'));
        self::assertNull(pdrGcashExtensionForMime('application/pdf'));
    }

    public function testProofErrorRejectsDisguisedTextFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'pdr');
        file_put_contents($path, '<?php echo "not an image";');
        $error = pdrGcashProofError(
            ['error' => UPLOAD_ERR_OK, 'size' => filesize($path), 'tmp_name' => $path],
            5 * 1024 * 1024
        );
        unlink($path);
        self::assertSame('INVALID_FILE', $error);
    }

    public function testProofErrorAcceptsTinyPng(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'pdr');
        file_put_contents($path, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        ));
        $error = pdrGcashProofError(
            ['error' => UPLOAD_ERR_OK, 'size' => filesize($path), 'tmp_name' => $path],
            5 * 1024 * 1024
        );
        unlink($path);
        self::assertNull($error);
    }

    public function testProofErrorTooLarge(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'pdr');
        file_put_contents($path, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        ));
        $error = pdrGcashProofError(
            ['error' => UPLOAD_ERR_OK, 'size' => filesize($path), 'tmp_name' => $path],
            10
        );
        unlink($path);
        self::assertSame('FILE_TOO_LARGE', $error);
    }

    public function testProofPathStaysInsideTheBase(): void
    {
        $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pdr-proof-' . bin2hex(random_bytes(4));
        mkdir($base . DIRECTORY_SEPARATOR . 'payment_proofs', 0777, true);
        $file = $base . DIRECTORY_SEPARATOR . 'payment_proofs' . DIRECTORY_SEPARATOR . 'a.png';
        file_put_contents($file, 'x');

        self::assertSame(realpath($file), pdrGcashProofPath('payment_proofs/a.png', $base));
        self::assertNull(pdrGcashProofPath('../config/db.php', $base));
        self::assertNull(pdrGcashProofPath('payment_proofs/missing.png', $base));

        unlink($file);
        rmdir($base . DIRECTORY_SEPARATOR . 'payment_proofs');
        rmdir($base);
    }

    public function testReviewNote(): void
    {
        self::assertSame('Blurry receipt', pdrGcashReviewNote('{"review_note":"Blurry receipt"}'));
        self::assertNull(pdrGcashReviewNote('{"other":1}'));
        self::assertNull(pdrGcashReviewNote('not json'));
        self::assertNull(pdrGcashReviewNote(null));
    }
}
```

Add to `tests/bootstrap.php` after the `config/payments.php` line:

```php
require_once $root . '/lib/GcashPayment.php';
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `vendor\bin\phpunit.bat --filter GcashPaymentTest`
Expected: FAIL with `Call to undefined function pdrGcashAmounts()`.

- [ ] **Step 3: Create `config/gcash.php`**

```php
<?php
/**
 * GCash QR payment display + limits. No secrets.
 * The real QR image is environment-specific and git-ignored.
 */
return [
    // Leave blank to hide the name/number line (the test QR is a personal
    // account; do not label it with the restaurant name). Set before the demo
    // or when the client's QR is installed.
    'account_name'    => '',
    'account_number'  => '',
    'qr_image'        => 'GcashQR.jpg',                      // project-root relative
    'demo_mode'       => true,                               // false once the client QR is live
    'deposit_percent' => 50,
    'max_proof_bytes' => 5 * 1024 * 1024,
];
```

- [ ] **Step 4: Create `lib/GcashPayment.php`**

Implement the nine functions above. Key rules the tests pin:

- `pdrGcashConfig()` caches `require config/gcash.php` and merges the defaults above.
- `pdrGcashAmounts()` clamps `percent` to 1–99 (default 50), rounds to 2 decimals, returns all zeros when `balance <= 0`, and clamps `deposit` to `min(balance, max(1.0, total * percent / 100))`.
- `pdrGcashNormalizeReference()` does `strtoupper(str_replace([' ', '-'], '', trim($reference)))`.
- `pdrGcashProofError()` ignores the client-supplied `size`, reads `filesize($tmp_name)`, checks `UPLOAD_ERR_OK`, size, `finfo` MIME via `pdrGcashExtensionForMime()`, then `getimagesize()` and the 6000 px cap.
- `pdrGcashProofPath()` rejects empty/`..`/absolute relative paths, `realpath()`s both sides, and requires the resolved path to start with `realpath($baseDir) . DIRECTORY_SEPARATOR`.
- `pdrGcashReviewNote()` decodes `raw_response` and returns a non-empty `review_note`, else `null`.

- [ ] **Step 5: Run the tests to verify they pass**

Run: `vendor\bin\phpunit.bat --filter GcashPaymentTest`
Expected: PASS, 20 test cases.

- [ ] **Step 6: Commit**

```bash
git add config/gcash.php lib/GcashPayment.php tests/GcashPaymentTest.php tests/bootstrap.php
git commit -m "feat: add GCash payment helpers and unit tests"
```

---

### Task 2: Migration and private upload directory

**Files:**
- Create: `database/migrations/012_gcash_payment_proof.sql`
- Create: `uploads/.htaccess`
- Create: `uploads/index.html`

**Interfaces:**
- Consumes: nothing.
- Produces: `payments.proof_image` column and `idx_payments_provider_status`; a web-inaccessible `uploads/` directory.

- [ ] **Step 1: Write the migration**

`database/migrations/012_gcash_payment_proof.sql`:

```sql
-- 012: GCash proof-of-payment submissions.
-- proof_image is present in database/schema.sql but was never added by a
-- migration; the runner skips the duplicate-column error on fresh installs.

ALTER TABLE `payments` ADD COLUMN `proof_image` VARCHAR(255) NULL AFTER `payment_channel`;

ALTER TABLE `payments`
  MODIFY COLUMN `status` ENUM('Pending','Verified','Rejected','For Review') NULL DEFAULT 'Pending';

ALTER TABLE `payments` ADD KEY `idx_payments_provider_status` (`provider`, `status`);
```

- [ ] **Step 2: Create the deny-all upload directory**

`uploads/.htaccess`:

```apache
# Payment proofs are private. Only admin/payment_proof.php may read them.
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order allow,deny
    Deny from all
</IfModule>
```

`uploads/index.html`: empty file.

- [ ] **Step 3: Apply the migration**

Run: `C:\xampp\php\php.exe database\migrate.php --status`
Expected: `PENDING  012_gcash_payment_proof.sql`.

Run: `C:\xampp\php\php.exe database\migrate.php`
Expected: `Applying 012_gcash_payment_proof.sql` and `recorded 012_gcash_payment_proof.sql`.

- [ ] **Step 4: Verify the column exists**

Run:

```powershell
@'
<?php
require 'config/db.php';
$r = $pdo->query("SHOW COLUMNS FROM payments LIKE 'proof_image'")->fetch();
var_dump($r['Field'], $r['Type']);
'@ | Set-Content -Encoding UTF8 "$env:TEMP\pdr-check.php"
C:\xampp\php\php.exe "$env:TEMP\pdr-check.php"
Remove-Item "$env:TEMP\pdr-check.php"
```

Expected: an array with `Field => proof_image`, `Type => varchar(255)`.

- [ ] **Step 5: Verify direct access is denied**

Start Apache, then open `http://localhost/pdrsystem/uploads/` and `http://localhost/pdrsystem/uploads/index.html`.
Expected: `403 Forbidden` for both.

- [ ] **Step 6: Commit**

```bash
git add database/migrations/012_gcash_payment_proof.sql uploads/.htaccess uploads/index.html
git commit -m "feat: add GCash proof migration and private upload directory"
```

---

### Task 3: Read paths — status, booking lookup, receipt, dashboard

**Files:**
- Modify: `api/payments/status.php`
- Modify: `api/lookup_reservation.php`
- Modify: `admin/receipt.php:52`
- Modify: `admin/dashboard.php:207`

**Interfaces:**
- Consumes: `pdrGcashConfig()`, `pdrGcashReviewNote()`.
- Produces:
  - `api/payments/status.php` JSON adds `gcash` (`accountName`, `accountNumber`, `qrImage`, `qrImageAvailable`, `demoMode`), `pendingReview` (bool), and `latestPayment` (`status`, `reference`, `submittedAt`, `rejectionReason`) or `null`.
  - `api/lookup_reservation.php` adds `pendingReview` and `latestPayment` to `reservation`.

- [ ] **Step 1: Update `api/payments/status.php`**

- Remove the `pdrSyncXenditPayments($pdo, $reservationId);` call and its comment.
- Require `../../lib/GcashPayment.php`.
- Replace the `config/xendit.php` deposit lookup with `pdrGcashConfig()`.
- Add a helper query (scoped to `provider='gcash'`):

```sql
SELECT status, provider_reference, created_at, raw_response
  FROM payments
 WHERE reservation_id = ? AND provider = 'gcash'
 ORDER BY id DESC
 LIMIT 1
```

- Build `latestPayment` from that row: `status`, `reference` (`provider_reference`), `submittedAt` (`created_at`), `rejectionReason` (`pdrGcashReviewNote($row['raw_response'])`). Return `null` when there is no row.
- `pendingReview` = a `provider='gcash'` row with `status='For Review'` exists.
- Add `gcash` from `pdrGcashConfig()`; `qrImageAvailable` = `is_file(dirname(__DIR__, 2) . '/' . $config['qr_image'])`.
- Keep the existing fallback block working when `payment_status`/`amount_paid` columns are missing; add `pendingReview=false` and `latestPayment=null` there.

- [ ] **Step 2: Update `api/lookup_reservation.php`**

- Remove the `pdrSyncXenditPayments($pdo, $reservationId);` call and its comment (lines 43–45).
- Require `../lib/GcashPayment.php`.
- After the `$customerView` array is built, add the same `pendingReview` and `latestPayment` queries/values used in `status.php`, then add them to `$customerView`.

- [ ] **Step 3: Fix the admin receipt**

In `admin/receipt.php`, change line 52 from:

```php
if (in_array($p['status'], ['Verified', 'For Review'], true)) {
```

to:

```php
if (($p['status'] ?? '') === 'Verified') {
```

This matches `customer/receipt.php:63` and keeps a pending proof out of the paid total.

- [ ] **Step 4: Scope the dashboard badge**

In `admin/dashboard.php`, change line 207 from:

```sql
SELECT COUNT(*) FROM payments WHERE status = 'For Review'
```

to:

```sql
SELECT COUNT(*) FROM payments WHERE status = 'For Review' AND provider = 'gcash'
```

- [ ] **Step 5: Lint and verify**

Run: `C:\xampp\php\php.exe -l api\payments\status.php` and the same for `api\lookup_reservation.php`, `admin\receipt.php`, `admin\dashboard.php`.
Expected: `No syntax errors detected` for each.

With a confirmed test booking, verify the JSON:

```powershell
Invoke-RestMethod "http://localhost/pdrsystem/api/payments/status.php" -Method POST `
  -ContentType "application/json" `
  -Body (@{ reservationId = "PDR-2026-0001"; bookingPin = "123456" } | ConvertTo-Json)
```

Expected: `ok: true`, a `gcash` object, `pendingReview: false`, `latestPayment: null`.

- [ ] **Step 6: Commit**

```bash
git add api/payments/status.php api/lookup_reservation.php admin/receipt.php admin/dashboard.php
git commit -m "feat: expose GCash review state on customer and admin read paths"
```

---

### Task 4: Public proof submission endpoint

**Files:**
- Create: `api/payments/submit_proof.php`

**Interfaces:**
- Consumes: `pdrLookupNormalizeId()`, `pdrLookupGuard()`, `pdrLookupReject()`, `pdrLookupRecord()`, `pdrRecomputeReservationPayment()`, `pdrGcashConfig()`, `pdrGcashAmounts()`, `pdrGcashPayableAmount()`, `pdrGcashNormalizeReference()`, `pdrGcashReferenceError()`, `pdrGcashProofError()`, `pdrGcashExtensionForMime()`, `pdrAudit()`.
- Produces: `POST multipart/form-data` contract.

Request fields: `reservationId`, `bookingPin`, `paymentType` (`full|deposit`), `reference`, `proof` (file).

Success `200`:

```json
{"ok":true,"status":"For Review","amount":500.00,"reference":"1234567890123","paymentId":42}
```

Errors: `400 INVALID`, `404 NOT_FOUND`, `409 NOT_CONFIRMED|ALREADY_PAID|PENDING_REVIEW|DUPLICATE_REFERENCE|DEPOSIT_NOT_ALLOWED`, `422 INVALID_FILE|FILE_TOO_LARGE`, `500 SERVER_ERROR`, plus `429 TOO_MANY_ATTEMPTS` / `503 SECURITY_MIGRATION_REQUIRED` from the lookup guard.

- [ ] **Step 1: Write the endpoint**

Implement this order exactly:

1. `header('Content-Type: application/json')`; require `config/db.php`, `api/lookup_guard.php`, `config/payments.php`, `config/audit.php`, `lib/GcashPayment.php`.
2. Read `$_POST`; normalize ID with `pdrLookupNormalizeId()`. Require non-empty ID, PIN, and `paymentType` in `full|deposit` (else `400 INVALID`). If `$_FILES['proof']` is missing, return `422 INVALID_FILE`.
3. `pdrLookupGuard($pdo, $id)`; call `pdrLookupReject()` when it returns non-null.
4. Load the reservation (`reservation_id, booking_pin_hash, status, estimated_total`); `password_verify()` the PIN. On failure, `pdrLookupRecord($pdo, $id, false)` and return `404 NOT_FOUND`. On success, `pdrLookupRecord($pdo, $id, true)`.
5. Require `status='Confirmed'`.
6. Call `pdrRecomputeReservationPayment($pdo, $id)` and use its `estimatedTotal`, `amountPaid`, `balance`. Return `ALREADY_PAID` when `balance <= 0`.
7. Refuse when a `provider='gcash'` row with `status='For Review'` already exists: `PENDING_REVIEW`.
8. Refuse `paymentType='deposit'` when `amountPaid > 0.009`: `DEPOSIT_NOT_ALLOWED`.
9. `pdrGcashReferenceError($reference)` → `400 INVALID` with `field: reference`.
10. `pdrGcashProofError($_FILES['proof'], $config['max_proof_bytes'])` → `422` with that code.
11. `pdrGcashAmounts($totals['estimatedTotal'], $totals['amountPaid'], $config['deposit_percent'])`; `$amount = pdrGcashPayableAmount($amounts, $paymentType)`; refuse `INVALID` when `$amount <= 0`.
12. `is_uploaded_file($_FILES['proof']['tmp_name'])` must be true.
13. Save the file:
    - `$root = dirname(__DIR__, 2); $dir = $root . '/uploads/payment_proofs';`
    - `mkdir($dir, 0775, true)` when missing.
    - `$ext = pdrGcashExtensionForMime(finfo MIME); $name = bin2hex(random_bytes(16)) . '.' . $ext;`
    - `move_uploaded_file()` to `$dir . '/' . $name`; `chmod(..., 0644)`; `$proofImage = 'payment_proofs/' . $name;`.
14. Look up an existing row by `provider='gcash' AND provider_reference = <normalized ref>`:
    - **none** → `INSERT` with `provider='gcash'`, `provider_reference`, `amount`, `paid_amount=NULL`, `payment_type`, `payment_channel='GCash'`, `proof_image`, `status='For Review'`, `paid_at=NULL`, `raw_response=json{submitted_at, original_name, mime, size}`.
    - **status `Rejected`** → `UPDATE` that row in place: new `proof_image`, `amount`, `payment_type`, `status='For Review'`, `paid_at=NULL`, and `raw_response` = previous `raw_response` + `{resubmitted_at, previous_proof_image, previous_review_note}`.
    - **status `For Review` or `Verified`** → delete the just-saved file and return `409 DUPLICATE_REFERENCE`.
15. On any DB exception, delete the saved file and return `500 SERVER_ERROR`.
16. `pdrAudit($pdo, 'payment.submit', 'reservation', $id, ['paymentId'=>..., 'amount'=>$amount, 'reference'=>$ref, 'status'=>'For Review'])`.
17. Respond with the success JSON above.

- [ ] **Step 2: Lint**

Run: `C:\xampp\php\php.exe -l api\payments\submit_proof.php`
Expected: `No syntax errors detected`.

- [ ] **Step 3: Create a confirmed test booking**

Use the site to create a booking, note the Reservation ID and PIN, then confirm it in Admin → Reservations. For the examples below assume `PDR-2026-0001` / `123456` and a `receipt.png` in `C:\temp`.

- [ ] **Step 4: Test the happy path and amount tampering**

```powershell
curl.exe -s -X POST http://localhost/pdrsystem/api/payments/submit_proof.php `
  -F "reservationId=PDR-2026-0001" -F "bookingPin=123456" `
  -F "paymentType=deposit" -F "reference=1234567890123" `
  -F "amount=1" -F "proof=@C:\temp\receipt.png"
```

Expected: `ok: true`, `status: "For Review"`, `amount` equal to 50% of the total (not `1`). This is the amount-tampering test.

- [ ] **Step 5: Test the duplicate and retry rules**

Run the same command again.
Expected: `409 PENDING_REVIEW` (the first proof is still open).

In Admin → Payment Tracking, reject the proof with a note. Run the same command again.
Expected: `200`, and the rejected row is reused (`paymentId` is the same), not a new row. This is the duplicate-reference test.

- [ ] **Step 6: Test file and auth failures**

- Wrong PIN → `404 NOT_FOUND`.
- A text file renamed `fake.jpg` → `422 INVALID_FILE`.
- A valid PNG over 5 MB → `422 FILE_TOO_LARGE`.
- Submit a `deposit` after a partial payment → `409 DEPOSIT_NOT_ALLOWED`.

- [ ] **Step 7: Commit**

```bash
git add api/payments/submit_proof.php
git commit -m "feat: accept GCash proof submissions for review"
```

---

### Task 5: Admin review API

**Files:**
- Modify: `api/admin/payments.php`

**Interfaces:**
- Consumes: `pdrGcashReviewNote()`, `pdrRecomputeReservationPayment()`, `pdrAudit()`.
- Produces:
  - `GET ?review=1` → `{"ok":true,"proofs":[{"id","reservationId","customerName","eventDate","amount","reference","proofImage","submittedAt"}]}`.
  - `POST {"action":"approve","paymentId":42}` → `{"ok":true,"reservation":{...totals}}`.
  - `POST {"action":"reject","paymentId":42,"note":"..."}` → `{"ok":true}`.
  - Errors: `NOT_FOUND`, `NOT_REVIEWABLE`, `EXCEEDS_BALANCE` (with `balance`), `NOT_PAYABLE`, `INVALID`, `INVALID_CSRF_TOKEN`, `FORBIDDEN`.

- [ ] **Step 1: Remove the Xendit sync path**

- Delete the `pdrSyncXenditPayments($pdo, $id);` call in the `?id=` branch.
- Delete the entire `if ($action === 'sync') { ... }` block.

- [ ] **Step 2: Extend the `?id=` history rows**

Add `proof_image, raw_response` to the `payments` SELECT. In the row mapping add:

```php
'proofImage'  => $p['proof_image'] ?: null,
'reviewNote'  => pdrGcashReviewNote($p['raw_response']),
'submittedAt' => $p['created_at'],
```

- [ ] **Step 3: Add `?review=1`**

Place it after the `?id=` block and before the picker. Gate it with `pdrRequireApiCapability('manage_payments')` (the GET branch already ran `view`; this adds the stricter check). Query:

```sql
SELECT p.id, p.reservation_id, p.amount, p.provider_reference, p.proof_image, p.created_at,
       r.customer_name, r.event_date
  FROM payments p
  JOIN reservations r ON r.reservation_id = p.reservation_id
 WHERE p.status = 'For Review' AND p.provider = 'gcash'
 ORDER BY p.id ASC
```

Return the `proofs` array above.

- [ ] **Step 4: Add `approve`**

Before the `record` branch, handle `action === 'approve'`:

1. `paymentId` must be > 0.
2. Transaction; `SELECT id, reservation_id, amount, status, provider FROM payments WHERE id = ? FOR UPDATE`.
3. Require `provider='gcash'` and `status='For Review'`; otherwise `409 NOT_REVIEWABLE`.
4. Lock the reservation; require `status` in `Pending|Confirmed|Completed`; otherwise `409 NOT_PAYABLE`.
5. `$totals = pdrRecomputeReservationPayment($pdo, $reservationId);` and compare `$row['amount']` with `$totals['balance']`. If `$amount > $balance + 0.01`, roll back and return `409 EXCEEDS_BALANCE` with `balance`.
6. `UPDATE payments SET status='Verified', paid_amount=amount, paid_at=NOW(), payment_channel='GCash' WHERE id=? AND status='For Review'`; require `rowCount() === 1`, else roll back with `NOT_REVIEWABLE`.
7. `UPDATE reservations SET payment_method='GCash' WHERE reservation_id=?`.
8. Commit; `pdrAudit($pdo, 'payment.approve', 'payment', (string) $paymentId, ['reservationId'=>..., 'amount'=>...])`.
9. Return `{ok:true, reservation:$totals}`.

- [ ] **Step 5: Add `reject`**

Before the `record` branch, handle `action === 'reject'`:

1. `paymentId` > 0; `note` trimmed to 255 characters.
2. Transaction; lock the row; require `provider='gcash'` and `status='For Review'`; otherwise `NOT_REVIEWABLE`.
3. Merge into `raw_response`: `{review_note, reviewed_by: $_SESSION['admin_username'], reviewed_at: date('Y-m-d H:i:s')}`. Preserve any existing JSON keys.
4. `UPDATE payments SET status='Rejected', raw_response=? WHERE id=? AND status='For Review'`; require `rowCount() === 1`.
5. Commit; `pdrAudit($pdo, 'payment.reject', 'payment', (string) $paymentId, ['reservationId'=>..., 'note'=>$note])`.
6. Return `{ok:true}`.

- [ ] **Step 6: Lint and test with an admin session**

Run: `C:\xampp\php\php.exe -l api\admin\payments.php`
Expected: `No syntax errors detected`.

Use PowerShell to log in and capture the session + CSRF token:

```powershell
$base = "http://localhost/pdrsystem"
$s = $null
$login = Invoke-WebRequest "$base/admin/index.php" -SessionVariable s
$token = [regex]::Match($login.Content, 'name="csrf_token" value="([^"]+)"').Groups[1].Value
Invoke-WebRequest "$base/admin/index.php" -Method POST -WebSession $s -Body @{
  csrf_token = $token; username = "admin"; password = "YOUR_PASSWORD"
} | Out-Null
$page = Invoke-WebRequest "$base/admin/payment.php" -WebSession $s
$api = [regex]::Match($page.Content, 'const PDR_CSRF_TOKEN = "([^"]+)"').Groups[1].Value
Invoke-RestMethod "$base/api/admin/payments.php?review=1" -WebSession $s
```

Expected: `ok: true` and the submitted proof in `proofs`.

- [ ] **Step 7: Test approve, double-approve, and overpayment**

```powershell
$body = '{"action":"approve","paymentId":42}'
Invoke-RestMethod "$base/api/admin/payments.php" -Method POST -WebSession $s `
  -Headers @{ "X-CSRF-Token" = $api } -ContentType "application/json" -Body $body
```

Expected: `ok: true`, `reservation.paymentStatus` moves to `Partially Paid` or `Paid`.

Run the same command again.
Expected: `409 NOT_REVIEWABLE`. This is the double-approval test; the totals must not change.

To test overpayment: create a second proof, record a manual payment that covers most of the balance, then approve the proof.
Expected: `409 EXCEEDS_BALANCE` with the current balance.

- [ ] **Step 8: Commit**

```bash
git add api/admin/payments.php
git commit -m "feat: review, approve, and reject GCash proofs"
```

---

### Task 6: Authenticated proof streamer

**Files:**
- Create: `admin/payment_proof.php`

**Interfaces:**
- Consumes: `pdrSessionStart()`, `pdrCan()`, `pdrGcashProofPath()`.
- Produces: `GET ?id=<paymentId>` returns the image bytes, or `401`/`403`/`404`.

- [ ] **Step 1: Write the streamer**

1. `require config/csrf.php`; `pdrSessionStart()`.
2. If `$_SESSION['admin_id']` is missing → `401` and exit.
3. Require `config/rbac.php`; if `!pdrCan('manage_payments')` → `403` and exit.
4. `$id = (int) ($_GET['id'] ?? 0)`; require `> 0`.
5. Query `SELECT proof_image FROM payments WHERE id = ? AND provider = 'gcash'`.
6. `$path = pdrGcashProofPath((string) $row['proof_image'], __DIR__ . '/../uploads');` — `404` when null.
7. `finfo` MIME must be `image/jpeg`, `image/png`, or `image/webp`; otherwise `404`.
8. Send `Content-Type`, `Content-Length`, `Content-Disposition: inline`, `X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store`; `readfile($path)`.

- [ ] **Step 2: Lint and test**

Run: `C:\xampp\php\php.exe -l admin\payment_proof.php`
Expected: `No syntax errors detected`.

With the admin session from Task 5:

```powershell
Invoke-WebRequest "$base/admin/payment_proof.php?id=42" -WebSession $s -OutFile "$env:TEMP\proof.png"
```

Expected: a valid image file.

Without the session: `curl.exe -i "$base/admin/payment_proof.php?id=42"` → `401`.

`curl.exe -i "$base/admin/payment_proof.php?id=1"` (a manual row) → `404`.

`curl.exe -i "$base/uploads/payment_proofs/anything.png"` → `403`. This is the path-traversal/direct-URL test.

- [ ] **Step 3: Commit**

```bash
git add admin/payment_proof.php
git commit -m "feat: serve payment proofs only to authorized staff"
```

---

### Task 7: Admin review UI

**Files:**
- Modify: `admin/payment.php`
- Modify: `admin/payment.css`

**Interfaces:**
- Consumes: `GET ?review=1`, `POST approve|reject`, `payment_proof.php?id=`.
- Produces: a "GCash proofs waiting for review" panel and working approve/reject buttons.

- [ ] **Step 1: Replace the server-rendered review block**

- Delete the PHP block at the top of `admin/payment.php` that builds `$reviewPayments` (the `SELECT ... WHERE status = 'For Review'` query).
- Replace the red `<?php if (!empty($reviewPayments)): ?>` block with an empty JS-rendered container:

```html
<div id="proofReviewPanel" class="proof-review" hidden>
  <h3>GCash proofs waiting for review (<span id="proofReviewCount">0</span>)</h3>
  <div id="proofReviewList"></div>
</div>
```

- Remove the "Sync Xendit" button (`id="syncBtn"`).

- [ ] **Step 2: Add the review JavaScript**

Inside the existing IIFE:

- Add `loadProofs()`, `renderProofs(proofs)`, `approveProof(id)`, `rejectProof(id)`.
- `loadProofs()` fetches `API + "?review=1"`; hides the panel when `proofs.length === 0`; otherwise renders one `.proof-item` per row with:
  - `<img class="proof-thumb" src="payment_proof.php?id=<id>" alt="Payment proof">`
  - reservation ID, customer, amount, reference, submitted time
  - `data-approve="<id>"` and `data-reject="<id>"` buttons.
- `approveProof(id)` POSTs `{action:'approve',paymentId:id}` with `X-CSRF-Token`; on success reload proofs and reservations and show `showAlert("Payment approved.", "success")`.
- `rejectProof(id)` uses `prompt("Reason for rejection?")`; POSTs `{action:'reject',paymentId:id,note}`; reloads.
- Call `loadProofs()` on init and after each action.
- Delete the `syncBtn` click handler and the `sync` fetch branch.
- Add the new reasons to `reasonText()`: `NOT_REVIEWABLE`, `EXCEEDS_BALANCE`, `NOT_PAYABLE`.

- [ ] **Step 3: Show proof links in the history modal**

In the history row renderer, when `p.proofImage` is present, add a link:

```html
<a href="payment_proof.php?id=<id>" target="_blank" rel="noopener">View proof</a>
```

Keep the existing delete button limited to `canDelete` (`provider='manual'`).

- [ ] **Step 4: Add styles**

In `admin/payment.css`, add `.proof-review`, `.proof-item`, `.proof-thumb` (e.g. 96×96, `object-fit: cover`), and `.proof-actions` rules consistent with the existing table/modal styles.

- [ ] **Step 5: Verify in the browser**

- Open Admin → Payment Tracking with one `For Review` proof.
- The panel shows the thumbnail, amount, reference, and buttons.
- Approve → the row disappears, the reservation shows the new paid amount, and the receipt/booking status reflect it.
- Reject with a note → the row disappears; the customer payment page shows the rejection reason.
- The "Sync Xendit" button is gone.

- [ ] **Step 6: Commit**

```bash
git add admin/payment.php admin/payment.css
git commit -m "feat: add GCash proof review queue to the admin payment page"
```

---

### Task 8: Customer payment page

**Files:**
- Modify: `customer/payment/payment.html`
- Modify: `customer/payment/payment.js`
- Modify: `customer/payment/payment.css`

**Interfaces:**
- Consumes: `api/payments/status.php` (`gcash`, `pendingReview`, `latestPayment`) and `api/payments/submit_proof.php`.
- Produces: QR display, proof form, waiting/rejected states, demo banner.

- [ ] **Step 1: Replace the Xendit block in `payment.html`**

Inside `#payAction`:

```html
<div id="demoBanner" class="notice error" hidden>DEMO MODE — do not send real money.</div>
<h2>Pay with GCash</h2>
<div class="gcash-qr">
  <img id="gcashQr" alt="GCash QR code" />
  <p><strong id="gcashName"></strong><br><span id="gcashNumber"></span></p>
</div>
<div id="qrMissing" class="notice" hidden>GCash QR is not configured yet. Please contact the restaurant.</div>

<form id="payForm" enctype="multipart/form-data">
  <label class="choice">
    <input type="radio" name="paymentType" value="full" checked />
    <span><strong>Pay full balance</strong> <span id="fullAmt" class="amt"></span></span>
  </label>
  <label class="choice" id="depositChoice">
    <input type="radio" name="paymentType" value="deposit" />
    <span><strong>Pay deposit (<span id="depPct">50</span>%)</strong> <span id="depAmt" class="amt"></span></span>
  </label>

  <p class="muted small">Scan the QR with your GCash app, then enter the reference number and upload your receipt.</p>
  <p class="pay-amount">Amount to pay: <strong id="payAmount">₱0.00</strong></p>

  <label>GCash reference number
    <input type="text" name="reference" id="reference" maxlength="32" required autocomplete="off" />
  </label>
  <label>Proof of payment
    <input type="file" name="proof" id="proof" accept="image/jpeg,image/png,image/webp" required />
  </label>

  <button type="submit" class="btn-primary" id="payBtn">Submit payment proof</button>
</form>
```

Add after `#payAction`:

```html
<div id="payWaiting" class="notice" hidden>Your payment proof is waiting for staff verification.</div>
<div id="payRejected" class="notice error" hidden></div>
```

Remove the Xendit copy from the card intro and the old `payForm` markup.

- [ ] **Step 2: Rewrite the state handling in `payment.js`**

- Remove the `create_invoice.php` submit handler and the redirect to `invoice_url`.
- After the status response:
  - Set `#gcashQr.src = "../../" + data.gcash.qrImage`.
  - Set `#gcashName` / `#gcashNumber`, and hide their containing line when both
    values are blank (the test QR is a personal account).
  - Show `#demoBanner` when `data.gcash.demoMode`.
  - If `!data.gcash.qrImageAvailable`, show `#qrMissing` and hide the form.
  - If `data.pendingReview`, hide `#payAction` and show `#payWaiting`.
  - If `data.latestPayment && data.latestPayment.status === "Rejected"`, show `#payRejected` with `rejectionReason` and keep the form available for retry.
  - Update `#payAmount` whenever a radio changes, using the same 50% clamp as `pdrGcashAmounts()` (display only).
- Submit:
  ```js
  const fd = new FormData($("payForm"));
  fd.append("reservationId", reservationId);
  fd.append("bookingPin", bookingPin);
  const out = await fetch("../../api/payments/submit_proof.php", { method: "POST", body: fd });
  ```
  On `out.ok`, hide `#payAction`, show `#payWaiting`. On error, map the reason codes to the messages listed in the spec and re-enable the button.
- Keep the existing not-confirmed and fully-paid messages.

- [ ] **Step 3: Add styles**

In `customer/payment/payment.css`, add `.gcash-qr` (centered card, max-width image), `.gcash-qr img` (e.g. 260px), and `.pay-amount`.

- [ ] **Step 4: Verify in the browser**

- With `demo_mode => true`: the banner shows.
- The QR, account name, and number render.
- Changing full/deposit updates the amount line.
- Submitting a valid reference + image shows the waiting state.
- Rejecting it in admin shows the reason and allows a retry.
- Renaming `GcashQR.jpg` shows the "not configured" notice, not a broken image.

- [ ] **Step 5: Commit**

```bash
git add customer/payment/payment.html customer/payment/payment.js customer/payment/payment.css
git commit -m "feat: pay confirmed bookings with the GCash QR and proof upload"
```

---

### Task 9: Booking Status shows the review state

**Files:**
- Modify: `customer/booking-status.js`

**Interfaces:**
- Consumes: `reservation.pendingReview`, `reservation.latestPayment` from `api/lookup_reservation.php`.
- Produces: "Awaiting staff verification" and rejection reason rows.

- [ ] **Step 1: Add the rows**

In the PAYMENT section, after the `Payment Status` row, add:

```js
${reservation.pendingReview ? row("Payment Proof", "Awaiting staff verification") : ""}
${(!reservation.pendingReview && reservation.latestPayment && reservation.latestPayment.status === "Rejected")
    ? row("Payment Proof", "Rejected — " + esc(reservation.latestPayment.rejectionReason || "please re-submit"))
    : ""}
```

Use the file's existing `row()`/`esc()` helpers so the reason is escaped.

- [ ] **Step 2: Verify in the browser**

- While a proof is pending, Booking Status shows "Awaiting staff verification".
- After a rejection, it shows the reason.
- After approval, it shows the updated amount paid/balance and the normal payment status.

- [ ] **Step 3: Commit**

```bash
git add customer/booking-status.js
git commit -m "feat: show GCash proof review state on Booking Status"
```

---

### Task 10: Retire Xendit

**Files:**
- Delete: `api/payments/create_invoice.php`
- Delete: `api/payments/webhook.php`
- Delete: `config/xendit.example.php`
- Delete: `customer/payment/result.html`
- Delete: `customer/payment/result.js`
- Delete: `deploy/webhook-tunnel.ps1`
- Delete: `database/run_xendit_migration.php`
- Modify: `config/payments.php`
- Modify: `deploy/check.php`
- Modify: `deploy/DEPLOY-ORACLE.md`
- Modify: `deploy/tunnel-setup.ps1`
- Modify: `deploy/tunnel-start.ps1`
- Modify: `deploy/TUNNEL-WINDOWS.md`
- Modify: `README.md`
- Modify: `.env.example`
- Modify: `.gitignore`
- Move: `database/migrate_xendit_payments.sql` → `database/archive/`

**Interfaces:**
- Consumes: nothing.
- Produces: a runtime with no Xendit code, config, UI, or deployment references.

- [ ] **Step 1: Remove the Xendit helpers**

In `config/payments.php`, delete `pdrXenditInvoice()` and `pdrSyncXenditPayments()`. Keep `pdrPaymentStatus()`, `pdrPaymentAmountSql()`, and `pdrRecomputeReservationPayment()`. Update the file docblock to drop "Xendit webhook".

- [ ] **Step 2: Delete the dead files**

```bash
git rm api/payments/create_invoice.php api/payments/webhook.php
git rm config/xendit.example.php
git rm customer/payment/result.html customer/payment/result.js
git rm deploy/webhook-tunnel.ps1
git rm database/run_xendit_migration.php
mkdir -p database/archive
git mv database/migrate_xendit_payments.sql database/archive/migrate_xendit_payments.sql
```

- [ ] **Step 3: Purge the remaining references**

Run `git grep -n -i xendit` and remove or rewrite each hit outside `docs/` and `database/archive/`:

- `README.md`: replace the Xendit setup section with a short GCash section (QR image + `config/gcash.php` + proof review), and drop the `PDR_APP_BASE_URL` bullet.
- `.env.example`: remove `PDR_APP_BASE_URL` entirely. It is only read by the deleted `config/xendit.php` / `create_invoice.php`; nothing else uses it.
- `.gitignore`: remove the `config/xendit.php` line.
- `deploy/check.php`: remove the Xendit config check/warning.
- `deploy/DEPLOY-ORACLE.md`, `deploy/tunnel-*.ps1`, `deploy/TUNNEL-WINDOWS.md`: remove the webhook/Xendit sections, flags, and checklist items. Keep the generic deployment/tunnel content that still applies to the app.

- [ ] **Step 4: Verify nothing is left**

Run:

```bash
git grep -n "pdrSyncXenditPayments\|pdrXenditInvoice" -- ':!docs'
git grep -n -i xendit -- ':!docs' ':!database/archive'
```

Expected: no output from either command. The first catches any endpoint still
calling a deleted helper; the second catches config, UI, and deployment text.

- [ ] **Step 5: Lint the changed PHP**

```powershell
C:\xampp\php\php.exe -l config\payments.php
C:\xampp\php\php.exe -l deploy\check.php
```

Expected: `No syntax errors detected` for each.

- [ ] **Step 6: Run the unit suite**

Run: `vendor\bin\phpunit.bat`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add -A
git commit -m "chore: remove the Xendit payment integration"
```

---

### Task 11: End-to-end verification

**Files:** none (verification only).

- [ ] **Step 1: Run the full unit suite**

Run: `vendor\bin\phpunit.bat`
Expected: PASS, no failures.

- [ ] **Step 2: Lint every changed PHP file**

```powershell
$files = git diff --name-only HEAD~10 -- "*.php"
foreach ($f in $files) { C:\xampp\php\php.exe -l $f }
```

Expected: `No syntax errors detected` for every file.

- [ ] **Step 3: Walk the full flow**

1. Create a booking and confirm it in admin.
2. Open the payment page; confirm the demo banner, QR, account details, and amount.
3. Submit a deposit proof; confirm the waiting state.
4. Open Booking Status; confirm "Awaiting staff verification".
5. In admin, approve the proof; confirm the panel clears, the reservation shows the paid amount, and both receipts show only the verified amount.
6. Reject a second proof; confirm the customer sees the reason and can retry.
7. Confirm the dashboard badge counts only `provider='gcash'` rows.

- [ ] **Step 4: Re-run the security checks**

- Direct `uploads/payment_proofs/*.png` → `403`.
- `admin/payment_proof.php` without a session → `401`.
- `admin/payment_proof.php?id=<manual>` → `404`.
- A text file renamed `.jpg` → `422 INVALID_FILE`.
- A request with `amount=1` → the stored amount is the server-computed amount.

- [ ] **Step 5: Confirm the repo is clean**

Run: `git status --porcelain`
Expected: only the intended files, or empty.

- [ ] **Step 6: Final commit (if verification produced fixes)**

```bash
git add -A
git commit -m "test: verify the GCash payment flow end to end"
```
