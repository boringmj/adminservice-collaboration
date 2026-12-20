<?php

namespace Tests\Fixtures;

use base\RequestDtoInterface;
use base\RequestDtoModelInterface;
use base\RequestDtoModelTrait;

/**
 * 继承带 MapTo 构造函数的模型绑定请求 DTO
 */
final class InheritedMapToChildDto extends InheritedMapToBaseDto implements RequestDtoInterface,RequestDtoModelInterface {

    use RequestDtoModelTrait;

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
