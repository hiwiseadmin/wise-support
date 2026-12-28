<?php
declare(strict_types=1);

namespace wise\support\exception;

use think\facade\Config;
use think\facade\Request;

/**
 * WiseException 默认渲染器
 *
 * 将 WiseException（或任意 Throwable）转换为统一数组结构。
 * - WiseException       → 直接使用 toArray()
 * - 其他 Throwable       → 提取 message/code，生产环境下隐藏详情
 *
 * 由 JsonResponse::exceptionResponse() 直接实例化使用；
 * 需要自定义渲染时覆写宿主侧响应逻辑即可。
 *
 * @package wise\support\exception
 */
class DefaultExceptionRenderer implements ExceptionRendererInterface
{

    /**
     * 将业务错误码映射为 HTTP 状态码
     *
     * 业务错误统一 HTTP 200 + `code != 0`（与 `JsonResponse::error()` 同一套方案）：
     *   · 业务/校验类错误 → **200**（错误信息由响应体的 `code`/`msg` 承载，客户端按 `code` 分支）
     *   · 只有**传输 / 鉴权 / 限流 / 基础设施**故障才用 4xx/5xx，
     *     且这些码在本函数里都是**显式列举**的（401 / 403 / 404 / 405 / 429 / 500 / 503）
     *
     * @param int $code 业务错误码
     * @return int 对应的 HTTP 状态码
     */
    public static function errorCodeToHttpCode(int $code): int
    {
        return match (true) {
            $code === WiseException::CODE_SUCCESS,
            $code === WiseException::CODE_UNKNOWN => 500,

            $code === GeneralErrorCode::BAD_REQUEST->value          => 400,
            $code === GeneralErrorCode::UNAUTHORIZED->value         => 401,
            $code === GeneralErrorCode::FORBIDDEN->value            => 403,
            $code === GeneralErrorCode::NOT_FOUND->value            => 404,
            $code === GeneralErrorCode::METHOD_NOT_ALLOWED->value   => 405,
            $code === GeneralErrorCode::TOO_MANY_REQUESTS->value    => 429,
            $code === GeneralErrorCode::SERVER_ERROR->value         => 500,
            $code === GeneralErrorCode::SERVICE_UNAVAILABLE->value  => 503,

            $code >= 200 && $code < 300                            => 200,

            $code >= 300 && $code < 400                            => 500,

            $code >= 400 && $code < 10000                          => 200,

            $code >= 10000                                         => 200,

            default                                                => 500,
        };
    }

    /**
     * 渲染异常为统一结构数组
     *
     * @return array{code: int, msg: string, data?: array}
     */
    public function render(\Throwable $e): array
    {
        if ($e instanceof WiseException) {
            return $e->toArray();
        }

        return $this->renderGeneric($e);
    }

    /**
     * 是否允许向调用方披露异常内部细节（唯一判定点）
     *
     * 全部披露路径必须调用本方法，且默认拒绝：
     *   - app.debug 为假 → 一律不披露；
     *   - 请求 IP 命中 app.debug_allow_ips → 披露；
     *   - 否则由调用方传入的 $authorized（如子类覆写的 isDebugAuthorized()、
     *     管理员登录态）决定，默认 false。
     *
     * @param bool $authorized 调用方的自定义授权结果（默认拒绝）
     * @return bool 是否允许向调用方披露异常内部细节
     */
    public static function isDebugDisclosureAllowed(bool $authorized = false): bool
    {
        if (!Config::get('app.debug', false)) {
            return false;
        }

        try {
            $ip = Request::ip();
        } catch (\Throwable) {
            return false;
        }

        $allowedIps = Config::get('app.debug_allow_ips', []);
        if (!empty($allowedIps) && in_array($ip, $allowedIps, true)) {
            return true;
        }

        return $authorized;
    }

    /**
     * 渲染非 WiseException 的通用异常
     */
    protected function renderGeneric(\Throwable $e): array
    {
        $debug = self::isDebugDisclosureAllowed();

        $result = [
            'code' => $e->getCode() ?: WiseException::CODE_UNKNOWN,
            'msg'  => $debug
                ? $e->getMessage()
                : '服务器内部错误',
        ];

        if ($debug) {
            $result['data'] = [
                'exception' => get_class($e),
                'file'      => $e->getFile(),
                'line'      => $e->getLine(),
            ];
        }

        return $result;
    }
}
