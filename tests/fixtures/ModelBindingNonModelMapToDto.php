<?php

namespace Tests\Fixtures;

use base\Attribute\MapTo;
use base\Dto\RequestDtoInterface;

/**
 * 未实现模型绑定契约但使用 MapTo 的请求 DTO 用例
 */
final class ModelBindingNonModelMapToDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $name 用户名
     */
    public function __construct(
        #[MapTo('name')]
        public string $name=''
    ) {
    }

}
