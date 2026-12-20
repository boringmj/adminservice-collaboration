<?php

namespace Tests\Fixtures;

use base\Attribute\DtoArray;
use base\Dto\RequestDtoInterface;

/**
 * 默认数组元素不是 DTO 实例的请求对象
 */
final class DtoArrayBadDefaultDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param array<int,array<string,string>> $items 元素列表
     */
    public function __construct(
        #[DtoArray(DtoArrayItemDto::class)]
        public array $items=array(array('name'=>'x'))
    ) {
    }

}
