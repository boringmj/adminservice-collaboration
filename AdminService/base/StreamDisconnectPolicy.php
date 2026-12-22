<?php

namespace base;

/**
 * 流式响应断开处理策略
 *
 * - `Response::stream()` 的 `on_disconnect` 选项同时接受枚举与字符串
 * - `stop`: 客户端断开时写入器抛异常, 生成器停止
 * - `continue`: 客户端断开后写入器变为空操作, 生成器继续执行
 */
enum StreamDisconnectPolicy: string {

    /**
     * 客户端断开时停止生成
     */
    case Stop='stop';

    /**
     * 客户端断开后继续执行生成器
     */
    case Continue='continue';

}
