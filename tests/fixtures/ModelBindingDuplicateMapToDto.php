<?php

namespace Tests\Fixtures;

use base\Attribute\MapTo;
use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoModelInterface;
use base\Dto\RequestDtoModelTrait;

/**
 * 重复映射模型属性的请求 DTO 用例
 */
final class ModelBindingDuplicateMapToDto implements RequestDtoInterface,RequestDtoModelInterface {

    use RequestDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param string $first 第一个字段
     * @param string $second 第二个字段
     */
    public function __construct(
        #[MapTo('name')]
        public string $first='',
        #[MapTo('name')]
        public string $second=''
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
