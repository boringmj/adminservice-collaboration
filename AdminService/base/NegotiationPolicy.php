<?php

namespace base;

/**
 * 内容协商模式
 *
 * - 配置 `response.default.negotiation` 同时接受枚举与字符串
 * - `strict`: 按 Accept 协商, 不可接受时返回 406
 * - `fallback`: 按 Accept 协商, 不可接受时按第一个声明类型回落
 * - `off`: 不读取 Accept、不返回 406、不自动追加 Vary
 */
enum NegotiationPolicy: string {

    /**
     * 严格协商
     */
    case Strict='strict';

    /**
     * 协商失败回落
     */
    case Fallback='fallback';

    /**
     * 关闭自动协商
     */
    case Off='off';

}
