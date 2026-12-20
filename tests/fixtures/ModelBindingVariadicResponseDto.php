<?php

namespace Tests\Fixtures;

use base\Dto\ResponseDtoInterface;
use base\Dto\ResponseDtoModelInterface;
use base\Dto\ResponseDtoModelTrait;
use base\Dto\ResponseDtoTrait;

/**
 * 可变参数构造函数的响应 DTO 用例
 */
final class ModelBindingVariadicResponseDto implements ResponseDtoInterface,ResponseDtoModelInterface {

    use ResponseDtoTrait;
    use ResponseDtoModelTrait;

    /**
     * 值列表
     * @var array<int,string>
     */
    private array $values;

    /**
     * 构造方法
     *
     * @access public
     * @param int $id 前置必填参数
     * @param string ...$values 值列表
     */
    public function __construct(private int $id,string ...$values) {
        $this->values=$values;
    }

    /**
     * 转为可编码的数组
     *
     * @access public
     * @return array<string,mixed>
     */
    public function toArray(): array {
        return array('id'=>$this->id,'values'=>$this->values);
    }

}
