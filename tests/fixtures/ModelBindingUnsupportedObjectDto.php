<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoModelInterface;
use base\Dto\RequestDtoModelTrait;

/**
 * 包含不自动转换对象的请求 DTO 用例
 */
final class ModelBindingUnsupportedObjectDto implements RequestDtoInterface,RequestDtoModelInterface {

    use RequestDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param object $value 任意对象
     */
    public function __construct(
        public object $value
    ) {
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
