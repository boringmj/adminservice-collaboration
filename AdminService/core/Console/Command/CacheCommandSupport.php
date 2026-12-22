<?php

namespace AdminService\Console\Command;

use base\CacheTarget;
use base\Console\InputInterface;
use InvalidArgumentException;

use function count;
use function is_string;
use function strtolower;
use function trim;

/**
 * 编译缓存命令公共目标解析
 *
 * @access public
 * @package AdminService\Console\Command
 * @version 1.0.0
 */
final class CacheCommandSupport {

    /**
     * 默认构建目标(不含环境快照)
     * @var array<int,string>
     */
    public const TARGETS=array('config','routes','container');

    /**
     * 全部构建目标(含环境快照, 不含视图)
     * @var array<int,string>
     */
    public const ALL_TARGETS=array('env','config','routes','container');

    /**
     * 状态查看目标(含环境快照与视图)
     * @var array<int,string>
     */
    public const STATUS_TARGETS=array('env','config','routes','container','view');

    /**
     * 从参数解析目标
     *
     * @access public
     * @param InputInterface $input 已解析参数
     * @return string|null null = 全部
     * @throws InvalidArgumentException 目标非法
     */
    public static function target(InputInterface $input): ?string {
        $arguments=$input->arguments();
        if(count($arguments)>1)
            throw new InvalidArgumentException('多余位置参数(Unexpected argument): '.$arguments[1]);
        if($input->hasOption('target')) {
            $target=$input->option('target');
            if(!is_string($target)||trim($target)==='')
                throw new InvalidArgumentException('缓存目标需要值(Cache target requires a value).');
            return self::normalize($target);
        }
        $target=$input->argument(0);
        if($target===null)
            return null;
        if(trim($target)==='')
            throw new InvalidArgumentException('缓存目标需要值(Cache target requires a value).');
        return self::normalize($target);
    }

    /**
     * 归一化目标
     *
     * - 接受 `CacheTarget` 枚举或目标名; 目标名忽略大小写与首尾空白
     * - `route` 归一为 `routes`, `all` 与空串表示全部
     *
     * @access public
     * @param CacheTarget|string $target 目标
     * @return string|null null = 全部
     * @throws InvalidArgumentException 目标非法
     */
    public static function normalize(CacheTarget|string $target): ?string {
        if($target instanceof CacheTarget)
            return $target->value;
        $target=strtolower(trim($target));
        if($target===''||$target==='all')
            return null;
        $resolved=CacheTarget::tryFromName($target);
        if($resolved===null)
            throw new InvalidArgumentException('缓存目标无效(Cache target is invalid): '.$target);
        return $resolved->value;
    }

    /**
     * 目标显示名
     *
     * @access public
     * @param CacheTarget|string|null $target 目标
     * @return string
     */
    public static function label(CacheTarget|string|null $target): string {
        if($target instanceof CacheTarget)
            return $target->value;
        return $target===null?'all':$target;
    }

}
