<?php

namespace Tests\Fixtures;

use base\RequestDtoInterface;
use base\RequestDtoModelInterface;
use base\RequestDtoModelTrait;

/**
 * 继承构造函数的请求 DTO 基类
 */
class BaseModelBindingDto implements RequestDtoInterface,RequestDtoModelInterface {

    use RequestDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param string $name 私有用户名
     * @param int $age 年龄
     */
    public function __construct(
        private string $name='base',
        public int $age=0
    ) {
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
