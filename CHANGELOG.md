# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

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

[Unreleased]: https://github.com/hiwiseadmin/wise-support/compare/v1.0.6...HEAD
[1.0.6]: https://github.com/hiwiseadmin/wise-support/releases/tag/v1.0.6
