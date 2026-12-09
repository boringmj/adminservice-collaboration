<?php

namespace AdminService\View;

use base\ConfigInterface;

use function array_unique;
use function array_values;
use function count;
use function dirname;
use function explode;
use function is_array;
use function is_string;
use function ltrim;
use function preg_match;
use function realpath;
use function serialize;
use function str_replace;
use function str_starts_with;

/**
 * 模板允许根目录
 *
 * - 来源为 `app.path`、错误模板所在目录与 `view.allowed_paths`
 * - 相对路径按项目根目录解析; 无法解析的目录与含上级目录段的条目会被忽略
 * - 解析结果按配置值在进程内记忆, 生命周期与进程一致; 需要强制重新解析时调用 `reset()`
 *
 * @access public
 * @package AdminService\View
 * @version 1.2.0
 */
final class AllowedRoots {

    /**
     * 已解析的允许根目录
     *
     * - 按配置值记忆; 解析失败的配置不进入缓存, 目录创建后可重新解析
     * @var array<string,array<int,string>>
     */
    private static array $cache=array();

    /**
     * 从配置解析允许根目录
     *
     * @access public
     * @param ConfigInterface $config 配置
     * @return array<int,string> 去重后的真实目录
     */
    public static function fromConfig(ConfigInterface $config): array {
        $app_path=$config->get('app.path');
        $error_template=$config->get('app.error_template');
        $allowed_paths=$config->get('view.allowed_paths',array());
        $key=self::cacheKey($app_path,$error_template,$allowed_paths);
        if(isset(self::$cache[$key]))
            return self::$cache[$key];
        [$roots,$resolved]=self::build($app_path,$error_template,$allowed_paths);
        // 解析失败不记忆: 目录可能在运行期创建
        if($resolved) {
            if(count(self::$cache)>=256)
                self::$cache=array();
            self::$cache[$key]=$roots;
        }
        return $roots;
    }

    /**
     * 构造允许根目录
     *
     * @access private
     * @param mixed $app_path `app.path` 配置值
     * @param mixed $error_template `app.error_template` 配置值
     * @param mixed $allowed_paths `view.allowed_paths` 配置值
     * @return array{0:array<int,string>,1:bool} 去重后的真实目录与是否全部解析成功
     */
    private static function build(mixed $app_path,mixed $error_template,mixed $allowed_paths): array {
        $roots=array();
        $resolved=true;
        if(is_string($app_path)&&$app_path!=='') {
            $root=self::resolve($app_path);
            if($root===null)
                $resolved=false;
            else
                $roots[]=$root;
        }
        if(is_string($error_template)&&$error_template!=='') {
            $error_dir=dirname($error_template);
            // 裸文件名、父级路径与文件系统根会把项目根 / 上级目录放进允许列表
            if($error_dir!=='.'&&$error_dir!==''&&$error_dir!==DIRECTORY_SEPARATOR
                &&preg_match('#^[A-Za-z]:[\\\\/]*$#',$error_dir)!==1
                &&!self::containsParentSegment($error_dir)) {
                $root=self::resolve($error_dir);
                if($root===null)
                    $resolved=false;
                else
                    $roots[]=$root;
            }
        }
        if(is_array($allowed_paths))
            foreach($allowed_paths as $path)
                // 含上级目录段的相对路径会把项目外目录放进允许列表, 与错误模板目录的防护一致忽略
                if(is_string($path)&&$path!==''&&!self::containsParentSegment($path)) {
                    $root=self::resolve($path);
                    if($root===null)
                        $resolved=false;
                    else
                        $roots[]=$root;
                }
        return array(array_values(array_unique($roots)),$resolved);
    }

    /**
     * 生成配置值缓存键
     *
     * - 只取参与解析的字符串值; 非字符串按未配置处理, 与解析行为一致
     *
     * @access private
     * @param mixed $app_path `app.path` 配置值
     * @param mixed $error_template `app.error_template` 配置值
     * @param mixed $allowed_paths `view.allowed_paths` 配置值
     * @return string
     */
    private static function cacheKey(mixed $app_path,mixed $error_template,mixed $allowed_paths): string {
        $allowed=array();
        if(is_array($allowed_paths))
            foreach($allowed_paths as $path)
                if(is_string($path))
                    $allowed[]=$path;
        return serialize(array(
            is_string($app_path)?$app_path:null,
            is_string($error_template)?$error_template:null,
            $allowed
        ));
    }

    /**
     * 清空已解析的允许根目录
     *
     * @access public
     * @return void
     */
    public static function reset(): void {
        self::$cache=array();
    }

    /**
     * 应用目录真实路径
     *
     * @access public
     * @param ConfigInterface $config 配置
     * @return string|null 未配置或无法解析时为 null
     */
    public static function appPath(ConfigInterface $config): ?string {
        $app_path=$config->get('app.path');
        return is_string($app_path)&&$app_path!==''?self::resolve($app_path):null;
    }

    /**
     * 解析目录真实路径
     *
     * @access private
     * @param string $path 目录
     * @return string|null 无法解析时为 null
     */
    private static function resolve(string $path): ?string {
        if(!self::isAbsolutePath($path))
            $path=dirname(__DIR__,3).'/'.ltrim($path,'/\\');
        $real=realpath($path);
        return is_string($real)&&$real!==''?$real:null;
    }

    /**
     * 判断相对路径是否包含上级目录段
     *
     * @access private
     * @param string $path 路径
     * @return bool
     */
    private static function containsParentSegment(string $path): bool {
        if(self::isAbsolutePath($path))
            return false;
        foreach(explode('/',str_replace('\\','/',$path)) as $segment)
            if($segment==='..')
                return true;
        return false;
    }

    /**
     * 判断路径是否为绝对路径
     *
     * @access private
     * @param string $path 路径
     * @return bool
     */
    private static function isAbsolutePath(string $path): bool {
        return preg_match('#^[A-Za-z]:[\\\\/]#',$path)===1
            ||str_starts_with($path,'/')
            ||str_starts_with($path,'\\\\');
    }

}
