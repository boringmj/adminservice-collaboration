<?php

namespace base\Attribute;

use Attribute;

/**
 * 请求级缓存作用域
 *
 * - 不填写作用域时使用注入点声明类的完整类名
 * - 填写时使用给定值; 前导反斜杠会被归一化
 * - 只能标在请求级缓存的注入参数或属性上
 *
 * @access public
 * @package base\Attribute
 * @version 1.0.0
 */
#[Attribute(Attribute::TARGET_PARAMETER|Attribute::TARGET_PROPERTY)]
final class RequestCacheScope {

    /**
     * 作用域
     * @var string|null
     */
    private ?string $scope;

    /**
     * 构造方法
     *
     * @access public
     * @param string|null $scope 作用域(null = 使用声明类完整类名)
     */
    public function __construct(?string $scope=null) {
        $this->scope=$scope;
    }

    /**
     * 获取作用域
     *
     * @access public
     * @return string|null 作用域(null = 自动解析)
     */
    public function getScope(): ?string {
        return $this->scope;
    }

}
