<?php
declare(strict_types=1);

namespace wise\support\contracts\entitlement;

/**
 * 授权动作常量
 *
 * Action 决定「校验强度」：`read` 是主体级授权，不绑域名；
 * `run` / `download` 必须命中许可绑定的域名。
 *
 * @package wise\support\contracts\entitlement
 */
final class Actions
{
    /** 阅读 / 查看内容（主体级，不绑域名） */
    public const READ = 'read';

    /** 在某个站点运行（必须命中 license.domain） */
    public const RUN = 'run';

    /** 下载安装包（必须命中 license.domain 或下载令牌） */
    public const DOWNLOAD = 'download';

    /** 付费写操作 */
    public const WRITE = 'write';

    /** 调用付费 API */
    public const API = 'api';

    /**
     * 所有合法动作
     *
     * @return string[]
     */
    public static function all(): array
    {
        return [self::READ, self::RUN, self::DOWNLOAD, self::WRITE, self::API];
    }

    /**
     * 该动作是否需要校验域名
     */
    public static function needsDomain(string $action): bool
    {
        return in_array($action, [self::RUN, self::DOWNLOAD], true);
    }
}
