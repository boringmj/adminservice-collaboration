<?php

namespace Tests\Fixtures;

use base\Attribute\MapFrom;
use base\Dto\ResponseDtoInterface;
use base\Dto\ResponseDtoModelInterface;
use base\Dto\ResponseDtoModelTrait;
use base\Dto\ResponseDtoTrait;

/**
 * 使用字段映射注解的响应 DTO 用例
 */
final class ModelBindingMappedResponseDto implements ResponseDtoInterface,ResponseDtoModelInterface {

    use ResponseDtoTrait;
    use ResponseDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param string $displayName 显示名(模型属性 name)
     * @param OrderStatus|null $state 状态(模型属性 status)
     */
    public function __construct(
        #[MapFrom('name')]
        private string $displayName,
        #[MapFrom('status')]
        private ?OrderStatus $state=null
    ) {
    }

    /**
     * 转为可编码的数组
     *
     * @access public
     * @return array<string,mixed>
     */
    public function toArray(): array {
        return array(
            'displayName'=>$this->displayName,
            'state'=>$this->state?->value
        );
    }

}
