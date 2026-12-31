<?php

declare(strict_types=1);

namespace WordPressDocker\Tests;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class SmokeTestFpmTest extends TestCase
{
    private const array REQUIRED_EXTS = [
        'Zend OPcache',
        'redis',
        'igbinary',
        'zstd',
        'apcu',
        'imagick',
        'gd',
        'intl',
        'curl',
        'mysqli',
        'pdo_mysql',
        'mbstring',
        'xml',
        'zip',
        'bcmath',
        'gmp',
        'exif',
        'fileinfo',
        'iconv',
        'openssl',
        'sodium',
    ];

    private int $capturedStatus = 0;
    private string $capturedBody = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->capturedStatus = 0;
        $this->capturedBody = '';
        putenv('SBS_TEST_MODE=1');
    }

    protected function tearDown(): void
    {
        putenv('SBS_TEST_MODE');
        putenv('EXPECTED_PHP_VERSION');
        unset($GLOBALS['sbs_smoke_probes']);
        parent::tearDown();
    }

    private function buildHappyProbes(array $overrides = []): array
    {
        $defaults = [
            'expected' => '8.5',
            'actual' => '8.5',
            'extension_loaded' => static fn (string $ext): bool => in_array($ext, self::REQUIRED_EXTS, true),
            'imagick_class_exists' => static fn (): bool => true,
            'imagick_formats' => static fn (): array => ['JPEG', 'PNG', 'GIF', 'WEBP', 'AVIF', 'HEIC'],
            'imagick_encode' => static fn (string $enc): string => 'stub-blob',
            'gd_info' => static fn (): array => [
                'JPEG Support' => true,
                'PNG Support' => true,
                'WebP Support' => true,
                'AVIF Support' => true,
            ],
            'iconv' => static fn (string $from, string $to, string $str): string => $str,
            'timezone' => static fn (string $tz): \DateTimeZone => new \DateTimeZone($tz),
            'ini_get' => static fn (string $key): string => 'exec,system',
            'respond' => function (int $statusCode, string $body): void {
                $this->capturedStatus = $statusCode;
                $this->capturedBody = $body;
            },
        ];

        return array_replace($defaults, $overrides);
    }

    private function runScript(array $overrides = []): void
    {
        $GLOBALS['sbs_smoke_probes'] = $this->buildHappyProbes($overrides);
        require dirname(__DIR__) . '/.github/scripts/smoke-test-fpm.php';
    }

    public function testHappyPathReturnsOk(): void
    {
        $this->runScript();

        $this->assertSame(200, $this->capturedStatus);
        $this->assertSame("SMOKE_OK\n", $this->capturedBody);
    }

    public function testPhpVersionMismatch(): void
    {
        $this->runScript([
            'expected' => '8.6',
            'actual' => '8.5',
        ]);

        $this->assertSame(500, $this->capturedStatus);
        $this->assertStringContainsString('PHP version mismatch: got 8.5, want 8.6', $this->capturedBody);
    }

    public function testMissingRequiredExtensions(): void
    {
        $this->runScript([
            'extension_loaded' => static fn (string $ext): bool => false,
        ]);

        $this->assertSame(500, $this->capturedStatus);
        foreach (self::REQUIRED_EXTS as $ext) {
            $this->assertStringContainsString("Missing extension: {$ext}", $this->capturedBody);
        }
    }

    public function testForbiddenExtensionsLoaded(): void
    {
        $this->runScript([
            'extension_loaded' => static fn (string $ext): bool => true,
        ]);

        $this->assertSame(500, $this->capturedStatus);
        $this->assertStringContainsString('Forbidden extension loaded: ffi', $this->capturedBody);
        $this->assertStringContainsString('Forbidden extension loaded: readline', $this->capturedBody);
    }

    public function testImagickMissingAndBlockedFormats(): void
    {
        $this->runScript([
            'imagick_formats' => static fn (): array => ['MVG', 'MSL', 'URL', 'PDF', 'PS', 'XPS'],
        ]);

        $this->assertSame(500, $this->capturedStatus);
        foreach (['JPEG', 'PNG', 'GIF', 'WEBP', 'AVIF', 'HEIC'] as $fmt) {
            $this->assertStringContainsString("Imagick missing format: {$fmt}", $this->capturedBody);
        }
        foreach (['MVG', 'MSL', 'URL', 'PDF', 'PS', 'XPS'] as $blocked) {
            $this->assertStringContainsString(
                "Imagick still exposes blocked format: {$blocked}",
                $this->capturedBody
            );
        }
    }

    public function testImagickEmptyBlob(): void
    {
        $this->runScript([
            'imagick_encode' => static fn (string $enc): string => '',
        ]);

        $this->assertSame(500, $this->capturedStatus);
        foreach (['jpeg', 'png', 'webp', 'avif'] as $enc) {
            $this->assertStringContainsString("Imagick produced empty {$enc} blob", $this->capturedBody);
        }
    }

    public function testImagickThrowsExceptionDuringEncode(): void
    {
        $this->runScript([
            'imagick_encode' => static function (string $enc): string {
                throw new \RuntimeException('encode boom');
            },
        ]);

        $this->assertSame(500, $this->capturedStatus);
        foreach (['jpeg', 'png', 'webp', 'avif'] as $enc) {
            $this->assertStringContainsString("Imagick {$enc} failed: encode boom", $this->capturedBody);
        }
    }

    public function testSkipsImagickWhenClassUnavailable(): void
    {
        $this->runScript([
            'imagick_class_exists' => static fn (): bool => false,
        ]);

        $this->assertSame(200, $this->capturedStatus);
        $this->assertSame("SMOKE_OK\n", $this->capturedBody);
    }

    public function testGdMissingCapabilities(): void
    {
        $this->runScript([
            'gd_info' => static fn (): array => [],
        ]);

        $this->assertSame(500, $this->capturedStatus);
        foreach (['JPEG Support', 'PNG Support', 'WebP Support', 'AVIF Support'] as $cap) {
            $this->assertStringContainsString("GD missing capability: {$cap}", $this->capturedBody);
        }
    }

    public function testSkipsGdWhenUnavailable(): void
    {
        $this->runScript([
            'gd_info' => static fn (): ?array => null,
        ]);

        $this->assertSame(200, $this->capturedStatus);
        $this->assertSame("SMOKE_OK\n", $this->capturedBody);
    }

    public function testRuntimeSystemCheckFailures(): void
    {
        $this->runScript([
            'iconv' => static fn (string $from, string $to, string $str): false => false,
            'timezone' => static function (string $tz): \DateTimeZone {
                throw new \DateInvalidTimeZoneException('bad zone');
            },
            'ini_get' => static fn (string $key): string => '',
        ]);

        $this->assertSame(500, $this->capturedStatus);
        $this->assertStringContainsString('iconv conversion failed', $this->capturedBody);
        $this->assertStringContainsString('DateTimeZone failed: bad zone', $this->capturedBody);
        $this->assertStringContainsString('disable_functions from www.conf not applied', $this->capturedBody);
    }

    public function testSkipsDisableFunctionsCheckWhenRequested(): void
    {
        $this->runScript([
            'skip_disable_functions' => true,
            'ini_get' => static fn (string $key): string => '',
        ]);

        $this->assertSame(200, $this->capturedStatus);
        $this->assertSame("SMOKE_OK\n", $this->capturedBody);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDefaultProductionProbesErrorResponse(): void
    {
        if (!class_exists(\Imagick::class, false)) {
            require_once dirname(__DIR__) . '/stubs/Imagick_Stub.php';
        }
        putenv('SBS_TEST_MODE');
        putenv('EXPECTED_PHP_VERSION=9.9');

        ob_start();
        try {
            require dirname(__DIR__) . '/.github/scripts/smoke-test-fpm.php';
            $output = (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }

        $this->assertStringContainsString('PHP version mismatch:', $output);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDefaultRespondSuccessResponse(): void
    {
        putenv('SBS_TEST_MODE=1');
        $GLOBALS['sbs_smoke_probes'] = [
            'expected' => '8.5',
            'actual' => '8.5',
            'extension_loaded' => static fn (string $ext): bool => in_array($ext, self::REQUIRED_EXTS, true),
            'imagick_class_exists' => static fn (): bool => true,
            'imagick_formats' => static fn (): array => ['JPEG', 'PNG', 'GIF', 'WEBP', 'AVIF', 'HEIC'],
            'imagick_encode' => static fn (string $enc): string => 'stub-blob',
            'gd_info' => static fn (): array => [
                'JPEG Support' => true,
                'PNG Support' => true,
                'WebP Support' => true,
                'AVIF Support' => true,
            ],
            'iconv' => static fn (string $from, string $to, string $str): string => $str,
            'timezone' => static fn (string $tz): \DateTimeZone => new \DateTimeZone($tz),
            'ini_get' => static fn (string $key): string => 'exec',
        ];

        ob_start();
        try {
            require dirname(__DIR__) . '/.github/scripts/smoke-test-fpm.php';
            $output = (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }

        $this->assertSame("SMOKE_OK\n", $output);
    }
}
