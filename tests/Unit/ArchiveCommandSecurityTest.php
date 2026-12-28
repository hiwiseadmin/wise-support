<?php
declare(strict_types=1);

namespace wise\support\test\Unit;

use InvalidArgumentException;
use PharData;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use wise\support\tools\ArchiveTool;
use wise\support\tools\CommandTool;

/**
 * ArchiveTool 路径穿越与 CommandTool 命令执行面的安全回归测试
 */
class ArchiveCommandSecurityTest extends TestCase
{
    private string $work;
    private string $dest;

    protected function setUp(): void
    {
        if (!class_exists(PharData::class)) {
            $this->markTestSkipped('Phar 扩展不可用');
        }

        $this->work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wise_sec_' . bin2hex(random_bytes(6));
        $this->dest = $this->work . DIRECTORY_SEPARATOR . 'dest';
        mkdir($this->dest, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->work);
    }


    public function test_extract_rejects_tar_entry_with_traversal(): void
    {
        $archive = $this->makeTar([
            '../escape.txt' => 'PWNED',
            'normal.txt'    => 'OK',
        ]);

        $tool = new ArchiveTool();

        $this->assertFalse($tool->extract($archive, $this->dest), '含 ../ 条目的归档必须被拒绝');
        $this->assertStringContainsString('越界', (string) $tool->getLastError());

        $this->assertFileDoesNotExist($this->work . DIRECTORY_SEPARATOR . 'escape.txt');
        $this->assertFileDoesNotExist($this->dest . DIRECTORY_SEPARATOR . 'normal.txt');
    }

    public function test_extract_normal_tar_still_works(): void
    {
        $archive = $this->makeTar([
            'normal.txt'  => 'OK',
            'sub/ok.txt'  => 'SUB',
        ]);

        $tool = new ArchiveTool();

        $this->assertTrue($tool->extract($archive, $this->dest), implode('; ', $tool->getErrors()));
        $this->assertSame('OK', file_get_contents($this->dest . DIRECTORY_SEPARATOR . 'normal.txt'));
        $this->assertSame('SUB', file_get_contents($this->dest . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'ok.txt'));
    }


    public function test_execute_args_escapes_every_argument(): void
    {
        $tool = new CommandTool();
        $args = ['hello world', 'a; touch /tmp/pwned', "it's fine"];

        $method = new ReflectionMethod($tool, 'buildCommandWithArgs');
        $method->setAccessible(true);
        $built = $method->invoke($tool, 'echo', $args);

        $expected = 'echo ' . implode(' ', array_map('escapeshellarg', $args));
        $this->assertSame($expected, $built);
        $this->assertStringContainsString(escapeshellarg('a; touch /tmp/pwned'), $built);
    }

    public function test_execute_args_rejects_non_scalar_argument(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new CommandTool())->executeArgs('echo', [['nested']]);
    }

    public function test_coroutine_guard_rejects_execute_and_execute_async(): void
    {
        $tool = new class extends CommandTool {
            protected function inCoroutine(): bool
            {
                return true;
            }
        };

        $sync = $tool->execute('echo should_not_run');
        $this->assertFalse($sync['success']);
        $this->assertSame(CommandTool::ERROR_COROUTINE_CONTEXT, $sync['error_code']);
        $this->assertStringContainsString('Swoole 协程', $sync['message']);

        $async = $tool->executeAsync('echo should_not_run');
        $this->assertFalse($async['success']);
        $this->assertSame(CommandTool::ERROR_COROUTINE_CONTEXT, $async['error_code']);
    }

    public function test_whitelist_rejects_command_outside_allowed_commands(): void
    {
        $tool = new CommandTool(['allowed_commands' => ['echo']]);

        $result = $tool->execute('php -v');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('不在白名单内', $result['message']);
    }

    public function test_whitelist_matches_first_command_token_by_basename(): void
    {
        $tool = new CommandTool(['allowed_commands' => ['echo']]);
        $options = [
            'allowed_commands' => ['echo'],
            'allow_dangerous' => false,
            'dangerous_patterns' => [],
        ];

        $method = new ReflectionMethod($tool, 'checkSecurity');
        $method->setAccessible(true);

        $this->assertTrue($method->invoke($tool, '/usr/bin/echo hi', $options)['allowed']);
        $this->assertFalse($method->invoke($tool, '/usr/bin/php -v', $options)['allowed']);
    }


    /**
     * @param array<string, string> $entries 条目名 => 内容
     */
    private function makeTar(array $entries): string
    {
        $archive = $this->work . DIRECTORY_SEPARATOR . 'archive_' . bin2hex(random_bytes(3)) . '.tar';

        $builder = new PharData($archive);
        foreach ($entries as $name => $content) {
            $builder->addFromString($name, $content);
        }
        unset($builder);

        return $archive;
    }

    private function removeDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($dir);
    }
}
