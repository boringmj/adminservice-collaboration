<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 基础查询过滤 DTO
 */
final class QueryFilterDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param int $page 页码
     * @param int $size 每页数量
     * @param string $keyword 关键字
     * @param string|null $email 邮箱(可选)
     */
    public function __construct(
        public int $page=1,
        public int $size=10,
        public string $keyword='',
        public ?string $email=null
    ) {
    }

}
