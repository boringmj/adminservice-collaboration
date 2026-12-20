<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoModelInterface;
use base\Dto\RequestDtoModelTrait;

/**
 * 构造函数由父类声明且类本身未声明属性的请求 DTO 基类
 */
class ModelBindingInheritedConstructorDto implements RequestDtoInterface,RequestDtoModelInterface {

    use RequestDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param string $name 用户名
     */
    public function __construct(string $name='base') {
        $this->name=$name;
    }

    /**
     * 目标模型类名
     *
     * @access protected
     * @return class-string<DtoBindingModel>
     */
    protected static function modelClass(): string {
        return DtoBindingModel::class;
    }

}
