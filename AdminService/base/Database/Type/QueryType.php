<?php
namespace base\Database\Type;

/**
 * 查询类型(位掩码)
 *
 * - 支持按位组合; 位掩码不适合原生枚举, 保留整数常量
 */
final class QueryType {

    /**
     * 允许读取
     * @var int
     */
    public const READ=0x02;
    
    /**
     * 允许写入
     * @var int
     */
    public const WRITE=0x04;

    /**
     * 允许读写
     * @var int
     */
    public const READ_WRITE=self::READ|self::WRITE;

}