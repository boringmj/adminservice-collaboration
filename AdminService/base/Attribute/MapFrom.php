<?php

namespace base\Attribute;

use Attribute;
use InvalidArgumentException;

use function trim;

/**
 * 请求 DTO 字段名映射(构造函数参数级)
 *
 * - 只用于请求 DTO 的构造函数参数
 * - 参数名仍是 DTO 字段名, 请求键改为注解值
 * - 空键与首尾空白直接拒绝, 不静默回落到参数名
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final class MapFrom {

    /**
     * 请求键名
     * @var string
     */
    private string $key;

    /**
     * 构造方法
     *
     * @access public
     * @param string $key 请求键名
     * @throws InvalidArgumentException 键名为空或含首尾空白
     */
    public function __construct(string $key) {
        if(trim($key)==='')
            throw new InvalidArgumentException('MapFrom key must not be empty.');
        if($key!==trim($key))
            throw new InvalidArgumentException('MapFrom key must not have leading or trailing whitespace.');
        $this->key=$key;
    }

    /**
     * 获取请求键名
     *
     * @access public
     * @return string
     */
    public function getKey(): string {
        return $this->key;
    }

}
