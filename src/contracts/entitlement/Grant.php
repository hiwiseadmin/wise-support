<?php
declare(strict_types=1);

namespace wise\support\contracts\entitlement;

/**
 * 单条授权
 *
 * @package wise\support\contracts\entitlement
 */
final class Grant
{
    /**
     * @param string      $resource  资源标识，如 `plugin:wisecms`
     * @param array       $actions   该资源上的动作，默认仅 read
     * @param string|null $expiresAt 到期时间（Y-m-d H:i:s），null 表示永久
     */
    public function __construct(
        public readonly string $resource,
        public readonly array $actions = [Actions::READ],
        public readonly ?string $expiresAt = null,
    ) {
    }

    /**
     * 是否允许某动作
     */
    public function allows(string $action): bool
    {
        return in_array($action, $this->actions, true);
    }
}
