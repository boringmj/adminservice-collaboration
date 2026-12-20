<?php

namespace Tests\Fixtures;

use base\Attribute\MapFrom;
use base\Attribute\MapTo;
use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoModelInterface;
use base\Dto\RequestDtoModelTrait;

/**
 * 使用字段映射注解的请求 DTO 用例
 */
final class ModelBindingMappedDto implements RequestDtoInterface,RequestDtoModelInterface {

    use RequestDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param string $displayName 显示名(模型属性 name)
     * @param int $years 年限(模型属性 age)
     * @param int $status 状态
     */
    public function __construct(
        #[MapFrom('user_name')]
        #[MapTo('name')]
        public string $displayName='',
        #[MapTo('age')]
        public int $years=0,
        public int $status=0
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
