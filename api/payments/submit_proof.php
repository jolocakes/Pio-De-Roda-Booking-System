<?php
/**
 * API: Submit a GCash payment proof for staff review.
 *
 * POST multipart/form-data:
 *   reservationId, bookingPin, paymentType ("full"|"deposit"), reference, proof
 *
 * Public endpoint: authenticated by reservation ID + booking PIN and throttled
 * by lookup_guard.php. The amount is always recomputed on the server; any
 * client-supplied amount field is ignored.
 */
header('Content-Type: application/json');
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../lookup_guard.php';
require_once __DIR__ . '/../../config/payments.php';
require_once __DIR__ . '/../../config/audit.php';
require_once __DIR__ . '/../../lib/GcashPayment.php';

$fail = static function (int $code, string $reason, array $extra = []): void {
    http_response_code($code);
    echo json_encode(array_merge(['ok' => false, 'reason' => $reason], $extra));
    exit();
};

$discardProof = static function (?string $path): void {
    if ($path !== null && $path !== '' && is_file($path)) {
        @unlink($path);
    }
};

$reservationId = pdrLookupNormalizeId((string) ($_POST['reservationId'] ?? ''));
$bookingPin    = trim((string) ($_POST['bookingPin'] ?? ''));
$paymentType   = strtolower(trim((string) ($_POST['paymentType'] ?? '')));

if ($reservationId === '' || $bookingPin === '') {
    $fail(400, 'INVALID');
}
if (!in_array($paymentType, ['full', 'deposit'], true)) {
    $fail(400, 'INVALID', ['field' => 'paymentType']);
}
if (!isset($_FILES['proof']) || !is_array($_FILES['proof']) || is_array($_FILES['proof']['error'] ?? null)) {
    $fail(422, 'INVALID_FILE');
}

$lock = pdrLookupGuard($pdo, $reservationId);
if ($lock !== null) {
    pdrLookupReject($lock);
}

$savedProof = null;

try {
    $stmt = $pdo->prepare(
        "SELECT reservation_id, booking_pin_hash, status, estimated_total
           FROM reservations
          WHERE reservation_id = ?"
    );
    $stmt->execute([$reservationId]);
    $res = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$res || !password_verify($bookingPin, (string) $res['booking_pin_hash'])) {
        pdrLookupRecord($pdo, $reservationId, false);
        $fail(404, 'NOT_FOUND');
    }

    pdrLookupRecord($pdo, $reservationId, true);

    if ((string) ($res['status'] ?? '') !== 'Confirmed') {
        $fail(409, 'NOT_CONFIRMED', ['status' => $res['status']]);
    }

    // Recompute from Verified rows so a pending proof never counts as paid.
    $totals = pdrRecomputeReservationPayment($pdo, $reservationId);
    if ($totals === null) {
        $fail(404, 'NOT_FOUND');
    }
    if ($totals['balance'] <= 0) {
        $fail(409, 'ALREADY_PAID');
    }

    // One open submission per reservation.
    $pendingStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM payments
          WHERE reservation_id = ? AND provider = 'gcash' AND status = 'For Review'"
    );
    $pendingStmt->execute([$reservationId]);
    if ((int) $pendingStmt->fetchColumn() > 0) {
        $fail(409, 'PENDING_REVIEW');
    }

    // A deposit only makes sense before any verified payment exists.
    if ($paymentType === 'deposit' && $totals['amountPaid'] > 0.009) {
        $fail(409, 'DEPOSIT_NOT_ALLOWED');
    }
    // The first payment must be the required fixed deposit.
    if ($paymentType === 'full' && $totals['amountPaid'] <= 0.009) {
        $fail(409, 'DEPOSIT_REQUIRED');
    }

    $reference = (string) ($_POST['reference'] ?? '');
    if (pdrGcashReferenceError($reference) !== null) {
        $fail(400, 'INVALID', ['field' => 'reference']);
    }
    $normalizedReference = pdrGcashNormalizeReference($reference);

    $config = pdrGcashConfig();
    $maxProofBytes = (int) ($config['max_proof_bytes'] ?? (5 * 1024 * 1024));

    $proofError = pdrGcashProofError($_FILES['proof'], $maxProofBytes);
    if ($proofError !== null) {
        $fail(422, $proofError);
    }

    $amounts = pdrGcashAmounts(
        (float) $totals['estimatedTotal'],
        (float) $totals['amountPaid'],
        (float) ($config['deposit_amount'] ?? 2000.00)
    );
    $amount = pdrGcashPayableAmount($amounts, $paymentType);
    if ($amount <= 0) {
        $fail(400, 'INVALID', ['field' => 'paymentType']);
    }
    $amount = round($amount, 2);

    $tmpName = (string) $_FILES['proof']['tmp_name'];
    if (!is_uploaded_file($tmpName)) {
        $fail(422, 'INVALID_FILE');
    }

    // Sniffed again so the stored extension always matches the real bytes.
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($tmpName);
    $ext = pdrGcashExtensionForMime($mime);
    if ($ext === null) {
        $fail(422, 'INVALID_FILE');
    }

    $actualSize = filesize($tmpName);
    $actualSize = $actualSize === false ? 0 : (int) $actualSize;
    $originalName = basename((string) ($_FILES['proof']['name'] ?? ''));
    $submittedAt = date('Y-m-d H:i:s');

    $root = dirname(__DIR__, 2);
    $dir = $root . '/uploads/payment_proofs';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        error_log('submit_proof: cannot create ' . $dir);
        $fail(500, 'SERVER_ERROR');
    }

    // Never reuse the client filename.
    $storedName = bin2hex(random_bytes(16)) . '.' . $ext;
    $destination = $dir . '/' . $storedName;
    if (!move_uploaded_file($tmpName, $destination)) {
        error_log('submit_proof: move_uploaded_file failed for ' . $storedName);
        $fail(500, 'SERVER_ERROR');
    }
    @chmod($destination, 0644);
    $savedProof = $destination;
    $proofImage = 'payment_proofs/' . $storedName;

    $newRawResponse = [
        'submitted_at'  => $submittedAt,
        'original_name' => $originalName,
        'mime'          => $mime,
        'size'          => $actualSize,
    ];

    // The GCash reference is unique per provider, so look for an existing row
    // before inserting. A rejected row may be retried with the same reference.
    $existingStmt = $pdo->prepare(
        "SELECT id, reservation_id, status, proof_image, raw_response
           FROM payments
          WHERE provider = 'gcash' AND provider_reference = ?
          ORDER BY id DESC
          LIMIT 1"
    );
    $existingStmt->execute([$normalizedReference]);
    $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        // A reference belongs to exactly one booking; never take over another
        // reservation's row.
        if ((string) $existing['reservation_id'] !== $reservationId
            || (string) $existing['status'] !== 'Rejected') {
            $discardProof($savedProof);
            $fail(409, 'DUPLICATE_REFERENCE');
        }

        $previousRaw = json_decode((string) ($existing['raw_response'] ?? ''), true);
        if (!is_array($previousRaw)) {
            $previousRaw = [];
        }
        $updateRaw = array_merge($previousRaw, $newRawResponse, [
            'resubmitted_at'       => $submittedAt,
            'previous_proof_image' => $existing['proof_image'],
            'previous_review_note' => pdrGcashReviewNote($existing['raw_response'] ?? null),
        ]);

        $update = $pdo->prepare(
            "UPDATE payments
                SET proof_image = ?, amount = ?, payment_type = ?,
                    status = 'For Review', paid_at = NULL, raw_response = ?
              WHERE id = ? AND status = 'Rejected'"
        );
        $update->execute([
            $proofImage,
            $amount,
            $paymentType,
            json_encode($updateRaw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            (int) $existing['id'],
        ]);

        if ($update->rowCount() !== 1) {
            // Another request moved the row between our lookup and update.
            $discardProof($savedProof);
            $fail(409, 'DUPLICATE_REFERENCE');
        }

        $paymentId = (int) $existing['id'];
    } else {
        $insert = $pdo->prepare(
            "INSERT INTO payments
                (reservation_id, provider, provider_reference, external_id, amount,
                 paid_amount, payment_type, payment_channel, proof_image, status,
                 paid_at, raw_response)
             VALUES (?, 'gcash', ?, NULL, ?, NULL, ?, 'GCash', ?, 'For Review', NULL, ?)"
        );
        $insert->execute([
            $reservationId,
            $normalizedReference,
            $amount,
            $paymentType,
            $proofImage,
            json_encode($newRawResponse, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        $paymentId = (int) $pdo->lastInsertId();
    }

    pdrAudit($pdo, 'payment.submit', 'reservation', $reservationId, [
        'paymentId' => $paymentId,
        'amount'    => $amount,
        'reference' => $normalizedReference,
        'status'    => 'For Review',
    ]);

    echo json_encode([
        'ok'        => true,
        'status'    => 'For Review',
        'amount'    => $amount,
        'reference' => $normalizedReference,
        'paymentId' => $paymentId,
    ]);
} catch (Throwable $e) {
    $discardProof($savedProof);

    // The unique (provider, provider_reference) key is the last line of defence
    // against two requests racing for the same reference.
    if ($e instanceof PDOException && (string) $e->getCode() === '23000') {
        error_log('submit_proof duplicate reference: ' . $e->getMessage());
        $fail(409, 'DUPLICATE_REFERENCE');
    }

    error_log('submit_proof error: ' . $e->getMessage());
    $fail(500, 'SERVER_ERROR');
}
