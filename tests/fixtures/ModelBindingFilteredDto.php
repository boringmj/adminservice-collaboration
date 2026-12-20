<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoModelInterface;
use base\Dto\RequestDtoModelTrait;

/**
 * 受模型 fillable 过滤的请求 DTO 用例
 */
final class ModelBindingFilteredDto implements RequestDtoInterface,RequestDtoModelInterface {

    use RequestDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param string $name 用户名
     * @param int $age 年龄
     * @param string $secret 不在 fillable 中的字段
     */
    public function __construct(
        public string $name='',
        public int $age=0,
        public string $secret='hidden'
    ) {
    }

    /**
     * 目标模型类名
     *
     * @access protected
     * @return class-string<User>
     */
    protected static function modelClass(): string {
        return User::class;
    }

}
