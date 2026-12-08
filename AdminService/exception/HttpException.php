<?php

namespace AdminService\exception;

use AdminService\Exception;
use base\HttpStatusExceptionInterface;
use InvalidArgumentException;

use function is_array;
use function is_scalar;
use function is_string;
use function str_contains;

/**
 * 带 HTTP 状态码的异常
 *
 * - 4xx 由错误出口输出简短正文, 5xx 仍按框架错误页处理
 * - 子类固定状态码; 动态响应头用子类提供的工厂方法
 *
 * @access public
 * @package AdminService\exception
 * @version 1.0.0
 */
class HttpException extends Exception implements HttpStatusExceptionInterface {

    /**
     * 响应头
     * @var array<string,string|array<string>>
     */
    protected array $headers=array();

    /**
     * HTTP 状态码
     * @var int
     */
    protected int $status=500;

    /**
     * 构造方法
     *
     * @access public
     * @param string $message 消息
     * @param int $status HTTP 状态码(400-599)
     * @param array<string,string|array<string>> $headers 响应头
     * @param int $error_code 错误码
     * @param array<mixed> $data 额外数据
     * @param \Throwable|null $previous 原始异常
     * @throws InvalidArgumentException 状态码或响应头非法
     */
    public function __construct(
        string $message='',
        int $status=500,
        array $headers=array(),
        int $error_code=0,
        array $data=array(),
        ?\Throwable $previous=null
    ) {
        if($status<400||$status>599)
            throw new InvalidArgumentException('HTTP exception status must be between 400 and 599.');
        $this->status=$status;
        $this->headers=self::normalizeHeaders($headers);
        parent::__construct($message,$error_code,$data,$previous);
    }

    /**
     * HTTP 状态码
     *
     * @access public
     * @return int
     */
    public function statusCode(): int {
        return $this->status;
    }

    /**
     * 响应头
     *
     * @access public
     * @return array<string,string|array<string>>
     */
    public function headers(): array {
        return $this->headers;
    }

    /**
     * 指定状态码创建异常
     *
     * - 子类已固定状态码, 这里只用于直接构造通用 HTTP 异常
     *
     * @access public
     * @param int $status HTTP 状态码(400-599)
     * @param string $message 消息
     * @param array<string,string|array<string>> $headers 响应头
     * @return self
     */
    public static function withStatus(int $status,string $message='',array $headers=array()): self {
        return new self($message,$status,$headers);
    }

    /**
     * 归一并校验响应头
     *
     * - 名称不能为空或包含 CR/LF / 冒号; 值不能包含 CR/LF
     * - 标量值转成字符串, 数组值逐项校验
     *
     * @access private
     * @param array<string,string|array<string>> $headers 响应头
     * @return array<string,string|array<string>>
     * @throws InvalidArgumentException 响应头非法
     */
    private static function normalizeHeaders(array $headers): array {
        $normalized=array();
        foreach($headers as $name=>$value) {
            if(!is_string($name)||$name===''
                ||str_contains($name,"\r")||str_contains($name,"\n")||str_contains($name,':'))
                throw new InvalidArgumentException('HTTP exception header name is invalid.');
            $values=is_array($value)?$value:array($value);
            $list=array();
            foreach($values as $item) {
                if(!is_scalar($item))
                    throw new InvalidArgumentException('HTTP exception header value must be scalar.');
                $string=(string)$item;
                if(str_contains($string,"\r")||str_contains($string,"\n"))
                    throw new InvalidArgumentException('HTTP exception header value contains CR/LF.');
                $list[]=$string;
            }
            $normalized[$name]=is_array($value)?$list:$list[0];
        }
        return $normalized;
    }

}
