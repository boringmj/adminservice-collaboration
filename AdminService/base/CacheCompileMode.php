<?php

namespace base;

/**
 * 编译缓存模式
 *
 * - 配置 `cache.compile.mode` 同时接受枚举与字符串; 环境变量 `CACHE_COMPILE_MODE` 为字符串入口
 * - `auto`: debug 按跳过策略处理, 非 debug 零探测
 * - `always`: 每次按源指纹校验
 * - `off`: 关闭编译缓存
 */
enum CacheCompileMode: string {

    /**
     * 自动模式
     */
    case Auto='auto';

    /**
     * 始终校验
     */
    case Always='always';

    /**
     * 关闭缓存
     */
    case Off='off';

}
