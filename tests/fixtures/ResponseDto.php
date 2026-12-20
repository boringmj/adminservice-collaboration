<?php

namespace Tests\Fixtures;

use base\Dto\ResponseDtoInterface;
use base\Dto\ResponseDtoTrait;

/**
 * 响应 DTO 用例对象
 *
 * - `toArray()` 只导出 id 与 name, 用于验证字段选择
 */
final class ResponseDto implements ResponseDtoInterface {

    use ResponseDtoTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param int $id 标识
     * @param string $name 名称
     * @param string $secret 内部字段
     */
    public function __construct(
        private int $id=7,
        private string $name='x',
        private string $secret='hidden'
    ) {
    }

    /**
     * 转为可编码的数组
     *
     * @access public
     * @return array<string,mixed>
     */
    public function toArray(): array {
        return array('id'=>$this->id,'name'=>$this->name);
    }

}
