<?php
declare(strict_types=1);

namespace wise\support\entitlement;

use think\facade\Cache;
use think\facade\Log;
use wise\support\contracts\RequestStateResetterInterface;
use wise\support\contracts\entitlement\Actions;
use wise\support\contracts\entitlement\Decision;
use wise\support\contracts\entitlement\Grant;
use wise\support\contracts\entitlement\GrantProviderInterface;
use wise\support\contracts\entitlement\GrantSet;
use wise\support\contracts\entitlement\IdentityProviderInterface;
use wise\support\contracts\entitlement\Reasons;
use wise\support\contracts\entitlement\Subject;
use wise\support\ExtPoint;
use wise\support\ExtPoints;

/**
 * 授权判定入口（消费方唯一调用点）
 *
 * 消费方只依赖本类与 contracts/entitlement 下的值对象：
 *  - 身份问题问 IdP（identity.provider，按 realm 路由）
 *  - 授权问题问 Grant Provider（entitlement.provider，单实现）
 *
 * fail-closed 四条铁律：
 *  1. 没有注册 entitlement.provider → no_provider，不抛异常；
 *  2. provider 抛异常 → error，warning 按分钟去重；
 *  3. subject 为 null → 需要主体的判定一律 anonymous；
 *  4. 资源串为空 → no_provider（配置缺失，不伪装成「未购买」）。
 *
 * 请求级状态：subject / provider / revision 结果按请求 memo，
 * 由 {@see RequestStateResetterInterface} 在请求边界清理（Swoole / Workerman 必须）。
 *
 * @package wise\support\entitlement
 */
final class EntitlementGate implements RequestStateResetterInterface
{
    /** @var array<string, Subject|null> realm => 主体（null 也缓存，避免重复解析） */
    private array $subjects = [];

    /** @var array<string, bool> */
    private array $subjectResolved = [];

    /** @var GrantProviderInterface|null|false false = 已解析但不存在 */
    private GrantProviderInterface|null|false $provider = false;

    /** @var int|null */
    private ?int $revision = null;

    /**
     * 解析当前访问者
     *
     * @param string|null $realm 账号体系，null 取 config('entitlement.default_realm', 'member')
     */
    public function subject(?string $realm = null): ?Subject
    {
        $default = function_exists('config')
            ? (string) (config('entitlement.default_realm') ?: 'member')
            : 'member';
        $realm = $realm ?? $default;

        if (array_key_exists($realm, $this->subjectResolved)) {
            return $this->subjects[$realm] ?? null;
        }

        $this->subjectResolved[$realm] = true;
        $this->subjects[$realm]        = $this->resolveSubject($realm);

        return $this->subjects[$realm];
    }

    /**
     * 是否允许（decision 的布尔快捷方式）
     */
    public function can(string $resource, string $action = Actions::READ, ?Subject $subject = null): bool
    {
        return $this->decision($resource, $action, $subject)->allowed;
    }

    /**
     * 判定
     */
    public function decision(string $resource, string $action = Actions::READ, ?Subject $subject = null): Decision
    {
        $resource = trim($resource);

        if ($resource === '') {
            return Decision::deny(Reasons::NO_PROVIDER, $this->revision());
        }

        $subject = $subject ?? $this->subject();
        if (!$subject instanceof Subject) {
            return Decision::deny(Reasons::ANONYMOUS, $this->revision());
        }

        $provider = $this->provider();
        if (!$provider instanceof GrantProviderInterface) {
            return Decision::deny(Reasons::NO_PROVIDER, $this->revision());
        }

        $revision = $this->revision();
        $ttl      = $this->cacheTtl();
        $cacheKey = $ttl > 0 ? $this->cacheKey('d', $subject, $resource, $action) : '';

        if ($cacheKey !== '') {
            $cached = $this->cacheGet($cacheKey);

            if (is_array($cached) && (int) ($cached['revision'] ?? -1) === $revision) {
                $decision = new Decision(
                    (bool) ($cached['allowed'] ?? false),
                    (string) ($cached['reason'] ?? Reasons::ERROR),
                    $revision,
                    $cached['expiresAt'] ?? null,
                    (string) ($cached['source'] ?? 'market'),
                );

                $this->audit($subject, $resource, $action, $decision->reason, 'cache');

                return $decision;
            }
        }

        try {
            $decision = $provider->decide($subject, $resource, $action);

            if (!$decision instanceof Decision) {
                $this->reportProviderError(sprintf(
                    'provider [%s] decide() 返回类型非法：%s',
                    $provider->name(),
                    get_debug_type($decision),
                ));

                return Decision::deny(Reasons::ERROR, $revision);
            }

            if ($cacheKey !== '') {
                $this->cacheSet($cacheKey, [
                    'allowed'   => $decision->allowed,
                    'reason'    => $decision->reason,
                    'revision'  => $decision->revision,
                    'expiresAt' => $decision->expiresAt,
                    'source'    => $decision->source,
                ], $ttl);
            }

            $this->audit($subject, $resource, $action, $decision->reason, 'provider');

            return $decision;
        } catch (\Throwable $e) {
            $this->reportProviderError(sprintf(
                'provider [%s] decide() 异常：%s — %s',
                $provider->name(),
                $e::class,
                $e->getMessage(),
            ));

            return Decision::deny(Reasons::ERROR, $revision);
        }
    }

    /**
     * 一次预取全部授权（列表 / 导航）
     */
    public function grants(?Subject $subject = null): GrantSet
    {
        $subject = $subject ?? $this->subject();
        if (!$subject instanceof Subject) {
            return new GrantSet();
        }

        $provider = $this->provider();
        if (!$provider instanceof GrantProviderInterface) {
            return new GrantSet();
        }

        $revision = $this->revision();
        $ttl      = $this->cacheTtl();
        $cacheKey = $ttl > 0 ? $this->cacheKey('g', $subject) : '';

        if ($cacheKey !== '') {
            $cached = $this->cacheGet($cacheKey);

            if (is_array($cached) && (int) ($cached['revision'] ?? -1) === $revision) {
                $items = [];

                foreach ((array) ($cached['items'] ?? []) as $item) {
                    if (!is_array($item)) {
                        continue;
                    }

                    $items[] = new Grant(
                        (string) ($item['resource'] ?? ''),
                        (array) ($item['actions'] ?? [Actions::READ]),
                        $item['expiresAt'] ?? null,
                    );
                }

                return new GrantSet($items, $revision);
            }
        }

        try {
            $grants = $provider->grants($subject);
            $grants = $grants instanceof GrantSet ? $grants : new GrantSet();

            if ($cacheKey !== '') {
                $items = [];

                foreach ($grants->items as $grant) {
                    if (!$grant instanceof Grant) {
                        continue;
                    }

                    $items[] = [
                        'resource'  => $grant->resource,
                        'actions'   => $grant->actions,
                        'expiresAt' => $grant->expiresAt,
                    ];
                }

                $this->cacheSet($cacheKey, ['revision' => $grants->revision, 'items' => $items], $ttl);
            }

            return $grants;
        } catch (\Throwable $e) {
            $this->reportProviderError(sprintf(
                'provider [%s] grants() 异常：%s — %s',
                $provider->name(),
                $e::class,
                $e->getMessage(),
            ));

            return new GrantSet();
        }
    }

    /**
     * 当前授权版本号（provider 未注册时为 0）
     */
    public function revision(): int
    {
        if ($this->revision !== null) {
            return $this->revision;
        }

        $provider = $this->provider();

        try {
            $this->revision = $provider instanceof GrantProviderInterface ? max(0, $provider->revision()) : 0;
        } catch (\Throwable) {
            $this->revision = 0;
        }

        return $this->revision;
    }

    /**
     * 清理请求级状态
     */
    public function resetRequestState(): void
    {
        $this->subjects        = [];
        $this->subjectResolved = [];
        $this->provider        = false;
        $this->revision        = null;
    }

    /**
     * 解析某 realm 的主体（身份提供者缺席 / 解析失败均视为未登录）
     */
    private function resolveSubject(string $realm): ?Subject
    {
        $concrete = ExtPoint::get(ExtPoints::IDENTITY_PROVIDER, $realm);
        if ($concrete === null) {
            return null;
        }

        try {
            $provider = $this->make($concrete);

            if (!$provider instanceof IdentityProviderInterface) {
                $this->reportProviderError(sprintf(
                    'identity.provider [%s] 必须实现 %s，当前: %s',
                    $realm,
                    IdentityProviderInterface::class,
                    get_debug_type($provider),
                ));

                return null;
            }

            $context  = function_exists('request') ? request() : null;
            $subject  = $provider->resolve($context);

            return $subject instanceof Subject ? $subject : null;
        } catch (\Throwable $e) {
            $this->reportProviderError(sprintf(
                'identity.provider [%s] 解析异常：%s — %s',
                $realm,
                $e::class,
                $e->getMessage(),
            ));

            return null;
        }
    }

    /**
     * 解析授权提供者（未注册返回 null，并缓存本次请求的结论）
     */
    private function provider(): ?GrantProviderInterface
    {
        if ($this->provider !== false) {
            return $this->provider;
        }

        $this->provider = null;

        $active = ExtPoint::active(ExtPoints::ENTITLEMENT_PROVIDER);
        if ($active === null || !isset($active['concrete'])) {
            return null;
        }

        try {
            $instance = $this->make($active['concrete']);

            if ($instance instanceof GrantProviderInterface) {
                $this->provider = $instance;
            } else {
                $this->reportProviderError(sprintf(
                    'entitlement.provider 必须实现 %s，当前: %s',
                    GrantProviderInterface::class,
                    get_debug_type($instance),
                ));
            }
        } catch (\Throwable $e) {
            $this->reportProviderError(sprintf(
                'entitlement.provider 实例化失败：%s — %s',
                $e::class,
                $e->getMessage(),
            ));
        }

        return $this->provider;
    }

    /**
     * 类名走容器，闭包直接调用
     */
    private function make(string|callable $concrete): mixed
    {
        if (is_string($concrete)) {
            return function_exists('app') ? app($concrete) : new $concrete();
        }

        return $concrete();
    }

    /**
     * provider 异常日志：按分钟去重 + 采样，避免刷爆日志
     *
     * 注意：本项目日志级别只落 error / info，warning 不落盘，
     * 因此这里用 warning 级别会「写了等于没写」——统一用 info，
     * 由消息前缀 `[entitlement]` 区分。
     */
    private function reportProviderError(string $message): void
    {
        $sample = function_exists('config')
            ? (float) (config('entitlement.log_sample') ?? 1)
            : 1.0;
        if ($sample < 1 && $sample < mt_rand() / mt_getrandmax()) {
            return;
        }

        try {
            $key = 'wise:entitlement:warn:' . date('YmdHi');
            if (class_exists(\think\facade\Cache::class) && \think\facade\Cache::get($key)) {
                return;
            }

            \think\facade\Cache::set($key, 1, 60);
            Log::info('[entitlement] ' . $message);
        } catch (\Throwable) {
        }
    }

    /**
     * 共享缓存时长（秒）；0 = 不缓存
     */
    private function cacheTtl(): int
    {
        if (!function_exists('config')) {
            return 0;
        }

        return max(0, (int) (config('entitlement.cache_ttl') ?? 300));
    }

    /**
     * 缓存键 = 主体 + 全局代际 + 主体代际 + 资源/动作
     *
     * 代际由 `entitlement.changed` 事件推进，因此不需要驱动支持通配删除。
     */
    private function cacheKey(string $prefix, Subject $subject, string $resource = '', string $action = ''): string
    {
        try {
            $global   = (int) Cache::get('ent:gen:__all__', 0);
            $personal = (int) Cache::get('ent:gen:' . $subject->ref(), 0);
        } catch (\Throwable) {
            $global   = 0;
            $personal = 0;
        }

        return sprintf(
            'ent:%s:%s:%d:%d:%s:%s',
            $prefix,
            $subject->ref(),
            $global,
            $personal,
            $resource,
            $action,
        );
    }

    /**
     * @return mixed
     */
    private function cacheGet(string $key): mixed
    {
        try {
            return Cache::get($key);
        } catch (\Throwable) {
            return null;
        }
    }

    private function cacheSet(string $key, array $value, int $ttl): void
    {
        try {
            Cache::set($key, $value, $ttl);
        } catch (\Throwable) {
        }
    }

    /**
     * 判定审计（采样，避免日志爆炸）
     *
     * 记录「谁在何时查了哪个 subject 的哪个 resource」，命中缓存与真实判定都记，
     * `source` 字段可区分。只落 info 级别（本项目 warning 不落盘）。
     */
    private function audit(
        Subject $subject,
        string $resource,
        string $action,
        string $reason,
        string $source
    ): void {
        try {
            $sample = function_exists('config') ? (float) (config('entitlement.audit_sample') ?? 0.1) : 0.0;
            if ($sample <= 0 || $sample < mt_rand() / mt_getrandmax()) {
                return;
            }

            Log::info(sprintf(
                '[entitlement] audit sub=%s res=%s act=%s reason=%s src=%s',
                $subject->ref(),
                $resource,
                $action,
                $reason,
                $source,
            ));
        } catch (\Throwable) {
        }
    }
}
