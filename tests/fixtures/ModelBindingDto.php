<?php

namespace Tests\Fixtures;

use base\Attribute\MapFrom;
use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoModelInterface;
use base\Dto\RequestDtoModelTrait;

/**
 * 模型绑定请求 DTO 用例
 *
 * - 覆盖字段映射、枚举与数组转换、私有提升属性
 */
final class ModelBindingDto implements RequestDtoInterface,RequestDtoModelInterface {

    use RequestDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param string $name 用户名(请求键为 user_name)
     * @param int $age 年龄
     * @param OrderStatus|null $status 状态
     * @param array<string> $flags 状态列表
     * @param string $token 私有令牌字段
     * @param string $ignored 未受 fillable 约束时的附加字段
     */
    public function __construct(
        #[MapFrom('user_name')]
        public string $name='',
        public int $age=0,
        public ?OrderStatus $status=null,
        public array $flags=array(),
        private string $token='token',
        public string $ignored='ignored'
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
