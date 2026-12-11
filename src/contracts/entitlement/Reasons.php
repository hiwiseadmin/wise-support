<?php
declare(strict_types=1);

namespace wise\support\contracts\entitlement;

/**
 * 判定原因常量
 *
 * `reason` 直接驱动消费方界面文案，因此取值必须稳定、可枚举。
 * 新增取值视为契约变更，需同步 README / CHANGELOG 与消费方文案表。
 *
 * @package wise\support\contracts\entitlement
 */
final class Reasons
{
    /** 有授权 */
    public const GRANTED = 'granted';

    /** 未登录 / 账号冻结 / 未安装身份提供者（等价于没有登录） */
    public const ANONYMOUS = 'anonymous';

    /** 已登录，但没有对应授权 */
    public const NO_LICENSE = 'no_license';

    /** 授权已过期 */
    public const EXPIRED = 'expired';

    /** 授权已吊销 */
    public const REVOKED = 'revoked';

    /** 未接入授权服务 / 资源未配置 / provider 不负责该账号体系 */
    public const NO_PROVIDER = 'no_provider';

    /** provider 异常（fail-closed） */
    public const ERROR = 'error';

    /** 域名不符（仅 run / download 产生） */
    public const DOMAIN_MISMATCH = 'domain_mismatch';
}
