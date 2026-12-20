<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * self 与标量组成联合类型的请求对象
 */
final class SelfUnionDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param self|string $node 节点
     */
    public function __construct(
        public self|string $node=''
    ) {
    }

}
