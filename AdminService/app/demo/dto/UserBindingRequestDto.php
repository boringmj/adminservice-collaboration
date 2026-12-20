<?php

namespace app\demo\dto;

use app\demo\model\User;
use base\Attribute\MapFrom;
use base\Attribute\MapTo;
use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoModelInterface;
use base\Dto\RequestDtoModelTrait;

/**
 * 模型绑定请求 DTO 示例
 *
 * - 请求键 `user_name` 映射到字段 `displayName`, 再映射到模型属性 `name`
 * - 转换为示例用户模型(不保存); `token` 不在模型 `$fillable` 中, 不进入模型属性
 */
final class UserBindingRequestDto implements RequestDtoInterface,RequestDtoModelInterface {

    use RequestDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param string $displayName 显示名(模型属性 name)
     * @param int $age 年龄
     * @param int $status 状态
     * @param string $token 令牌(不写入模型)
     */
    public function __construct(
        #[MapFrom('user_name')]
        #[MapTo('name')]
        public string $displayName='',
        public int $age=0,
        public int $status=0,
        public string $token=''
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
