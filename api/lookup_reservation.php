<?php
/**
 * API: Lookup Reservation (Customer view with masked phone/email)
 * Pio De Roda Hospitality Reservation and Event Booking System
 */
header('Content-Type: application/json');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/lookup_guard.php';
require_once __DIR__ . '/capacity.php';
require_once __DIR__ . '/../config/payments.php';
require_once __DIR__ . '/../lib/GcashPayment.php';

$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput, true);

$reservationId = pdrLookupNormalizeId((string) ($data['reservationId'] ?? ''));
$bookingPin = trim((string) ($data['bookingPin'] ?? ''));

if ($reservationId === '' || $bookingPin === '') {
    http_response_code(404);
    echo json_encode(['ok' => false, 'reason' => 'NOT_FOUND']);
    exit();
}

$lock = pdrLookupGuard($pdo, $reservationId);
if ($lock !== null) {
    pdrLookupReject($lock);
}

try {
    $stmt = $pdo->prepare("SELECT * FROM reservations WHERE reservation_id = ?");
    $stmt->execute([$reservationId]);
    $res = $stmt->fetch();

    if (!$res || !password_verify($bookingPin, $res['booking_pin_hash'])) {
        pdrLookupRecord($pdo, $reservationId, false);
        http_response_code(404);
        echo json_encode(['ok' => false, 'reason' => 'NOT_FOUND']);
        exit();
    }

    pdrLookupRecord($pdo, $reservationId, true);

    $fresh = $pdo->prepare("SELECT amount_paid, payment_status, payment_method FROM reservations WHERE reservation_id = ?");
    $fresh->execute([$reservationId]);
    $freshRow = $fresh->fetch(PDO::FETCH_ASSOC);
    if ($freshRow) {
        $res = array_merge($res, $freshRow);
    }

    // Mask phone and email
    $phone = $res['contact_number'];
    $phoneMasked = strlen($phone) < 4 ? '••••' : substr($phone, 0, 2) . str_repeat('*', strlen($phone) - 3) . substr($phone, -1);

    $email = $res['email'];
    $at = strpos($email, '@');
    $emailMasked = $at === false ? '••••' : substr($email, 0, 1) . '***' . substr($email, $at);

    // T-37: expose the self-service policy so the page never has to hardcode
    // the windows. The server re-checks every rule on submit anyway.
    $daysUntilEvent = pdrDaysUntilDate((string) $res['event_date']);
    $rescheduleCount = (int) ($res['reschedule_count'] ?? 0);
    $changeable = in_array((string) $res['status'], ['Pending', 'Confirmed'], true);

    // Payment summary comes from the same cached columns the customer payment
    // page uses, so the booking-status page can show paid/balance too.
    $estimatedTotal = round((float) ($res['estimated_total'] ?? 0), 2);
    $amountPaid     = round((float) ($res['amount_paid'] ?? 0), 2);
    $balance        = max(0.0, round($estimatedTotal - $amountPaid, 2));
    $paymentStatus  = trim((string) ($res['payment_status'] ?? ''));
    if ($paymentStatus === '') {
        $paymentStatus = pdrPaymentStatus($estimatedTotal, $amountPaid);
    }

    $customerView = [
        'reservationId' => $res['reservation_id'],
        'status' => $res['status'],
        'submittedAt' => $res['submitted_at'],
        'customerName' => $res['customer_name'],
        'contactPerson' => $res['contact_person'],
        'contactNumberMasked' => $phoneMasked,
        'emailMasked' => $emailMasked,
        'address' => $res['address'] ?? null,
        'eventDate' => $res['event_date'],
        'eventTime' => $res['event_time'],
        'eventType' => $res['event_type'],
        'guests' => $res['guests'],
        'mainService' => $res['main_service'],
        'selectedPackage' => $res['selected_package'],
        'mainCourses' => $res['main_courses'] ? json_decode($res['main_courses'], true) : [],
        'additionalServices' => $res['additional_services'] ? json_decode($res['additional_services'], true) : [],
        // Raw numeric amount — the client formats it (see booking-status.js money()).
        // Sending a pre-formatted "₱1,234.00" here made Number() return NaN.
        'estimatedTotal' => $estimatedTotal,
        'amountPaid' => $amountPaid,
        'balance' => $balance,
        'paymentStatus' => $paymentStatus,
        'paymentMethod' => $res['payment_method'] ?? null,
        'daysUntilEvent' => $daysUntilEvent,
        'rescheduleCount' => $rescheduleCount,
        'maxReschedules' => PDR_MAX_RESCHEDULES,
        'cancelMinDays' => PDR_CANCEL_MIN_DAYS,
        'rescheduleMinDays' => PDR_RESCHEDULE_MIN_DAYS,
        'canCancel' => $changeable && $daysUntilEvent >= PDR_CANCEL_MIN_DAYS,
        'canReschedule' => $changeable
            && $daysUntilEvent >= PDR_RESCHEDULE_MIN_DAYS
            && $rescheduleCount < PDR_MAX_RESCHEDULES,
    ];

    // GCash review state (same rules as api/payments/status.php). Scoped to
    // provider='gcash' so historical gateway rows are ignored. Wrapped so an
    // install without the payments table still returns the booking.
    $pendingReview = false;
    $latestPayment = null;
    try {
        $latestStmt = $pdo->prepare(
            "SELECT status, provider_reference, created_at, raw_response
               FROM payments
              WHERE reservation_id = ? AND provider = 'gcash'
              ORDER BY id DESC
              LIMIT 1"
        );
        $latestStmt->execute([$reservationId]);
        $latestRow = $latestStmt->fetch(PDO::FETCH_ASSOC);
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
    } catch (Throwable $reviewErr) {
        error_log('lookup_reservation review state: ' . $reviewErr->getMessage());
    }

    $customerView['pendingReview'] = $pendingReview;
    $customerView['latestPayment'] = $latestPayment;

    echo json_encode(['ok' => true, 'reservation' => $customerView]);

} catch (Throwable $e) {
    error_log('lookup_reservation error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'reason' => 'NETWORK']);
}
