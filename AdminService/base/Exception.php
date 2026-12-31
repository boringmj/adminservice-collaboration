<?php

namespace base;

abstract class Exception extends \Exception {

    /**
     * 额外数据
     * @var array<string,mixed>
     */
    protected array $data;

    /**
     * 构造方法
     *
     * @access public
     * @param string $message
     * @param int $error_code 错误码占位, 框架不再分配错误码
     * @param array<string,mixed> $data
     * @param \Throwable|null $previous 原始异常
     */
    public function __construct(string $message,int $error_code=0,array $data=array(),?\Throwable $previous=null) {
        $this->message=$message;
        $this->data=$data;
        parent::__construct($message,$error_code,$previous);
    }

    /**
     * 获取额外的数据
     * 
     * @access public
     * @return array<string,mixed>
     */
    final public function getData(): array {
        return $this->data;
    }

}