<?php

namespace app\demo\dto;

use base\Dto\ResponseDtoInterface;
use base\Dto\ResponseDtoTrait;

/**
 * 用户详情响应 DTO
 *
 * - 演示嵌套响应 DTO 递归序列化
 */
final class UserProfileDto implements ResponseDtoInterface {

    use ResponseDtoTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param UserSummaryDto $summary 用户摘要
     * @param array<string> $tags 标签
     */
    public function __construct(
        private UserSummaryDto $summary,
        private array $tags=array()
    ) {
    }

    /**
     * 转为可编码的数组
     *
     * @access public
     * @return array<string,mixed>
     */
    public function toArray(): array {
        return array('summary'=>$this->summary,'tags'=>$this->tags);
    }

}
