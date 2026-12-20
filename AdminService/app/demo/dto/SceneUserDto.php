<?php

namespace app\demo\dto;

use base\Attribute\MapFrom;
use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoSceneValidationInterface;

/**
 * 场景校验请求 DTO
 *
 * - 演示字段名映射、枚举转换与 create / update 场景
 */
final class SceneUserDto implements RequestDtoInterface,RequestDtoSceneValidationInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $name 用户名
     * @param string $token 令牌
     * @param OrderStatus|null $status 订单状态
     */
    public function __construct(
        #[MapFrom('user_name')]
        public string $name='',
        public string $token='',
        public ?OrderStatus $status=null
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
            'name'=>'required|min_length:2',
            'token'=>'required',
            'status'=>'in:open,closed'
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

    /**
     * 场景字段
     *
     * @access public
     * @return array<string,list<string>>
     */
    public static function scenes(): array {
        return array(
            'create'=>array('name','token','status'),
            'update'=>array('name','status')
        );
    }

}
