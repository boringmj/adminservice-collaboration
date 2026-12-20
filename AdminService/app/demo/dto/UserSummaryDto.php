<?php

namespace app\demo\dto;

use base\Dto\ResponseDtoInterface;
use base\Dto\ResponseDtoTrait;

/**
 * 用户摘要响应 DTO
 *
 * - 演示 `toArray()` 决定输出字段
 */
final class UserSummaryDto implements ResponseDtoInterface {

    use ResponseDtoTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param int $page 页码
     * @param int $size 每页数量
     * @param string $keyword 关键字
     */
    public function __construct(
        private int $page,
        private int $size,
        private string $keyword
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
            'page'=>$this->page,
            'size'=>$this->size,
            'keyword'=>$this->keyword
        );
    }

}
