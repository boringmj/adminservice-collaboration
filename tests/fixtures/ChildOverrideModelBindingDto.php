<?php

namespace Tests\Fixtures;

/**
 * 子类重声明构造函数并复用父类私有属性的请求 DTO 用例
 */
final class ChildOverrideModelBindingDto extends BaseModelBindingDto {

    /**
     * 构造方法
     *
     * @access public
     * @param string $name 用户名
     */
    public function __construct(string $name='base') {
        parent::__construct($name);
    }

}
