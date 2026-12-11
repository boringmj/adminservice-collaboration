<?php

namespace base\Attribute;

use Attribute;
use InvalidArgumentException;
use base\Request;

/**
 * 请求 DTO 数据区声明(类级 / 构造函数参数级)
 *
 * - 不声明时按 `ALL_PARAM` 语义检索: 属性区优先, 其余按参数处理顺序检索
 * - 类级声明作为默认值, 参数级声明覆盖类级
 * - 声明后按位掩码限定检索的数据区; 属性区只在 `ALL_PARAM` 时参与
 */
#[Attribute(Attribute::TARGET_CLASS|Attribute::TARGET_PARAMETER)]
final class Source {

    /**
     * 数据区位掩码
     * @var int
     */
    private int $mask;

    /**
     * 构造方法
     *
     * @access public
     * @param int $mask 数据区位掩码(`GET_PARAM` / `POST_PARAM` / `COOKIE_PARAM` 的按位组合)
     * @throws InvalidArgumentException 掩码含未定义位
     */
    public function __construct(int $mask=Request::ALL_PARAM) {
        if($mask<0||$mask>7)
            throw new InvalidArgumentException('Source mask must combine Request::GET_PARAM, Request::POST_PARAM and Request::COOKIE_PARAM.');
        $this->mask=$mask;
    }

    /**
     * 获取数据区位掩码
     *
     * @access public
     * @return int 位掩码(0 表示 `ALL_PARAM`)
     */
    public function getMask(): int {
        return $this->mask;
    }

}
