<?php

namespace AdminService;

use base\RequestCacheInterface;

use function array_key_exists;

/**
 * 请求级内存缓存
 *
 * - 只保存当前请求内的数据, 不写盘、不序列化
 * - 由请求容器按请求创建; 请求结束由 `Application::endRequest()` 清空
 * - 对象按引用返回, 数组按 PHP 写时复制语义返回
 *
 * @access public
 * @package AdminService
 * @version 1.0.0
 */
final class RequestCache implements RequestCacheInterface {

    /**
     * 缓存数据
     * @var array<string,mixed>
     */
    private array $values=array();

    /**
     * 读取缓存
     *
     * @access public
     * @param string $key 缓存键
     * @param mixed $default 默认值
     * @return mixed
     * @throws Exception 键为空
     */
    public function get(string $key,mixed $default=null): mixed {
        $this->assertKey($key);
        return array_key_exists($key,$this->values)?$this->values[$key]:$default;
    }

    /**
     * 写入缓存
     *
     * @access public
     * @param string $key 缓存键
     * @param mixed $value 缓存值
     * @return void
     * @throws Exception 键为空
     */
    public function set(string $key,mixed $value): void {
        $this->assertKey($key);
        $this->values[$key]=$value;
    }

    /**
     * 判断缓存是否存在
     *
     * @access public
     * @param string $key 缓存键
     * @return bool
     * @throws Exception 键为空
     */
    public function has(string $key): bool {
        $this->assertKey($key);
        return array_key_exists($key,$this->values);
    }

    /**
     * 删除缓存
     *
     * @access public
     * @param string $key 缓存键
     * @return void
     * @throws Exception 键为空
     */
    public function delete(string $key): void {
        $this->assertKey($key);
        unset($this->values[$key]);
    }

    /**
     * 读取并删除缓存
     *
     * @access public
     * @param string $key 缓存键
     * @param mixed $default 默认值
     * @return mixed
     * @throws Exception 键为空
     */
    public function pull(string $key,mixed $default=null): mixed {
        $this->assertKey($key);
        if(!array_key_exists($key,$this->values))
            return $default;
        $value=$this->values[$key];
        unset($this->values[$key]);
        return $value;
    }

    /**
     * 命中则返回缓存; 未命中时执行回调并写入
     *
     * - 回调抛出异常时不写入缓存
     *
     * @access public
     * @param string $key 缓存键
     * @param callable():mixed $callback 回源回调
     * @return mixed
     * @throws Exception 键为空
     */
    public function remember(string $key,callable $callback): mixed {
        $this->assertKey($key);
        if(array_key_exists($key,$this->values))
            return $this->values[$key];
        $value=$callback();
        $this->values[$key]=$value;
        return $value;
    }

    /**
     * 清空当前请求的全部缓存
     *
     * @access public
     * @return void
     */
    public function clear(): void {
        $this->values=array();
    }

    /**
     * 校验缓存键
     *
     * @access private
     * @param string $key 缓存键
     * @return void
     * @throws Exception 键为空
     */
    private function assertKey(string $key): void {
        if($key==='')
            throw new Exception('Request cache key must not be empty.');
    }

}
