<?php
declare(strict_types=1);

namespace wise\support\runtime;

/**
 * CLI 运行期权限守卫（只提示，不阻断）
 *
 * ## 它解决什么
 *
 * `runtime/` 同时被 Web 进程与 CLI 写入。以 `root` 跑一次 `php think menu:sync`、
 * `composer update`（会触发包清理钩子）或 `upgrade.php`，就会在里面留下
 * `root:root 0644` 的文件与 `0755` 的目录；之后 Web 进程（`www-data`）
 * 既写不进也删不掉，而且**没有任何报错**（写入侧普遍用 try/catch 或 `@` 吞掉）。
 *
 * 本类在 CLI 启动时做两类检查，命中即向 STDERR 输出一段提示（不会中断命令）：
 *
 *   1. **以 root 运行，但项目明显归属其他用户**（`runtime/` 或项目根属主不是 root）
 *      —— 这是「即将制造 root 文件」的时机，提示用站点用户执行或事后 chown；
 *   2. **runtime 下已有当前用户不可写的条目**（不管当前是谁）
 *      —— 这是「已经踩坑」的时机，列出具体文件与属主，给出 chown 命令。
 *
 * ## 为什么只提示不阻断
 *
 * 安装、升级、容器部署等场景确实会以 root 执行（部分面板/容器里也只有 root），
 * 一刀切失败会打断这些流程。这里只负责把「接下来会发生什么」讲清楚，
 * 并提供环境变量开关：
 *   - `WISE_CLI_ALLOW_ROOT=1`         已知以 root 运行，跳过第 1 条；
 *   - `WISE_CLI_NO_PERMISSION_TIP=1` 完全跳过。
 *
 * ## 为什么不新增 CLI 选项
 *
 * 新增全局选项属于命令契约变更（要同步命令表/skill/README）。用环境变量表达
 * 「这是可接受的环境」成本更低，且不会让每个命令都多出一个与业务无关的参数。
 *
 * 输出走 STDERR：`--json` 命令的 stdout 保持干净，脚本解析不受影响。
 *
 * @package wise\support\runtime
 */
final class RuntimePermissionGuard
{
    /** 承认「以 root 运行」的开关（跳过 root 提示） */
    public const ALLOW_ROOT_ENV = 'WISE_CLI_ALLOW_ROOT';

    /** 完全关闭权限提示的开关 */
    public const SILENT_ENV = 'WISE_CLI_NO_PERMISSION_TIP';

    /** 最多列出的不可写条目数（避免刷屏） */
    private const MAX_LISTED = 5;

    /** 最多检查的目录条目数（runtime 里可能堆积临时文件，如 wiseconfig-*.json） */
    private const MAX_SCAN = 200;

    /** 同一进程只输出一次（服务可能在启动链里被 boot 多次） */
    private static bool $reported = false;

    /**
     * 检查并输出提示（幂等，单进程一次）
     *
     * @param string $rootPath 应用根目录
     */
    public static function report(string $rootPath): void
    {
        if (self::$reported) {
            return;
        }

        $message = self::check($rootPath);

        if ($message === null) {
            return;
        }

        self::$reported = true;

        if (defined('STDERR')) {
            fwrite(STDERR, $message);
        }
    }

    /**
     * 计算提示文案（不输出，便于测试）
     *
     * @param string $rootPath 应用根目录
     * @return string|null null 表示无需提示
     */
    public static function check(string $rootPath): ?string
    {
        if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY === 'Windows') {
            return null;
        }

        if (self::envFlag(self::SILENT_ENV)) {
            return null;
        }

        if (getenv('COMPOSER_BINARY') !== false) {
            return null;
        }

        $rootPath = rtrim($rootPath, '/\\');
        $runtime  = $rootPath . DIRECTORY_SEPARATOR . 'runtime';
        $euid     = function_exists('posix_geteuid') ? posix_geteuid() : null;

        if ($euid === 0 && !self::envFlag(self::ALLOW_ROOT_ENV)) {
            $webUser = self::strandedWebUser($rootPath);

            if ($webUser !== null) {
                return self::rootMessage($runtime, $webUser);
            }
        }

        if ($euid !== 0 && is_dir($runtime)) {
            $blocked = self::blockedEntries($runtime);

            if ($blocked['count'] > 0) {
                return self::blockedMessage($runtime, $blocked);
            }
        }

        return null;
    }

    /**
     * 「以 root 运行，但项目属于别的用户」时返回该用户，否则 null
     *
     * 同一条判断被两处需要：启动期提示（{@see self::report()}）与
     * 「刚刚写了一个只有 Web 会读的文件」的命令（如 `env:seed` 写 `runtime/keys`）。
     * 后者需要知道自己是否正在制造 root 属主的密钥，而不是等下次 CLI 启动才被告知。
     *
     * @param string $rootPath 应用根目录
     */
    public static function strandedWebUser(string $rootPath): ?string
    {
        if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY === 'Windows') {
            return null;
        }

        if (self::envFlag(self::ALLOW_ROOT_ENV) || self::envFlag(self::SILENT_ENV)) {
            return null;
        }

        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return null;
        }

        $rootPath = rtrim($rootPath, '/\\');

        return self::firstNonRootOwner([$rootPath . DIRECTORY_SEPARATOR . 'runtime', $rootPath]);
    }

    /**
     * 「以 root 运行」提示
     */
    private static function rootMessage(string $runtime, string $webUser): string
    {
        return PHP_EOL
            . '[wise] 运行期权限提示：本次命令以 root 运行' . PHP_EOL
            . PHP_EOL
            . sprintf('  runtime/ 属于 %s，而当前进程是 root。以 root 执行的命令', $webUser) . PHP_EOL
            . '  （menu:sync、wise:package:cleanup、composer 钩子、upgrade.php 等）' . PHP_EOL
            . '  会在 runtime/ 下新建属于 root 的文件（0644）与目录（0755），' . PHP_EOL
            . '  之后 Web 进程将无法写入或删除它们，常见现象：' . PHP_EOL
            . '    菜单懒同步反复全量执行、package_cleanup.log 断档、一键清缓存提示成功却没删掉。' . PHP_EOL
            . PHP_EOL
            . '  建议改用站点用户执行 CLI：' . PHP_EOL
            . sprintf('    sudo -u %s php think <command>', $webUser) . PHP_EOL
            . '  或在本次执行后修正属主：' . PHP_EOL
            . sprintf('    chown -R %s:%s %s', $webUser, $webUser, $runtime) . PHP_EOL
            . PHP_EOL
            . sprintf('  确认可以 root 运行（如容器内只有 root）时，设 %s=1 关闭本提示。', self::ALLOW_ROOT_ENV) . PHP_EOL
            . PHP_EOL;
    }

    /**
     * 「已有不可写文件」提示
     *
     * @param array{count:int, lines:array<int,string>, truncated:bool} $blocked
     */
    private static function blockedMessage(string $runtime, array $blocked): string
    {
        $self = RuntimeFile::currentUser();

        $message = PHP_EOL
            . sprintf(
                '[wise] 运行期权限提示：runtime/ 下有 %d 项当前用户（%s）不可写',
                $blocked['count'],
                $self
            ) . PHP_EOL
            . PHP_EOL;

        foreach ($blocked['lines'] as $line) {
            $message .= $line . PHP_EOL;
        }

        if ($blocked['count'] > count($blocked['lines'])) {
            $message .= sprintf('    ……（共 %d 项，仅列前 %d 项）', $blocked['count'], self::MAX_LISTED) . PHP_EOL;
        }

        if (!empty($blocked['truncated'])) {
            $message .= sprintf('    ……（仅检查前 %d 项，其余条目未扫描）', self::MAX_SCAN) . PHP_EOL;
        }

        return $message
            . PHP_EOL
            . '  这些条目由其他用户（常见 root）执行 CLI/composer 时创建，Web 进程写入会失败，' . PHP_EOL
            . '  表现为状态停在旧值、日志断档、清缓存删不掉。修复：' . PHP_EOL
            . sprintf('    chown -R %s:%s %s', $self, $self, $runtime) . PHP_EOL
            . PHP_EOL
            . sprintf('  关闭本提示：%s=1', self::SILENT_ENV) . PHP_EOL
            . PHP_EOL;
    }

    /**
     * 找出第一个「属主不是 root」的路径属主名
     *
     * 用于判断项目实际归属用户：runtime/ 优先，其次项目根。
     * 两处属主都是 root 时无法判断（容器内 root 是常态），返回 null 不提示。
     *
     * @param string[] $paths
     */
    private static function firstNonRootOwner(array $paths): ?string
    {
        foreach ($paths as $path) {
            if (!file_exists($path)) {
                continue;
            }

            $uid = @fileowner($path);

            if ($uid === false || (int) $uid === 0) {
                continue;
            }

            return RuntimeFile::ownerName($path);
        }

        return null;
    }

    /**
     * 扫描 runtime 顶层「当前用户不可写」的条目
     *
     * 只扫顶层：状态文件、日志、升备份目录都在这一层；递归扫描在 runtime 大时成本不可控。
     *
     * @return array{count:int, lines:array<int,string>, truncated:bool}
     */
    private static function blockedEntries(string $runtime): array
    {
        $entries = @scandir($runtime);

        if (!is_array($entries)) {
            return ['count' => 0, 'lines' => [], 'truncated' => false];
        }

        $count     = 0;
        $scanned   = 0;
        $truncated = false;
        $lines     = [];

        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            if ($scanned >= self::MAX_SCAN) {
                $truncated = true;
                break;
            }

            $scanned++;

            $path = $runtime . DIRECTORY_SEPARATOR . $name;

            if (is_writable($path)) {
                continue;
            }

            $count++;

            if (count($lines) < self::MAX_LISTED) {
                $lines[] = sprintf(
                    '    %-32s %s %s',
                    $name,
                    RuntimeFile::ownerName($path) ?? '未知',
                    RuntimeFile::mode($path)
                );
            }
        }

        return ['count' => $count, 'lines' => $lines, 'truncated' => $truncated];
    }

    /**
     * 布尔型环境变量
     */
    private static function envFlag(string $name): bool
    {
        $value = getenv($name);

        if ($value === false) {
            return false;
        }

        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }
}
