<?php
/**
 * Authenticated GCash payment-proof streamer.
 *
 *   payment_proof.php?id=<paymentId>
 *
 * The payment ID is the only input. The stored proof_image path is resolved
 * under uploads/ by pdrGcashProofPath(), which rejects traversal, absolute
 * paths and missing files, so a client can never name a file to read.
 */

require_once __DIR__ . '/../config/csrf.php';

pdrSessionStart();

if (!isset($_SESSION['admin_id'])) {
    http_response_code(401);
    header('Cache-Control: no-store');
    exit();
}

require_once __DIR__ . '/../config/rbac.php';

if (!pdrCan('manage_payments')) {
    http_response_code(403);
    header('Cache-Control: no-store');
    exit();
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/GcashPayment.php';

function pdrProofNotFound(): void
{
    http_response_code(404);
    header('Cache-Control: no-store');
    exit();
}

$id = (int) ($_GET['id'] ?? 0);
if ($id <= 0) {
    pdrProofNotFound();
}

$stmt = $pdo->prepare(
    "SELECT proof_image FROM payments WHERE id = ? AND provider = 'gcash'"
);
$stmt->execute([$id]);
$row = $stmt->fetch();

if (!$row || $row['proof_image'] === null || $row['proof_image'] === '') {
    pdrProofNotFound();
}

$path = pdrGcashProofPath((string) $row['proof_image'], __DIR__ . '/../uploads');
if ($path === null) {
    pdrProofNotFound();
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = (string) $finfo->file($path);
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
    pdrProofNotFound();
}

$size = filesize($path);
if ($size === false) {
    pdrProofNotFound();
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . $size);
header('Content-Disposition: inline');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

readfile($path);
exit();
