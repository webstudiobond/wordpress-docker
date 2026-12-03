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
        ];

        private const array BLOCKED_ATTACHMENT_EXTENSIONS = [
            'php',
            'phtml',
            'phar',
            'inc',
            'env',
            'ini',
            'conf',
            'sh',
            'key',
            'pem',
            'crt',
            'sock',
            'sql',
        ];

        /**
         * @param (callable(string, string): bool)|null $transport
         * @param (callable(string): (string|false))|null $mimeDetector
         * @param (callable(string): void)|null $logger
         * @param (callable(\CurlHandle): array{string|bool, int, string})|null $curlExecutor
         */
        public function __construct(
            private readonly ?string $socketPath = null,
            private readonly ?int $maxAttachmentSizeMb = null,
            private readonly mixed $transport = null,
            private readonly mixed $mimeDetector = null,
            private readonly ?string $logLevel = null,
            private readonly mixed $logger = null,
            private readonly mixed $curlExecutor = null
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

            foreach ($rawAttachments as $attPath) {
                $path = \trim((string) $attPath);
                if (!$this->isAllowedAttachmentPath($path)) {
                    continue;
                }

                $size = \filesize($path);
                if ($size === false || ($maxBytes > 0 && $size > $maxBytes)) {
                    continue;
                }

                $content = \file_get_contents($path);
                \assert($content !== false);

                $mimeType = $this->detectMimeType($path);

                $parsed[] = [
                    'filename' => \basename($path),
                    'mime_type' => $mimeType,
                    'content_base64' => \base64_encode($content),
                ];
            }

            return $parsed;
        }

        private function isAllowedAttachmentPath(string $path): bool
        {
            if (
                !\str_starts_with($path, '/')
                || \str_starts_with($path, '//')
                || \str_contains($path, '..')
                || \str_contains($path, "\0")
                || \is_link($path)
            ) {
                return false;
            }

            $realPath = \realpath($path);
            $resolved = $realPath !== false ? $realPath : $path;

            foreach (self::BLOCKED_ATTACHMENT_PREFIXES as $prefix) {
                if (\str_starts_with($path, $prefix) || \str_starts_with($resolved, $prefix)) {
                    return false;
                }
            }

            $filename = \basename($resolved);
            if (\str_starts_with($filename, '.') || \stripos($filename, 'wp-config') !== false) {
                return false;
            }

            $ext = \strtolower(\pathinfo($filename, PATHINFO_EXTENSION));
            if ($ext !== '' && \in_array($ext, self::BLOCKED_ATTACHMENT_EXTENSIONS, true)) {
                return false;
            }

            return $realPath !== false && \is_file($realPath) && \is_readable($realPath);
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
                $envMaxMb = \getenv('NOTIFY_MAX_ATTACHMENT_SIZE_MB', true);
                if ($envMaxMb !== false && \is_numeric($envMaxMb)) {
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
                $envSocket = \getenv('NOTIFY_SOCKET_PATH', true);
                $candidate = (\is_string($envSocket) && \trim($envSocket) !== '')
                    ? \trim($envSocket)
                    : '/var/run/sockets/notify/notify.sock';
            }

            if (
                !\str_starts_with($candidate, '/')
                || \str_starts_with($candidate, '//')
                || \str_contains($candidate, '..')
                || \str_contains($candidate, "\0")
            ) {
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

            $envLevel = \getenv('NOTIFY_LOG_LEVEL', true);
            return $envLevel !== false && \strtolower(\trim($envLevel)) === 'debug';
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
