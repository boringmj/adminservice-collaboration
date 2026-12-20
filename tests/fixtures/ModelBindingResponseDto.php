<?php

namespace Tests\Fixtures;

use base\Dto\ResponseDtoInterface;
use base\Dto\ResponseDtoModelInterface;
use base\Dto\ResponseDtoModelTrait;
use base\Dto\ResponseDtoTrait;

/**
 * 模型绑定响应 DTO 用例
 *
 * - 覆盖标量转换、枚举转换、缺键默认值与显式输出投影
 */
final class ModelBindingResponseDto implements ResponseDtoInterface,ResponseDtoModelInterface {

    use ResponseDtoTrait;
    use ResponseDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param int $id 标识
     * @param string $name 名称
     * @param OrderStatus|null $status 状态
     * @param bool $active 是否启用
     * @param array<string> $flags 标记列表
     * @param string $secret 内部字段(由 toArray 显式输出)
     */
    public function __construct(
        private int $id,
        private string $name='',
        private ?OrderStatus $status=null,
        private bool $active=false,
        private array $flags=array(),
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
        return array(
            'id'=>$this->id,
            'name'=>$this->name,
            'status'=>$this->status?->value,
            'active'=>$this->active,
            'flags'=>$this->flags,
            'secret'=>$this->secret
        );
    }

}
