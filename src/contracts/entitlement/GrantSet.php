<?php
declare(strict_types=1);

namespace wise\support\contracts\entitlement;

/**
 * 授权集合（一次预取）
 *
 * 列表页 / 导航用它做「一次查询 + 内存判断」，避免逐条调用 decide() 造成 N+1。
 *
 * @package wise\support\contracts\entitlement
 */
final class GrantSet
{
    /**
     * @param Grant[] $items    授权列表
     * @param int     $revision 授权版本号
     */
    public function __construct(
        public readonly array $items = [],
        public readonly int $revision = 0,
    ) {
    }

    /**
     * 是否允许某资源上的某动作
     */
    public function allows(string $resource, string $action = Actions::READ): bool
    {
        foreach ($this->items as $item) {
            if ($item instanceof Grant && $item->resource === $resource && $item->allows($action)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 是否包含该资源的任意授权
     */
    public function has(string $resource): bool
    {
        foreach ($this->items as $item) {
            if ($item instanceof Grant && $item->resource === $resource) {
                return true;
            }
        }

        return false;
    }

    /**
     * 已授权的资源列表（去重，供 SQL whereIn 使用）
     *
     * @return string[]
     */
    public function resources(): array
    {
        $resources = [];

        foreach ($this->items as $item) {
            if ($item instanceof Grant && $item->resource !== '') {
                $resources[$item->resource] = true;
            }
        }

        return array_keys($resources);
    }

    /**
     * 是否为空集
     */
    public function isEmpty(): bool
    {
        return $this->items === [];
    }
}
