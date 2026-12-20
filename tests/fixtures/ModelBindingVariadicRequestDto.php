<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoModelInterface;
use base\Dto\RequestDtoModelTrait;

/**
 * 可变参数构造函数的请求 DTO 用例
 */
final class ModelBindingVariadicRequestDto implements RequestDtoInterface,RequestDtoModelInterface {

    use RequestDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param string ...$values 值列表
     */
    public function __construct(string ...$values) {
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
