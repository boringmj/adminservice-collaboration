<?php

namespace app\demo\dto;

use base\Attribute\MapFrom;
use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoValidationInterface;

/**
 * 分页请求 DTO
 *
 * - 演示构造函数参数装配、默认值与规则校验
 */
final class PaginationDto implements RequestDtoInterface,RequestDtoValidationInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param int $page 页码
     * @param int $size 每页数量
     * @param string $keyword 关键字
     */
    public function __construct(
        public int $page=1,
        #[MapFrom('page_size')]
        public int $size=10,
        public string $keyword=''
    ) {
    }

    /**
     * 校验规则
     *
     * @access public
     * @return array<string,string>
     */
    public static function rules(): array {
        return array(
            'page'=>'integer|min:1',
            'size'=>'integer|between:1,100',
            'keyword'=>'max_length:20'
        );
    }

    /**
     * 自定义消息
     *
     * @access public
     * @return array<string,string>
     */
    public static function messages(): array {
        return array();
    }

}
