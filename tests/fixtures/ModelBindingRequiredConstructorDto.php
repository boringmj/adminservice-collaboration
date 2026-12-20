<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoModelInterface;
use base\Dto\RequestDtoModelTrait;

/**
 * 绑定目标构造函数带必填参数的请求 DTO 用例
 */
final class ModelBindingRequiredConstructorDto implements RequestDtoInterface,RequestDtoModelInterface {

    use RequestDtoModelTrait;

    /**
     * 目标模型类名
     *
     * @access protected
     * @return class-string<ModelBindingRequiredConstructorModel>
     */
    protected static function modelClass(): string {
        return ModelBindingRequiredConstructorModel::class;
    }

}
