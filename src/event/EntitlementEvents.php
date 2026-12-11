<?php
declare(strict_types=1);

namespace wise\support\event;

/**
 * 授权协议事件名
 *
 * 事件只携带「缓存失效信号」，不携带授权内容：消费方收到后放弃本地判定缓存，
 * 下一次判定重新询问 provider。事件丢失最坏结果是「多查一次」，不会错放行。
 *
 * @package wise\support\event
 */
final class EntitlementEvents
{
    /**
     * 授权发生变更
     *
     * payload: {subject: string|null, resource: string|null, actions: array, effect: string, revision: int}
     */
    public const CHANGED = 'entitlement.changed';
}
