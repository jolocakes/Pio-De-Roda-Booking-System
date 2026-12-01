<?php
/**
 * GCash manual-payment helpers.
 *
 * Pure functions shared by the public proof-submission endpoint, the admin
 * review API, and the payment page. Nothing here touches the database or the
 * session, so the unit suite can exercise the money, reference, and upload
 * rules without a server.
 */

if (!function_exists('pdrGcashConfig')) {
    /**
     * GCash display + limit config, merged over the safe defaults so a missing
     * or partial config/gcash.php still yields a usable array.
     */
    function pdrGcashConfig(): array
    {
        static $config = null;
        if ($config !== null) {
            return $config;
        }

        $defaults = [
            'account_name'    => '',
            'account_number'  => '',
            'qr_image'        => 'GcashQR.jpg',
            'demo_mode'       => true,
            'deposit_percent' => 50,
            'max_proof_bytes' => 5 * 1024 * 1024,
        ];

        $path = dirname(__DIR__) . '/config/gcash.php';
        $loaded = is_file($path) ? require $path : [];

        $config = array_merge($defaults, is_array($loaded) ? $loaded : []);

        return $config;
    }
}

if (!function_exists('pdrGcashAmounts')) {
    /**
     * Split the outstanding balance into the deposit and full-payment options.
     * The deposit is a percentage of the estimate, but never more than the
     * balance and never less than ₱1.00 (unless the balance itself is smaller).
     */
    function pdrGcashAmounts(float $total, float $paid, int $percent): array
    {
        if ($percent < 1 || $percent > 99) {
            $percent = 50;
        }

        $balance = round($total - $paid, 2);
        if ($balance <= 0) {
            return ['balance' => 0.0, 'deposit' => 0.0, 'full' => 0.0];
        }

        $deposit = min($balance, max(1.0, round($total * $percent / 100, 2)));

        return [
            'balance' => $balance,
            'deposit' => round($deposit, 2),
            'full'    => $balance,
        ];
    }
}

if (!function_exists('pdrGcashPayableAmount')) {
    /**
     * Amount the customer asked to pay. Unknown types return 0.0 so the caller
     * can refuse the request instead of charging a guessed figure.
     */
    function pdrGcashPayableAmount(array $amounts, string $paymentType): float
    {
        return match (strtolower($paymentType)) {
            'deposit' => (float) ($amounts['deposit'] ?? 0.0),
            'full'    => (float) ($amounts['full'] ?? 0.0),
            default   => 0.0,
        };
    }
}

if (!function_exists('pdrGcashNormalizeReference')) {
    /**
     * Canonical form of a GCash reference: trimmed, spaces/dashes removed,
     * uppercased. Duplicate detection and storage both use this value.
     */
    function pdrGcashNormalizeReference(string $reference): string
    {
        return strtoupper(str_replace([' ', '-'], '', trim($reference)));
    }
}

if (!function_exists('pdrGcashReferenceError')) {
    /**
     * Validate a GCash reference. Returns REQUIRED, INVALID, or null.
     */
    function pdrGcashReferenceError(string $reference): ?string
    {
        $normalized = pdrGcashNormalizeReference($reference);
        if ($normalized === '') {
            return 'REQUIRED';
        }
        if (!preg_match('/^[A-Z0-9]{6,32}$/', $normalized)) {
            return 'INVALID';
        }

        return null;
    }
}

if (!function_exists('pdrGcashExtensionForMime')) {
    /**
     * File extension for an allowed proof MIME type, or null when unsupported.
     */
    function pdrGcashExtensionForMime(string $mime): ?string
    {
        return match (strtolower($mime)) {
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            default      => null,
        };
    }
}

if (!function_exists('pdrGcashProofError')) {
    /**
     * Validate an uploaded proof file. The browser-supplied `size` is ignored;
     * the real byte count and MIME are read from the temporary file. Returns
     * INVALID_FILE, FILE_TOO_LARGE, or null.
     */
    function pdrGcashProofError(array $file, int $maxBytes): ?string
    {
        if (!isset($file['error'], $file['tmp_name']) || (int) $file['error'] !== UPLOAD_ERR_OK) {
            return 'INVALID_FILE';
        }

        $tmp = (string) $file['tmp_name'];
        if ($tmp === '' || !is_file($tmp) || !is_readable($tmp)) {
            return 'INVALID_FILE';
        }

        $size = filesize($tmp);
        if ($size === false) {
            return 'INVALID_FILE';
        }
        if ($size > $maxBytes) {
            return 'FILE_TOO_LARGE';
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($tmp);
        if (pdrGcashExtensionForMime((string) $mime) === null) {
            return 'INVALID_FILE';
        }

        $info = @getimagesize($tmp);
        if ($info === false) {
            return 'INVALID_FILE';
        }
        if (($info[0] ?? 0) > 6000 || ($info[1] ?? 0) > 6000) {
            return 'INVALID_FILE';
        }

        return null;
    }
}

if (!function_exists('pdrGcashProofPath')) {
    /**
     * Resolve a stored proof path against the uploads base directory. Returns
     * null for traversal, absolute paths, missing files, or anything that
     * escapes the base.
     */
    function pdrGcashProofPath(string $relative, string $baseDir): ?string
    {
        $relative = trim($relative);
        if ($relative === '' || str_contains($relative, '..')) {
            return null;
        }
        if ($relative[0] === '/' || $relative[0] === '\\' || preg_match('/^[A-Za-z]:[\\\\\/]/', $relative)) {
            return null;
        }

        $base = realpath($baseDir);
        if ($base === false) {
            return null;
        }

        $candidate = $base . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative);
        $path = realpath($candidate);
        if ($path === false) {
            return null;
        }

        $prefix = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!str_starts_with($path, $prefix)) {
            return null;
        }

        return is_file($path) ? $path : null;
    }
}

if (!function_exists('pdrGcashReviewNote')) {
    /**
     * Staff rejection note from a payment row's raw_response JSON, or null.
     */
    function pdrGcashReviewNote(?string $rawResponse): ?string
    {
        if ($rawResponse === null || $rawResponse === '') {
            return null;
        }

        $data = json_decode($rawResponse, true);
        if (!is_array($data)) {
            return null;
        }

        $note = $data['review_note'] ?? null;
        if (!is_string($note)) {
            return null;
        }

        $note = trim($note);

        return $note === '' ? null : $note;
    }
}
