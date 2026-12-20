<?php

namespace Tests\Fixtures;

use stdClass;
use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoModelInterface;
use base\Dto\RequestDtoModelTrait;

/**
 * 绑定目标不是模型子类的请求 DTO 用例
 */
final class ModelBindingInvalidModelDto implements RequestDtoInterface,RequestDtoModelInterface {

    use RequestDtoModelTrait;

    /**
     * 目标模型类名
     *
     * - 故意返回非模型类, 用于验证绑定目标校验
     *
     * @access protected
     * @return class-string<stdClass>
     */
    protected static function modelClass(): string {
        return stdClass::class;
    }

}
