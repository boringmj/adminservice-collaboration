<?php

namespace Tests\Fixtures;

use base\Dto\ResponseDtoInterface;
use base\Dto\ResponseDtoTrait;

/**
 * 含嵌套 DTO 的响应对象
 */
final class ResponseNestedDto implements ResponseDtoInterface {

    use ResponseDtoTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param ResponseDto $user 用户
     * @param array<mixed> $items 附加项
     */
    public function __construct(
        private ResponseDto $user,
        private array $items=array()
    ) {
    }

    /**
     * 转为可编码的数组
     *
     * @access public
     * @return array<string,mixed>
     */
    public function toArray(): array {
        return array('user'=>$this->user,'items'=>$this->items);
    }

}
