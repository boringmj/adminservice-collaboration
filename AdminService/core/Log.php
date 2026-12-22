<?php

namespace AdminService;

use AdminService\Config\Repository;
use AdminService\Log\Logger;
use AdminService\Log\Manager;
use base\ConfigInterface;
use base\LogLevel;

use function error_log;

/**
 * 日志门面
 *
 * - 任意层直接调用静态方法; 需要按渠道隔离时用 `channel()`
 * - 日志先进入内存缓冲, 请求结束或达到阈值时统一落盘
 * - 管理器按进程持有, 由 `configure()` 绑定应用配置
 *
 * @access public
 * @package AdminService
 * @version 2.0.0
 */
final class Log {

    /**
     * 进程级管理器
     * @var Manager|null
     */
    private static ?Manager $manager=null;

    /**
     * 显式绑定的配置
     * @var ConfigInterface|null
     */
    private static ?ConfigInterface $config=null;

    /**
     * 绑定配置并放弃旧缓冲
     *
     * - 由应用在引导期调用; 重复绑定会重建管理器
     *
     * @access public
     * @param ConfigInterface $config 配置契约
     * @return void
     */
    public static function configure(ConfigInterface $config): void {
        // 替换管理器前先落盘旧缓冲, 避免引导期日志静默丢失
        if(self::$manager!==null&&self::$manager->pending()) {
            try {
                self::$manager->flush();
            } catch(\Throwable $e) {
                error_log('Log flush failed before reconfigure: '.$e->getMessage());
            }
        }
        self::$config=$config;
        self::$manager=null;
    }

    /**
     * 复位门面状态
     *
     * - 供测试清理进程级缓冲与配置
     *
     * @access public
     * @return void
     */
    public static function reset(): void {
        self::$config=null;
        self::$manager=null;
    }

    /**
     * 取指定渠道的日志句柄
     *
     * @access public
     * @param string|null $channel 渠道名(null = 配置的默认渠道)
     * @return Logger
     */
    public static function channel(?string $channel=null): Logger {
        return new Logger($channel);
    }

    /**
     * 调试级别
     *
     * @access public
     * @param string $message 日志内容
     * @param array<string,mixed> $vars 绑定变量
     * @return void
     */
    public static function debug(string $message,array $vars=array()): void {
        self::writeTo(null,LogLevel::Debug,$message,$vars);
    }

    /**
     * 信息级别
     *
     * @access public
     * @param string $message 日志内容
     * @param array<string,mixed> $vars 绑定变量
     * @return void
     */
    public static function info(string $message,array $vars=array()): void {
        self::writeTo(null,LogLevel::Info,$message,$vars);
    }

    /**
     * 警告级别
     *
     * @access public
     * @param string $message 日志内容
     * @param array<string,mixed> $vars 绑定变量
     * @return void
     */
    public static function warning(string $message,array $vars=array()): void {
        self::writeTo(null,LogLevel::Warning,$message,$vars);
    }

    /**
     * 错误级别
     *
     * @access public
     * @param string $message 日志内容
     * @param array<string,mixed> $vars 绑定变量
     * @return void
     */
    public static function error(string $message,array $vars=array()): void {
        self::writeTo(null,LogLevel::Error,$message,$vars);
    }

    /**
     * 按信息级别写入
     *
     * @access public
     * @param string $message 日志内容
     * @param array<string,mixed> $vars 绑定变量
     * @return void
     */
    public static function write(string $message,array $vars=array()): void {
        self::writeTo(null,LogLevel::Info,$message,$vars);
    }

    /**
     * 按渠道与级别写入
     *
     * @access public
     * @param string|null $channel 渠道名
     * @param LogLevel|string $level 级别(枚举或名称)
     * @param string $message 日志内容
     * @param array<string,mixed> $vars 绑定变量
     * @return void
     */
    public static function writeTo(?string $channel,LogLevel|string $level,string $message,array $vars=array()): void {
        self::manager()->write($channel,$level,$message,$vars);
    }

    /**
     * 落盘全部缓冲
     *
     * - 没有写入过日志时不创建管理器
     *
     * @access public
     * @return void
     */
    public static function flush(): void {
        self::$manager?->flush();
    }

    /**
     * 当前是否有待写入内容
     *
     * @access public
     * @return bool
     */
    public static function pending(): bool {
        return self::$manager!==null&&self::$manager->pending();
    }

    /**
     * 当前管理器
     *
     * @access private
     * @return Manager
     */
    private static function manager(): Manager {
        return self::$manager??=new Manager(self::$config??Config::repository()??new Repository(array()));
    }

}
