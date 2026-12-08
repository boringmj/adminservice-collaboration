<?php

namespace AdminService\exception;

use InvalidArgumentException;

/**
 * 429 Too Many Requests
 *
 * @access public
 * @package AdminService\exception
 * @version 1.0.0
 */
final class TooManyRequestsException extends HttpException {

    /**
     * 构造方法
     *
     * @access public
     * @param string $message 消息
     * @param array<string,string|array<string>> $headers 响应头
     * @param int $error_code 错误码
     * @param array<mixed> $data 额外数据
     * @param \Throwable|null $previous 原始异常
     */
    public function __construct(
        string $message='',
        array $headers=array(),
        int $error_code=0,
        array $data=array(),
        ?\Throwable $previous=null
    ) {
        parent::__construct($message,429,$headers,$error_code,$data,$previous);
    }

    /**
     * 创建带 Retry-After 头的异常
     *
     * @access public
     * @param int $seconds 建议重试等待秒数
     * @param string $message 消息
     * @return self
     * @throws InvalidArgumentException 秒数为负
     */
    public static function withRetryAfter(int $seconds,string $message=''): self {
        if($seconds<0)
            throw new InvalidArgumentException('Retry-After must not be negative.');
        return new self($message,array('Retry-After'=>(string)$seconds));
    }

}
