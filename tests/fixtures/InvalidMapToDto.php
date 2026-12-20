<?php

namespace Tests\Fixtures;

use base\Attribute\MapTo;
use base\RequestDtoInterface;
use base\RequestDtoModelInterface;
use base\RequestDtoModelTrait;

/**
 * MapTo 字段名无效的请求 DTO 用例
 */
final class InvalidMapToDto implements RequestDtoInterface,RequestDtoModelInterface {

    use RequestDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param string $name 用户名
     */
    public function __construct(
        #[MapTo('')]
        public string $name=''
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
