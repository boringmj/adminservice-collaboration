<?php

namespace base;

/**
 * 日志写入契约
 *
 * - 按级别写入当前渠道, `write()` 等价于 `info()`
 * - `flush()` 把缓冲区落到磁盘; 同一渠道的多条日志合并为一次追加
 * - 契约层不依赖实现层
 *
 * @access public
 * @package base
 * @version 1.0.0
 */
interface LogInterface {

    /**
     * 调试级别
     *
     * @access public
     * @param string $message 日志内容(支持 `{变量名}` 绑定)
     * @param array<string,mixed> $vars 绑定变量
     * @return void
     */
    public function debug(string $message,array $vars=array()): void;

    /**
     * 信息级别
     *
     * @access public
     * @param string $message 日志内容
     * @param array<string,mixed> $vars 绑定变量
     * @return void
     */
    public function info(string $message,array $vars=array()): void;

    /**
     * 警告级别
     *
     * @access public
     * @param string $message 日志内容
     * @param array<string,mixed> $vars 绑定变量
     * @return void
     */
    public function warning(string $message,array $vars=array()): void;

    /**
     * 错误级别
     *
     * @access public
     * @param string $message 日志内容
     * @param array<string,mixed> $vars 绑定变量
     * @return void
     */
    public function error(string $message,array $vars=array()): void;

    /**
     * 按信息级别写入
     *
     * @access public
     * @param string $message 日志内容
     * @param array<string,mixed> $vars 绑定变量
     * @return void
     */
    public function write(string $message,array $vars=array()): void;

    /**
     * 落盘当前缓冲区
     *
     * @access public
     * @return void
     */
    public function flush(): void;

}
