<?php
declare(strict_types=1);

namespace wise\support\auth;

use think\facade\Request;
use wise\support\exception\GeneralErrorCode;
use wise\support\exception\WiseException;
use wise\support\jwt\JwtManager;

/**
 * Token 认证守卫（JWT）
 *
 * 从 HTTP Authorization Header 中解析 Bearer Token，
 * 使用 JWT 引擎解析并获取当前用户。
 *
 * JWT 引擎通过 ExtPoint('jwt.provider') 获取，
 * 用户解析器通过 setUserResolver() 设置。
 *
 * 适用于：API 接口、小程序接口
 *
 * 【安全敏感入口】引擎不可用时本守卫默认 fail-open（降级为访客），以保持既有兼容。
 * 认证 / 授权 / 支付等安全敏感入口【必须显式】调用 failClosedOnEngineUnavailable(true)，
 * 让引擎故障返回 503，而不是静默把请求当成未登录放行到后续逻辑。
 *
 * 使用示例：
 * <pre>
 * $guard = new TokenGuard('api');
 * $guard->setUserResolver(function ($payload) {
 *     return \app\api\model\User::find($payload['sub']);
 * });
 *
 * // 请求头: Authorization: Bearer eyJhbG...
 * $user = $guard->user();
 * </pre>
 *
 * @package wise\support\auth
 */
class TokenGuard implements GuardInterface
{
    /**
     * 守卫名称
     */
    protected string $name;

    /**
     * 用户解析器：接收 JWT payload，返回用户对象
     *
     * @var callable|null
     */
    protected $userResolver = null;

    /**
     * 当前用户缓存
     */
    protected ?object $cachedUser = null;

    /**
     * 是否已经尝试解析
     */
    protected bool $resolvedUser = false;

    /**
     * 已解析的 JWT payload
     */
    protected ?array $parsedPayload = null;

    /**
     * 是否要求在请求上下文中设置用户
     */
    protected bool $autoSetContext = true;

    /**
     * 是否允许从 query（?token=）与 Cookie 提取 Token。
     *
     * 默认关闭：仅信任 Authorization: Bearer 头。URL 参数中的 JWT 会被访问日志 /
     * 代理 / 浏览器历史长期留存，Cookie 通道则由浏览器自动携带，均属额外暴露面。
     * 仅当客户端确无法自定义请求头（如部分小程序）时，才由调用方显式开启。
     */
    protected bool $allowParamToken = false;

    /**
     * 本次解析失败是否源于「引擎不可用」而非「凭据非法」
     *
     * 二者必须区分：凭据非法是确定性结论（可锁存为访客），引擎未注册 /
     * 初始化失败 / 依赖故障只是暂时无法判定，不得锁存，也不应被当成未登录。
     */
    protected bool $engineUnavailable = false;

    /**
     * 引擎不可用时是否拒绝请求（默认否，保持既有「降级为访客」行为）
     *
     * 【安全敏感】默认 false 即 fail-open：引擎故障时按未登录放行，仅为兼容既有行为。
     * 认证 / 授权 / 支付等安全敏感入口【必须显式】调用 failClosedOnEngineUnavailable(true)，
     * 让引擎故障返回 503，而不是静默把请求当成未登录放行到后续逻辑。
     */
    protected bool $failClosedOnEngineUnavailable = false;

    /**
     * @param string $name 守卫名称，如 'admin', 'api'、'member'
     */
    public function __construct(string $name)
    {
        $this->name = $name;
    }

    /**
     * 是否允许从 query / Cookie 通道提取 Token（默认关闭，见属性说明）
     *
     * @return $this
     */
    public function allowParamToken(bool $allow = true): self
    {
        $this->allowParamToken = $allow;
        return $this;
    }

    /**
     * 引擎不可用时拒绝请求（默认否，保持「降级为访客」）
     *
     * @return $this
     */
    public function failClosedOnEngineUnavailable(bool $failClosed = true): self
    {
        $this->failClosedOnEngineUnavailable = $failClosed;
        return $this;
    }

    /**
     * 设置用户解析器
     *
     * @param callable $resolver fn(array $payload): ?object
     * @return $this
     */
    public function setUserResolver(callable $resolver): self
    {
        $this->userResolver = $resolver;
        return $this;
    }

    /**
     * 是否自动设置上下文
     */
    public function autoSetContext(bool $auto = true): self
    {
        $this->autoSetContext = $auto;
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function user(): ?object
    {
        if ($this->resolvedUser) {
            return $this->cachedUser;
        }

        $token = $this->extractToken();
        if ($token === null) {
            return null;
        }

        $payload = $this->parseToken($token);
        if ($payload === null) {
            if ($this->engineUnavailable) {
                if ($this->failClosedOnEngineUnavailable) {
                    throw new WiseException(
                        GeneralErrorCode::SERVICE_UNAVAILABLE->value,
                        '认证服务暂不可用，请稍后重试',
                        503,
                    );
                }
                return null;
            }

            $this->cachedUser = null;
            $this->resolvedUser = true;

            return null;
        }

        $this->parsedPayload = $payload;

        if ($this->userResolver !== null) {
            $user = ($this->userResolver)($payload);
            if ($user instanceof \think\Model) {
                $user = $user->toArray();
                $user = (object) $user;
            }

            if ($user === null) {
                return null;
            }

            $this->cachedUser = $user;
            $this->resolvedUser = true;

            return $this->cachedUser;
        }

        $this->cachedUser = (object) [
            'id'   => $payload['sub'] ?? null,
            'jti'  => $payload['jti'] ?? null,
        ];
        $this->resolvedUser = true;

        return $this->cachedUser;
    }

    /**
     * @inheritDoc
     */
    public function id(): string|int|null
    {
        $user = $this->user();
        if ($user === null) {
            return null;
        }
        return $user->id ?? null;
    }

    /**
     * @inheritDoc
     */
    public function check(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @inheritDoc
     */
    public function guest(): bool
    {
        return !$this->check();
    }

    /**
     * @inheritDoc
     */
    public function setUser(object $user): void
    {
        $this->cachedUser = $user;
        $this->resolvedUser = true;
    }

    /**
     * @inheritDoc
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * 获取已解析的 JWT Payload（供下游使用）
     */
    public function getPayload(): ?array
    {
        if ($this->parsedPayload === null && !$this->resolvedUser) {
            $this->user();
        }

        return $this->parsedPayload;
    }


    /**
     * 从请求中提取 Bearer Token
     *
     * 只走「容器当前请求」一条路径：`Request::instance()` 等价于 `app('request')`
     * （Swoole 沙箱下每请求独立），但不受 request() helper 的返回类型约束，
     * 宿主替换请求包装类时也能工作。
     *
     * 整体包 try/catch：容器 / 请求上下文不可用时按未认证处理，不抛给业务层。
     * 不回退超全局（$_SERVER / $_GET / $_COOKIE）：常驻运行时它们是跨请求共享的，
     * 一旦走到那里就会读到上一个请求的凭证——对认证而言这是最危险的一类脏数据。
     */
    protected function extractToken(): ?string
    {
        if (!class_exists(Request::class)) {
            return null;
        }

        try {
            $request = Request::instance();
            if (!is_object($request) || !method_exists($request, 'header')) {
                return null;
            }

            $header = $request->header('Authorization', '');
            if (str_starts_with($header, 'Bearer ')) {
                return substr($header, 7);
            }

            if ($this->allowParamToken) {
                $queryToken = $request->param('token', '');
                if (!empty($queryToken)) {
                    return $queryToken;
                }

                $cookieToken = $request->cookie('token', '');
                if (!empty($cookieToken)) {
                    return $cookieToken;
                }
            }
        } catch (\Throwable) {
        }

        return null;
    }

    /**
     * 解析 JWT Token
     *
     * 通过 JwtManager 代理统一获取 JWT 引擎（引擎由 wise-jwt 包注册）。
     * TokenGuard 需要宽容处理：引擎不可用时返回 null 而非抛异常。
     *
     * @param string $token
     * @return array|null JWT Payload，解析失败返回 null
     */
    protected function parseToken(string $token): ?array
    {
        $this->engineUnavailable = false;
        $resolved = false;

        try {
            $jwt = new JwtManager();

            if (!$jwt->isReady($this->name)) {
                $this->engineUnavailable = true;
                return null;
            }

            $engine   = $jwt->getEngine($this->name);
            $resolved = true;

            if (method_exists($engine, 'tryParse')) {
                try {
                    return $engine->tryParse($token);
                } catch (\Throwable) {
                    $this->engineUnavailable = true;
                    return null;
                }
            }

            if (method_exists($engine, 'parse')) {
                return $engine->parse($token);
            }

            $this->engineUnavailable = true;
            return null;
        } catch (\Throwable) {
            if (!$resolved) {
                $this->engineUnavailable = true;
            }
            return null;
        }
    }

    /**
     * 重置用户缓存
     *
     * 用户信息变更后调用，下次 user() 将重新解析 JWT Token。
     */
    public function resetUser(): void
    {
        $this->cachedUser = null;
        $this->resolvedUser = false;
        $this->parsedPayload = null;
    }
}
