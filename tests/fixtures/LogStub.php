<?php

namespace Tests\Fixtures;

use base\LogInterface;

/**
 * 日志契约的空实现
 *
 * - 供夹具按需覆盖单个级别方法
 *
 * @access public
 * @package Tests\Fixtures
 * @version 1.0.0
 */
class LogStub implements LogInterface {

    /**
     * 调试级别
     *
     * @access public
     * @param string $message 日志内容
     * @param array<string,mixed> $vars 绑定变量
     * @return void
     */
    public function debug(string $message,array $vars=array()): void {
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
    }

    /**
     * 落盘
     *
     * @access public
     * @return void
     */
    public function flush(): void {
    }

}
