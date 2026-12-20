<?php

namespace base\Attribute;

use Attribute;
use InvalidArgumentException;

use function trim;

/**
 * DTO 字段名映射(构造函数参数级)
 *
 * - 请求 DTO: 请求键名映射为构造函数参数名, 只用于请求 DTO 的构造函数参数
 * - 响应 DTO: 模型属性名映射为构造函数参数名, 与 `ResponseDtoModelTrait` 配合
 * - 参数名仍是 DTO 字段名, 错误键使用字段名
 * - 空键与首尾空白直接拒绝, 不静默回落到参数名
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final class MapFrom {

    /**
     * 字段名首尾空白集合
     *
     * - 包含 NUL 字节, 与默认 `trim()` 的空白集合一致
     * @var string
     */
    private const WHITESPACE=" \t\n\r\v\f\0";

    /**
     * 源键名(请求 DTO 为请求键, 响应模型 DTO 为模型属性名)
     * @var string
     */
    private string $key;

    /**
     * 构造方法
     *
     * @access public
     * @param string $key 源键名(请求 DTO 为请求键, 响应模型 DTO 为模型属性名)
     * @throws InvalidArgumentException 键名为空或含首尾空白
     */
    public function __construct(string $key) {
        $trimmed=trim($key,self::WHITESPACE);
        if($trimmed==='')
            throw new InvalidArgumentException('MapFrom key must not be empty.');
        if($key!==$trimmed)
            throw new InvalidArgumentException('MapFrom key must not have leading or trailing whitespace.');
        $this->key=$key;
    }

    /**
     * 获取源键名
     *
     * @access public
     * @return string 请求 DTO 返回请求键, 响应模型 DTO 返回模型属性名
     */
    public function getKey(): string {
        return $this->key;
    }

}
