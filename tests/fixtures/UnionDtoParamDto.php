<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 嵌套 DTO 与其他类型组成联合类型的请求对象
 */
final class UnionDtoParamDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param NestedUserDto|string $value 值
     */
    public function __construct(
        public NestedUserDto|string $value=''
    ) {
    }

}
