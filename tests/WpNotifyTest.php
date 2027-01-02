<?php

declare(strict_types=1);

namespace WordPressDocker\Tests;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use WordPressDocker\Notify\WpNotifyMailer;

final class WpNotifyTest extends TestCase
{
    private string $testTmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testTmpDir = sys_get_temp_dir() . '/wp_notify_test_' . bin2hex(random_bytes(6));
        mkdir($this->testTmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        putenv('NOTIFY_SOCKET_PATH');
        putenv('NOTIFY_MAX_ATTACHMENT_SIZE_MB');
        putenv('NOTIFY_LOG_LEVEL');
        putenv('NOTIFY_ALLOWED_ATTACHMENT_DIRS');
        putenv('NOTIFY_ALLOWED_ATTACHMENT_EXTENSIONS');
        putenv('WORDPRESS_CONTENT_DIR');
        $GLOBALS['test_fired_actions'] = [];
        $this->removeDirectory($this->testTmpDir);
        parent::tearDown();
    }

    public function testEmptyRecipientsReturnsFalse(): void
    {
        $mailer = new WpNotifyMailer();

        $this->assertFalse($mailer->send('', 'Subject', 'Message'));
        $this->assertFalse($mailer->send('   ', 'Subject', 'Message'));
        $this->assertFalse($mailer->send([], 'Subject', 'Message'));
        $this->assertFalse($mailer->send(['   ', ''], 'Subject', 'Message'));
    }

    public function testMissingSocketFileLogsErrorAndReturnsFalse(): void
    {
        $nonExistentSocket = $this->testTmpDir . '/missing.sock';
        $mailer = new WpNotifyMailer(socketPath: $nonExistentSocket);

        $this->assertFalse($mailer->send('admin@example.com', 'Subject', 'Message'));
    }

    public function testJsonSerializationExceptionReturnsFalse(): void
    {
        $socketFile = $this->testTmpDir . '/dummy.sock';
        touch($socketFile);

        $mailer = new WpNotifyMailer(
            socketPath: $socketFile,
            transport: fn(): bool => true
        );

        $invalidUtf8Subject = "Test \xB1\x31";
        $this->assertFalse($mailer->send('admin@example.com', $invalidUtf8Subject, 'Message'));
    }

    public function testSuccessfulSendWithInjectedTransport(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        /** @var array<string, mixed>|null $capturedPayload */
        $capturedPayload = null;
        $capturedSocket = null;

        $transport = function (string $socket, string $payload) use (&$capturedPayload, &$capturedSocket): bool {
            $capturedSocket = $socket;
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $capturedPayload = $decoded;
            return true;
        };

        $mailer = new WpNotifyMailer(
            socketPath: $socketFile,
            transport: $transport
        );

        $result = $mailer->send(
            to: 'admin@example.com, security@example.org',
            subject: 'Security Alert',
            message: 'Suspicious activity detected'
        );

        $this->assertTrue($result);
        $this->assertSame($socketFile, $capturedSocket);
        $this->assertIsArray($capturedPayload);
        $this->assertSame(['admin@example.com', 'security@example.org'], $capturedPayload['to']);
        $this->assertSame([], $capturedPayload['cc']);
        $this->assertSame([], $capturedPayload['bcc']);
        $this->assertSame('Security Alert', $capturedPayload['subject']);
        $this->assertSame('Suspicious activity detected', $capturedPayload['body_text']);
        $this->assertSame('', $capturedPayload['body_html']);
        $this->assertSame('', $capturedPayload['reply_to']);
        $this->assertSame([], $capturedPayload['attachments']);
    }

    public function testHtmlHeaderSetsHtmlBodyAndClearsTextBody(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        /** @var array<string, mixed>|null $capturedPayload */
        $capturedPayload = null;

        $transport = function (string $socket, string $payload) use (&$capturedPayload): bool {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $capturedPayload = $decoded;
            return true;
        };

        $mailer = new WpNotifyMailer(socketPath: $socketFile, transport: $transport);

        $headers = "Content-Type: text/html; charset=UTF-8\r\nReply-To: support@example.com\r\n\r\n";
        $result = $mailer->send(
            to: ['user@example.net'],
            subject: 'Welcome HTML',
            message: '<h1>Welcome</h1>',
            headers: $headers
        );

        $this->assertTrue($result);
        $this->assertIsArray($capturedPayload);
        $this->assertSame('', $capturedPayload['body_text']);
        $this->assertSame('<h1>Welcome</h1>', $capturedPayload['body_html']);
        $this->assertSame('support@example.com', $capturedPayload['reply_to']);
    }

    public function testArrayHeadersParsing(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        /** @var array<string, mixed>|null $capturedPayload */
        $capturedPayload = null;

        $transport = function (string $socket, string $payload) use (&$capturedPayload): bool {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $capturedPayload = $decoded;
            return true;
        };

        $mailer = new WpNotifyMailer(socketPath: $socketFile, transport: $transport);

        $headers = [
            'content-type: text/html',
            'reply-to: contact@example.org',
            '',
        ];

        $result = $mailer->send(
            to: 'admin@example.com',
            subject: 'Array Headers',
            message: '<p>Body</p>',
            headers: $headers
        );

        $this->assertTrue($result);
        $this->assertIsArray($capturedPayload);
        $this->assertSame('<p>Body</p>', $capturedPayload['body_html']);
        $this->assertSame('contact@example.org', $capturedPayload['reply_to']);
    }

    public function testAttachmentsProcessingWithValidFiles(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        $file1 = $this->testTmpDir . '/report.txt';
        file_put_contents($file1, 'Sample report content');

        $file2 = $this->testTmpDir . '/data.bin';
        file_put_contents($file2, "\x00\x01\x02\x03\x04");

        /** @var array<string, mixed>|null $capturedPayload */
        $capturedPayload = null;

        $transport = function (string $socket, string $payload) use (&$capturedPayload): bool {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $capturedPayload = $decoded;
            return true;
        };

        $mailer = new WpNotifyMailer(
            socketPath: $socketFile,
            transport: $transport,
            allowedAttachmentDirs: [$this->testTmpDir],
            allowedAttachmentExtensions: ['txt', 'bin']
        );

        $result = $mailer->send(
            to: 'admin@example.com',
            subject: 'With Attachments',
            message: 'See attached',
            attachments: [$file1, $file2]
        );

        $this->assertTrue($result);
        $this->assertIsArray($capturedPayload);
        $this->assertIsArray($capturedPayload['attachments']);
        $this->assertCount(2, $capturedPayload['attachments']);

        $att1 = $capturedPayload['attachments'][0];
        $this->assertSame('report.txt', $att1['filename']);
        $this->assertSame(base64_encode('Sample report content'), $att1['content_base64']);

        $att2 = $capturedPayload['attachments'][1];
        $this->assertSame('data.bin', $att2['filename']);
        $this->assertSame(base64_encode("\x00\x01\x02\x03\x04"), $att2['content_base64']);
    }

    public function testSingleStringAttachment(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        $file = $this->testTmpDir . '/single.txt';
        file_put_contents($file, 'Single file');

        /** @var array<string, mixed>|null $capturedPayload */
        $capturedPayload = null;

        $transport = function (string $socket, string $payload) use (&$capturedPayload): bool {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $capturedPayload = $decoded;
            return true;
        };

        $mailer = new WpNotifyMailer(
            socketPath: $socketFile,
            transport: $transport,
            allowedAttachmentDirs: [$this->testTmpDir]
        );

        $result = $mailer->send(
            to: 'admin@example.com',
            subject: 'Single Attachment',
            message: 'Message body',
            attachments: $file
        );

        $this->assertTrue($result);
        $this->assertIsArray($capturedPayload);
        $this->assertCount(1, $capturedPayload['attachments']);
        $this->assertSame('single.txt', $capturedPayload['attachments'][0]['filename']);
    }

    public function testSkippedInvalidAndOversizedAttachments(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        $oversizedFile = $this->testTmpDir . '/large.bin';
        $fp = fopen($oversizedFile, 'w');
        $this->assertIsResource($fp);
        fseek($fp, 2 * 1024 * 1024);
        fwrite($fp, "\x00");
        fclose($fp);

        $validFile = $this->testTmpDir . '/valid.txt';
        file_put_contents($validFile, 'Small file');

        $phpFile = $this->testTmpDir . '/shell.php';
        file_put_contents($phpFile, '<?php echo 1;');

        $wpConfigFile = $this->testTmpDir . '/wp-config.txt';
        file_put_contents($wpConfigFile, 'secret');

        $dotFile = $this->testTmpDir . '/.env';
        file_put_contents($dotFile, 'SECRET=1');

        $symlinkFile = $this->testTmpDir . '/symlink.txt';
        symlink($validFile, $symlinkFile);

        /** @var array<string, mixed>|null $capturedPayload */
        $capturedPayload = null;

        $transport = function (string $socket, string $payload) use (&$capturedPayload): bool {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $capturedPayload = $decoded;
            return true;
        };

        $logs = [];
        $mailer = new WpNotifyMailer(
            socketPath: $socketFile,
            maxAttachmentSizeMb: 1,
            transport: $transport,
            logger: function (string $line) use (&$logs): void {
                $logs[] = $line;
            },
            allowedAttachmentDirs: [$this->testTmpDir]
        );

        $attachments = [
            '',
            '   ',
            'relative/file.txt',
            '//network/share/file.txt',
            $this->testTmpDir . '/../traversal.txt',
            '/etc/wordpress/secrets/db_password.txt',
            '/run/secrets/db_password',
            $phpFile,
            $wpConfigFile,
            $dotFile,
            $symlinkFile,
            $this->testTmpDir . '/non_existent_file.pdf',
            $oversizedFile,
            $validFile,
        ];

        $result = $mailer->send(
            to: 'admin@example.com',
            subject: 'Filtering Test',
            message: 'Body',
            attachments: $attachments
        );

        $this->assertTrue($result);
        $this->assertIsArray($capturedPayload);
        $this->assertCount(1, $capturedPayload['attachments']);
        $this->assertSame('valid.txt', $capturedPayload['attachments'][0]['filename']);
        $this->assertNotEmpty($logs);

        $invalidSocketMailer = new WpNotifyMailer(
            socketPath: '../invalid/socket.sock',
            transport: $transport
        );
        $this->assertFalse($invalidSocketMailer->send('admin@example.com', 'Subject', 'Body'));
    }

    public function testZeroMaxAttachmentSizeDisablesLimit(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        $oversizedFile = $this->testTmpDir . '/unlimited.bin';
        file_put_contents($oversizedFile, str_repeat('A', 50000));

        /** @var array<string, mixed>|null $capturedPayload */
        $capturedPayload = null;

        $transport = function (string $socket, string $payload) use (&$capturedPayload): bool {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $capturedPayload = $decoded;
            return true;
        };

        $mailer = new WpNotifyMailer(
            socketPath: $socketFile,
            maxAttachmentSizeMb: 0,
            transport: $transport,
            allowedAttachmentDirs: [$this->testTmpDir],
            allowedAttachmentExtensions: ['bin']
        );

        $result = $mailer->send(
            to: 'admin@example.com',
            subject: 'No Size Limit',
            message: 'Body',
            attachments: [$oversizedFile]
        );

        $this->assertTrue($result);
        $this->assertIsArray($capturedPayload);
        $this->assertCount(1, $capturedPayload['attachments']);
        $this->assertSame('unlimited.bin', $capturedPayload['attachments'][0]['filename']);
    }

    public function testMaxAttachmentSizeEnvResolution(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        putenv('NOTIFY_MAX_ATTACHMENT_SIZE_MB=1');

        $oversizedFile = $this->testTmpDir . '/env_oversized.bin';
        $fp = fopen($oversizedFile, 'w');
        $this->assertIsResource($fp);
        fseek($fp, 2 * 1024 * 1024);
        fwrite($fp, "\x00");
        fclose($fp);

        /** @var array<string, mixed>|null $capturedPayload */
        $capturedPayload = null;

        $transport = function (string $socket, string $payload) use (&$capturedPayload): bool {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $capturedPayload = $decoded;
            return true;
        };

        $logs = [];
        $mailer = new WpNotifyMailer(
            socketPath: $socketFile,
            transport: $transport,
            logger: function (string $line) use (&$logs): void {
                $logs[] = $line;
            },
            allowedAttachmentDirs: [$this->testTmpDir],
            allowedAttachmentExtensions: ['bin']
        );

        $result = $mailer->send(
            to: 'admin@example.com',
            subject: 'Env Limit Test',
            message: 'Body',
            attachments: [$oversizedFile]
        );

        $this->assertTrue($result);
        $this->assertIsArray($capturedPayload);
        $this->assertSame([], $capturedPayload['attachments']);
        $this->assertCount(1, $logs);
        $this->assertStringContainsString('size limit', $logs[0]);
    }

    public function testInvalidMaxAttachmentSizeEnvFallsBackToDefault(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        putenv('NOTIFY_MAX_ATTACHMENT_SIZE_MB=invalid_value');

        $file = $this->testTmpDir . '/normal.txt';
        file_put_contents($file, 'Content within default 10MB limit');

        /** @var array<string, mixed>|null $capturedPayload */
        $capturedPayload = null;

        $transport = function (string $socket, string $payload) use (&$capturedPayload): bool {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $capturedPayload = $decoded;
            return true;
        };

        $mailer = new WpNotifyMailer(
            socketPath: $socketFile,
            transport: $transport,
            allowedAttachmentDirs: [$this->testTmpDir]
        );

        $result = $mailer->send(
            to: 'admin@example.com',
            subject: 'Invalid Env Test',
            message: 'Body',
            attachments: [$file]
        );

        $this->assertTrue($result);
        $this->assertIsArray($capturedPayload);
        $this->assertCount(1, $capturedPayload['attachments']);
    }

    public function testResolveSocketPathFromEnvironmentAndDefault(): void
    {
        $customSocket = $this->testTmpDir . '/custom.sock';
        touch($customSocket);
        putenv('NOTIFY_SOCKET_PATH=' . $customSocket);

        $capturedSocket = null;
        $transport = function (string $socket) use (&$capturedSocket): bool {
            $capturedSocket = $socket;
            return true;
        };

        $mailer = new WpNotifyMailer(transport: $transport);
        $this->assertTrue($mailer->send('admin@example.com', 'Subj', 'Msg'));
        $this->assertSame($customSocket, $capturedSocket);

        putenv('NOTIFY_SOCKET_PATH');
        $defaultMailer = new WpNotifyMailer();
        $this->assertFalse($defaultMailer->send('admin@example.com', 'Subj', 'Msg'));
    }

    public function testDefaultCurlExecutionReturnsFalseWhenSocketFails(): void
    {
        $dummySocket = $this->testTmpDir . '/dummy_not_a_server.sock';
        touch($dummySocket);

        $mailer = new WpNotifyMailer(socketPath: $dummySocket);

        $this->assertFalse($mailer->send('admin@example.com', 'Subject', 'Message'));
    }

    public function testGlobalWpMailFunctionDelegatesToMailer(): void
    {
        $this->assertFalse(wp_mail('', 'Subject', 'Message'));

        $nonExistent = $this->testTmpDir . '/absent.sock';
        putenv('NOTIFY_SOCKET_PATH=' . $nonExistent);

        $this->assertFalse(wp_mail('admin@example.com', 'Subject', 'Message'));
    }

    public function testMimeTypeFallbackWhenUndetected(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        $file = $this->testTmpDir . '/fallback.unknown';
        file_put_contents($file, 'dummy content');

        /** @var array<string, mixed>|null $capturedPayload */
        $capturedPayload = null;

        $transport = function (string $socket, string $payload) use (&$capturedPayload): bool {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $capturedPayload = $decoded;
            return true;
        };

        $mailer = new WpNotifyMailer(
            socketPath: $socketFile,
            transport: $transport,
            mimeDetector: fn(string $path): false => false,
            allowedAttachmentDirs: [$this->testTmpDir],
            allowedAttachmentExtensions: ['unknown']
        );

        $result = $mailer->send(
            to: 'admin@example.com',
            subject: 'Fallback MIME',
            message: 'Body',
            attachments: [$file]
        );

        $this->assertTrue($result);
        $this->assertIsArray($capturedPayload);
        /** @var list<array<string, string>> $attachments */
        $attachments = $capturedPayload['attachments'];
        $this->assertCount(1, $attachments);
        $this->assertSame('application/octet-stream', $attachments[0]['mime_type']);
    }

    public function testDefaultCurlTransportFailure(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        $mailer = new WpNotifyMailer(socketPath: $socketFile);
        $result = $mailer->send(
            to: 'admin@example.com',
            subject: 'Default curl',
            message: 'Body'
        );

        $this->assertFalse($result);
    }

    public function testCcAndBccHeadersParsingInStringAndArrayFormats(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        /** @var array<string, mixed>|null $capturedPayload */
        $capturedPayload = null;

        $transport = function (string $socket, string $payload) use (&$capturedPayload): bool {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $capturedPayload = $decoded;
            return true;
        };

        $mailer = new WpNotifyMailer(socketPath: $socketFile, transport: $transport);

        $headers = "Content-Type: text/html; charset=UTF-8\r\n"
            . "Cc: Team <team@example.com>, ops@example.net\r\n"
            . "Bcc: audit@example.org\r\n"
            . "Bcc: sec1@example.com, sec2@example.net\r\n";

        $result = $mailer->send(
            to: ['info@example.com, lead@example.org'],
            subject: 'Form Submission',
            message: '<p>Message</p>',
            headers: $headers
        );

        $this->assertTrue($result);
        $this->assertIsArray($capturedPayload);
        $this->assertSame(['info@example.com', 'lead@example.org'], $capturedPayload['to']);
        $this->assertSame(['Team <team@example.com>', 'ops@example.net'], $capturedPayload['cc']);
        $this->assertSame(['audit@example.org', 'sec1@example.com', 'sec2@example.net'], $capturedPayload['bcc']);

        $assocResult = $mailer->send(
            to: '',
            subject: 'BCC Only Form',
            message: 'Plain text',
            headers: [
                'CC' => 'manager@example.com',
                'Bcc' => 'hidden@example.org',
            ]
        );

        $this->assertTrue($assocResult);
        $this->assertSame([], $capturedPayload['to']);
        $this->assertSame(['manager@example.com'], $capturedPayload['cc']);
        $this->assertSame(['hidden@example.org'], $capturedPayload['bcc']);
    }

    public function testDebugLoggingAndErrorLoggingWithInjectedLogger(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        $debugLogs = [];
        $logger = function (string $line) use (&$debugLogs): void {
            $debugLogs[] = $line;
        };

        putenv('NOTIFY_LOG_LEVEL=debug');
        $debugMailer = new WpNotifyMailer(
            socketPath: $socketFile,
            transport: fn(): bool => true,
            logger: $logger
        );

        $this->assertTrue($debugMailer->send(
            to: 'info@example.com',
            subject: 'Verbose Log Subject',
            message: 'Body',
            headers: ['Bcc: audit@example.org', 'Reply-To: user@example.net']
        ));
        $this->assertCount(2, $debugLogs);
        $this->assertStringContainsString('wp-notify dispatching', $debugLogs[0]);
        $this->assertStringContainsString('bcc=audit@example.org', $debugLogs[0]);
        $this->assertStringContainsString('wp-notify delivered successfully', $debugLogs[1]);

        putenv('NOTIFY_LOG_LEVEL=info');
        $infoLogs = [];
        $infoLogger = function (string $line) use (&$infoLogs): void {
            $infoLogs[] = $line;
        };

        $infoMailer = new WpNotifyMailer(
            socketPath: $socketFile,
            transport: fn(): bool => true,
            logger: $infoLogger
        );
        $this->assertTrue($infoMailer->send('info@example.com', 'Quiet Subject', 'Body'));
        $this->assertSame([], $infoLogs);

        $failingMailer = new WpNotifyMailer(
            socketPath: $socketFile,
            transport: fn(): bool => false,
            logLevel: 'info',
            logger: $infoLogger
        );
        $this->assertFalse($failingMailer->send('info@example.com', 'Fail Subject', 'Body'));
        $this->assertCount(1, $infoLogs);
        $this->assertStringContainsString('wp-notify transport returned false', $infoLogs[0]);

        $curlErrorMailer = new WpNotifyMailer(
            socketPath: $socketFile,
            logger: $infoLogger
        );
        $this->assertFalse($curlErrorMailer->send('info@example.com', 'Curl Fail', 'Body'));
        $this->assertCount(2, $infoLogs);
        $this->assertStringContainsString('wp-notify curl error:', $infoLogs[1]);

        $missingSocketMailer = new WpNotifyMailer(
            socketPath: $this->testTmpDir . '/absent.sock',
            logger: $infoLogger
        );
        $this->assertFalse($missingSocketMailer->send('info@example.com', 'Missing', 'Body'));
        $this->assertCount(3, $infoLogs);
        $this->assertStringContainsString('wp-notify socket missing:', $infoLogs[2]);
    }

    public function testGlobalWpMailHandlesNullableArgumentsSafely(): void
    {
        $nonExistent = $this->testTmpDir . '/absent.sock';
        putenv('NOTIFY_SOCKET_PATH=' . $nonExistent);

        $this->assertFalse(wp_mail(null, null, null, null, null));
    }

    public function testMalformedAndEmptyHeaderValuesAreSkipped(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        /** @var array<string, mixed>|null $capturedPayload */
        $capturedPayload = null;

        $transport = function (string $socket, string $payload) use (&$capturedPayload): bool {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $capturedPayload = $decoded;
            return true;
        };

        $mailer = new WpNotifyMailer(socketPath: $socketFile, transport: $transport);

        $result = $mailer->send(
            to: 'info@example.com',
            subject: 'Malformed Headers',
            message: 'Body',
            headers: [
                'MalformedHeaderNoColon',
                'Bcc:   ',
                'Reply-To: ',
                'Cc: copy@example.com',
            ]
        );

        $this->assertTrue($result);
        $this->assertIsArray($capturedPayload);
        $this->assertSame(['copy@example.com'], $capturedPayload['cc']);
        $this->assertSame([], $capturedPayload['bcc']);
        $this->assertSame('', $capturedPayload['reply_to']);
    }

    #[RunInSeparateProcess]
    public function testTriggerMailFailedFiresWordPressAction(): void
    {
        ensure_wordpress_stubs();

        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        $logs = [];
        $mailer = new WpNotifyMailer(
            socketPath: $socketFile,
            transport: fn(): bool => false,
            logger: function (string $line) use (&$logs): void {
                $logs[] = $line;
            }
        );

        $this->assertFalse($mailer->send('info@example.com', 'Failed Action Subject', 'Body'));
        $this->assertCount(1, $logs);

        /** @var array<string, list<list<mixed>>> $fired */
        $fired = $GLOBALS['test_fired_actions'] ?? [];
        $this->assertArrayHasKey('wp_mail_failed', $fired);
        $this->assertCount(1, $fired['wp_mail_failed']);

        $wpError = $fired['wp_mail_failed'][0][0] ?? null;
        $this->assertInstanceOf(\WP_Error::class, $wpError);
        $this->assertSame('wp_mail_failed', $wpError->get_error_code());
        $this->assertSame('wp-notify transport returned false', $wpError->get_error_message());

        $errorData = $wpError->get_error_data();
        $this->assertIsArray($errorData);
        $this->assertSame('Failed Action Subject', $errorData['subject']);
    }

    public function testExecuteCurlHandlesSuccessAndHttpErrorResponses(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        $cases = [
            [
                'executorResult' => ['{"status":"delivered"}', 200, ''],
                'expectedResult' => true,
                'expectedLog' => 'wp-notify delivered successfully',
            ],
            [
                'executorResult' => ['{"error":"dispatch failed"}', 502, ''],
                'expectedResult' => false,
                'expectedLog' => 'wp-notify http error 502: {"error":"dispatch failed"}',
            ],
        ];

        foreach ($cases as $case) {
            $logs = [];
            $executorResult = $case['executorResult'];
            $mailer = new WpNotifyMailer(
                socketPath: $socketFile,
                logLevel: 'debug',
                logger: function (string $line) use (&$logs): void {
                    $logs[] = $line;
                },
                curlExecutor: static function (\CurlHandle $handle) use ($executorResult): array {
                    return $executorResult;
                }
            );

            $actual = $mailer->send('info@example.com', 'Curl Executor Test', 'Body');
            $this->assertSame($case['expectedResult'], $actual);
            $this->assertContains($case['expectedLog'], $logs);
        }
    }

    #[RunInSeparateProcess]
    public function testDefaultUploadsDirResolutionFromWpContentDirConstant(): void
    {
        $contentDir = $this->testTmpDir . '/custom-content';
        $uploadsDir = $contentDir . '/uploads';
        mkdir($uploadsDir, 0700, true);
        define('WP_CONTENT_DIR', $contentDir);

        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        $validFile = $uploadsDir . '/resume.pdf';
        file_put_contents($validFile, '%PDF-1.4 sample');

        $contentRootFile = $contentDir . '/secret.txt';
        file_put_contents($contentRootFile, 'should be blocked');

        /** @var array<string, mixed>|null $capturedPayload */
        $capturedPayload = null;
        $logs = [];

        $mailer = new WpNotifyMailer(
            socketPath: $socketFile,
            transport: static function (string $socket, string $payload) use (&$capturedPayload): bool {
                /** @var array<string, mixed> $decoded */
                $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
                $capturedPayload = $decoded;
                return true;
            },
            logger: static function (string $line) use (&$logs): void {
                $logs[] = $line;
            }
        );

        $this->assertTrue($mailer->send(
            to: 'hr@example.com',
            subject: 'Application',
            message: 'Resume attached',
            attachments: [$validFile, $contentRootFile]
        ));

        $this->assertIsArray($capturedPayload);
        $this->assertCount(1, $capturedPayload['attachments']);
        $this->assertSame('resume.pdf', $capturedPayload['attachments'][0]['filename']);
        $this->assertCount(1, $logs);
        $this->assertStringContainsString('directory not allowed', $logs[0]);
    }

    #[RunInSeparateProcess]
    public function testDefaultUploadsDirFallbackFromWordpressContentDirEnv(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        $file = $this->testTmpDir . '/outside.pdf';
        file_put_contents($file, '%PDF-1.4 sample');

        $cases = [
            'app',
            '../evil',
            'wp-admin',
        ];

        foreach ($cases as $envValue) {
            putenv('WORDPRESS_CONTENT_DIR=' . $envValue);
            $logs = [];
            $mailer = new WpNotifyMailer(
                socketPath: $socketFile,
                transport: static fn(): bool => true,
                logger: static function (string $line) use (&$logs): void {
                    $logs[] = $line;
                }
            );

            $this->assertTrue($mailer->send(
                to: 'admin@example.com',
                subject: 'Fallback Env Test',
                message: 'Body',
                attachments: [$file]
            ));
            $this->assertCount(1, $logs);
            $this->assertStringContainsString('directory not allowed', $logs[0]);
        }
    }

    public function testSiblingPrefixAndSymlinkedSubdirectoryAreRejected(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        $allowedDir = $this->testTmpDir . '/allowed';
        $siblingDir = $this->testTmpDir . '/allowed-evil';
        $outsideDir = $this->testTmpDir . '/outside';
        mkdir($allowedDir, 0700, true);
        mkdir($siblingDir, 0700, true);
        mkdir($outsideDir, 0700, true);

        $validFile = $allowedDir . '/ok.pdf';
        file_put_contents($validFile, '%PDF-1.4 ok');

        $siblingFile = $siblingDir . '/evil.pdf';
        file_put_contents($siblingFile, '%PDF-1.4 evil');

        $outsideFile = $outsideDir . '/ext.pdf';
        file_put_contents($outsideFile, '%PDF-1.4 ext');

        $linkedSubdir = $allowedDir . '/linkdir';
        symlink($outsideDir, $linkedSubdir);

        /** @var array<string, mixed>|null $capturedPayload */
        $capturedPayload = null;
        $logs = [];

        $mailer = new WpNotifyMailer(
            socketPath: $socketFile,
            transport: static function (string $socket, string $payload) use (&$capturedPayload): bool {
                /** @var array<string, mixed> $decoded */
                $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
                $capturedPayload = $decoded;
                return true;
            },
            logger: static function (string $line) use (&$logs): void {
                $logs[] = $line;
            },
            allowedAttachmentDirs: [$allowedDir, $linkedSubdir]
        );

        $this->assertTrue($mailer->send(
            to: 'admin@example.com',
            subject: 'Boundary Test',
            message: 'Body',
            attachments: [$validFile, $siblingFile, $linkedSubdir . '/ext.pdf']
        ));

        $this->assertIsArray($capturedPayload);
        $this->assertCount(1, $capturedPayload['attachments']);
        $this->assertSame('ok.pdf', $capturedPayload['attachments'][0]['filename']);
        $this->assertCount(2, $logs);
        $this->assertStringContainsString('directory not allowed', $logs[0]);
        $this->assertStringContainsString('directory not allowed', $logs[1]);
    }

    #[RunInSeparateProcess]
    public function testAllowedAttachmentDirsEnvModesAndHardCeilings(): void
    {
        $outerDir = $this->testTmpDir . '/outer';
        $contentDir = $outerDir . '/content';
        $uploadsDir = $contentDir . '/uploads';
        $extraDir = $this->testTmpDir . '/extra';
        mkdir($uploadsDir, 0700, true);
        mkdir($extraDir, 0700, true);
        $linkToOuter = $this->testTmpDir . '/link-outer';
        symlink($outerDir, $linkToOuter);
        define('WP_CONTENT_DIR', $contentDir);

        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        $defaultFile = $uploadsDir . '/default.pdf';
        file_put_contents($defaultFile, '%PDF-1.4 default');

        $extraFile = $extraDir . '/extra.pdf';
        file_put_contents($extraFile, '%PDF-1.4 extra');

        $contentRootFile = $contentDir . '/root.txt';
        file_put_contents($contentRootFile, 'root blocked');

        $cases = [
            [
                'env' => 'none',
                'expected' => [],
            ],
            [
                'env' => 'NONE',
                'expected' => [],
            ],
            [
                'env' => ':' . $extraDir . '::',
                'expected' => ['default.pdf', 'extra.pdf'],
            ],
            [
                'env' => $extraDir,
                'expected' => ['extra.pdf'],
            ],
            [
                'env' => implode(':', [
                    '/',
                    '/private',
                    '/var',
                    '/var/www',
                    '/var/www/html',
                    '/tmp',
                    '/var/www/tmp',
                    $contentDir,
                    $linkToOuter . '/content',
                    '/etc',
                    '/run/secrets',
                    '/var/www/.wp-cli',
                ]),
                'expected' => [],
            ],
        ];

        foreach ($cases as $case) {
            putenv('NOTIFY_ALLOWED_ATTACHMENT_DIRS=' . $case['env']);
            /** @var array<string, mixed>|null $capturedPayload */
            $capturedPayload = null;
            $logs = [];

            $mailer = new WpNotifyMailer(
                socketPath: $socketFile,
                transport: static function (string $socket, string $payload) use (&$capturedPayload): bool {
                    /** @var array<string, mixed> $decoded */
                    $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
                    $capturedPayload = $decoded;
                    return true;
                },
                logger: static function (string $line) use (&$logs): void {
                    $logs[] = $line;
                }
            );

            $this->assertTrue($mailer->send(
                to: 'admin@example.com',
                subject: 'Env Dirs Mode',
                message: 'Body',
                attachments: [$defaultFile, $extraFile, $contentRootFile]
            ));

            $this->assertIsArray($capturedPayload);
            /** @var list<array{filename: string}> $attachments */
            $attachments = $capturedPayload['attachments'];
            $names = array_column($attachments, 'filename');
            $this->assertSame($case['expected'], $names, 'Failed for env=' . $case['env']);
        }
    }

    public function testAllowedAttachmentExtensionsDefaultModesAndHardCeilings(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        $files = [
            'report.pdf',
            'cv.docx',
            'photo.webp',
            'export.csv',
            'notes.txt',
            'archive.zip',
            'invoice.xml',
            'data.json',
            'debug.log',
            'copy.bak',
            'shell.php',
            'script.php9',
            'dump.sql',
            'sess_abc123',
            'sess_abc123.txt',
            'noext',
            '.htaccess',
        ];

        $paths = [];
        foreach ($files as $name) {
            $full = $this->testTmpDir . '/' . $name;
            file_put_contents($full, 'content-' . $name);
            $paths[] = $full;
        }

        $cases = [
            [
                'env' => null,
                'expected' => ['report.pdf', 'cv.docx', 'photo.webp', 'export.csv', 'notes.txt'],
            ],
            [
                'env' => 'none',
                'expected' => [],
            ],
            [
                'env' => ':zip:xml::',
                'expected' => [
                    'report.pdf',
                    'cv.docx',
                    'photo.webp',
                    'export.csv',
                    'notes.txt',
                    'archive.zip',
                    'invoice.xml',
                ],
            ],
            [
                'env' => 'pdf:docx',
                'expected' => ['report.pdf', 'cv.docx'],
            ],
            [
                'env' => ':php:php9:phtml:phar:env:log:bak:sql:htaccess:*:toolongext12',
                'expected' => ['report.pdf', 'cv.docx', 'photo.webp', 'export.csv', 'notes.txt'],
            ],
        ];

        foreach ($cases as $case) {
            if ($case['env'] === null) {
                putenv('NOTIFY_ALLOWED_ATTACHMENT_EXTENSIONS');
            } else {
                putenv('NOTIFY_ALLOWED_ATTACHMENT_EXTENSIONS=' . $case['env']);
            }

            /** @var array<string, mixed>|null $capturedPayload */
            $capturedPayload = null;
            $logs = [];

            $mailer = new WpNotifyMailer(
                socketPath: $socketFile,
                transport: static function (string $socket, string $payload) use (&$capturedPayload): bool {
                    /** @var array<string, mixed> $decoded */
                    $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
                    $capturedPayload = $decoded;
                    return true;
                },
                logger: static function (string $line) use (&$logs): void {
                    $logs[] = $line;
                },
                allowedAttachmentDirs: [$this->testTmpDir]
            );

            $this->assertTrue($mailer->send(
                to: 'admin@example.com',
                subject: 'Ext Modes Test',
                message: 'Body',
                attachments: $paths
            ));

            $this->assertIsArray($capturedPayload);
            /** @var list<array{filename: string}> $attachments */
            $attachments = $capturedPayload['attachments'];
            $names = array_column($attachments, 'filename');
            $this->assertSame($case['expected'], $names, 'Failed for env=' . ($case['env'] ?? 'default'));
        }
    }

    public function testRejectionLoggingAtInfoLevelSanitizesPathsAndSkipsEmpty(): void
    {
        $socketFile = $this->testTmpDir . '/notify.sock';
        touch($socketFile);

        $logs = [];
        $mailer = new WpNotifyMailer(
            socketPath: $socketFile,
            maxAttachmentSizeMb: 1,
            transport: static fn(): bool => true,
            logLevel: 'info',
            logger: static function (string $line) use (&$logs): void {
                $logs[] = $line;
            },
            allowedAttachmentDirs: [$this->testTmpDir]
        );

        $this->assertTrue($mailer->send('admin@example.com', 'Empty Atts', 'Body', '', ''));
        $this->assertTrue($mailer->send('admin@example.com', 'Whitespace Atts', 'Body', '', ['   ', '']));
        $this->assertSame([], $logs);

        $oversizedFile = $this->testTmpDir . '/big.pdf';
        $fp = fopen($oversizedFile, 'w');
        $this->assertIsResource($fp);
        fseek($fp, 2 * 1024 * 1024);
        fwrite($fp, "\x00");
        fclose($fp);

        $crlfPath = $this->testTmpDir . "/bad\r\nname.php";
        $longPath = $this->testTmpDir . '/' . str_repeat('a', 320) . '.php';

        $this->assertTrue($mailer->send(
            to: 'admin@example.com',
            subject: 'Log Sanitization',
            message: 'Body',
            attachments: [$crlfPath, $longPath, $oversizedFile]
        ));

        $this->assertCount(3, $logs);
        $this->assertStringContainsString('wp-notify attachment rejected', $logs[0]);
        $this->assertStringNotContainsString("\r", $logs[0]);
        $this->assertStringNotContainsString("\n", $logs[0]);

        $prefixLen = strlen('wp-notify attachment rejected (blocked extension): ');
        $this->assertSame(256, strlen($logs[1]) - $prefixLen);

        $this->assertStringContainsString('wp-notify attachment rejected (size limit):', $logs[2]);
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $items = scandir($path);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $fullPath = $path . '/' . $item;
            if (!is_link($fullPath) && is_dir($fullPath)) {
                $this->removeDirectory($fullPath);
            } else {
                @unlink($fullPath);
            }
        }

        @rmdir($path);
    }
}
