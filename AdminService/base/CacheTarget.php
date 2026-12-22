<?php

namespace base;

/**
 * 编译缓存目标
 *
 * - 命令行与清理入口同时接受枚举与原有字符串; `route` 为 `routes` 的兼容别名
 * - 命令行入口把 `all` 与空值解析为全部目标
 */
enum CacheTarget: string {

    /**
     * 环境快照
     */
    case Env='env';

    /**
     * 配置编译缓存
     */
    case Config='config';

    /**
     * 路由编译缓存
     */
    case Routes='routes';

    /**
     * 容器编译缓存
     */
    case Container='container';

    /**
     * 视图编译缓存
     */
    case View='view';

    /**
     * 按名称解析目标
     *
     * - 大小写敏感; `route` 按 `routes` 处理
     *
     * @access public
     * @param string $name 目标名
     * @return self|null 未知名称返回 null
     */
    public static function tryFromName(string $name): ?self {
        if($name==='route')
            return self::Routes;
        return self::tryFrom($name);
    }

}
