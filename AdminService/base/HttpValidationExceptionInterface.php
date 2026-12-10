<?php

namespace base;

/**
 * 带字段级校验错误的异常
 *
 * - 错误出口在 JSON 正文的 `error.errors` 中输出字段错误
 * - 实现时同时应实现 `HttpStatusExceptionInterface`, 否则按 500 处理
 */
interface HttpValidationExceptionInterface {

    /**
     * 字段错误
     *
     * @access public
     * @return array<string,list<string>> 字段名 => 消息列表
     */
    public function errors(): array;

}
