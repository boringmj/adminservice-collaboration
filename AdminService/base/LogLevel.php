<?php

namespace base;

/**
 * 日志级别
 *
 * - 配置 `log.level` 与日志写入入口同时接受枚举与字符串
 * - `base\LogInterface` 的具名方法保持原签名
 */
enum LogLevel: string {

    /**
     * 调试级别
     */
    case Debug='debug';

    /**
     * 信息级别
     */
    case Info='info';

    /**
     * 警告级别
     */
    case Warning='warning';

    /**
     * 错误级别
     */
    case Error='error';

}
