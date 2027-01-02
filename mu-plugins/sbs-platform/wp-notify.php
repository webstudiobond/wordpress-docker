<?php

/**
 * Plugin Name: WP Notify Mailer
 * Description: Intercepts wp_mail() and dispatches payloads to go-notifier over a local UNIX socket.
 * Version: 1.1.0
 * Author: underhax
 */

declare(strict_types=1);

namespace WordPressDocker\Notify {
    final class WpNotifyMailer
    {
        private const array BLOCKED_ATTACHMENT_PREFIXES = [
            '/etc/',
            '/private/etc/',
            '/run/',
            '/var/run/',
            '/private/var/run/',
            '/proc/',
            '/sys/',
            '/dev/',
            '/root/',
            '/usr/',
            '/var/www/.wp-cli/',
        ];

        private const array BLOCKED_ALLOWED_DIR_EXACT = [
            '',
            '/private',
            '/var',
            '/private/var',
            '/var/www',
            '/var/www/html',
            '/tmp',
            '/private/tmp',
            '/var/www/tmp',
        ];

        private const array DEFAULT_ALLOWED_ATTACHMENT_EXTENSIONS = [
            'pdf',
            'doc',
            'docx',
            'xls',
            'xlsx',
            'ppt',
            'pptx',
            'odt',
            'ods',
            'rtf',
            'txt',
            'csv',
            'jpg',
            'jpeg',
            'png',
            'gif',
            'webp',
            'avif',
            'heic',
        ];

        private const array BLOCKED_ATTACHMENT_EXTENSIONS = [
            'php',
            'php3',
            'php4',
            'php5',
            'php7',
            'php8',
            'pht',
            'phtml',
            'phar',
            'inc',
            'env',
            'ini',
            'conf',
            'sh',
            'bash',
            'cgi',
            'pl',
            'py',
            'rb',
            'jsp',
            'asp',
            'aspx',
            'key',
            'pem',
            'crt',
            'p12',
            'pfx',
            'sock',
            'sql',
            'sqlite',
            'sqlite3',
            'db',
            'log',
            'bak',
            'old',
            'orig',
            'swp',
            'swo',
            'htaccess',
            'htpasswd',
        ];

        /**
         * @param (callable(string, string): bool)|null $transport
         * @param (callable(string): (string|false))|null $mimeDetector
         * @param (callable(string): void)|null $logger
         * @param (callable(\CurlHandle): array{string|bool, int, string})|null $curlExecutor
         * @param list<string>|null $allowedAttachmentDirs
         * @param list<string>|null $allowedAttachmentExtensions
         */
        public function __construct(
            private readonly ?string $socketPath = null,
            private readonly ?int $maxAttachmentSizeMb = null,
            private readonly mixed $transport = null,
            private readonly mixed $mimeDetector = null,
            private readonly ?string $logLevel = null,
            private readonly mixed $logger = null,
            private readonly mixed $curlExecutor = null,
            private readonly ?array $allowedAttachmentDirs = null,
            private readonly ?array $allowedAttachmentExtensions = null
        ) {
        }

        /**
         * @param string|array<int|string, string> $to
         * @param string $subject
         * @param string $message
         * @param string|array<int|string, string> $headers
         * @param string|array<int|string, string> $attachments
         */
        public function send(
            string|array $to,
            string $subject,
            string $message,
            string|array $headers = '',
            string|array $attachments = []
        ): bool {
            $recipients = $this->parseAddressList($to);
            [$isHtml, $replyTo, $cc, $bcc] = $this->parseHeaders($headers);

            if ($recipients === [] && $cc === [] && $bcc === []) {
                $this->logDebug('wp-notify skipped: empty recipients (to/cc/bcc)');
                return false;
            }

            $bodyText = $isHtml ? '' : $message;
            $bodyHtml = $isHtml ? $message : '';

            $parsedAttachments = $this->parseAttachments($attachments);
            $socket = $this->resolveSocketPath();

            $mailData = [
                'to' => $recipients,
                'cc' => $cc,
                'bcc' => $bcc,
                'subject' => $subject,
                'attachments' => $parsedAttachments,
            ];

            if ($socket === '' || \is_link($socket) || !\file_exists($socket)) {
                $reason = 'wp-notify socket missing: ' . $socket;
                $this->log($reason);
                $this->triggerMailFailed($reason, $mailData);
                return false;
            }

            $payload = [
                'to' => $recipients,
                'cc' => $cc,
                'bcc' => $bcc,
                'subject' => $subject,
                'body_text' => $bodyText,
                'body_html' => $bodyHtml,
                'reply_to' => $replyTo,
                'attachments' => $parsedAttachments,
            ];

            try {
                $jsonData = \json_encode($payload, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                $reason = 'wp-notify json serialization error: ' . $e->getMessage();
                $this->log($reason);
                $this->triggerMailFailed($reason, $mailData);
                return false;
            }

            $this->logDebug(\sprintf(
                'wp-notify dispatching socket=%s to=%s cc=%s bcc=%s reply_to=%s subject=%s html=%s attachments=%d',
                $socket,
                \implode(',', $recipients),
                \implode(',', $cc),
                \implode(',', $bcc),
                $replyTo,
                $subject,
                $isHtml ? 'true' : 'false',
                \count($parsedAttachments)
            ));

            if (\is_callable($this->transport)) {
                $ok = (bool) ($this->transport)($socket, $jsonData);
                $errorReason = $ok ? '' : 'wp-notify transport returned false';
            } else {
                [$ok, $errorReason] = $this->executeCurl($socket, $jsonData);
            }

            if (!$ok) {
                $this->log($errorReason);
                $this->triggerMailFailed($errorReason, $mailData);
            } else {
                $this->logDebug('wp-notify delivered successfully');
            }

            return $ok;
        }

        /**
         * @param string|array<int|string, string> $addresses
         * @return list<string>
         */
        private function parseAddressList(string|array $addresses): array
        {
            $items = [];
            $rawList = \is_array($addresses) ? $addresses : [$addresses];
            foreach ($rawList as $entry) {
                foreach (\explode(',', (string) $entry) as $part) {
                    $cleaned = \trim(\str_replace(["\r", "\n", "\0"], '', $part));
                    if ($cleaned !== '') {
                        $items[] = $cleaned;
                    }
                }
            }

            return $items;
        }

        /**
         * @param string|array<int|string, string> $headers
         * @return array{bool, string, list<string>, list<string>}
         */
        private function parseHeaders(string|array $headers): array
        {
            $normalizedLines = [];
            if (\is_array($headers)) {
                foreach ($headers as $key => $value) {
                    $cleanVal = \trim(\str_replace(["\r", "\n", "\0"], '', (string) $value));
                    if ($cleanVal === '') {
                        continue;
                    }
                    if (\is_string($key) && !\str_contains($cleanVal, ':')) {
                        $cleanKey = \trim(\str_replace(["\r", "\n", "\0"], '', $key));
                        $normalizedLines[] = $cleanKey !== '' ? $cleanKey . ': ' . $cleanVal : $cleanVal;
                        continue;
                    }
                    $normalizedLines[] = $cleanVal;
                }
            } else {
                foreach (\explode("\n", \str_replace("\r\n", "\n", (string) $headers)) as $line) {
                    $cleanLine = \trim(\str_replace(["\r", "\n", "\0"], '', $line));
                    if ($cleanLine !== '') {
                        $normalizedLines[] = $cleanLine;
                    }
                }
            }

            $isHtml = false;
            $replyTo = '';
            $cc = [];
            $bcc = [];

            foreach ($normalizedLines as $line) {
                $colonPos = \strpos($line, ':');
                if ($colonPos === false) {
                    continue;
                }

                $name = \strtolower(\trim(\substr($line, 0, $colonPos)));
                $value = \trim(\substr($line, $colonPos + 1));
                if ($value === '') {
                    continue;
                }

                if ($name === 'content-type' && \stripos($value, 'text/html') !== false) {
                    $isHtml = true;
                } elseif ($name === 'reply-to') {
                    $replyTo = $value;
                } elseif ($name === 'cc') {
                    \array_push($cc, ...$this->parseAddressList($value));
                } elseif ($name === 'bcc') {
                    \array_push($bcc, ...$this->parseAddressList($value));
                }
            }

            return [$isHtml, $replyTo, $cc, $bcc];
        }

        /**
         * @param string|array<int|string, string> $attachments
         * @return list<array{filename: string, mime_type: string, content_base64: string}>
         */
        private function parseAttachments(string|array $attachments): array
        {
            $maxBytes = $this->resolveMaxBytes();
            $rawAttachments = \is_array($attachments) ? $attachments : [$attachments];
            $parsed = [];
            $allowedDirs = null;
            $allowedExtensions = null;

            foreach ($rawAttachments as $attPath) {
                $path = \trim((string) $attPath);
                if ($path === '') {
                    continue;
                }

                $allowedDirs ??= $this->resolveAllowedAttachmentDirs();
                $allowedExtensions ??= $this->resolveAllowedAttachmentExtensions();

                [$realPath, $rejectReason] = $this->resolveAllowedAttachmentPath(
                    $path,
                    $allowedDirs,
                    $allowedExtensions
                );
                if ($realPath === null) {
                    $this->log(\sprintf(
                        'wp-notify attachment rejected (%s): %s',
                        $rejectReason,
                        $this->sanitizeLogPath($path)
                    ));
                    continue;
                }

                $size = \filesize($realPath);
                if ($size === false || ($maxBytes > 0 && $size > $maxBytes)) {
                    $this->log(\sprintf(
                        'wp-notify attachment rejected (size limit): %s',
                        $this->sanitizeLogPath($path)
                    ));
                    continue;
                }

                $content = \file_get_contents($realPath);
                \assert($content !== false);

                $mimeType = $this->detectMimeType($realPath);

                $parsed[] = [
                    'filename' => \basename($realPath),
                    'mime_type' => $mimeType,
                    'content_base64' => \base64_encode($content),
                ];
            }

            return $parsed;
        }

        /**
         * @param list<string> $allowedDirs
         * @param list<string> $allowedExtensions
         * @return array{?string, string}
         */
        private function resolveAllowedAttachmentPath(
            string $path,
            array $allowedDirs,
            array $allowedExtensions
        ): array {
            if (!$this->isSafeAbsolutePath($path)) {
                return [null, 'invalid path'];
            }

            if ($this->matchesBlockedPrefix($path)) {
                return [null, 'blocked prefix'];
            }

            $lexicalError = $this->validateFilenameAndExtension(\basename($path), $allowedExtensions);
            if ($lexicalError !== null) {
                return [null, $lexicalError];
            }

            if ($allowedDirs === []) {
                return [null, 'directory not allowed'];
            }

            if (\is_link($path)) {
                return [null, 'symlink not allowed'];
            }

            $realPath = \realpath($path);
            if ($realPath === false || !\is_file($realPath) || !\is_readable($realPath)) {
                return [null, 'file unreadable'];
            }

            if (!$this->isWithinAllowedDirs($realPath, $allowedDirs)) {
                return [null, 'directory not allowed'];
            }

            return [$realPath, ''];
        }

        /**
         * @param list<string> $allowedExtensions
         */
        private function validateFilenameAndExtension(string $filename, array $allowedExtensions): ?string
        {
            if (
                $filename === ''
                || \str_starts_with($filename, '.')
                || \stripos($filename, 'wp-config') !== false
                || \stripos($filename, 'sess_') === 0
            ) {
                return 'blocked filename';
            }

            $ext = \strtolower(\pathinfo($filename, PATHINFO_EXTENSION));
            if ($ext === '') {
                return 'missing extension';
            }

            if (!$this->isPermittedExtensionToken($ext)) {
                return 'blocked extension';
            }

            if (!\in_array($ext, $allowedExtensions, true)) {
                return 'extension not allowed';
            }

            return null;
        }

        /**
         * @return list<string>
         */
        private function resolveAllowedAttachmentDirs(): array
        {
            $contentDir = $this->resolveDefaultContentDir();
            $candidates = $this->resolveScopedList(
                $this->allowedAttachmentDirs,
                'NOTIFY_ALLOWED_ATTACHMENT_DIRS',
                [$contentDir . '/uploads']
            );

            $blockedExact = self::BLOCKED_ALLOWED_DIR_EXACT;
            $normalizedContentDir = \rtrim($contentDir, '/');
            $blockedExact[] = $normalizedContentDir;
            if (!$this->matchesBlockedPrefix($normalizedContentDir . '/')) {
                $realContentDir = \realpath($normalizedContentDir);
                if ($realContentDir !== false) {
                    $blockedExact[] = \rtrim($realContentDir, '/');
                }
            }

            $resolvedDirs = [];
            foreach ($candidates as $candidate) {
                $trimmed = \rtrim(\trim($candidate), '/');
                if (
                    !$this->isSafeAbsolutePath($trimmed)
                    || $this->matchesBlockedPrefix($trimmed . '/')
                    || \in_array($trimmed, $blockedExact, true)
                ) {
                    continue;
                }

                if (\is_link($trimmed)) {
                    continue;
                }

                $realDir = \realpath($trimmed);
                if ($realDir === false || !\is_dir($realDir)) {
                    continue;
                }

                $normalizedReal = \rtrim($realDir, '/');
                if (
                    $this->matchesBlockedPrefix($normalizedReal . '/')
                    || \in_array($normalizedReal, $blockedExact, true)
                ) {
                    continue;
                }

                $resolvedDirs[] = $normalizedReal . '/';
            }

            return \array_values(\array_unique($resolvedDirs));
        }

        /**
         * @return list<string>
         */
        private function resolveAllowedAttachmentExtensions(): array
        {
            $candidates = $this->resolveScopedList(
                $this->allowedAttachmentExtensions,
                'NOTIFY_ALLOWED_ATTACHMENT_EXTENSIONS',
                self::DEFAULT_ALLOWED_ATTACHMENT_EXTENSIONS
            );

            $extensions = [];
            foreach ($candidates as $candidate) {
                $normalized = \strtolower(\trim($candidate));
                if ($this->isPermittedExtensionToken($normalized)) {
                    $extensions[] = $normalized;
                }
            }

            return \array_values(\array_unique($extensions));
        }

        private function isPermittedExtensionToken(string $ext): bool
        {
            if (\preg_match('/^[a-z0-9]{1,10}$/', $ext) !== 1) {
                return false;
            }

            if (\preg_match('/^ph(?:p\d*|t|tml|ar)$/', $ext) === 1) {
                return false;
            }

            return !\in_array($ext, self::BLOCKED_ATTACHMENT_EXTENSIONS, true);
        }

        private function matchesBlockedPrefix(string $path): bool
        {
            foreach (self::BLOCKED_ATTACHMENT_PREFIXES as $prefix) {
                if (\str_starts_with($path, $prefix)) {
                    return true;
                }
            }

            return false;
        }

        /**
         * @param list<string> $allowedDirs
         */
        private function isWithinAllowedDirs(string $realPath, array $allowedDirs): bool
        {
            foreach ($allowedDirs as $dir) {
                if (\str_starts_with($realPath, $dir)) {
                    return true;
                }
            }

            return false;
        }

        private function isSafeAbsolutePath(string $path): bool
        {
            return \str_starts_with($path, '/')
                && !\str_starts_with($path, '//')
                && !\str_contains($path, '..')
                && !\str_contains($path, "\0");
        }

        private function resolveDefaultContentDir(): string
        {
            if (\defined('WP_CONTENT_DIR')) {
                $trimmed = \rtrim(\trim(\constant('WP_CONTENT_DIR')), '/');
                if ($this->isSafeAbsolutePath($trimmed)) {
                    return $trimmed;
                }
            }

            $folder = 'wp-content';
            $envContentDir = $this->readEnv('WORDPRESS_CONTENT_DIR');
            if ($envContentDir !== null) {
                $cleaned = \trim($envContentDir, "/\\ \t\n\r\0\x0B");
                if (
                    \basename($cleaned) === $cleaned
                    && !\in_array($cleaned, ['', '.', '..', 'wp-admin', 'wp-includes'], true)
                ) {
                    $folder = $cleaned;
                }
            }

            return '/var/www/html/' . $folder;
        }

        /**
         * @param list<string>|null $override
         * @param list<string> $defaults
         * @return list<string>
         */
        private function resolveScopedList(?array $override, string $envName, array $defaults): array
        {
            if ($override !== null) {
                return $override;
            }

            $raw = $this->readEnv($envName);
            if ($raw === null) {
                return $defaults;
            }

            if (\strtolower($raw) === 'none') {
                return [];
            }

            $appendToDefaults = \str_starts_with($raw, ':');
            $tokens = [];
            foreach (\explode(':', $raw) as $part) {
                $trimmed = \trim($part);
                if ($trimmed !== '') {
                    $tokens[] = $trimmed;
                }
            }

            if ($appendToDefaults) {
                return \array_values(\array_unique(\array_merge($defaults, $tokens)));
            }

            return \array_values(\array_unique($tokens));
        }

        private function readEnv(string $name): ?string
        {
            $value = \getenv($name, true);
            if ($value === false) {
                return null;
            }

            $trimmed = \trim($value);
            return $trimmed !== '' ? $trimmed : null;
        }

        private function sanitizeLogPath(string $path): string
        {
            $cleaned = \str_replace(["\r", "\n", "\0"], '', $path);
            if (\strlen($cleaned) > 256) {
                return \substr($cleaned, 0, 256);
            }

            return $cleaned;
        }

        private function detectMimeType(string $path): string
        {
            if (\is_callable($this->mimeDetector)) {
                $detected = ($this->mimeDetector)($path);
            } else {
                $detected = \function_exists('mime_content_type') ? @mime_content_type($path) : false;
            }

            if (!\is_string($detected) || $detected === '') {
                return 'application/octet-stream';
            }

            return $detected;
        }

        private function resolveMaxBytes(): int
        {
            $maxMb = 10;
            if ($this->maxAttachmentSizeMb !== null) {
                $maxMb = $this->maxAttachmentSizeMb;
            } else {
                $envMaxMb = $this->readEnv('NOTIFY_MAX_ATTACHMENT_SIZE_MB');
                if ($envMaxMb !== null && \is_numeric($envMaxMb)) {
                    $maxMb = (int) $envMaxMb;
                }
            }

            return $maxMb > 0 ? $maxMb * 1024 * 1024 : 0;
        }

        private function resolveSocketPath(): string
        {
            if ($this->socketPath !== null) {
                $candidate = \trim($this->socketPath);
            } else {
                $candidate = $this->readEnv('NOTIFY_SOCKET_PATH') ?? '/var/run/sockets/notify/notify.sock';
            }

            if (!$this->isSafeAbsolutePath($candidate)) {
                return '';
            }

            return $candidate;
        }

        /**
         * @return array{bool, string}
         */
        private function executeCurl(string $socketPath, string $jsonData): array
        {
            \assert($socketPath !== '');

            $ch = \curl_init('http://localhost/notify');
            \assert($ch instanceof \CurlHandle);

            \curl_setopt_array($ch, [
                CURLOPT_UNIX_SOCKET_PATH => $socketPath,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $jsonData,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_CONNECTTIMEOUT => 5,
            ]);

            if (\is_callable($this->curlExecutor)) {
                /** @var array{string|bool, int, string} $executed */
                $executed = ($this->curlExecutor)($ch);
                [$result, $statusCode, $curlErr] = $executed;
            } else {
                $result = \curl_exec($ch);
                $statusCode = \curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlErr = \curl_error($ch);
            }

            if ($result === false) {
                return [false, 'wp-notify curl error: ' . $curlErr];
            }

            if ($statusCode !== 200) {
                $responseBody = \is_string($result) ? \trim($result) : '';
                return [false, \sprintf('wp-notify http error %d: %s', $statusCode, $responseBody)];
            }

            return [true, ''];
        }

        private function isDebugLoggingEnabled(): bool
        {
            if ($this->logLevel !== null) {
                return \strtolower(\trim($this->logLevel)) === 'debug';
            }

            $envLevel = $this->readEnv('NOTIFY_LOG_LEVEL');
            return $envLevel !== null && \strtolower($envLevel) === 'debug';
        }

        private function log(string $message): void
        {
            if (\is_callable($this->logger)) {
                ($this->logger)($message);
                return;
            }

            \error_log($message);
        }

        private function logDebug(string $message): void
        {
            if ($this->isDebugLoggingEnabled()) {
                $this->log($message);
            }
        }

        /**
         * @param array<string, mixed> $mailData
         */
        private function triggerMailFailed(string $reason, array $mailData): void
        {
            if (\function_exists('do_action') && \class_exists(\WP_Error::class)) {
                \do_action('wp_mail_failed', new \WP_Error('wp_mail_failed', $reason, $mailData));
            }
        }
    }
}

namespace {
    use WordPressDocker\Notify\WpNotifyMailer;

    if (!\function_exists('wp_mail')) {
        /**
         * Intercepts wp_mail and delivers messages via the wp-notify daemon Unix socket.
         *
         * @param string|array<int|string, string>|null $to
         * @param string|null $subject
         * @param string|null $message
         * @param string|array<int|string, string>|null $headers
         * @param string|array<int|string, string>|null $attachments
         */
        function wp_mail(
            string|array|null $to,
            ?string $subject,
            ?string $message,
            string|array|null $headers = '',
            string|array|null $attachments = []
        ): bool {
            return (new WpNotifyMailer())->send(
                $to ?? [],
                $subject ?? '',
                $message ?? '',
                $headers ?? '',
                $attachments ?? []
            );
        }
    }
}
