<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 含整数边界枚举字段的 DTO
 */
final class BoundaryEnumDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param BoundaryStatus $status 状态
     */
    public function __construct(
        public BoundaryStatus $status=BoundaryStatus::Max
    ) {
    }

}
