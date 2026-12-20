<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoModelInterface;
use base\Dto\RequestDtoModelTrait;

/**
 * 自定义映射的请求 DTO 用例
 *
 * - 覆盖 `toModelData()` 改名并排除嵌套对象
 */
final class ModelBindingCustomDto implements RequestDtoInterface,RequestDtoModelInterface {

    use RequestDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param string $userName 用户名
     * @param NestedUserDto|null $nested 嵌套 DTO
     */
    public function __construct(
        public string $userName='',
        public ?NestedUserDto $nested=null
    ) {
    }

    /**
     * 取写入模型的字段
     *
     * @access protected
     * @return array<string,mixed>
     */
    protected function toModelData(): array {
        return array('name'=>$this->userName);
    }

    /**
     * 目标模型类名
     *
     * @access protected
     * @return class-string<DtoBindingModel>
     */
    protected static function modelClass(): string {
        return DtoBindingModel::class;
    }

}
