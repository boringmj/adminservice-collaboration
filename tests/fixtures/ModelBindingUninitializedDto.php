<?php

namespace Tests\Fixtures;

use base\RequestDtoInterface;
use base\RequestDtoModelInterface;
use base\RequestDtoModelTrait;

/**
 * 同名属性未初始化的请求 DTO 用例
 */
final class ModelBindingUninitializedDto implements RequestDtoInterface,RequestDtoModelInterface {

    use RequestDtoModelTrait;

    /**
     * 未赋值的属性
     * @var string
     */
    public string $name;

    /**
     * 构造方法
     *
     * @access public
     * @param string $name 用户名
     */
    public function __construct(string $name='') {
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
