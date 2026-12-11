<?php
declare(strict_types=1);

namespace wise\support\contracts\entitlement;

/**
 * 授权提供者契约（Grant Provider）
 *
 * 唯一事实源：只有它知道「谁买了什么」。消费方只拿 {@see Decision}，不读任何表。
 *
 * 约定：
 *  - 不解析登录态（主体由 IdP 提供）；
 *  - 不认识的 `realm` / `resource` 前缀返回 `no_provider`，让 Gate 明确区分
 *    「没接入」与「没购买」；
 *  - 抛出异常由 Gate 兜底为 `error`（fail-closed），实现方不必自己 try/catch。
 *
 * 注册（单实现）：
 * `ExtPoint::register(ExtPoints::ENTITLEMENT_PROVIDER, 'wise-market', MarketGrantProvider::class)`
 *
 * @package wise\support\contracts\entitlement
 */
interface GrantProviderInterface
{
    /**
     * 实现标识，如 'wise-market'
     */
    public function name(): string;

    /**
     * 授权版本号（任何签发 / 吊销 / 过期都推进；Phase 0 可恒返回 0）
     */
    public function revision(): int;

    /**
     * 判定某主体对某资源是否有某动作的授权
     *
     * @param Subject $subject  主体
     * @param string  $resource 资源标识，如 `plugin:wisecms`
     * @param string  $action   动作，见 {@see Actions}
     */
    public function decide(Subject $subject, string $resource, string $action = Actions::READ): Decision;

    /**
     * 一次性取该主体的全部授权（列表页 / 导航预取）
     */
    public function grants(Subject $subject): GrantSet;
}
