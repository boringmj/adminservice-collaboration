<?php

namespace Tests\Fixtures;

use base\Dto\ResponseDtoInterface;
use base\Dto\ResponseDtoModelInterface;
use base\Dto\ResponseDtoModelTrait;
use base\Dto\ResponseDtoTrait;

/**
 * 构造函数使用大写 PARENT 类型的响应 DTO 用例
 */
final class ModelBindingUppercaseParentResponseDto extends ModelBindingParentTypeResponseDto implements ResponseDtoInterface,ResponseDtoModelInterface {

    use ResponseDtoTrait;
    use ResponseDtoModelTrait;

    /**
     * 父类实例
     * @var ModelBindingParentTypeResponseDto
     */
    private ModelBindingParentTypeResponseDto $parent;

    /**
     * 构造方法
     *
     * @access public
     * @param PARENT $parent 父类实例
     * @param string $id 标识
     */
    public function __construct(PARENT $parent,private string $id='') {
        $this->parent=$parent;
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
            'parent'=>$this->parent->name
        );
    }

}
