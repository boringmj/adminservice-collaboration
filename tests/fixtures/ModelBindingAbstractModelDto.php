<?php

namespace Tests\Fixtures;

use base\RequestDtoInterface;
use base\RequestDtoModelInterface;
use base\RequestDtoModelTrait;

/**
 * 绑定目标为抽象模型的请求 DTO 用例
 */
final class ModelBindingAbstractModelDto implements RequestDtoInterface,RequestDtoModelInterface {

    use RequestDtoModelTrait;

    /**
     * 目标模型类名
     *
     * @access protected
     * @return class-string<AbstractDtoBindingModel>
     */
    protected static function modelClass(): string {
        return AbstractDtoBindingModel::class;
    }

}
