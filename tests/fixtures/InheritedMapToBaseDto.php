<?php

namespace Tests\Fixtures;

use base\Attribute\MapTo;
use base\Dto\RequestDtoInterface;

/**
 * 继承构造函数上的 MapTo 请求 DTO 基类
 */
class InheritedMapToBaseDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $displayName 显示名(模型属性 name)
     */
    public function __construct(
        #[MapTo('name')]
        public string $displayName=''
    ) {
    }

}
