<?php

namespace app\demo\dto;

use base\Attribute\MapFrom;
use base\Dto\ResponseDtoInterface;
use base\Dto\ResponseDtoModelInterface;
use base\Dto\ResponseDtoModelTrait;
use base\Dto\ResponseDtoTrait;

/**
 * 模型绑定响应 DTO 示例
 *
 * - 模型属性 `name` 映射到字段 `displayName`
 * - 从示例用户模型构造并只输出声明字段
 */
final class UserBindingResponseDto implements ResponseDtoInterface,ResponseDtoModelInterface {

    use ResponseDtoTrait;
    use ResponseDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param string $displayName 显示名(模型属性 name)
     * @param int $age 年龄
     * @param int $status 状态
     */
    public function __construct(
        #[MapFrom('name')]
        private string $displayName='',
        private int $age=0,
        private int $status=0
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
            'name'=>$this->displayName,
            'age'=>$this->age,
            'status'=>$this->status
        );
    }

}
