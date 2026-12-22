<?php

namespace AdminService\Cache;

use AdminService\Config;
use AdminService\Config\Repository;
use AdminService\Exception;
use AdminService\Runtime;
use base\CacheCompileMode;
use base\CacheTarget;
use base\ConfigInterface;
use Closure;
use UnitEnum;

use function array_key_exists;
use function dirname;
use function explode;
use function file_put_contents;
use function filemtime;
use function filesize;
use function function_exists;
use function is_array;
use function is_dir;
use function is_file;
use function is_link;
use function is_object;
use function is_resource;
use function is_string;
use function mkdir;
use function opcache_invalidate;
use function preg_match;
use function rename;
use function rmdir;
use function rtrim;
use function scandir;
use function serialize;
use function sha1;
use function strlen;
use function str_replace;
use function time;
use function trim;
use function uniqid;
use function unlink;
use function var_export;

/**
 * 系统编译缓存存储
 *
 * - 把纯数组导出为 `compile/<name>.cache.php`, 由 OPcache 承载
 * - `auto`: 开发期校验指纹, 生产期直接读取; `always`: 始终校验; `off`: 关闭
 * - 写入使用同目录临时文件 + rename; 不可导出或写入失败时仅跳过缓存
 *
 * @access public
 * @package AdminService\Cache
 * @version 1.0.0
 */
final class CompileStore {

    /**
     * 错误码
     */
    private const ERROR_INVALID_NAME=100301;
    private const ERROR_DIRECTORY_FAILED=100302;

    /**
     * 配置
     * @var ConfigInterface|null
     */
    private ?ConfigInterface $config=null;

    /**
     * 是否忽略 debug 跳过名单(命令行 `--force` 专用)
     * @var bool
     */
    private bool $force=false;

    /**
     * 最近一次写入是否失败
     * @var bool
     */
    private bool $write_failed=false;

    /**
     * 构造方法
     *
     * @access public
     * @param ConfigInterface|null $config 配置契约实例(未注入时回落门面当前那份)
     */
    public function __construct(?ConfigInterface $config=null) {
        $this->config=$config;
    }

    /**
     * 设置本次实例是否忽略 debug 跳过名单
     *
     * - 只影响当前 `CompileStore` 实例, 不修改全局配置
     * - 不绕过 `enabled=false` 或 `mode=off`
     *
     * @access public
     * @param bool $force 是否强制
     * @return self
     */
    public function force(bool $force=true): self {
        $this->force=$force;
        return $this;
    }

    /**
     * 最近一次实际写入是否失败
     *
     * - 供 CLI 区分“不可导出”和“目录不可写”
     *
     * @access public
     * @return bool
     */
    public function writeFailed(): bool {
        return $this->write_failed;
    }

    /**
     * 取配置契约实例
     *
     * @access public
     * @return ConfigInterface
     */
    public function config(): ConfigInterface {
        return $this->config??Config::repository()??new Repository(array());
    }

    /**
     * 当前实例是否处于强制模式
     *
     * @access public
     * @return bool
     */
    public function forceEnabled(): bool {
        return $this->force;
    }

    /**
     * 当前编译缓存模式
     *
     * - 配置值同时接受 `CacheCompileMode` 枚举与字符串; 非法值回落 `auto`
     *
     * @access public
     * @return string auto / always / off
     */
    public function mode(): string {
        return $this->modeEnum()->value;
    }

    /**
     * 当前编译缓存模式(枚举)
     *
     * @access public
     * @return CacheCompileMode
     */
    public function modeEnum(): CacheCompileMode {
        if(!self::flagEnabled($this->config()->get('cache.compile.enabled',true)))
            return CacheCompileMode::Off;
        $mode=$this->config()->get('cache.compile.mode',CacheCompileMode::Auto);
        if($mode instanceof CacheCompileMode)
            return $mode;
        if(is_string($mode)) {
            $resolved=CacheCompileMode::tryFrom($mode);
            if($resolved!==null)
                return $resolved;
        }
        return CacheCompileMode::Auto;
    }

    /**
     * 读取编译缓存; 未命中时执行构建并尝试写入
     *
     * - `$fingerprint` 只在需要校验或写入时调用; 生产零探测命中不会调用
     * - `$builder` 返回 null 或不可导出数组时不写缓存
     *
     * @access public
     * @param string $name 缓存名
     * @param callable():string $fingerprint 源指纹回调(无参数, 返回字符串)
     * @param callable():mixed $builder 构建回调(无参数)
     * @param string|null $context 配置上下文(用于零探测模式下识别配置切换)
     * @return mixed
     * @throws Exception 缓存名非法
     */
    public function load(string $name,callable $fingerprint,callable $builder,?string $context=null): mixed {
        $name=$this->assertName($name);
        $this->write_failed=false;
        if(!$this->enabled($name))
            return $builder();
        $file=$this->path($name);
        $validate=$this->shouldValidate();
        $current=$validate?(string)$fingerprint():null;
        $cached=$this->read($file);
        if($cached!==null
            &&($context===null||$cached['context']===$context)
            &&(!$validate||$cached['fingerprint']===$current))
            return $cached['payload'];
        // 重建成功后才删除旧文件; 构建抛异常时保留快照, 供配置恢复命令定位缓存路径
        $payload=$builder();
        if($cached!==null)
            $this->removeFile($file);
        if($payload===null||!$this->isExportable($payload))
            return $payload;
        $this->write($file,$validate?$current:(string)$fingerprint(),$payload,$context);
        return $payload;
    }

    /**
     * 编译缓存文件路径
     *
     * @access public
     * @param string $name 缓存名
     * @return string
     * @throws Exception 缓存名非法
     */
    public function path(string $name): string {
        return $this->compileRoot().'/'.$this->assertName($name).'.cache.php';
    }

    /**
     * 只读检查编译缓存文件
     *
     * - 不删除损坏文件, 不触发重建, 仅返回文件与结构信息
     * - 供命令行 `cache status` 等诊断入口使用
     *
     * @access public
     * @param string $name 缓存名
     * @param bool $load_payload 是否加载并解析 payload
     * @return array{
     *     name:string,
     *     path:string,
     *     exists:bool,
     *     size:int|null,
     *     mtime:int|null,
     *     created_at:int|null,
     *     fingerprint:string|null,
     *     context:string|null,
     *     payload:mixed,
     *     valid:bool,
     *     reason:string|null
     * }
     * @throws Exception 缓存名非法
     */
    public function inspect(string $name,bool $load_payload=true): array {
        $name=$this->assertName($name);
        $path=$this->path($name);
        $result=array(
            'name'=>$name,
            'path'=>$path,
            'exists'=>is_file($path),
            'size'=>null,
            'mtime'=>null,
            'created_at'=>null,
            'fingerprint'=>null,
            'context'=>null,
            'payload'=>null,
            'valid'=>false,
            'reason'=>null
        );
        if(!$result['exists']) {
            $result['reason']='缓存文件不存在';
            return $result;
        }
        $size=@filesize($path);
        $mtime=@filemtime($path);
        $result['size']=$size===false?null:(int)$size;
        $result['mtime']=$mtime===false?null:(int)$mtime;
        if(!$load_payload) {
            $result['reason']='缓存内容未加载';
            return $result;
        }
        try {
            $data=@include $path;
        } catch(\Throwable) {
            $result['reason']='缓存文件无法解析';
            return $result;
        }
        if(!is_array($data)
            ||!isset($data['fingerprint'])
            ||!is_string($data['fingerprint'])
            ||!array_key_exists('payload',$data)) {
            $result['reason']='缓存文件结构无效';
            return $result;
        }
        $result['fingerprint']=$data['fingerprint'];
        $result['context']=isset($data['context'])&&is_string($data['context'])?$data['context']:null;
        $result['created_at']=isset($data['created_at'])&&is_int($data['created_at'])?$data['created_at']:null;
        $result['payload']=$data['payload'];
        $result['valid']=true;
        return $result;
    }

    /**
     * 指定缓存当前是否可用
     *
     * - 配置未显式给出 `cache.path` 时视为不可用: 读写都不落默认 runtime,
     *   避免裸配置进程(测试 / 未装配置的子进程)把无关类写进项目缓存
     *
     * @access public
     * @param string $name 缓存名
     * @return bool
     * @throws Exception 缓存名非法
     */
    public function enabled(string $name): bool {
        $name=$this->assertName($name);
        $path=$this->config()->get('cache.path');
        if(!is_string($path)||trim($path)==='')
            return false;
        $mode=$this->modeEnum();
        return $mode!==CacheCompileMode::Off&&$this->enabledFor($name)
            &&!($mode===CacheCompileMode::Auto&&!$this->force&&$this->skipOnDebug($name));
    }

    /**
     * 直接保存编译缓存
     *
     * - 供需要增量维护单个缓存文件的组件使用
     * - 不可导出或缓存关闭时不写入
     *
     * @access public
     * @param string $name 缓存名
     * @param string $fingerprint 源指纹
     * @param mixed $payload 数据
     * @param string|null $context 配置上下文
     * @return bool
     * @throws Exception 缓存名非法
     */
    public function save(string $name,string $fingerprint,mixed $payload,?string $context=null): bool {
        $name=$this->assertName($name);
        $this->write_failed=false;
        if(!$this->enabled($name))
            return false;
        if($payload===null||!$this->isExportable($payload))
            return false;
        return $this->write($this->path($name),$fingerprint,$payload,$context);
    }

    /**
     * 删除指定编译缓存
     *
     * @access public
     * @param string $name 缓存名
     * @return bool
     * @throws Exception 缓存名非法
     */
    public function invalidate(string $name): bool {
        return $this->removeFile($this->path($name));
    }

    /**
     * 清空编译缓存
     *
     * @access public
     * @param string|null $name 缓存名(null = 全部)
     * @return bool
     * @throws Exception 缓存名非法
     */
    public function clear(?string $name=null): bool {
        if($name!==null)
            return $this->invalidate($name);
        $dir=$this->compileRoot();
        if(!is_dir($dir)||is_link($dir))
            return true;
        $entries=@scandir($dir);
        if($entries===false)
            return false;
        $ok=true;
        foreach($entries as $entry) {
            if($entry==='.'||$entry==='..')
                continue;
            $path=$dir.'/'.$entry;
            if(!$this->removeFile($path))
                $ok=false;
        }
        return $ok;
    }

    /**
     * 生成值的稳定哈希
     *
     * - 不可序列化的值返回随机哈希, 使缓存无法误命中
     *
     * @access public
     * @param mixed $value 值
     * @return string
     */
    public function hash(mixed $value): string {
        try {
            return sha1(serialize($value));
        } catch(\Throwable) {
            return sha1(uniqid('',true));
        }
    }

    /**
     * 当前模式是否需要校验源指纹
     *
     * @access public
     * @return bool
     */
    public function shouldValidate(): bool {
        $mode=$this->modeEnum();
        if($mode===CacheCompileMode::Always)
            return true;
        if($mode===CacheCompileMode::Off)
            return false;
        return (bool)$this->config()->get('app.debug',false);
    }

    /**
     * debug + auto 模式下是否跳过指定缓存
     *
     * - `cache.compile.skip_on_debug` 支持逗号字符串、数组、布尔值或 `CacheTarget`
     * - 默认只跳过 `config`; 路由与容器缓存继续按指纹校验
     *
     * @access private
     * @param string $name 缓存名
     * @return bool
     */
    private function skipOnDebug(string $name): bool {
        if((bool)$this->config()->get('app.debug',false)===false)
            return false;
        $targets=$this->config()->get('cache.compile.skip_on_debug','config');
        if($targets===true)
            return true;
        if($targets===false)
            return false;
        if($targets instanceof CacheTarget)
            $targets=array($targets);
        elseif(is_string($targets))
            $targets=$targets===''?array():explode(',',$targets);
        if(!is_array($targets))
            return false;
        $key=self::configKey($name);
        foreach($targets as $target) {
            if($target instanceof CacheTarget) {
                $target_key=self::configKey($target);
            } elseif(is_string($target)) {
                $target=trim($target);
                if($target==='')
                    continue;
                $target_key=self::configKey($target);
            } else {
                continue;
            }
            if($target_key===$key)
                return true;
        }
        return false;
    }

    /**
     * 指定缓存名是否启用
     *
     * @access private
     * @param string $name 缓存名
     * @return bool
     */
    private function enabledFor(string $name): bool {
        $key=self::configKey($name);
        return self::flagEnabled($this->config()->get('cache.compile.'.$key,true));
    }

    /**
     * 缓存名或目标对应的编译开关键
     *
     * - `routes` 与 `route` 共用配置键 `route`; 未知名称按原值回退
     *
     * @access private
     * @param CacheTarget|string $target 缓存名或目标
     * @return string
     */
    private static function configKey(CacheTarget|string $target): string {
        $resolved=$target instanceof CacheTarget?$target:CacheTarget::tryFromName($target);
        if($resolved===null)
            return (string)$target;
        return match($resolved) {
            CacheTarget::Config=>'config',
            CacheTarget::Routes=>'route',
            CacheTarget::Container=>'container',
            CacheTarget::View=>'view',
            CacheTarget::Env=>'env'
        };
    }

    /**
     * 解析编译开关值
     *
     * - `.env` 的 `0` 按字符串保留, 与配置文件里的布尔 false 语义保持一致
     *
     * @access public
     * @param mixed $value 配置值
     * @return bool
     */
    public static function flagEnabled(mixed $value): bool {
        return !($value===false||$value===0||$value==='0'||$value==='false');
    }

    /**
     * 读取缓存文件
     *
     * @access private
     * @param string $file 文件路径
     * @return array{fingerprint:string,context:string|null,payload:mixed}|null
     */
    private function read(string $file): ?array {
        if(!is_file($file))
            return null;
        try {
            $data=@include $file;
        } catch(\Throwable) {
            $this->removeFile($file);
            return null;
        }
        if(!is_array($data)
            ||!isset($data['fingerprint'])
            ||!is_string($data['fingerprint'])
            ||!array_key_exists('payload',$data)) {
            $this->removeFile($file);
            return null;
        }
        return array(
            'fingerprint'=>$data['fingerprint'],
            'context'=>isset($data['context'])&&is_string($data['context'])?$data['context']:null,
            'payload'=>$data['payload']
        );
    }

    /**
     * 写入缓存文件
     *
     * @access private
     * @param string $file 文件路径
     * @param string $fingerprint 源指纹
     * @param mixed $payload 数据
     * @param string|null $context 配置上下文
     * @return bool
     */
    private function write(string $file,string $fingerprint,mixed $payload,?string $context=null): bool {
        $this->write_failed=false;
        try {
            $dir=dirname($file);
            $this->ensureDirectory($dir);
            $content="<?php\n\nreturn ".var_export(array(
                'fingerprint'=>$fingerprint,
                'context'=>$context,
                'created_at'=>time(),
                'payload'=>$payload
            ),true).";\n";
            $tmp=$dir.'/.cachetmp_'.str_replace('.','',uniqid('',true));
            $written=@file_put_contents($tmp,$content);
            if($written===false)
                return $this->cleanupFailedWrite($tmp);
            if($written<strlen($content))
                return $this->cleanupFailedWrite($tmp);
            if(!@rename($tmp,$file)) {
                @unlink($file);
                if(!@rename($tmp,$file))
                    return $this->cleanupFailedWrite($tmp);
            }
            if(function_exists('opcache_invalidate'))
                @opcache_invalidate($file,true);
            return true;
        } catch(\Throwable) {
            $this->write_failed=true;
            return false;
        }
    }

    /**
     * 写入失败清理
     *
     * @access private
     * @param string $tmp 临时文件
     * @return false
     */
    private function cleanupFailedWrite(string $tmp): bool {
        $this->write_failed=true;
        @unlink($tmp);
        return false;
    }

    /**
     * 判断值是否可由 var_export 导出
     *
     * @access private
     * @param mixed $value 值
     * @param int $depth 当前深度
     * @return bool
     */
    private function isExportable(mixed $value,int $depth=0): bool {
        if($value instanceof UnitEnum)
            return true;
        if(is_object($value)||is_resource($value)||$value instanceof Closure)
            return false;
        if(!is_array($value))
            return true;
        if($depth>=64)
            return false;
        foreach($value as $item)
            if(!$this->isExportable($item,$depth+1))
                return false;
        return true;
    }

    /**
     * 删除缓存文件
     *
     * @access private
     * @param string $path 文件路径
     * @return bool 文件已不存在时返回 true
     */
    private function removeFile(string $path): bool {
        if(is_link($path)||is_file($path)) {
            $ok=@unlink($path);
            if($ok&&function_exists('opcache_invalidate'))
                @opcache_invalidate($path,true);
            return $ok;
        }
        return true;
    }

    /**
     * 缓存根目录
     *
     * - 拒绝解析后落在文件系统根、盘符根或当前目录的路径(与 `Cache::cacheRoot()` 一致)
     *
     * @access private
     * @return string
     * @throws Exception 缓存路径非法
     */
    private function cacheRoot(): string {
        $path=$this->config()->get('cache.path');
        if(!is_string($path)||trim($path)==='')
            $path=Runtime::path().'/cache';
        $path=rtrim(str_replace('\\','/',trim($path)),'/');
        if($path==='')
            $path=Runtime::path().'/cache';
        PathGuard::assertSafe($path);
        return $path;
    }

    /**
     * 编译缓存目录
     *
     * @access private
     * @return string
     */
    private function compileRoot(): string {
        return $this->cacheRoot().'/compile';
    }

    /**
     * 确保目录存在
     *
     * @access private
     * @param string $dir 目录
     * @return void
     * @throws Exception 目录创建失败
     */
    private function ensureDirectory(string $dir): void {
        if(is_dir($dir))
            return;
        $mode=(int)$this->config()->get('cache.dir_mode',0755);
        if($mode<=0)
            $mode=0755;
        if(!@mkdir($dir,$mode,true)&&!is_dir($dir))
            throw new Exception('Cache directory create failed: '.$dir,self::ERROR_DIRECTORY_FAILED,array(
                'dir'=>$dir
            ));
    }

    /**
     * 校验并返回缓存名
     *
     * @access private
     * @param string $name 缓存名
     * @return string
     * @throws Exception 缓存名非法
     */
    private function assertName(string $name): string {
        if(preg_match('/^[a-zA-Z0-9_-]+$/',$name)!==1)
            throw new Exception('Compile cache name is invalid.',self::ERROR_INVALID_NAME,array(
                'name'=>$name
            ));
        return $name;
    }

}
