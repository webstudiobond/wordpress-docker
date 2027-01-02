<?php

declare(strict_types=1);

namespace WordPressDocker\Tests;

use PHPUnit\Framework\TestCase;

final class WpConfigTest extends TestCase
{
    private const string LOADED_MARKER_SETTINGS = "<?php\necho 'WP_LOADED_OK';\n";

    private const string CONTENT_URL_PROBE_SETTINGS
        = "<?php\necho defined('WP_CONTENT_URL') ? WP_CONTENT_URL : 'UNDEFINED', PHP_EOL;\n";

    private string $testTmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testTmpDir = sys_get_temp_dir() . '/wp_config_test_' . bin2hex(random_bytes(6));
        mkdir($this->testTmpDir . '/secrets', 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->testTmpDir);
        parent::tearDown();
    }

    public function testMissingSecretsThrowsRuntimeException(): void
    {
        $result = $this->runConfig(['PATH' => (string) getenv('PATH')], self::LOADED_MARKER_SETTINGS);

        $this->assertNotSame(0, $result['exit_code']);
        $output = $result['output'] . $result['stderr'];
        $this->assertStringContainsString('Required Docker Secrets are missing or empty.', $output);
    }

    public function testExecutionWithValidSecretsAndMockSettings(): void
    {
        $env = $this->validSecretsEnv();
        $env['WORDPRESS_DEBUG'] = 'true';
        $env['WORDPRESS_DISABLE_CRON'] = 'true';
        $env['WORDPRESS_CLI_HOST'] = 'example.com';
        $env['WP_REDIS_DISABLED'] = 'true';

        $result = $this->runConfig($env, self::LOADED_MARKER_SETTINGS);

        $this->assertSame(0, $result['exit_code'], "STDERR: {$result['stderr']}");
        $this->assertStringContainsString('WP_LOADED_OK', $result['output']);
    }

    public function testContentUrlResolutionForCustomContentDir(): void
    {
        /** @var array<string, array{string|null, string}> $cases */
        $cases = [
            'site url anchors the content url' => ['https://example.com', 'https://example.com/content'],
            'trailing slash is trimmed' => ['https://example.com/', 'https://example.com/content'],
            'unset site url falls back to the request host' => [null, 'http://localhost/content'],
        ];

        foreach ($cases as $label => [$siteUrl, $expected]) {
            $env = $this->validSecretsEnv();
            $env['WORDPRESS_CONTENT_DIR'] = 'content';
            if ($siteUrl !== null) {
                $env['WORDPRESS_SITEURL'] = $siteUrl;
            }

            $result = $this->runConfig($env, self::CONTENT_URL_PROBE_SETTINGS);

            $this->assertSame(0, $result['exit_code'], "{$label}: STDERR: {$result['stderr']}");
            $this->assertSame($expected, trim($result['output']), $label);
        }
    }

    public function testContentUrlStaysUndefinedForDefaultContentDir(): void
    {
        $result = $this->runConfig($this->validSecretsEnv(), self::CONTENT_URL_PROBE_SETTINGS);

        $this->assertSame(0, $result['exit_code'], "STDERR: {$result['stderr']}");
        $this->assertSame('UNDEFINED', trim($result['output']));
    }

    public function testHelperFunctionsDirectly(): void
    {
        $helperScript = <<<'PHP'
<?php
declare(strict_types=1);

$configFile = $argv[1];
$secretFile = $argv[2];

$lines = file($configFile);
$functionCode = '';
$capture = false;
$braceCount = 0;

foreach ($lines as $line) {
    if (str_contains($line, 'function get_docker_secret') || str_contains($line, 'function getenv_docker')) {
        $capture = true;
    }
    if ($capture) {
        $functionCode .= $line;
        $braceCount += substr_count($line, '{') - substr_count($line, '}');
        if ($braceCount === 0 && str_contains($line, '}')) {
            $capture = false;
        }
    }
}

eval($functionCode);

putenv('WORDPRESS_TEST_SECRET_FILE=' . $secretFile);
putenv('TEST_DIRECT_ENV=hello_env');

$sec = get_docker_secret('test_secret');
$env1 = getenv_docker('TEST_DIRECT_ENV');
$env2 = getenv_docker('NON_EXISTENT_ENV', 'fallback_val');

echo json_encode([
    'secret' => $sec,
    'env1' => $env1,
    'env2' => $env2,
], JSON_THROW_ON_ERROR);
PHP;

        $secretPath = $this->testTmpDir . '/secrets/my_secret.txt';
        file_put_contents($secretPath, "my_secret_value\r\n");

        $runnerFile = $this->testTmpDir . '/helper_runner.php';
        file_put_contents($runnerFile, $helperScript);

        $configFile = dirname(__DIR__) . '/examples/data/wp-config.php.example';

        $command = sprintf(
            '%s %s %s %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($runnerFile),
            escapeshellarg($configFile),
            escapeshellarg($secretPath)
        );

        $output = shell_exec($command);
        $this->assertIsString($output);

        /** @var array{secret: string, env1: string, env2: string} $data */
        $data = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('my_secret_value', $data['secret']);
        $this->assertSame('hello_env', $data['env1']);
        $this->assertSame('fallback_val', $data['env2']);
    }

    /**
     * @param array<string, string> $env
     * @return array{exit_code: int, output: string, stderr: string}
     */
    private function runConfig(array $env, string $settingsSource): array
    {
        $targetConfig = $this->testTmpDir . '/wp-config.php';
        copy(dirname(__DIR__) . '/examples/data/wp-config.php.example', $targetConfig);
        file_put_contents($this->testTmpDir . '/wp-settings.php', $settingsSource);

        $command = sprintf(
            '%s -d display_errors=1 %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($targetConfig)
        );

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptors, $pipes, $this->testTmpDir, $env);
        $this->assertIsResource($process);

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit_code' => proc_close($process), 'output' => $stdout, 'stderr' => $stderr];
    }

    /**
     * @return array<string, string>
     */
    private function validSecretsEnv(): array
    {
        $requiredSecrets = [
            'db_name' => 'test_db',
            'db_user' => 'test_user',
            'db_password' => 'dummy_pass',
            'table_prefix' => 'wp_',
            'auth_key' => 'dummy_auth_val',
            'secure_auth_key' => 'dummy_secure_val',
            'logged_in_key' => 'dummy_logged_val',
            'nonce_key' => 'dummy_nonce_val',
            'auth_salt' => 'dummy_auth_salt',
            'secure_auth_salt' => 'dummy_secure_salt',
            'logged_in_salt' => 'dummy_logged_salt',
            'nonce_salt' => 'dummy_nonce_salt',
        ];

        $env = ['PATH' => (string) getenv('PATH')];

        foreach ($requiredSecrets as $key => $val) {
            $filePath = $this->testTmpDir . '/secrets/' . $key . '.txt';
            file_put_contents($filePath, $val . "\r\n");
            $env['WORDPRESS_' . strtoupper($key) . '_FILE'] = $filePath;
        }

        return $env;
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
            $itemPath = $path . '/' . $item;
            if (is_dir($itemPath)) {
                $this->removeDirectory($itemPath);
            } else {
                unlink($itemPath);
            }
        }

        rmdir($path);
    }
}
