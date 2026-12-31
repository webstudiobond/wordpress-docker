<?php

declare(strict_types=1);

(static function (): void {
    $probes = [];
    if (\PHP_SAPI === 'cli' && \defined('SBS_TEST_SUITE') && \getenv('SBS_TEST_MODE', true) === '1') {
        if (isset($GLOBALS['sbs_smoke_probes']) && \is_array($GLOBALS['sbs_smoke_probes'])) {
            $probes = $GLOBALS['sbs_smoke_probes'];
        }
    }

    $expected = isset($probes['expected']) && \is_string($probes['expected'])
        ? $probes['expected']
        : (\getenv('EXPECTED_PHP_VERSION') ?: '');
    $actual = isset($probes['actual']) && \is_string($probes['actual'])
        ? $probes['actual']
        : \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION;

    /** @var callable(string): bool $extensionLoaded */
    $extensionLoaded = isset($probes['extension_loaded']) && \is_callable($probes['extension_loaded'])
        ? $probes['extension_loaded']
        : static fn (string $ext): bool => \extension_loaded($ext);

    /** @var callable(): bool $imagickClassExists */
    $imagickClassExists = isset($probes['imagick_class_exists']) && \is_callable($probes['imagick_class_exists'])
        ? $probes['imagick_class_exists']
        : static fn (): bool => \class_exists(\Imagick::class);

    /** @var callable(): list<string> $imagickFormats */
    $imagickFormats = isset($probes['imagick_formats']) && \is_callable($probes['imagick_formats'])
        ? $probes['imagick_formats']
        : static fn (): array => \Imagick::queryFormats();

    /** @var callable(string): string $imagickEncode */
    $imagickEncode = isset($probes['imagick_encode']) && \is_callable($probes['imagick_encode'])
        ? $probes['imagick_encode']
        : static function (string $enc): string {
            $im = new \Imagick();
            $im->newImage(16, 16, new \ImagickPixel('#336699'));
            $im->resizeImage(8, 8, \Imagick::FILTER_LANCZOS, 1);
            $im->setImageFormat($enc);
            $blob = $im->getImageBlob();
            $im->clear();
            return $blob;
        };

    /** @var callable(): ?array<string, mixed> $gdInfo */
    $gdInfo = isset($probes['gd_info']) && \is_callable($probes['gd_info'])
        ? $probes['gd_info']
        : static fn (): ?array => \function_exists('gd_info') ? \gd_info() : null;

    /** @var callable(string, string, string): (string|false) $iconvFn */
    $iconvFn = isset($probes['iconv']) && \is_callable($probes['iconv'])
        ? $probes['iconv']
        : static fn (string $from, string $to, string $str): string|false => @\iconv($from, $to, $str);

    /** @var callable(string): \DateTimeZone $timezoneFactory */
    $timezoneFactory = isset($probes['timezone']) && \is_callable($probes['timezone'])
        ? $probes['timezone']
        : static fn (string $tz): \DateTimeZone => new \DateTimeZone($tz);

    /** @var callable(string): string $iniGet */
    $iniGet = isset($probes['ini_get']) && \is_callable($probes['ini_get'])
        ? $probes['ini_get']
        : static fn (string $key): string => (string) \ini_get($key);

    /** @var callable(int, string): void $respond */
    $respond = isset($probes['respond']) && \is_callable($probes['respond'])
        ? $probes['respond']
        : static function (int $statusCode, string $body): void {
            if ($statusCode !== 200) {
                \http_response_code($statusCode);
            }
            \header('Content-Type: text/plain');
            echo $body;
        };

    $errors = [];

    if ($expected !== '' && $actual !== $expected) {
        $errors[] = "PHP version mismatch: got {$actual}, want {$expected}";
    }

    $requiredExts = [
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
    foreach ($requiredExts as $ext) {
        if (!$extensionLoaded($ext)) {
            $errors[] = "Missing extension: {$ext}";
        }
    }

    foreach (['ffi', 'readline'] as $forbidden) {
        if ($extensionLoaded($forbidden)) {
            $errors[] = "Forbidden extension loaded: {$forbidden}";
        }
    }

    if ($imagickClassExists()) {
        $formats = \array_map('strtoupper', $imagickFormats());
        foreach (['JPEG', 'PNG', 'GIF', 'WEBP', 'AVIF', 'HEIC'] as $fmt) {
            if (!\in_array($fmt, $formats, true)) {
                $errors[] = "Imagick missing format: {$fmt}";
            }
        }
        foreach (['MVG', 'MSL', 'URL', 'PDF', 'PS', 'XPS'] as $blocked) {
            if (\in_array($blocked, $formats, true)) {
                $errors[] = "Imagick still exposes blocked format: {$blocked}";
            }
        }
        foreach (['jpeg', 'png', 'webp', 'avif'] as $enc) {
            try {
                $blob = $imagickEncode($enc);
                if ($blob === '') {
                    $errors[] = "Imagick produced empty {$enc} blob";
                }
            } catch (\Throwable $e) {
                $errors[] = "Imagick {$enc} failed: " . $e->getMessage();
            }
        }
    }

    $gd = $gdInfo();
    if ($gd !== null) {
        foreach (['JPEG Support', 'PNG Support', 'WebP Support', 'AVIF Support'] as $cap) {
            if (empty($gd[$cap])) {
                $errors[] = "GD missing capability: {$cap}";
            }
        }
    }

    if ($iconvFn('UTF-8', 'Windows-1251', 'Тест') === false) {
        $errors[] = 'iconv conversion failed';
    }

    try {
        $timezoneFactory('UTC');
    } catch (\Throwable $e) {
        $errors[] = 'DateTimeZone failed: ' . $e->getMessage();
    }

    $skipDisableFunctions = isset($probes['skip_disable_functions']) && \is_bool($probes['skip_disable_functions'])
        ? $probes['skip_disable_functions']
        : \getenv('SMOKE_SKIP_DISABLE_FUNCTIONS') === '1';

    if (!$skipDisableFunctions) {
        $disabled = $iniGet('disable_functions');
        if (!\str_contains($disabled, 'exec')) {
            $errors[] = 'disable_functions from www.conf not applied';
        }
    }

    if ($errors !== []) {
        $respond(500, \implode("\n", $errors) . "\n");
        return;
    }

    $respond(200, "SMOKE_OK\n");
})();
