<?php

namespace AdminService;

use base\RequestCacheInterface;

use function array_key_exists;
use function array_keys;
use function ltrim;
use function preg_match;
use function str_starts_with;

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
     * 作用域与键的内部分隔符
     *
     * - 不出现在用户键中; 避免与 `user:1` 这类常见键名冲突
     */
    private const SEPARATOR="\x1F";

    /**
     * 缓存数据
     * @var array<string,mixed>
     */
    private array $values=array();

    /**
     * 键前缀
     * @var string
     */
    private string $prefix='';

    /**
     * 读取缓存
     *
     * @access public
     * @param string $key 缓存键
     * @param mixed $default 默认值
     * @return mixed
     * @throws Exception 键为空或包含控制字符
     */
    public function get(string $key,mixed $default=null): mixed {
        $key=$this->key($key);
        return array_key_exists($key,$this->values)?$this->values[$key]:$default;
    }

    /**
     * 写入缓存
     *
     * @access public
     * @param string $key 缓存键
     * @param mixed $value 缓存值
     * @return void
     * @throws Exception 键为空或包含控制字符
     */
    public function set(string $key,mixed $value): void {
        $this->values[$this->key($key)]=$value;
    }

    /**
     * 判断缓存是否存在
     *
     * @access public
     * @param string $key 缓存键
     * @return bool
     * @throws Exception 键为空或包含控制字符
     */
    public function has(string $key): bool {
        return array_key_exists($this->key($key),$this->values);
    }

    /**
     * 删除缓存
     *
     * @access public
     * @param string $key 缓存键
     * @return void
     * @throws Exception 键为空或包含控制字符
     */
    public function delete(string $key): void {
        unset($this->values[$this->key($key)]);
    }

    /**
     * 读取并删除缓存
     *
     * @access public
     * @param string $key 缓存键
     * @param mixed $default 默认值
     * @return mixed
     * @throws Exception 键为空或包含控制字符
     */
    public function pull(string $key,mixed $default=null): mixed {
        $key=$this->key($key);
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
     * @throws Exception 键为空或包含控制字符
     */
    public function remember(string $key,callable $callback): mixed {
        $key=$this->key($key);
        if(array_key_exists($key,$this->values))
            return $this->values[$key];
        $value=$callback();
        $this->values[$key]=$value;
        return $value;
    }

    /**
     * 派生一个作用域视图
     *
     * - 共享当前缓存的存储, 键统一加前缀
     * - 作用域不能为空, 不能包含控制字符与 `:`
     *
     * @access public
     * @param string $scope 作用域
     * @return static
     * @throws Exception 作用域非法
     */
    public function scope(string $scope): static {
        $scope=ltrim($scope,'\\');
        $this->assertScope($scope);
        $view=new static();
        $view->values=&$this->values;
        $view->prefix=$this->prefix.$scope.self::SEPARATOR;
        return $view;
    }

    /**
     * 清空当前作用域
     *
     * - 根作用域清空全部; 子作用域只清自己的键前缀
     *
     * @access public
     * @return void
     */
    public function clear(): void {
        if($this->prefix==='') {
            $this->values=array();
            return;
        }
        foreach(array_keys($this->values) as $key)
            if(str_starts_with($key,$this->prefix))
                unset($this->values[$key]);
    }

    /**
     * 拼接当前作用域前缀并校验键
     *
     * @access private
     * @param string $key 缓存键
     * @return string 实际存储键
     * @throws Exception 键为空或包含控制字符
     */
    private function key(string $key): string {
        $this->assertKey($key);
        return $this->prefix.$key;
    }

    /**
     * 校验缓存键
     *
     * @access private
     * @param string $key 缓存键
     * @return void
     * @throws Exception 键为空或包含控制字符或包含控制字符
     */
    private function assertKey(string $key): void {
        if($key===''||preg_match('/[\x00-\x1F\x7F]/',$key)===1)
            throw new Exception('Request cache key is invalid.');
    }

    /**
     * 校验作用域
     *
     * @access private
     * @param string $scope 作用域
     * @return void
     * @throws Exception 作用域为空或包含控制字符 / `:`
     */
    private function assertScope(string $scope): void {
        if($scope===''||preg_match('/[\x00-\x20\x7F:]/',$scope)===1)
            throw new Exception('Request cache scope is invalid.');
    }

}
