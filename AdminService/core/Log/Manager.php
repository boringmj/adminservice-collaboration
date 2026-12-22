<?php

namespace AdminService\Log;

use AdminService\Runtime;
use base\ConfigInterface;
use base\LogLevel;

use function addslashes;
use function array_search;
use function date;
use function dirname;
use function file_put_contents;
use function filesize;
use function is_dir;
use function is_file;
use function is_string;
use function json_encode;
use function mkdir;
use function pathinfo;
use function preg_match;
use function preg_replace;
use function rtrim;
use function str_replace;
use function strlen;
use function time;
use function trim;
use function var_export;

/**
 * 日志管理器
 *
 * - 按渠道缓冲日志, 刷盘时每个渠道只追加一次
 * - 级别阈值、渠道文件、轮转与目录创建都在这里处理
 * - 进程内单例, 由 `AdminService\Log` 门面持有
 *
 * @access public
 * @package AdminService\Log
 * @version 1.0.0
 */
final class Manager {

    /**
     * 级别权重
     * @var array<string,int>
     */
    private const LEVELS=array(
        'debug'=>0,
        'info'=>1,
        'warning'=>2,
        'error'=>3
    );

    /**
     * 配置
     * @var ConfigInterface
     */
    private ConfigInterface $config;

    /**
     * 渠道缓冲(渠道名 => 待写入内容)
     * @var array<string,string>
     */
    private array $buffers=array();

    /**
     * 渠道缓冲行数
     * @var array<string,int>
     */
    private array $lines=array();

    /**
     * 已确认存在的日志目录
     * @var array<string,bool>
     */
    private array $directories=array();

    /**
     * 各渠道当前写入的文件路径
     * @var array<string,string>
     */
    private array $paths=array();

    /**
     * 构造方法
     *
     * @access public
     * @param ConfigInterface $config 配置契约
     */
    public function __construct(ConfigInterface $config) {
        $this->config=$config;
    }

    /**
     * 写入一条日志
     *
     * @access public
     * @param string|null $channel 渠道名(null = 配置的默认渠道)
     * @param LogLevel|string $level 级别(枚举或名称)
     * @param string $message 日志内容(支持 `{变量名}` 绑定)
     * @param array<string,mixed> $vars 绑定变量
     * @return void
     * @throws LogException 渠道名非法或级别非法
     */
    public function write(?string $channel,LogLevel|string $level,string $message,array $vars=array()): void {
        $level=$level instanceof LogLevel?$level->value:$level;
        if(!isset(self::LEVELS[$level]))
            throw new LogException('日志级别不合法: '.$level);
        $weight=self::LEVELS[$level];
        $channel=$this->channel($channel);
        if($weight<self::LEVELS[$this->threshold()])
            return;
        $this->buffers[$channel]=($this->buffers[$channel]??'').$this->format($channel,$weight,$message,$vars);
        $this->lines[$channel]=($this->lines[$channel]??0)+1;
        if($this->shouldFlushEarly($channel))
            $this->flush();
    }

    /**
     * 落盘全部缓冲
     *
     * - 每个渠道一次追加; 失败时保留缓冲并抛异常, 由调用方决定是否继续
     *
     * @access public
     * @return void
     * @throws LogException 写入失败
     */
    public function flush(): void {
        $failure=null;
        foreach($this->buffers as $channel=>$content) {
            if($content==='')
                continue;
            try {
                $path=$this->target($channel);
                $dir=dirname($path);
                $this->ensureDirectory($dir);
                $written=@file_put_contents($path,$content,FILE_APPEND|LOCK_EX);
                if($written===false)
                    $written=@file_put_contents($path,$content,FILE_APPEND);
                if($written===false) {
                    // 目录可能在运行期被删除: 下轮重新检查并创建
                    unset($this->directories[$dir]);
                    throw new LogException('日志写入失败: '.$path);
                }
                if($written<strlen($content)) {
                    // 短写已落盘前缀, 缓冲只留未写入部分, 重试时接续追加不重复
                    $this->buffers[$channel]=substr($content,$written);
                    throw new LogException('日志写入失败: '.$path);
                }
                unset($this->buffers[$channel],$this->lines[$channel]);
            } catch(\Throwable $e) {
                // 单个渠道失败不阻塞其它渠道; 失败渠道保留缓冲
                $failure??=$e;
            }
        }
        if($failure!==null)
            throw $failure;
    }

    /**
     * 当前是否有待写入内容
     *
     * @access public
     * @return bool
     */
    public function pending(): bool {
        return $this->buffers!==array();
    }

    /**
     * 解析渠道名
     *
     * @access private
     * @param string|null $channel 渠道名
     * @return string
     * @throws LogException 渠道名非法
     */
    private function channel(?string $channel): string {
        if($channel===null||$channel==='') {
            $default=$this->config->get('log.default_file','{date}');
            if(!is_string($default)||$default==='')
                $default='{date}';
            $channel=$this->bind($default,array('date'=>date('Y-m-d',time())));
        }
        $rule=$this->config->get('log.rule.file','/^[a-zA-Z0-9_\-]+$/');
        if(!is_string($rule)||preg_match($rule,$channel)!==1)
            throw new LogException('日志名称不合法: '.$channel);
        return $channel;
    }

    /**
     * 当前级别阈值
     *
     * @access private
     * @return string
     */
    private function threshold(): string {
        $level=$this->config->get('log.level',LogLevel::Debug);
        if($level instanceof LogLevel)
            return $level->value;
        if(!is_string($level)||!isset(self::LEVELS[$level]))
            throw new LogException('日志级别配置不合法: '.var_export($level,true));
        return $level;
    }

    /**
     * 是否达到提前刷盘阈值
     *
     * @access private
     * @param string $channel 渠道名
     * @return bool
     */
    private function shouldFlushEarly(string $channel): bool {
        $max_lines=(int)$this->config->get('log.flush_lines',100);
        if($max_lines>0&&($this->lines[$channel]??0)>=$max_lines)
            return true;
        $max_bytes=(int)$this->config->get('log.flush_bytes',65536);
        return $max_bytes>0&&strlen($this->buffers[$channel]??'')>=$max_bytes;
    }

    /**
     * 格式化日志行
     *
     * @access private
     * @param string $channel 渠道名
     * @param int $level 级别权重
     * @param string $message 日志内容
     * @param array<string,mixed> $vars 绑定变量
     * @return string
     */
    private function format(string $channel,int $level,string $message,array $vars): string {
        $level_name=array_search($level,self::LEVELS,true);
        $now=time();
        $row=$this->config->get('log.row','[{date}-{time}] [{level}] {msg}');
        if(!is_string($row))
            $row='[{date}-{time}] [{level}] {msg}';
        return $this->filter($this->bind($row,array(
            'date'=>date('Y-m-d',$now),
            'time'=>date('H:i:s',$now),
            'level'=>is_string($level_name)?$level_name:'info',
            'channel'=>$channel,
            'msg'=>$this->bind($message,$vars)
        ))).PHP_EOL;
    }

    /**
     * 日志文件路径
     *
     * @access private
     * @param string $channel 渠道名
     * @return string
     */
    private function path(string $channel): string {
        $path=$this->config->get('log.path',Runtime::path().'/log');
        if(!is_string($path)||trim($path)==='')
            $path=Runtime::path().'/log';
        $ext=$this->config->get('log.ext_name','.log');
        if(!is_string($ext))
            $ext='.log';
        return rtrim(str_replace('\\','/',$path),'/').'/'.$channel.$ext;
    }

    /**
     * 确保日志目录存在
     *
     * - 按目录在进程内记忆; 创建失败抛异常
     *
     * @access private
     * @param string $dir 目录
     * @return void
     * @throws LogException 目录创建失败
     */
    private function ensureDirectory(string $dir): void {
        if(isset($this->directories[$dir]))
            return;
        $mode=(int)$this->config->get('log.dir_mode',0755);
        if($mode<=0)
            $mode=0755;
        if(!is_dir($dir)&&!@mkdir($dir,$mode,true)&&!is_dir($dir))
            throw new LogException('日志目录创建失败: '.$dir);
        $this->directories[$dir]=true;
    }

    /**
     * 当前应写入的文件路径(按最大尺寸推进轮转)
     *
     * - 每个渠道记住当前文件; 超过 `log.max_size` 后推进到 `(n)` 后缀
     * - 后缀 `(n)` 与旧实现一致, 上限 99
     *
     * @access private
     * @param string $channel 渠道名
     * @return string
     * @throws LogException 日志文件数量超过上限
     */
    private function target(string $channel): string {
        $path=$this->paths[$channel]??$this->path($channel);
        if(!is_file($path))
            return $this->paths[$channel]=$path;
        $size=@filesize($path);
        if($size===false||$size<(int)$this->config->get('log.max_size',104857600))
            return $path;
        $info=pathinfo($path);
        $name=$info['filename'];
        $ext=isset($info['extension'])?'.'.$info['extension']:'';
        preg_match('/\((\d+)\)$/',$name,$match);
        if($match===array())
            $name.='(1)';
        else
            $name=preg_replace('/\((\d+)\)$/','('.((int)$match[1]+1).')',$name);
        if($match!==array()&&(int)$match[1]>=99)
            throw new LogException('日志文件数量超过最大值: '.$path);
        return $this->paths[$channel]=$info['dirname'].'/'.$name.$ext;
    }

    /**
     * 字符串与变量绑定
     *
     * @access private
     * @param string $string 字符串
     * @param array<string,mixed> $vars 变量
     * @return string
     */
    private function bind(string $string,array $vars): string {
        if($vars===array())
            return $string;
        foreach($vars as $key=>$value) {
            if(!is_string($value)) {
                $encoded=json_encode($value,JSON_UNESCAPED_UNICODE);
                $value=$encoded===false?'' :$encoded;
            }
            $string=str_replace('{'.$key.'}',$value,$string);
        }
        return $string;
    }

    /**
     * 过滤日志内容
     *
     * @access private
     * @param string $content 日志内容
     * @return string
     */
    private function filter(string $content): string {
        return str_replace(
            array("\n","\r"),
            array('\\n','\\r'),
            addslashes($content)
        );
    }

}
