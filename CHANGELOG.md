# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [1.0.9] - 2026-12-28

### 新增
- 新增应用级中间件扩展点 `app.middleware.{app}`：`ExtPoints::APP_MIDDLEWARE_PREFIX`（`app.middleware`）并纳入 `ExtPoint::DYNAMIC_PREFIXES` 放行动态注册；新增 `wise\support\middleware\AppMiddleware::get(string $app)` 汇总该应用点下的活跃中间件（类名或 `[类名, 参数]`，类不存在时跳过），供 `app/{app}/middleware.php` 与框架自身中间件合并；插件停用后不再注册，中间件自然下线。

## [1.0.8] - 2026-12-26

### 安全修复
- `HttpClient` 修复下载目录模式的文件名穿越（净化 + realpath 二次校验）、启用协议白名单校验（入口 scheme + cURL `CURLOPT_PROTOCOLS`）、新增可选 SSRF 防护（`ssrf_protection`，拒绝内网/回环/云元数据）、响应体大小上限（`max_body_size` + 64MB 内存保护），HTTP 异常不再回显响应体或带 token 的 URL。
- `ArchiveTool` 增加 PHAR/TAR 解压路径校验（Zip Slip）；`CommandTool` 新增参数化 `executeArgs()`、协程守卫与命令白名单。
- `ContextualLogger` 对 context 中的敏感键（password/token/api_key/secret 等）递归掩码，与 `JsonResponse` 口径一致。

### 新增
- `HttpClient` 新增 `resolve` 选项（`CURLOPT_RESOLVE`），用于固定 DNS 解析结果，配合 Webhook 等场景的 SSRF / DNS rebinding 防护。
- `Once::memoize(callable $callback, ?string $key = null)` 支持显式缓存键：不传键时按闭包实例身份生成键，传键时按显式键缓存；配套 `once()` 辅助函数透传该参数。

### 修复
- `RateLimiter::hit()` 修复窗口 TTL 不生效：仅在缓存驱动支持 `expire()` 时走原子自增并设置窗口 TTL，其余驱动退回带 TTL 的 set 分支，避免限流计数键永不过期导致永久拦截；新增 `decrement()` 供业务回滚失败/被拒计数。
- `SupportServiceProvider::boot()` 增加幂等标志，避免重复注册事件监听。

## [1.0.7] - 2026-12-11

### 授权缓存与事件
- `EntitlementGate` 增加共享缓存：`Decision` / `GrantSet` 按主体 + 代际 + 资源缓存，命中时仍比对 provider 的 `revision`；缓存键包含 `ent:gen:*` 代际，`entitlement.changed` 事件只推进代际，不依赖缓存驱动的通配删除。
- 新增 `entitlement.cache_ttl`（默认 300）/ `entitlement.audit_sample`（默认 0.1）行为配置；判定审计按采样记录「谁在何时查了哪个 subject 的哪个 resource」。
- 新增 `EntitlementEvents::CHANGED` 事件常量，并在 `SupportServiceProvider::boot()` 注册缓存失效监听器。

### 测试与文档
- 新增 `tests/Unit/EntitlementGateTest.php`（14 例）：覆盖 fail-closed 判定顺序（空资源 / 无主体 / 无 provider / provider 异常）、显式主体、共享缓存命中与 `revision` 失效、`grants()` 预取缓存、`revision()` / `resetRequestState()` 的请求级 memo。
- README「授权能力协议」补充第三方实现模板（`GrantProviderInterface` + `boot()` 注册时序 + `IdentityProviderInterface` 提示）。

### Fixed
- `AuthManager` 实现 `RequestStateResetterInterface` 并注册到 `RequestStateRegistry`（priority 105）：队列 / 常驻 task worker 没有 request_id 世代，现在由每个 job / 请求边界显式清 Guard 缓存，避免上一个任务的 principal 串到下一个任务。
- `SessionGuard` / `TokenGuard` 不再锁存「无法判定」：无凭据、引擎不可用、用户解析器返回 null 时同一请求内可重试；凭据非法（确定性结论）仍锁存为访客，避免重复验签。
- `SessionGuard` 读取会话的两条通道都包 `try/catch`：Session 容器未就绪 / 驱动异常时降级为未登录，不再把存储故障升级成 500。
- `TokenGuard::extractToken()` 收敛为「容器当前请求」单一路径并加异常保护，删除不可达的 `request()` 回退分支与误导注释。

### Added
- 新增授权能力协议契约 `contracts/entitlement/`（8 个类型：`IdentityProviderInterface` / `GrantProviderInterface` / `Subject` / `Decision` / `Grant` / `GrantSet` / `Actions` / `Reasons`）与 `entitlement/EntitlementGate.php`：消费方只依赖本包契约，身份问 IdP、授权问 Grant Provider。
- 新增扩展点 `ExtPoints::IDENTITY_PROVIDER`（POLICY_ROUTED）与 `ENTITLEMENT_PROVIDER`（POLICY_SINGLE）；后者已列入 `ExtPoint::SECURITY_RELEVANT_POINTS`，未获宿主授权时不可切换活跃实现。
- `EntitlementGate` 实现 `RequestStateResetterInterface` 并注册到 `RequestStateRegistry`：主体 / provider / revision 按请求 memo，避免常驻运行时串身份。provider 缺席或异常一律 fail-closed（`no_provider` / `error`），不抛异常。

## [1.0.6] - 2026-12-01

### Added
- 新增运行期文件助手 `RuntimeFile`：把「建目录 → 写入 → 修正模式 → 校验结果」收敛到一处，目录 `0775`、文件 `0664`（Windows 自动跳过模式修正），写入后校验字节数（磁盘写满导致的半截 JSON 同样判为失败），失败原因经 `lastError()` 暴露实际属主、模式、当前用户与可直接执行的修复命令；提供 `write()` / `append()` / `ensureDir()` / `diagnose()`，`diagnose()` 在 Windows 上不臆造 `chown` 建议。
- 新增 CLI 运行期权限守卫 `RuntimePermissionGuard`：`boot()` 时检查「以 root 运行但 `runtime/` 属于其他用户」与「`runtime/` 下已有当前用户不可写的条目」，命中即向 STDERR 输出提示与 `chown -R` 命令，只提示不阻断（`--json` 命令的 stdout 不受影响）；`WISE_CLI_ALLOW_ROOT=1` 承认 root 运行，`WISE_CLI_NO_PERMISSION_TIP=1` 完全关闭；`strandedWebUser()` 供命令侧判断「自己是否正在制造 root 文件」。

### Fixed
- 文件锁目录改为 `0775`：Web 进程与 cron/CLI 通常不同身份，只给属主写会让另一侧打不开锁文件。
- 锁文件打不开时不再静默 `return false`，改为同进程每个锁文件提示一次（框架日志，容器不可用时退回 `error_log`），文案带 `[wise][lock]` 前缀与属主诊断 —— 避免「加不上锁」被当成「锁被占用」，让本该互斥的操作在无保护状态下继续。

## [1.0.5] - 2026-11-25

### Changed
- 异常详情默认不再回显；需白名单或显式授权才输出调试信息，熔断响应使用固定文案。
- 限流在 Redis 不可用且无降级器时改为拒绝；分布式锁 `isAcquired()` 统一表示「该 key 被占用」。
- 安全相关扩展点的切换需宿主授权，未绑定授权器时默认拒绝；常驻运行时请求上下文按世代隔离。
- JWT 引擎支持按守卫隔离；引擎不可用时不再被锁存为未登录。
- 菜单契约 `MenuItemProvider::parent()` 改为 `containers()`，支持多容器挂靠；相关模型需自行实现原 trait 钩子后调用对应同步方法。

### Fixed
- 修复 WebSocket 鉴权绕过、异步作业执行任意类、锁文件删除导致互斥失效、限流计数不过期等问题。
- 修复并发安装可能破坏 `.env`、私钥权限可能过宽，以及 JWT/上下文跨请求串号问题。

### Added
- `WiseException` 新增仅写日志的诊断上下文通道，避免敏感信息进入响应。

## [1.0.2] - 2024-01-01

- Initial release

[1.0.2]: https://github.com/hiwiseadmin/wise-support/releases/tag/v1.0.2

[1.0.5]: https://github.com/hiwiseadmin/wise-support/releases/tag/v1.0.5

[1.0.6]: https://github.com/hiwiseadmin/wise-support/releases/tag/v1.0.6

[1.0.7]: https://github.com/hiwiseadmin/wise-support/releases/tag/v1.0.7

[1.0.8]: https://github.com/hiwiseadmin/wise-support/releases/tag/v1.0.8

[Unreleased]: https://github.com/hiwiseadmin/wise-support/compare/v1.0.9...HEAD
[1.0.9]: https://github.com/hiwiseadmin/wise-support/releases/tag/v1.0.9
