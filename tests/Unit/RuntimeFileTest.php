<?php
declare(strict_types=1);

namespace wise\support\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\support\runtime\RuntimeFile;

/**
 * 运行期文件助手 RuntimeFile 单元测试
 *
 * 覆盖三件必须成立的事：
 *   1. 目录不存在时自动创建（含多级）；
 *   2. 新建文件/目录带上「同组可写」模式（Windows 无此语义，跳过）；
 *   3. 写失败不静默 —— 返回 false 且 lastError() 给出属主与修复命令。
 */
class RuntimeFileTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wise_runtime_' . bin2hex(random_bytes(4));
        @mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }


    public function test_write_creates_missing_directories(): void
    {
        $file = $this->tmpDir . '/a/b/menu_sync_state.json';

        $this->assertTrue(RuntimeFile::write($file, '{"idents":[]}'));
        $this->assertNull(RuntimeFile::lastError());
        $this->assertFileExists($file);
        $this->assertSame('{"idents":[]}', (string) file_get_contents($file));
    }

    public function test_write_overwrites_whole_file(): void
    {
        $file = $this->tmpDir . '/state.json';

        $this->assertTrue(RuntimeFile::write($file, str_repeat('a', 100)));
        $this->assertTrue(RuntimeFile::write($file, 'short'));

        $this->assertSame('short', (string) file_get_contents($file));
    }

    public function test_append_accumulates(): void
    {
        $file = $this->tmpDir . '/package_cleanup.log';

        $this->assertTrue(RuntimeFile::append($file, 'line-1' . PHP_EOL));
        $this->assertTrue(RuntimeFile::append($file, 'line-2' . PHP_EOL));

        $this->assertSame('line-1' . PHP_EOL . 'line-2' . PHP_EOL, (string) file_get_contents($file));
    }


    public function test_new_directory_and_file_are_group_writable(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows 无 POSIX 文件模式语义');
        }

        $file = $this->tmpDir . '/sub/menu_sync_state.json';

        $this->assertTrue(RuntimeFile::write($file, '{}'));

        $dirMode  = fileperms(dirname($file)) & 0777;
        $fileMode = fileperms($file) & 0777;

        $this->assertSame(0775, $dirMode, '目录应为 0775（同组可写）');
        $this->assertSame(0664, $fileMode, '文件应为 0664（同组可写）');
    }


    public function test_write_failure_is_reported_with_fix_hint(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows 无法通过 chmod 制造不可写目录');
        }

        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root 不受目录权限限制，无法构造写失败');
        }

        $dir = $this->tmpDir . '/locked';
        @mkdir($dir, 0555, true);

        try {
            $this->assertFalse(RuntimeFile::write($dir . '/state.json', '{}'));

            $error = RuntimeFile::lastError();
            $this->assertNotNull($error);
            $this->assertStringContainsString('chown -R', (string) $error);
        } finally {
            @chmod($dir, 0775);
        }
    }

    public function test_diagnose_includes_owner_mode_and_command(): void
    {
        $file = $this->tmpDir . '/state.json';
        $this->assertTrue(RuntimeFile::write($file, '{}'));

        $text = RuntimeFile::diagnose($file);

        $this->assertStringContainsString($file, $text);
        $this->assertStringContainsString('模式', $text);

        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertStringContainsString('属主', $text);
            $this->assertStringContainsString('chown -R', $text);
        }
    }

    public function test_empty_path_reports_reason_instead_of_silent_false(): void
    {
        $this->assertFalse(RuntimeFile::write('', '{}'));
        $this->assertSame('文件路径为空', RuntimeFile::lastError());

        $this->assertFalse(RuntimeFile::append('', 'x'));
        $this->assertSame('文件路径为空', RuntimeFile::lastError());

        $this->assertFalse(RuntimeFile::ensureDir(''));
        $this->assertSame('目录路径为空', RuntimeFile::lastError());
    }


    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        @chmod($dir, 0775);

        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
            if (is_dir($path)) {
                $this->removeDir($path);
                continue;
            }

            @unlink($path);
        }

        @rmdir($dir);
    }
}
