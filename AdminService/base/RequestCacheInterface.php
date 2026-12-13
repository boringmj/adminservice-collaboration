<?php

namespace base;

/**
 * 请求级缓存契约
 *
 * - 数据只存在于当前请求的内存中, 请求结束清空
 * - 不序列化, 不做过期时间、版本指纹与分池; 对象按引用返回
 * - 适合同一请求内重复耗时操作的记忆化
 *
 * @access public
 * @package base
 * @version 1.0.0
 */
interface RequestCacheInterface {

    /**
     * 读取缓存
     *
     * - 键不存在时返回默认值; 显式缓存 `null` 时返回 `null`
     *
     * @access public
     * @param string $key 缓存键
     * @param mixed $default 默认值
     * @return mixed
     */
    public function get(string $key,mixed $default=null): mixed;

    /**
     * 写入缓存
     *
     * @access public
     * @param string $key 缓存键
     * @param mixed $value 缓存值
     * @return void
     */
    public function set(string $key,mixed $value): void;

    /**
     * 判断缓存是否存在
     *
     * - 缓存 `null` 也视为存在
     *
     * @access public
     * @param string $key 缓存键
     * @return bool
     */
    public function has(string $key): bool;

    /**
     * 删除缓存
     *
     * @access public
     * @param string $key 缓存键
     * @return void
     */
    public function delete(string $key): void;

    /**
     * 读取并删除缓存
     *
     * @access public
     * @param string $key 缓存键
     * @param mixed $default 默认值
     * @return mixed
     */
    public function pull(string $key,mixed $default=null): mixed;

    /**
     * 命中则返回缓存; 未命中时执行回调并写入
     *
     * - 回调抛出异常时不写入缓存
     *
     * @access public
     * @param string $key 缓存键
     * @param callable():mixed $callback 回源回调
     * @return mixed
     */
    public function remember(string $key,callable $callback): mixed;

    /**
     * 派生一个作用域视图
     *
     * - 视图共享当前缓存的存储, 键统一加前缀
     * - 作用域不能为空, 不能包含控制字符与 `:`
     *
     * @access public
     * @param string $scope 作用域
     * @return static
     */
    public function scope(string $scope): static;

    /**
     * 清空当前请求的全部缓存
     *
     * @access public
     * @return void
     */
    public function clear(): void;

}
