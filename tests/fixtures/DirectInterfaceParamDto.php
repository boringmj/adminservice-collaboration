<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 嵌套字段直接声明为 DTO 根接口的父对象
 */
final class DirectInterfaceParamDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param RequestDtoInterface $value 值
     */
    public function __construct(
        public RequestDtoInterface $value
    ) {
    }

}
