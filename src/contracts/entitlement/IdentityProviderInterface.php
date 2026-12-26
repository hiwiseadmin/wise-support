<?php
declare(strict_types=1);

namespace wise\support\contracts\entitlement;

/**
 * 身份提供者契约（IdP）
 *
 * 负责把一次请求解析成不透明的主体句柄；**不判断**能否访问某个资源。
 *
 * 约定：
 *  - 未登录、账号冻结 / 停用 / 注销，一律返回 `null`（等价于没有登录）；
 *  - 不同登录方式（会话 / JWT / 第三方 openid）必须在实现内部收敛到同一个
 *    `realm + id`，不得产生第二个主体。
 *
 * 注册：`ExtPoint::register(ExtPoints::IDENTITY_PROVIDER, 'member', MemberIdentityProvider::class)`
 *
 * @package wise\support\contracts\entitlement
 */
interface IdentityProviderInterface
{
    /**
     * 账号体系标识，如 'member'
     */
    public function realm(): string;

    /**
     * 解析当前请求的主体
     *
     * @param mixed $context 请求上下文（通常为 Request），可为 null
     * @return Subject|null 未登录 / 不可用账号返回 null
     */
    public function resolve(mixed $context = null): ?Subject;
}
