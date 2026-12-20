<?php

namespace Tests\Fixtures;

use base\Attribute\MapFrom;
use base\Dto\ResponseDtoInterface;
use base\Dto\ResponseDtoModelInterface;
use base\Dto\ResponseDtoModelTrait;
use base\Dto\ResponseDtoTrait;

/**
 * 重复映射响应 DTO 源键的用例
 */
final class ModelBindingDuplicateMapFromResponseDto implements ResponseDtoInterface,ResponseDtoModelInterface {

    use ResponseDtoTrait;
    use ResponseDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param string $displayName 显示名
     * @param string $label 标签
     */
    public function __construct(
        #[MapFrom('name')]
        private string $displayName='',
        #[MapFrom('name')]
        private string $label=''
    ) {
    }

    /**
     * 转为可编码的数组
     *
     * @access public
     * @return array<string,mixed>
     */
    public function toArray(): array {
        return array('displayName'=>$this->displayName,'label'=>$this->label);
    }

}
