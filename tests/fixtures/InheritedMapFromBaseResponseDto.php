<?php

namespace Tests\Fixtures;

use base\Attribute\MapFrom;
use base\Dto\ResponseDtoInterface;
use base\Dto\ResponseDtoTrait;

/**
 * 继承构造函数上的 MapFrom 响应 DTO 基类
 */
class InheritedMapFromBaseResponseDto implements ResponseDtoInterface {

    use ResponseDtoTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param string $displayName 显示名(模型属性 name)
     */
    public function __construct(
        #[MapFrom('name')]
        private string $displayName=''
    ) {
    }

    /**
     * 转为可编码的数组
     *
     * @access public
     * @return array<string,mixed>
     */
    public function toArray(): array {
        return array('displayName'=>$this->displayName);
    }

}
