# GCash QR Payment — Design

Date: 2026-12-01
Status: Proposed (awaiting approval)
Supersedes: the Xendit invoice integration (`create_invoice.php`, `webhook.php`)

## Intent and why

The capstone defense cannot defend the Xendit integration. Three reasons, all
confirmed by the team:

1. There are no real Xendit credentials, so the checkout is permanently in test
   mode and looks unfinished.
2. The integration (invoices, callbacks, HMAC, reconciliation) is hard to explain
   under questioning.
3. The business is not a registered merchant, so a payment gateway is not a
   legitimate channel for it yet.

The client is also happy with GCash-only for now. So the system will replace the
gateway with a self-contained flow: the restaurant's own **GCash QR**, the
customer pays and submits a reference number plus a screenshot, and staff verify
it before the ledger marks the booking paid.

This is not a downgrade in defensibility. It is a smaller, fully explainable
system: no third-party account, no webhook, no credentials, no test mode. The
defense answer becomes "staff verify every payment against the restaurant's
actual GCash history" — a normal small-business control that can be demonstrated.

## Goals

- A customer with a **Confirmed** booking can see the GCash QR, the exact amount,
  pay, and submit a GCash reference number + proof image.
- The customer sees one clear state: waiting for verification, verified, or
  rejected with a reason.
- Staff can review submissions with the proof image side by side with the
  reservation and approve or reject them.
- Approving a submission updates `reservations.amount_paid` /
  `payment_status`, the customer page, the booking-status page, and the printable
  receipt through the existing ledger.
- Xendit is removed completely: code, config, UI, and copy.
- Cash / walk-in payments can still be recorded manually by staff.
- Historical `provider='xendit'` rows remain in the ledger untouched.

## Non-goals

- Automated confirmation of a GCash transfer (no GCash/bank API).
- Real-time reconciliation with the GCash app.
- Multiple gateways or a fallback provider.
- Automated refunds.
- SMS or email notifications (unless an existing hook makes it free).
- A merchant/QR Ph account.

## Anti-goals

- Never mark a payment `Verified` because a screenshot was uploaded.
- Never make proof images publicly reachable by URL.
- Never trust an amount supplied by the browser.
- Never keep Xendit code paths "just in case" — a second payment path doubles
  what has to be defended.
- Never delete or rewrite historical Xendit ledger rows.

## Constraints

- PHP 8 + PDO/MySQL on XAMPP; vanilla JS; no framework, no build step.
- `payments` already has: `provider`, `provider_reference`, `external_id`,
  `amount`, `paid_amount`, `payment_type`, `payment_channel`, `proof_image`,
  `status ENUM('Pending','Verified','Rejected','For Review')`, `paid_at`,
  `raw_response`, `created_at`.
- `proof_image` exists in `database/schema.sql` but **not in any migration**, so
  a live database created before the column was added may not have it.
- `uq_payments_provider_ref (provider, provider_reference)` is a unique key —
  useful as free replay protection for GCash reference numbers.
- `config/payments.php` recomputes totals from rows with `status='Verified'`
  only, so a `For Review` row never affects the balance.
- RBAC (`config/rbac.php`): `manage_payments` = admin + staff; `view` includes
  viewer. Payment pages already require `manage_payments`.
- Admin POST endpoints use `pdrRequireCsrfJson()`; public endpoints authenticate
  with reservation ID + booking PIN and are rate-limited by `api/lookup_guard.php`.
- CSP allows `img-src 'self' data: blob: https:` — a local QR image is fine.
- The QR asset already exists at `GcashQR.jpg` in the project root (117 KB).
- There is no `uploads/` directory and no file-upload code anywhere yet; this is
  the first upload feature.
- Root `.htaccess` denies `.sql/.log/.env/...` but says nothing about `uploads/`.

## Approaches considered

**A — Static GCash QR + proof upload + staff review. (chosen)**
The customer scans the restaurant's QR, pays, then submits a reference number and
a screenshot. The row lands as `For Review`; staff approve or reject. Fully
self-contained, demoable, and easy to defend. Slightly more work than B because
it needs upload handling and a review queue.

**B — Static GCash QR, staff record from GCash history.**
Show the QR, let the customer pay, and have staff type the payment in from the
GCash app. Less work, but the customer has no way to tell the system they paid,
there is no review screen to demonstrate, and staff must guess which deposit
belongs to which booking. Rejected as the primary flow, but the existing manual
"Record Payment" form stays for cash and walk-ins.

**C — GCash via a PSP merchant QR (PayMongo/Maya/Xendit QR Ph).**
Automated, but it is the same third-party problem being removed and still needs a
registered merchant. Rejected.

## The chosen design

### 1. Assets and configuration

- Display the configured QR image on the payment page.
- Add `config/gcash.php` returning:

  ```php
  return [
      'account_name'   => 'Pio De Roda Cafe and Restaurant', // confirm with client
      'account_number' => '09XX XXX XXXX',                    // confirm with client
      'qr_image'       => 'GcashQR.jpg',                      // project-root relative
      'demo_mode'      => true,                               // false once client QR is live
      'deposit_percent'=> 50,
      'max_proof_bytes'=> 5 * 1024 * 1024,
  ];
  ```

  This replaces `config/xendit.php` as the place the payment page reads the
  deposit percentage and display details from. It contains no secrets, but lives
  in `config/` which is already protected.
- The payment page resolves `qr_image` against the project root and renders a
  styled "QR not configured" placeholder when the file is missing, so a fresh
  clone never shows a broken image.
- When `demo_mode` is true, the page shows a visible
  "DEMO MODE — do not send real money" banner above the QR.
- The real/test QR file is **git-ignored** (see `.gitignore`). The test QR must
  never be committed; the client's QR is dropped in on the server, or committed
  only after the client approves it.

### 2. Customer payment page — `customer/payment/payment.html|js|css`

Replace the Xendit copy and "Proceed to Xendit Checkout" button with:

1. Summary block (unchanged): reservation, status, total, paid, balance,
   payment status.
2. If the booking is not `Confirmed`, or is fully paid, keep the current
   messages.
3. If a submission is already `For Review`: show "Your payment proof is waiting
   for staff verification" and hide the form.
4. If the latest submission was `Rejected`: show the rejection reason and allow a
   new submission.
5. Otherwise show:
   - the QR image, account name, account number;
   - amount choice: full balance or 50% deposit (existing radio pattern);
   - a live amount line that reflects the choice;
   - inputs: GCash reference number, proof image (`accept="image/jpeg,image/png,image/webp"`);
   - submit button "Submit payment proof".

Submission is `multipart/form-data` to `api/payments/submit_proof.php`. On
success, swap the form for a confirmation state inline (no redirect). Delete
`customer/payment/result.html` and `result.js`; the payment page owns the
waiting/rejected/verified states, and the booking-status page already shows the
ledger.

Amounts shown are for display only. The server recomputes the payable amount from
`paymentType` and the current balance.

### 3. `api/payments/status.php`

- Remove the `pdrSyncXenditPayments()` call.
- Read `deposit_percent` from `config/gcash.php` instead of `config/xendit.php`.
- Add to the response:
  - `pendingReview` — true when a `For Review` row exists;
  - `latestPayment` — `{ status, reference, submittedAt, rejectionReason }` for
    the newest `provider='gcash'` row;
  - keep the existing `payments` array.
- `reservation.paymentStatus` stays the cached Unpaid/Partially Paid/Paid value.
  "Waiting for verification" is derived from `pendingReview`, not written into
  the reservation summary.

### 4. `api/payments/submit_proof.php` (new, public)

POST `multipart/form-data`:
`reservationId`, `bookingPin`, `paymentType` (`full|deposit`), `reference`,
`proof` (file).

Order of checks:

1. Normalise the ID; require both ID and PIN; apply `pdrLookupGuard()`.
2. Load the reservation; `password_verify()` the PIN; record the attempt with
   `pdrLookupRecord()`.
3. Require `status = 'Confirmed'`.
4. Recompute the balance from `Verified` rows (the same SQL as
   `pdrPaymentAmountSql`); refuse when the balance is zero.
5. Refuse when a `For Review` row already exists for the reservation
   (`PENDING_REVIEW`) — one open submission at a time.
6. Compute the amount server-side:
   - deposit: `round(total * deposit_percent / 100, 2)`, clamped to
     `[1, balance]`;
   - full: the balance.
7. Validate the reference: trimmed, 6–32 characters, letters/digits/dash only.
8. Validate the file:
   - `$_FILES['proof']` present and `UPLOAD_ERR_OK`;
   - size ≤ `max_proof_bytes`;
   - `finfo` MIME in `image/jpeg`, `image/png`, `image/webp`;
   - `getimagesize()` succeeds and dimensions are sane (≤ 6000 px).
9. Store the file as `uploads/payment_proofs/<32 hex>.<ext>` with `0644`; create
   the directory with `0775` if missing. Never reuse the client filename.
10. Insert a `payments` row:
    `provider='gcash'`, `provider_reference=<reference>`,
    `external_id=NULL`, `amount=<server amount>`, `paid_amount=NULL`,
    `payment_type=<full|deposit>`, `payment_channel='GCash'`,
    `proof_image='payment_proofs/<name>'`, `status='For Review'`,
    `paid_at=NULL`, `raw_response=json{submitted_at, original_name, mime, size}`.
11. If the insert violates `uq_payments_provider_ref`, return
    `DUPLICATE_REFERENCE` and delete the just-saved file.
12. Call `pdrAudit($pdo, 'payment.submit', 'reservation', $id, [...])` (null actor
    is fine) and respond
    `{ ok: true, status: 'For Review', amount, reference }`.

Errors: `INVALID`, `NOT_FOUND`, `NOT_CONFIRMED`, `ALREADY_PAID`,
`PENDING_REVIEW`, `DUPLICATE_REFERENCE`, `INVALID_FILE`, `FILE_TOO_LARGE`,
`SERVER_ERROR`, plus the lookup guard's rate-limit response.

### 5. Admin review — `api/admin/payments.php` and `admin/payment.php`

`api/admin/payments.php`:

- Remove every `pdrSyncXenditPayments()` call and the `action='sync'` branch.
- `GET ?id=` history rows gain `proofImage` (relative path or viewer URL),
  `reviewNote`, `submittedAt`, and the existing `provider`/`status`.
- `GET ?review=1` returns `For Review` rows joined to reservations:
  payment id, reservation, customer, amount, reference, submitted at, proof
  presence.
- `POST { action: 'approve', paymentId }`:
  lock the row `FOR UPDATE`; require `status='For Review'` and
  `provider='gcash'`; set `status='Verified'`, `paid_amount=amount`,
  `paid_at=NOW()`, `payment_channel='GCash'`; call
  `pdrRecomputeReservationPayment()`; set `reservations.payment_method='GCash'`;
  audit `payment.approve`. Reject with `NOT_REVIEWABLE` if the row moved.
- `POST { action: 'reject', paymentId, note }`:
  lock the row; require `For Review`; set `status='Rejected'`; merge
  `{review_note, reviewed_by, reviewed_at}` into `raw_response`; audit
  `payment.reject`. The note is shown to the customer on the payment page.
- Keep `record` and `delete` as they are. `delete` stays limited to
  `provider='manual'`; `gcash` rows are immutable except through
  approve/reject.

`admin/payment.php`:

- Replace the current red "Payments needing review" block (which was written for
  Xendit amount mismatches) with a GCash proof review list: thumbnail (served by
  `payment_proof.php?id=<paymentId>`), customer, reservation, amount, reference,
  submitted at, and Approve / Reject buttons. Reject asks for a short reason.
- Remove the "Sync Xendit" button and its JS handler.
- Update the payment history modal to show provider/status and a "View proof"
  link for `gcash` rows.
- Keep the Record Payment modal unchanged for cash and walk-ins.

### 6. `admin/payment_proof.php` (new)

- Require an admin session and `manage_payments`.
- Accept only `?id=<paymentId>`; never a path.
- Load the payment, require a non-null `proof_image`.
- Resolve `realpath()` under `uploads/payment_proofs/` and confirm the result is
  inside that directory and is a file.
- Sniff the MIME with `finfo`, send `Content-Type`, `Content-Disposition: inline`,
  `X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store`.
- Return 404 for anything that does not match.

### 7. Storage

- Create `uploads/payment_proofs/` at runtime.
- Add `uploads/.htaccess` denying all access
  (`Require all denied` / `Deny from all` fallback), so a proof is never served
  as a static file. The only read path is `admin/payment_proof.php`.
- Optionally add `uploads/payment_proofs/index.html` as a second line of defence.

### 8. Migration — `database/migrations/012_gcash_payment_proof.sql`

- `ALTER TABLE payments ADD COLUMN proof_image VARCHAR(255) NULL AFTER payment_channel;`
  (skipped by the migration runner if the column already exists, per the 002
  convention).
- Re-assert the `For Review` enum value with a `MODIFY COLUMN` (003 already did
  this; the runner is safe to re-run).
- Add `KEY idx_payments_provider_status (provider, status)` for the review queue.
- No new columns for review metadata; it lives in `raw_response` JSON.

### 9. Retiring Xendit

Delete:

- `api/payments/create_invoice.php`
- `api/payments/webhook.php`
- `config/xendit.php` (git-ignored) and `config/xendit.example.php`
- `customer/payment/result.html`, `customer/payment/result.js`

Remove calls and code:

- `pdrSyncXenditPayments()` calls in `api/payments/status.php`,
  `api/lookup_reservation.php`, and `api/admin/payments.php`.
- `pdrXenditInvoice()` and `pdrSyncXenditPayments()` from `config/payments.php`
  (keep `pdrPaymentStatus`, `pdrPaymentAmountSql`,
  `pdrRecomputeReservationPayment`).
- The `sync` action and button, and Xendit wording in
  `admin/payment.php` / `customer/payment/*`.
- The `PDR_APP_BASE_URL` payment note in `.env.example` and the Xendit setup
  section of `README.md`; replace with a short GCash section.

Keep:

- Historical `provider='xendit'` rows and `database/migrate_xendit_payments.sql`
  (already marked deprecated). Consider moving the file to `database/archive/`.

### 10. Status display

`customer/booking-status.js` and the payment page should show "Payment submitted
— awaiting verification" when `pendingReview` is true, and the rejection reason
when the latest submission was rejected. The cached `paymentStatus` stays
Unpaid/Partially Paid/Paid so totals, receipts, and admin metrics are unaffected.

## Security and defense notes

- Public submission is authenticated by reservation ID + PIN, rate-limited, and
  never accepts a client-supplied amount.
- Proof images are private: deny-all directory plus an authenticated,
  ID-only streamer.
- Reference numbers are unique at the database level, so a screenshot/reference
  cannot be replayed.
- Nothing is auto-verified. Staff compare the reference and amount with the
  restaurant's GCash history before approving; the audit log records who did it.
- Rejected submissions keep their row and reason for accountability.
- Proof images may contain names and numbers. Retention/cleanup is out of scope
  for this change but should be stated as a known limitation in the defense.

## Demo safety (test QR)

A personal GCash QR is receive-only: nobody can drain the account with it, but
putting it on a publicly reachable site still creates real problems:

- it exposes the account holder's name (and masked number) to anyone with the
  link;
- a stranger can send real money, which then has to be refunded manually;
- a harvested public QR can be reused in a scam ("pay this to confirm your
  booking") and tied back to the account holder;
- personal accounts are not intended for business collections and have incoming
  limits.

The project has a public deployment path (`deploy/DEPLOY-ORACLE.md`, DuckDNS +
HTTPS), so "it is only on my laptop" stops being true the moment it is deployed.

Rules for the test QR:

- Keep `GcashQR.jpg` out of git (already added to `.gitignore`). It is currently
  untracked, so there is no history to scrub.
- Run the defense on localhost, or behind the admin login, not on the public
  Oracle URL.
- Leave `demo_mode => true` so the page carries the "do not send real money"
  banner.
- Prefer a **dedicated demo GCash account** with little or no balance and no
  linked bank/card over a primary personal account.
- Safest demo: use a **dummy QR** (a QR that resolves to text/URL, not a payment
  request) and demonstrate the flow by uploading a sample screenshot. Swap in
  the client's real QR when it arrives.
- Replace the test QR with the client's QR before any real deployment, and set
  `demo_mode => false` at the same time.

## Reviewer decisions (post-check)

The builder check found ten gaps. These are the calls made to close them; they
are part of the design, not open questions.

1. **Legacy Xendit review rows.** All new review logic (`pendingReview`, the
   queue, approve/reject, the dashboard badge) is scoped to
   `provider='gcash'`. Historical `provider='xendit'` rows, including any
   `For Review` ones, stay untouched and out of the new queue.
2. **Retrying a rejected reference.** A rejected submission may be retried with
   the same GCash reference: `submit_proof` updates that rejected `gcash` row in
   place (new proof image, status back to `For Review`, previous rejection
   appended to `raw_response` history). A `Verified` or `For Review` row with the
   same reference still returns `DUPLICATE_REFERENCE`.
3. **Booking Status needs the new state too.** `api/lookup_reservation.php` also
   returns `pendingReview` and the latest rejection note, because
   `customer/booking-status.js` reads that endpoint, not `payments/status.php`.
4. **Admin receipt over-counts.** `admin/receipt.php:52` currently sums
   `['Verified','For Review']`. It changes to `Verified` only, matching
   `customer/receipt.php:63` and the anti-goal.
5. **Approve vs. overpayment.** `approve` re-reads the balance from `Verified`
   rows. If the proof amount exceeds it by more than ₱0.01 (for example, staff
   recorded a manual payment while the proof was pending), it returns
   `EXCEEDS_BALANCE` and does not mark it paid.
6. **Deposit guard.** `deposit` is only allowed when the reservation has no prior
   verified payments, matching `create_invoice.php:103`.
7. **Deployment tooling is in scope.** Xendit references are removed from
   `deploy/*` (`check.php`, `DEPLOY-ORACLE.md`, `tunnel-*.ps1`,
   `TUNNEL-WINDOWS.md`, `webhook-tunnel.ps1`), `database/run_xendit_migration.php`,
   and `README.md`. `git grep -i xendit` may only find the historical
   `database/migrate_xendit_payments.sql` (or its archived copy).
8. **Review list capability.** `GET ?review=1` requires `manage_payments`, not
   the GET branch's `view`, so read-only viewers cannot see customer names,
   amounts, or GCash references.
9. **Approve vs. cancelled bookings.** `approve` requires the reservation to
   still be `Pending`, `Confirmed`, or `Completed`, matching the manual record
   endpoint.
10. **Proof directory is private.** `deploy/oracle-setup.sh` and
    `deploy/tunnel-setup.ps1` already set `AllowOverride All`, so the
    `uploads/.htaccess` deny-all is honored. Keep proofs in
    `uploads/payment_proofs/` with random names and the authenticated streamer.

## What is left to the builder

- Exact account name and number shown under the QR (placeholder until the client
  confirms).
- Whether the reference number must be exactly 13 digits or the lenient 6–32
  alphanumeric rule above.
- Retention period for proof images and whether to add a cleanup job.
- Whether to add a "pending proofs" badge to the admin sidebar/dashboard.
- Visual styling of the QR block, upload field, and review list.
- Whether the demo uses the personal QR, a dedicated demo account, or a dummy
  QR (see Demo safety). The build supports all three through `config/gcash.php`.
- Test coverage: a unit test for the amount computation and an integration test
  for submit → approve → recompute.

## Decisions already made (check these while reading)

- One payment path only; no Xendit fallback flag.
- Deposit stays at 50%; full payment stays.
- Customer uploads proof (Approach A), not staff-only.
- `provider='gcash'` for submissions; `provider='manual'` for staff-recorded
  cash/GCash; historical `xendit` rows kept.
- One open submission per reservation at a time.
- Review metadata stored in `raw_response` JSON rather than new columns.
