<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GcashPaymentTest extends TestCase
{
    #[DataProvider('amounts')]
    public function testAmounts(float $total, float $paid, float $depositAmount, float $balance, float $deposit, float $full): void
    {
        $a = pdrGcashAmounts($total, $paid, $depositAmount);
        self::assertSame($balance, $a['balance']);
        self::assertSame($deposit, $a['deposit']);
        self::assertSame($full, $a['full']);
    }

    public static function amounts(): array
    {
        return [
            'unpaid fixed deposit' => [5000.0, 0.0, 2000.0, 5000.0, 2000.0, 5000.0],
            'deposit already paid' => [5000.0, 2000.0, 2000.0, 3000.0, 2000.0, 3000.0],
            'balance below deposit cap' => [1500.0, 0.0, 2000.0, 1500.0, 1500.0, 1500.0],
            'remaining balance below deposit' => [5000.0, 3500.0, 2000.0, 1500.0, 1500.0, 1500.0],
            'fully paid' => [5000.0, 5000.0, 2000.0, 0.0, 0.0, 0.0],
            'no estimate' => [0.0, 0.0, 2000.0, 0.0, 0.0, 0.0],
            'invalid deposit defaults to 2000' => [5000.0, 0.0, 0.0, 5000.0, 2000.0, 5000.0],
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
