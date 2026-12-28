<?php
declare(strict_types=1);

namespace wise\support\middleware;

use wise\support\ExtPoint;
use wise\support\ExtPoints;

/**
 * 应用级中间件消费器 —— 读取 app.middleware.{app} 扩展点
 *
 * 与 wise\support\router\RouteRegistrar 同性质：都是「消费 ExtPoint」的业务 helper，
 * 不放进 ExtPoint / ExtPoints（那两者只做注册表与常量）。
 *
 * 由 app/{app}/middleware.php 调用：汇总该应用点下所有活跃实现的中间件类名
 * （或 [类名, 参数]），与框架自身的应用级中间件合并后交给 think-multi-app。
 */
final class AppMiddleware
{
    /**
     * 汇总某应用的扩展中间件（仅活跃、类存在才返回）
     *
     * @return array<int, string|array>
     */
    public static function get(string $app): array
    {
        $list = [];

        foreach (ExtPoint::all(ExtPoints::APP_MIDDLEWARE_PREFIX . '.' . $app) as $item) {
            if (!($item['active'] ?? true)) {
                continue;
            }

            $concrete = $item['concrete'] ?? null;
            $resolved = is_callable($concrete) ? $concrete() : $concrete;

            if (is_string($resolved) && class_exists($resolved)) {
                $list[] = $resolved;
            } elseif (is_array($resolved) && $resolved !== []) {
                $list[] = $resolved;
            }
        }

        return $list;
    }
}
