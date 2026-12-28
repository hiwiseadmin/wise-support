<?php
declare(strict_types=1);

namespace wise\support\test\Unit;

use PHPUnit\Framework\TestCase;
use think\Config;
use think\Container;
use wise\support\contracts\entitlement\Actions;
use wise\support\contracts\entitlement\Decision;
use wise\support\contracts\entitlement\Grant;
use wise\support\contracts\entitlement\GrantProviderInterface;
use wise\support\contracts\entitlement\GrantSet;
use wise\support\contracts\entitlement\IdentityProviderInterface;
use wise\support\contracts\entitlement\Reasons;
use wise\support\contracts\entitlement\Subject;
use wise\support\entitlement\EntitlementGate;
use wise\support\ExtPoint;
use wise\support\ExtPoints;

/**
 * 授权判定门面契约测试
 *
 * 覆盖 fail-closed 四条铁律、判定顺序、请求级 memo、共享缓存与 revision 比对。
 * 全部使用闭包注册的假实现，不连库、不依赖宿主应用。
 */
class EntitlementGateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        ExtPoint::reset();
        $this->useEntitlementConfig();
        Container::getInstance()->bind('cache', new ArrayCacheStub());
        Container::getInstance()->bind('request', new \think\Request());
    }

    protected function tearDown(): void
    {
        ExtPoint::reset();
        Container::getInstance()->delete('config');
        Container::getInstance()->delete('cache');
        Container::getInstance()->delete('request');

        parent::tearDown();
    }


    public function test_subject_is_null_without_identity_provider(): void
    {
        $gate = new EntitlementGate();

        $this->assertNull($gate->subject());
        $this->assertNull($gate->subject('member'));
    }

    public function test_subject_comes_from_identity_provider_and_is_memoized(): void
    {
        $identity = new FakeIdentityProvider(new Subject('member', 7));

        $this->registerIdentityProvider('member', $identity);

        $gate = new EntitlementGate();

        $this->assertSame(7, $gate->subject()?->id);
        $this->assertSame('member', $gate->subject()?->realm);
        $gate->subject();
        $this->assertSame(1, $identity->calls);
    }


    public function test_decision_without_subject_is_anonymous(): void
    {
        $provider = new FakeGrantProvider();

        $this->registerGrantProvider($provider);

        $decision = (new EntitlementGate())->decision('plugin:wisecms');

        $this->assertFalse($decision->allowed);
        $this->assertSame(Reasons::ANONYMOUS, $decision->reason);
        $this->assertSame('gate', $decision->source);
        $this->assertSame(0, $provider->decideCalls, '主体缺失时不得询问 provider');
    }

    public function test_decision_without_provider_is_no_provider(): void
    {
        $this->registerIdentityProvider('member', new FakeIdentityProvider(new Subject('member', 7)));

        $decision = (new EntitlementGate())->decision('plugin:wisecms');

        $this->assertFalse($decision->allowed);
        $this->assertSame(Reasons::NO_PROVIDER, $decision->reason);
        $this->assertSame('gate', $decision->source);
    }

    public function test_empty_resource_short_circuits_before_provider(): void
    {
        $provider = new FakeGrantProvider();

        $this->registerIdentityProvider('member', new FakeIdentityProvider(new Subject('member', 7)));
        $this->registerGrantProvider($provider);

        $decision = (new EntitlementGate())->decision('   ');

        $this->assertFalse($decision->allowed);
        $this->assertSame(Reasons::NO_PROVIDER, $decision->reason);
        $this->assertSame(0, $provider->decideCalls, '资源为空属于配置缺失，不得伪装成未购买');
    }

    public function test_decision_returns_provider_decision_verbatim(): void
    {
        $provider = new FakeGrantProvider();
        $provider->revisionValue = 12;
        $provider->expiresAt     = '2030-01-01 00:00:00';

        $this->registerGrantProvider($provider);

        $subject  = new Subject('member', 7);
        $decision = (new EntitlementGate())->decision('plugin:wisecms', Actions::READ, $subject);

        $this->assertTrue($decision->allowed);
        $this->assertSame(Reasons::GRANTED, $decision->reason);
        $this->assertSame(12, $decision->revision);
        $this->assertSame('2030-01-01 00:00:00', $decision->expiresAt);
        $this->assertSame(1, $provider->decideCalls);
        $this->assertTrue((new EntitlementGate())->can('plugin:wisecms', Actions::READ, $subject));
    }

    public function test_provider_exception_is_reported_as_error(): void
    {
        $provider = new FakeGrantProvider();
        $provider->onDecide = static function (): Decision {
            throw new \RuntimeException('license backend down');
        };

        $this->registerGrantProvider($provider);

        $decision = (new EntitlementGate())->decision('plugin:wisecms', Actions::READ, new Subject('member', 7));

        $this->assertFalse($decision->allowed);
        $this->assertSame(Reasons::ERROR, $decision->reason);
        $this->assertSame('gate', $decision->source);
    }


    public function test_cache_hit_skips_provider_within_same_revision(): void
    {
        $this->useEntitlementConfig(['cache_ttl' => 300]);

        $provider = new FakeGrantProvider();
        $this->registerGrantProvider($provider);

        $gate    = new EntitlementGate();
        $subject = new Subject('member', 7);

        $first  = $gate->decision('plugin:wisecms', Actions::READ, $subject);
        $second = $gate->decision('plugin:wisecms', Actions::READ, $subject);

        $this->assertTrue($first->allowed);
        $this->assertTrue($second->allowed);
        $this->assertSame(1, $provider->decideCalls, '同 revision 命中缓存时不再询问 provider');
        $this->assertSame(0, $second->revision);
    }

    public function test_revision_change_invalidates_cached_decision(): void
    {
        $this->useEntitlementConfig(['cache_ttl' => 300]);

        $provider = new FakeGrantProvider();
        $this->registerGrantProvider($provider);

        $gate    = new EntitlementGate();
        $subject = new Subject('member', 7);

        $gate->decision('plugin:wisecms', Actions::READ, $subject);
        $this->assertSame(1, $provider->decideCalls);

        $provider->revisionValue = 3;
        $provider->onDecide      = static fn (): Decision => Decision::deny(Reasons::REVOKED, 3, 'market');

        $gate->resetRequestState();

        $decision = $gate->decision('plugin:wisecms', Actions::READ, $subject);

        $this->assertFalse($decision->allowed);
        $this->assertSame(Reasons::REVOKED, $decision->reason);
        $this->assertSame(3, $decision->revision);
        $this->assertSame(2, $provider->decideCalls, 'revision 变化后必须重新询问 provider');
    }

    public function test_grants_prefetch_is_cached_per_request(): void
    {
        $this->useEntitlementConfig(['cache_ttl' => 300]);

        $provider = new FakeGrantProvider();
        $provider->grantSet = new GrantSet([
            new Grant('plugin:wisecms', [Actions::READ]),
            new Grant('plugin:wisedocs', [Actions::READ]),
        ]);

        $this->registerGrantProvider($provider);

        $gate    = new EntitlementGate();
        $subject = new Subject('member', 7);

        $first  = $gate->grants($subject);
        $second = $gate->grants($subject);

        $this->assertSame(['plugin:wisecms', 'plugin:wisedocs'], $first->resources());
        $this->assertSame($first->resources(), $second->resources());
        $this->assertSame(1, $provider->grantCalls);
    }

    public function test_grants_without_subject_returns_empty_without_asking_provider(): void
    {
        $provider = new FakeGrantProvider();
        $this->registerGrantProvider($provider);

        $grants = (new EntitlementGate())->grants();

        $this->assertTrue($grants->isEmpty());
        $this->assertSame(0, $provider->grantCalls);
    }


    public function test_revision_is_memoized_and_reset_reloads(): void
    {
        $provider = new FakeGrantProvider();
        $provider->revisionValue = 5;

        $this->registerGrantProvider($provider);

        $gate = new EntitlementGate();

        $this->assertSame(5, $gate->revision());
        $this->assertSame(5, $gate->revision());
        $this->assertSame(1, $provider->revisionCalls);

        $provider->revisionValue = 6;
        $gate->resetRequestState();

        $this->assertSame(6, $gate->revision());
        $this->assertSame(2, $provider->revisionCalls);
    }

    public function test_reset_request_state_clears_subject_memo(): void
    {
        $identity = new FakeIdentityProvider(new Subject('member', 7));

        $this->registerIdentityProvider('member', $identity);

        $gate = new EntitlementGate();

        $this->assertSame(7, $gate->subject()?->id);
        $identity->subject = new Subject('member', 8);

        $this->assertSame(7, $gate->subject()?->id, '同一请求内主体必须稳定');

        $gate->resetRequestState();

        $this->assertSame(8, $gate->subject()?->id);
        $this->assertSame(2, $identity->calls);
    }

    public function test_revision_is_zero_without_provider(): void
    {
        $this->assertSame(0, (new EntitlementGate())->revision());
    }


    /** @param array<string, mixed> $entitlement */
    private function useEntitlementConfig(array $entitlement = []): void
    {
        $config = new Config();
        $config->set([
            'entitlement' => array_merge([
                'default_realm' => 'member',
                'cache_ttl'     => 0,
                'audit_sample'  => 0,
                'log_sample'    => 0,
            ], $entitlement),
        ]);

        Container::getInstance()->bind('config', $config);
    }

    private function registerIdentityProvider(string $realm, IdentityProviderInterface $provider): void
    {
        ExtPoint::definePoint(
            ExtPoints::IDENTITY_PROVIDER,
            ExtPoint::POLICY_ROUTED,
            IdentityProviderInterface::class,
        );

        ExtPoint::register(ExtPoints::IDENTITY_PROVIDER, $realm, static fn () => $provider);
    }

    private function registerGrantProvider(GrantProviderInterface $provider): void
    {
        ExtPoint::definePoint(
            ExtPoints::ENTITLEMENT_PROVIDER,
            ExtPoint::POLICY_SINGLE,
            GrantProviderInterface::class,
        );

        ExtPoint::register(ExtPoints::ENTITLEMENT_PROVIDER, 'fake', static fn () => $provider);
    }
}

/**
 * 内存缓存替身（Gate 只用到 get / set）
 */
final class ArrayCacheStub
{
    /** @var array<string, mixed> */
    private array $store = [];

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->store[$key] ?? $default;
    }

    public function set(string $key, mixed $value, ?int $ttl = null): bool
    {
        $this->store[$key] = $value;

        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->store[$key]);

        return true;
    }
}

/**
 * 假身份提供者
 */
final class FakeIdentityProvider implements IdentityProviderInterface
{
    public int $calls = 0;

    public function __construct(public Subject $subject)
    {
    }

    public function realm(): string
    {
        return $this->subject->realm;
    }

    public function resolve(mixed $context = null): ?Subject
    {
        $this->calls++;

        return $this->subject;
    }
}

/**
 * 假授权提供者
 */
final class FakeGrantProvider implements GrantProviderInterface
{
    public int $decideCalls = 0;

    public int $grantCalls = 0;

    public int $revisionCalls = 0;

    public int $revisionValue = 0;

    public ?string $expiresAt = null;

    public ?GrantSet $grantSet = null;

    /** @var callable|null */
    public $onDecide = null;

    public function name(): string
    {
        return 'fake';
    }

    public function revision(): int
    {
        $this->revisionCalls++;

        return $this->revisionValue;
    }

    public function decide(Subject $subject, string $resource, string $action = Actions::READ): Decision
    {
        $this->decideCalls++;

        if ($this->onDecide !== null) {
            return ($this->onDecide)($subject, $resource, $action);
        }

        return Decision::allow($this->revisionValue, $this->expiresAt);
    }

    public function grants(Subject $subject): GrantSet
    {
        $this->grantCalls++;

        return $this->grantSet ?? new GrantSet([], $this->revisionValue);
    }
}
