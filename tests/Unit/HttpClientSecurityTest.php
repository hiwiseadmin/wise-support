<?php
declare(strict_types=1);

namespace wise\support\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\support\tools\HttpClient;

/**
 * HttpClient 安全加固回归测试
 *
 * 通过反射直接验证内部安全方法，避免真实网络请求。
 */
class HttpClientSecurityTest extends TestCase
{
    private function invoke(HttpClient $client, string $method, array $args = [])
    {
        $ref = new \ReflectionMethod($client, $method);
        $ref->setAccessible(true);
        return $ref->invokeArgs($client, $args);
    }


    public function test_reject_file_scheme(): void
    {
        $client = new HttpClient();
        $this->expectException(\wise\support\tools\HttpException::class);
        $this->invoke($client, 'assertUrlAllowed', ['file:///etc/passwd', ['protocols' => ['http', 'https']]]);
    }

    public function test_reject_gopher_scheme(): void
    {
        $client = new HttpClient();
        $this->expectException(\wise\support\tools\HttpException::class);
        $this->invoke($client, 'assertUrlAllowed', ['gopher://127.0.0.1:6379/_INFO', ['protocols' => ['http', 'https']]]);
    }

    public function test_allow_https_scheme(): void
    {
        $client = new HttpClient();
        $this->invoke($client, 'assertUrlAllowed', ['https://example.com/a', ['protocols' => ['http', 'https']]]);
        $this->assertTrue(true);
    }


    public function test_private_ips_are_detected(): void
    {
        $client = new HttpClient();
        foreach (['127.0.0.1', '10.0.0.1', '172.16.0.1', '192.168.1.1', '169.254.169.254'] as $ip) {
            $this->assertTrue($this->invoke($client, 'isPrivateIp', [$ip]), "应判定为内网: {$ip}");
        }
    }

    public function test_public_ips_are_allowed(): void
    {
        $client = new HttpClient();
        foreach (['8.8.8.8', '1.1.1.1', '93.184.216.34'] as $ip) {
            $this->assertFalse($this->invoke($client, 'isPrivateIp', [$ip]), "应判定为公网: {$ip}");
        }
    }

    public function test_ssrf_protection_rejects_literal_private_ip(): void
    {
        $client = new HttpClient();
        $this->expectException(\wise\support\tools\HttpException::class);
        $this->invoke($client, 'assertUrlAllowed', ['http://169.254.169.254/latest/meta-data', ['protocols' => ['http', 'https'], 'ssrf_protection' => true]]);
    }


    public function test_sanitize_filename_strips_path_traversal(): void
    {
        $client = new HttpClient();
        foreach (['../../etc/passwd', '..\\..\\windows\\system32\\x.exe', '/etc/cron.d/x'] as $name) {
            $result = $this->invoke($client, 'sanitizeDownloadFilename', [$name]);
            if ($result !== null) {
                $this->assertStringNotContainsString('/', $result);
                $this->assertStringNotContainsString('\\', $result);
                $this->assertNotSame('..', $result);
            }
        }
    }

    public function test_sanitize_filename_double_encoded_traversal(): void
    {
        $client = new HttpClient();
        $result = $this->invoke($client, 'sanitizeDownloadFilename', ['..%252f..%252fetc%252fpasswd']);
        if ($result !== null) {
            $this->assertStringNotContainsString('/', $result);
            $this->assertStringNotContainsString('..', $result);
        }
    }

    public function test_normal_filename_preserved(): void
    {
        $client = new HttpClient();
        $this->assertSame('report-2026.pdf', $this->invoke($client, 'sanitizeDownloadFilename', ['report-2026.pdf']));
        $this->assertSame('中文名.txt', $this->invoke($client, 'sanitizeDownloadFilename', ["%E4%B8%AD%E6%96%87%E5%90%8D.txt"]));
    }

    public function test_is_path_inside_dir_rejects_escape(): void
    {
        $client = new HttpClient();
        $base = sys_get_temp_dir() . '/hc_inside_' . uniqid();
        mkdir($base, 0775, true);
        try {
            $this->assertTrue($this->invoke($client, 'isPathInsideDir', [$base . '/ok.txt', $base]));
            $this->assertFalse($this->invoke($client, 'isPathInsideDir', [$base . '/../outside.txt', $base]));
        } finally {
            @rmdir($base);
        }
    }


    public function test_redact_url_removes_query_and_userinfo(): void
    {
        $client = new HttpClient();
        $redacted = $this->invoke($client, 'redactUrl', ['https://user:pass@api.example.com:8443/v1/send?token=SECRET&api_key=KEY']);
        $this->assertStringNotContainsString('SECRET', $redacted);
        $this->assertStringNotContainsString('api_key', $redacted);
        $this->assertStringNotContainsString('user:pass', $redacted);
        $this->assertStringContainsString('api.example.com', $redacted);
        $this->assertStringContainsString('/v1/send', $redacted);
        $this->assertStringContainsString('8443', $redacted);
    }
}
