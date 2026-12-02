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
    // Fixed non-refundable deposit required as the first payment (PHP). Capped
    // to the remaining balance when the booking total is smaller.
    'deposit_amount'  => 2000.00,
    'max_proof_bytes' => 5 * 1024 * 1024,
];
