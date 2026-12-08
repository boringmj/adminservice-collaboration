<?php

namespace AdminService\exception;

use function implode;

/**
 * 405 Method Not Allowed
 *
 * @access public
 * @package AdminService\exception
 * @version 1.0.0
 */
final class MethodNotAllowedException extends HttpException {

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
        parent::__construct($message,405,$headers,$error_code,$data,$previous);
    }

    /**
     * 创建带 Allow 头的异常
     *
     * @access public
     * @param array<int,string> $allowed 允许的请求方法
     * @param string $message 消息
     * @return self
     */
    public static function forAllowed(array $allowed,string $message=''): self {
        return new self($message,array('Allow'=>implode(', ',$allowed)));
    }

}
