<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 含路由占位符字段的 DTO
 */
final class RouteIdDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param int $id 资源标识(属性区优先)
     * @param string $keyword 关键字
     */
    public function __construct(
        public int $id=0,
        public string $keyword=''
    ) {
    }

}
