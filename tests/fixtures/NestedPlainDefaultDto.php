<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 默认子对象参数没有对应属性的父对象
 */
final class NestedPlainDefaultDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param NestedPlainChildDto $child 子对象
     */
    public function __construct(
        public NestedPlainChildDto $child=new NestedPlainChildDto('a')
    ) {
    }

}
