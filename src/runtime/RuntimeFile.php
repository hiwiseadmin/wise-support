<?php
declare(strict_types=1);

namespace wise\support\runtime;

/**
 * 运行期文件读写助手
 *
 * ## 为什么需要它
 *
 * `runtime/` 下的状态文件（菜单同步状态、包清理日志、升级备份……）同时被两类进程写入：
 *   - Web 进程（php-fpm / swoole worker），常见用户是 `www-data`；
 *   - CLI 进程（`php think`、composer 钩子、`upgrade.php`），常被以 `root` 执行。
 *
 * PHP 原生写文件的方式在这个前提下有两个坑：
 *   1. `file_put_contents()` 以 `0666 & ~umask` 创建文件（umask 022 → **0644**），
 *      `mkdir($dir, 0775)` 同样会被 umask 削成 **0755** —— 于是「谁先创建谁定属主，
 *      其他用户连写都写不进去」，且 0644 对所有人可读，报错只出现在写入侧；
 *   2. 调用方普遍丢弃返回值或 `@` 抑制，写失败后**没有任何人知道**
 *      （表现为状态停在旧值、日志断档、一键清缓存提示成功但文件还在）。
 *
 * 本类把「创建目录 → 写入 → 修正模式 → 校验结果」收敛成一处：
 *   - 目录 0775、文件 0664（同组可写；Windows 无此语义，自动跳过）；
 *   - 每次写入都检查返回值，失败记录到 {@see self::lastError()}；
 *   - {@see self::diagnose()} 给出实际属主/模式与可直接执行的修复命令。
 *
 * ## 边界（务必知道）
 *
 * `chmod()` 只能做到「同组可写」，**改不了属主**。当文件属主是 `root` 而当前进程是
 * `www-data` 时，chmod 无效、写入仍会失败 —— 这正是 `lastError()` 要暴露的信息。
 * 根治手段是让写 runtime 的进程使用同一个（或同组）用户，见
 * {@see RuntimePermissionGuard} 在 CLI 侧的提示。
 *
 * @package wise\support\runtime
 */
final class RuntimeFile
{
    /** 运行期目录模式：属主与同组可读写执行（配合 setgid 目录 + umask 002 生效） */
    public const DIR_MODE = 0775;

    /** 运行期文件模式：属主与同组可读写 */
    public const FILE_MODE = 0664;

    /** 最近一次失败的原因（成功时置 null） */
    private static ?string $lastError = null;

    /**
     * 确保目录存在（递归创建，创建后修正为 {@see self::DIR_MODE}）
     *
     * 已存在时不改其模式：运行时反复 chmod 既有目录没有必要，且可能覆盖运维的刻意设置。
     *
     * @param string $dir 目标目录
     * @return bool 目录最终是否可用
     */
    public static function ensureDir(string $dir): bool
    {
        if ($dir === '') {
            self::$lastError = '目录路径为空';
            return false;
        }

        if (is_dir($dir)) {
            return true;
        }

        $created = @mkdir($dir, self::DIR_MODE, true);

        if ($created === false && !is_dir($dir)) {
            self::$lastError = sprintf('无法创建目录：%s', self::diagnose($dir));
            return false;
        }

        if ($created) {
            @chmod($dir, self::DIR_MODE);
        }

        return true;
    }

    /**
     * 整体覆盖写入（适合 JSON 状态文件等小文件）
     *
     * @param string $file    目标文件
     * @param string $content 内容
     * @return bool 是否写入成功
     */
    public static function write(string $file, string $content): bool
    {
        self::$lastError = null;

        if ($file === '') {
            self::$lastError = '文件路径为空';
            return false;
        }

        if (!self::ensureDir(dirname($file))) {
            return false;
        }

        $bytes = @file_put_contents($file, $content, LOCK_EX);

        if ($bytes === false || $bytes !== strlen($content)) {
            self::$lastError = sprintf(
                '写入不完整（期望 %d 字节，实际 %s）：%s',
                strlen($content),
                $bytes === false ? '失败' : (string) $bytes,
                self::diagnose($file)
            );
            return false;
        }

        self::applyMode($file);

        return true;
    }

    /**
     * 追加写入（适合日志）
     *
     * @param string $file    目标文件
     * @param string $content 追加内容
     * @return bool 是否写入成功
     */
    public static function append(string $file, string $content): bool
    {
        self::$lastError = null;

        if ($file === '') {
            self::$lastError = '文件路径为空';
            return false;
        }

        if (!self::ensureDir(dirname($file))) {
            return false;
        }

        $bytes = @file_put_contents($file, $content, FILE_APPEND | LOCK_EX);

        if ($bytes === false || $bytes !== strlen($content)) {
            self::$lastError = sprintf(
                '追加不完整（期望 %d 字节，实际 %s）：%s',
                strlen($content),
                $bytes === false ? '失败' : (string) $bytes,
                self::diagnose($file)
            );
            return false;
        }

        self::applyMode($file);

        return true;
    }

    /**
     * 最近一次失败的说明（成功调用后为 null）
     *
     * 说明里已包含属主、模式、当前用户与修复命令，可直接进日志或异常消息。
     */
    public static function lastError(): ?string
    {
        return self::$lastError;
    }

    /**
     * 生成权限诊断文案（含修复命令）
     *
     * @param string $path 文件或目录（不存在时回退到其父目录）
     * @return string 单行说明，例如：
     *                `runtime/menu_sync_state.json（属主 root，模式 0644，当前用户 www-data）；
     *                 属主不一致时 chmod 无效，请用站点用户执行或 chown -R www-data runtime`
     */
    public static function diagnose(string $path): string
    {
        $target   = is_file($path) || is_dir($path) ? $path : dirname($path);
        $existing = is_file($target) || is_dir($target);
        $self     = self::currentUser();

        if (!$existing) {
            return sprintf('%s（不存在），当前用户 %s', $target, $self);
        }

        if (PHP_OS_FAMILY === 'Windows') {
            return sprintf('%s（模式 %s，当前用户 %s；Windows 无 POSIX 属主权限语义）', $target, self::mode($target), $self);
        }

        $owner = self::ownerName($target);
        $mode  = self::mode($target);

        $suggest = ($owner !== null && $owner !== $self) ? $owner : '<站点用户>';

        return sprintf(
            '%s（属主 %s，模式 %s，当前用户 %s）；属主不一致时 chmod 无效，'
            . '请用站点用户执行该命令，或 chown -R %s runtime',
            $target,
            $owner ?? '未知',
            $mode,
            $self,
            $suggest
        );
    }

    /**
     * 当前进程用户名（无 posix 扩展时退回环境变量）
     */
    public static function currentUser(): string
    {
        if (function_exists('posix_geteuid')) {
            $info = posix_getpwuid(posix_geteuid());

            if (is_array($info) && isset($info['name']) && $info['name'] !== '') {
                return (string) $info['name'];
            }
        }

        $env = getenv('USER') ?: getenv('USERNAME');

        return $env !== false && $env !== '' ? (string) $env : 'unknown';
    }

    /**
     * 文件/目录的属主名（无法解析时返回 uid 字符串）
     */
    public static function ownerName(string $path): ?string
    {
        $uid = @fileowner($path);
        if ($uid === false) {
            return null;
        }

        if (function_exists('posix_getpwuid')) {
            $info = posix_getpwuid((int) $uid);

            if (is_array($info) && isset($info['name']) && $info['name'] !== '') {
                return (string) $info['name'];
            }
        }

        return (string) $uid;
    }

    /**
     * 权限模式（如 0644；无法读取时返回 unknown）
     */
    public static function mode(string $path): string
    {
        $perms = @fileperms($path);

        if ($perms === false) {
            return 'unknown';
        }

        return substr(sprintf('%o', $perms & 0777), -4);
    }

    /**
     * 写入成功后修正文件模式（Windows 无对应语义，跳过）
     */
    private static function applyMode(string $file): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }

        @chmod($file, self::FILE_MODE);
    }
}
