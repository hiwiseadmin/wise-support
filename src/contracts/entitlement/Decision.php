<?php
declare(strict_types=1);

namespace wise\support\contracts\entitlement;

/**
 * 授权判定结果
 *
 * 消费方只依赖本对象，不关心判定过程。`reason` 直接驱动界面文案。
 *
 * @package wise\support\contracts\entitlement
 */
final class Decision
{
    /**
     * @param bool        $allowed   是否允许
     * @param string      $reason    原因，见 {@see Reasons}
     * @param int         $revision  授权版本号（Phase 0 恒为 0，供 Phase 1 缓存比对）
     * @param string|null $expiresAt 授权到期时间（Y-m-d H:i:s）
     * @param string      $source    判定来源：market（提供者）/ gate（Gate 自行合成）
     */
    public function __construct(
        public readonly bool $allowed,
        public readonly string $reason,
        public readonly int $revision = 0,
        public readonly ?string $expiresAt = null,
        public readonly string $source = 'market',
    ) {
    }

    /**
     * 允许
     */
    public static function allow(int $revision = 0, ?string $expiresAt = null, string $source = 'market'): self
    {
        return new self(true, Reasons::GRANTED, $revision, $expiresAt, $source);
    }

    /**
     * 拒绝
     */
    public static function deny(
        string $reason,
        int $revision = 0,
        string $source = 'gate',
        ?string $expiresAt = null,
    ): self {
        return new self(false, $reason, $revision, $expiresAt, $source);
    }

    /**
     * 到期时间转时间戳（解析失败返回 null，由消费方决定如何展示）
     */
    public function expiresAtTimestamp(): ?int
    {
        if ($this->expiresAt === null || $this->expiresAt === '') {
            return null;
        }

        $timestamp = strtotime($this->expiresAt);

        return $timestamp === false ? null : $timestamp;
    }
}
