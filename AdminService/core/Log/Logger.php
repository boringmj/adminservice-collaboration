<?php

namespace AdminService\Log;

use AdminService\Log;
use base\LogInterface;

/**
 * 渠道日志句柄
 *
 * - 只记录渠道名, 写入与刷盘交给门面持有的管理器
 * - 可由容器按 `base\LogInterface` 注入
 *
 * @access public
 * @package AdminService\Log
 * @version 1.0.0
 */
final class Logger implements LogInterface {

    /**
     * 渠道名(null = 配置的默认渠道)
     * @var string|null
     */
    private ?string $channel;

    /**
     * 构造方法
     *
     * @access public
     * @param string|null $channel 渠道名(null = 配置的默认渠道)
     */
    public function __construct(?string $channel=null) {
        $this->channel=$channel;
    }

    /**
     * 调试级别
     *
     * @access public
     * @param string $message 日志内容
     * @param array<string,mixed> $vars 绑定变量
     * @return void
     */
    public function debug(string $message,array $vars=array()): void {
        Log::writeTo($this->channel,'debug',$message,$vars);
    }

    /**
     * 信息级别
     *
     * @access public
     * @param string $message 日志内容
     * @param array<string,mixed> $vars 绑定变量
     * @return void
     */
    public function info(string $message,array $vars=array()): void {
        Log::writeTo($this->channel,'info',$message,$vars);
    }

    /**
     * 警告级别
     *
     * @access public
     * @param string $message 日志内容
     * @param array<string,mixed> $vars 绑定变量
     * @return void
     */
    public function warning(string $message,array $vars=array()): void {
        Log::writeTo($this->channel,'warning',$message,$vars);
    }

    /**
     * 错误级别
     *
     * @access public
     * @param string $message 日志内容
     * @param array<string,mixed> $vars 绑定变量
     * @return void
     */
    public function error(string $message,array $vars=array()): void {
        Log::writeTo($this->channel,'error',$message,$vars);
    }

    /**
     * 按信息级别写入
     *
     * @access public
     * @param string $message 日志内容
     * @param array<string,mixed> $vars 绑定变量
     * @return void
     */
    public function write(string $message,array $vars=array()): void {
        $this->info($message,$vars);
    }

    /**
     * 落盘当前缓冲区
     *
     * @access public
     * @return void
     */
    public function flush(): void {
        Log::flush();
    }

}
