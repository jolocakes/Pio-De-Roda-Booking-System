<?php
/**
 * API: Get payment summary for a reservation (verified by ID+PIN).
 * POST JSON: { reservationId, bookingPin }
 */
header('Content-Type: application/json');
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../lookup_guard.php';
require_once __DIR__ . '/../../config/payments.php';
require_once __DIR__ . '/../../lib/GcashPayment.php';

$raw = file_get_contents('php://input');
$data = json_decode($raw, true) ?: [];
$reservationId = pdrLookupNormalizeId((string) ($data['reservationId'] ?? ''));
$bookingPin    = trim((string) ($data['bookingPin'] ?? ''));

if ($reservationId === '' || $bookingPin === '') {
    http_response_code(404);
    echo json_encode(['ok' => false, 'reason' => 'NOT_FOUND']);
    exit();
}

$lock = pdrLookupGuard($pdo, $reservationId);
if ($lock !== null) {
    pdrLookupReject($lock);
}

// GCash display details are config-only, so they are available even when the
// ledger columns are still missing (the fallback branch below reuses them).
$gcashConfig   = pdrGcashConfig();
$depositAmount = round((float) ($gcashConfig['deposit_amount'] ?? 2000.00), 2);
$gcash = [
    'accountName'      => (string) ($gcashConfig['account_name'] ?? ''),
    'accountNumber'    => (string) ($gcashConfig['account_number'] ?? ''),
    'qrImage'          => (string) ($gcashConfig['qr_image'] ?? ''),
    'qrImageAvailable' => is_file(dirname(__DIR__, 2) . '/' . (string) ($gcashConfig['qr_image'] ?? '')),
    'demoMode'         => (bool) ($gcashConfig['demo_mode'] ?? true),
];

try {
    $stmt = $pdo->prepare("SELECT reservation_id, booking_pin_hash, status, estimated_total, payment_status, amount_paid, payment_method FROM reservations WHERE reservation_id = ?");
    $stmt->execute([$reservationId]);
    $res = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$res || !password_verify($bookingPin, $res['booking_pin_hash'])) {
        pdrLookupRecord($pdo, $reservationId, false);
        http_response_code(404);
        echo json_encode(['ok' => false, 'reason' => 'NOT_FOUND']);
        exit();
    }

    pdrLookupRecord($pdo, $reservationId, true);

    $fresh = $pdo->prepare("SELECT payment_status, amount_paid, payment_method FROM reservations WHERE reservation_id = ?");
    $fresh->execute([$reservationId]);
    $freshRow = $fresh->fetch(PDO::FETCH_ASSOC);
    if ($freshRow) {
        $res = array_merge($res, $freshRow);
    }

    $est = (float)($res['estimated_total'] ?? 0);
    $paid = (float)($res['amount_paid'] ?? 0);
    $balance = max(0.0, round($est - $paid, 2));

    $p = $pdo->prepare("SELECT id, provider, provider_reference, amount, payment_type, payment_channel, status, created_at, paid_at FROM payments WHERE reservation_id = ? ORDER BY id DESC LIMIT 10");
    $p->execute([$reservationId]);
    $payments = $p->fetchAll(PDO::FETCH_ASSOC);

    // GCash review state: the newest submission plus whether one is still open.
    // Both queries are scoped to provider='gcash' so historical gateway rows
    // never drive the customer-facing state.
    $latestStmt = $pdo->prepare(
        "SELECT status, provider_reference, created_at, raw_response
           FROM payments
          WHERE reservation_id = ? AND provider = 'gcash'
          ORDER BY id DESC
          LIMIT 1"
    );
    $latestStmt->execute([$reservationId]);
    $latestRow = $latestStmt->fetch(PDO::FETCH_ASSOC);
    $latestPayment = null;
    if ($latestRow) {
        $latestPayment = [
            'status'          => $latestRow['status'],
            'reference'       => $latestRow['provider_reference'],
            'submittedAt'     => $latestRow['created_at'],
            'rejectionReason' => pdrGcashReviewNote($latestRow['raw_response'] ?? null),
        ];
    }

    $reviewStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM payments
          WHERE reservation_id = ? AND provider = 'gcash' AND status = 'For Review'"
    );
    $reviewStmt->execute([$reservationId]);
    $pendingReview = (int) $reviewStmt->fetchColumn() > 0;

    echo json_encode([
        'ok' => true,
        'depositAmount' => $depositAmount,
        'gcash' => $gcash,
        'pendingReview' => $pendingReview,
        'latestPayment' => $latestPayment,
        'reservation' => [
            'reservationId' => $res['reservation_id'],
            'status'        => $res['status'],
            'estimatedTotal'=> $est,
            'amountPaid'    => $paid,
            'balance'       => $balance,
            'paymentStatus' => $res['payment_status'] ?? ($balance <= 0 && $est > 0 ? 'Paid' : 'Unpaid'),
            'paymentMethod' => $res['payment_method'],
        ],
        'payments' => $payments,
    ]);
} catch (Throwable $e) {
    // Fallback if migration not yet applied (payment_status/amount_paid columns missing)
    try {
        $stmt = $pdo->prepare("SELECT reservation_id, booking_pin_hash, status, estimated_total, payment_method FROM reservations WHERE reservation_id = ?");
        $stmt->execute([$reservationId]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$res || !password_verify($bookingPin, $res['booking_pin_hash'])) {
            pdrLookupRecord($pdo, $reservationId, false);
            http_response_code(404); echo json_encode(['ok'=>false,'reason'=>'NOT_FOUND']); exit();
        }
        pdrLookupRecord($pdo, $reservationId, true);
        echo json_encode(['ok'=>true,'depositAmount'=>$depositAmount,'gcash'=>$gcash,
            'pendingReview'=>false,'latestPayment'=>null,
            'reservation'=>[
            'reservationId'=>$res['reservation_id'],'status'=>$res['status'],
            'estimatedTotal'=>(float)$res['estimated_total'],'amountPaid'=>0,
            'balance'=>(float)$res['estimated_total'],'paymentStatus'=>'Unpaid',
            'paymentMethod'=>$res['payment_method']
        ],'payments'=>[],'warning'=>'MIGRATION_NEEDED']);
    } catch (Throwable $e2) {
        error_log('payments/status fallback error: ' . $e2->getMessage());
        http_response_code(500); echo json_encode(['ok'=>false,'reason'=>'SERVER_ERROR']);
    }
}
