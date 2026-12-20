<?php

namespace Tests\Fixtures;

/**
 * 子类声明构造函数参数同名属性的请求 DTO 用例
 */
final class ChildModelBindingPropertyDto extends ModelBindingInheritedConstructorDto {

    /**
     * 用户名
     * @var string
     */
    public string $name='';

}
