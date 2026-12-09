<?php

namespace base\Attribute;

/**
 * 资源路由声明的公共实现
 *
 * - `#[Resource]` 与 `#[ApiResource]` 共用路径、动作白名单与排除项的存取
 * - 本 trait 不是注解, 注解标记由使用它的类声明
 */
trait ResourceDeclaration {

    /**
     * 资源根路径
     * @var string
     */
    private string $path;

    /**
     * 仅注册的动作
     * @var array<string>
     */
    private array $only;

    /**
     * 从全量标准动作中排除的动作
     * @var array<string>
     */
    private array $except;

    /**
     * 构造方法
     *
     * @access public
     * @param string $path 资源根路径(如 `/users`)
     * @param array<string> $only 仅注册的动作(白名单)
     * @param array<string> $except 从全量标准动作中排除的动作
     */
    public function __construct(string $path,array $only=array(),array $except=array()) {
        $this->path=$path;
        $this->only=$only;
        $this->except=$except;
    }

    /**
     * 获取资源根路径
     *
     * @access public
     * @return string
     */
    public function getPath(): string {
        return $this->path;
    }

    /**
     * 获取仅注册的动作
     *
     * @access public
     * @return array<string>
     */
    public function getOnly(): array {
        return $this->only;
    }

    /**
     * 获取排除的动作
     *
     * @access public
     * @return array<string>
     */
    public function getExcept(): array {
        return $this->except;
    }

}
