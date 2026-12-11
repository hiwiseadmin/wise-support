<?php
declare(strict_types=1);

namespace wise\support\contracts\entitlement;

/**
 * 授权主体（不透明句柄）
 *
 * 设计要点：
 *  - `realm` 是**账号体系**（member / 第三方账号体系），不是登录方式。
 *    微信 / 手机号 / 密码登录都必须收敛到同一个 `realm + id`。
 *  - `id` 是强类型主键，授权提供者可以直接用它查库，**不解析字符串**。
 *  - `ref()` 仅用于日志与缓存键，不落库、不参与查询条件。
 *
 * @package wise\support\contracts\entitlement
 */
final class Subject
{
    /**
     * @param string     $realm 账号体系标识，如 'member'
     * @param int|string $id    该体系内的主键
     * @param array      $attrs 附加信息（等级 / 分组等），仅供消费方展示，协议不解释
     */
    public function __construct(
        public readonly string $realm,
        public readonly int|string $id,
        public readonly array $attrs = [],
    ) {
    }

    /**
     * 日志 / 缓存键用的可读引用，如 `member:123`
     */
    public function ref(): string
    {
        return $this->realm . ':' . $this->id;
    }

    /**
     * 取附加属性（不存在时返回默认值）
     */
    public function attr(string $key, mixed $default = null): mixed
    {
        return $this->attrs[$key] ?? $default;
    }
}
