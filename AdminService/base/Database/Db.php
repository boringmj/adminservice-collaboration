<?php

namespace base\Database;

use Throwable;
use base\Database\DatabaseConfigInterface;
use base\Database\Connection\ConnectionConfig;
use base\Database\Connection\ConnectionManagerInterface;
use base\Database\Connection\ConnectionSessionInterface;
use base\Database\Connection\PdoConnectionManager;
use base\Database\Coordinator\QueryCoordinator;
use base\Database\Exception\ConfigException;
use base\Database\Exception\TransactionException;
use base\Database\Middleware\QueryMiddlewareInterface;
use base\Database\Query\QueryContext;
use base\Database\Query\QueryInterface;
use base\Database\Result\ResultInterface;
use base\Database\Sql\Builder\QueryStatementBuilder;
use base\Database\Sql\Compiler\CompiledStatement;
use base\Database\Sql\Compiler\MysqlCompiler;
use base\Database\Sql\Compiler\SqlCompilerInterface;
use base\Database\Transaction\TransactionContextInterface;
use base\Database\Type\QueryType;
use base\ExecutionFlow;

use function array_key_exists;
use function array_merge;
use function ctype_alnum;
use function ctype_alpha;
use function ctype_digit;
use function ctype_space;
use function explode;
use function get_class;
use function get_debug_type;
use function implode;
use function is_a;
use function is_array;
use function is_int;
use function is_object;
use function is_scalar;
use function is_string;
use function ltrim;
use function ord;
use function preg_match;
use function preg_replace;
use function serialize;
use function spl_object_hash;
use function str_starts_with;
use function strlen;
use function strpos;
use function strtoupper;
use function substr;
use function trim;
use function var_export;

/**
 * 数据库入口(门面)
 *
 * - 新 DBAL 的公共执行入口, 与 Query 流式构建器配合使用
 * - 执行查询返回 Result, 支持事务作用域(可嵌套)与手动事务控制
 */
final class Db {

    /**
     * 连接管理器
     * @var ConnectionManagerInterface
     */
    private ConnectionManagerInterface $manager;

    /**
     * SQL 编译器
     * @var SqlCompilerInterface
     */
    private SqlCompilerInterface $compiler;

    /**
     * 中间件数组
     * @var array<QueryMiddlewareInterface>
     */
    private array $middlewares;

    /**
     * 按执行流绑定的事务会话
     *
     * - 键 = Db 实例标识 + 当前执行流标识 + 请求作用域标识
     * - 顺序执行用 `main`; Fiber / Swoole 协程各自独立
     * - 请求作用域由应用层在请求边界设置, 嵌套请求各自独立
     * - 避免共享 Db 单例在交错执行时复用到别的事务会话
     *
     * @var array<string,ConnectionSessionInterface>
     */
    private static array $sessions=array();

    /**
     * 当前执行流的请求作用域标识
     *
     * - 键 = 执行流标识; 由应用层在请求边界设置, 结束时恢复上一层
     * - 未设置时为空字符串(引导期 / 非请求代码)
     *
     * @var array<string,string>
     */
    private static array $scopes=array();

    /**
     * 按「连接名 + 配置指纹」缓存的数据库入口(纯配置调用共享单例)
     * @var array<string,static>
     */
    private static array $instances=array();

    /**
     * 数据库配置提供者(契约)
     *
     * - 由**应用层在引导期通过 `Db::setConfig()` 安装**
     * - 未安装且未提供手动配置时, 按"连接未配置"处理(抛 `ConfigException`)
     *
     * @var DatabaseConfigInterface|null
     */
    private static ?DatabaseConfigInterface $config=null;

    /**
     * 安装数据库配置提供者
     *
     * @access public
     * @param DatabaseConfigInterface|null $config 配置提供者(传 null 可卸载)
     * @return void
     */
    public static function setConfig(?DatabaseConfigInterface $config): void {
        self::$config=$config;
        self::clearInstances();
    }

    /**
     * 清空按配置缓存的数据库入口
     *
     * - 配置替换、测试复位或常驻 worker 重启时调用
     * - 清理前释放实例上绑定的活动事务会话, 避免旧连接/事务跨配置泄漏
     *
     * @access public
     * @return void
     */
    public static function clearInstances(): void {
        foreach(self::$instances as $instance)
            $instance->releaseSession();
        self::$instances=array();
        self::$scopes=array();
    }

    /**
     * 设置当前执行流的请求作用域
     *
     * - 应用层在请求开始时设置, 结束时恢复返回值
     * - 传 null 清除当前执行流的作用域
     *
     * @access public
     * @param string|null $scope 作用域标识
     * @return string|null 上一层作用域(未设置时为 null)
     */
    public static function setRequestScope(?string $scope): ?string {
        self::pruneDeadFlowState();
        $key=self::contextKey();
        $previous=self::$scopes[$key]??null;
        if($scope===null)
            unset(self::$scopes[$key]);
        else
            self::$scopes[$key]=$scope;
        return $previous;
    }

    /**
     * 当前执行流的请求作用域
     *
     * @access public
     * @return string|null 未设置时为 null
     */
    public static function requestScope(): ?string {
        return self::$scopes[self::contextKey()]??null;
    }

    /**
     * 释放本实例在全部执行流上绑定的事务会话
     *
     * - 供配置替换、测试复位或常驻 worker 重启时清理; 有活动事务时由会话/连接池负责回滚与归还
     * - 请求边界只应释放当前执行流, 使用 `releaseCurrentSessions()`
     *
     * @access public
     * @return void
     */
    public function releaseSession(): void {
        $prefix=spl_object_hash($this).'|';
        foreach(self::$sessions as $key=>$session) {
            if(!str_starts_with($key,$prefix))
                continue;
            $session->release();
            unset(self::$sessions[$key]);
        }
    }

    /**
     * 释放当前执行流绑定的事务会话
     *
     * - 请求结束时在上下文仍然存在的情况下调用
     * - 只影响当前 Fiber / 协程 / 顺序执行流
     *
     * @access public
     * @return void
     */
    public function releaseCurrentSession(): void {
        $key=$this->sessionKey();
        if(!isset(self::$sessions[$key]))
            return;
        self::$sessions[$key]->release();
        unset(self::$sessions[$key]);
    }

    /**
     * 释放所有数据库入口上的当前执行流事务会话
     *
     * @access public
     * @return void
     */
    public static function releaseCurrentSessions(): void {
        $flow=self::contextKey();
        $scope=self::$scopes[$flow]??'';
        foreach(self::$sessions as $key=>$session) {
            // 键结构: 实例哈希|执行流|请求作用域; 不依赖入口实例是否被缓存
            $parts=explode('|',$key,3);
            if(($parts[1]??'')!==$flow||($parts[2]??'')!==$scope)
                continue;
            $session->release();
            unset(self::$sessions[$key]);
        }
    }

    /**
     * 获取当前执行流绑定的事务会话
     *
     * @access private
     * @return ConnectionSessionInterface|null
     */
    private function currentSession(): ?ConnectionSessionInterface {
        return self::$sessions[$this->sessionKey()]??null;
    }

    /**
     * 设置当前执行流绑定的事务会话
     *
     * @access private
     * @param ConnectionSessionInterface|null $session 会话
     * @return void
     */
    private function setCurrentSession(?ConnectionSessionInterface $session): void {
        self::pruneDeadFlowState();
        $key=$this->sessionKey();
        if($session===null)
            unset(self::$sessions[$key]);
        else
            self::$sessions[$key]=$session;
    }

    /**
     * 清理已消亡执行流残留的会话与请求作用域
     *
     * - Fiber 被放弃后其未完成事务在此回滚并归还连接; Swoole 协程按存在性检查, 无法判定时保留
     * - 在登记或清除会话键与请求作用域键时触发
     *
     * @access private
     * @return void
     */
    private static function pruneDeadFlowState(): void {
        foreach(self::$scopes as $flow=>$scope)
            if(!ExecutionFlow::alive($flow))
                unset(self::$scopes[$flow]);
        foreach(self::$sessions as $key=>$session) {
            // 键结构: 实例哈希|执行流|请求作用域
            $flow=explode('|',$key,3)[1]??'';
            if($flow!==''&&!ExecutionFlow::alive($flow)) {
                $session->release();
                unset(self::$sessions[$key]);
            }
        }
    }

    /**
     * 当前 Db 实例 + 执行流的会话键
     *
     * @access private
     * @return string
     */
    private function sessionKey(): string {
        return spl_object_hash($this).'|'.self::contextKey().'|'.(self::$scopes[self::contextKey()]??'');
    }

    /**
     * 当前执行流标识
     *
     * - Fiber、Swoole 协程、OpenSwoole 协程与主流程各自独立
     *
     * @access private
     * @return string
     */
    private static function contextKey(): string {
        return ExecutionFlow::key();
    }

    /**
     * 构造方法
     *
     * @access public
     * @param ConnectionManagerInterface $manager 连接管理器
     * @param SqlCompilerInterface|null $compiler SQL 编译器
     * @param array<QueryMiddlewareInterface> $middlewares 中间件数组
     */
    public function __construct(
        ConnectionManagerInterface $manager,
        ?SqlCompilerInterface $compiler=null,
        array $middlewares=array()
    ) {
        $this->manager=$manager;
        $this->compiler=$compiler??new MysqlCompiler();
        $this->middlewares=$middlewares;
    }

    /**
     * 从框架配置创建数据库入口
     *
     * - 按名称选择配置文件中 database.connections.{name} 对应的连接
     * - $config 可覆盖所选连接的任意配置项(也可全量手动配置)
     * - $config['dialect'] / $config['compiler'] 为方言/编译器类名(class-string), 未指定默认 MySQL
     *
     * @access public
     * @param string $name 连接名称(默认 default)
     * @param array<string,mixed> $config 连接配置覆盖项
     * @return static
     * @throws ConfigException 指定连接未配置且未提供覆盖
     */
    public static function fromConfig(string $name='default',array $config=array()): static {
        $base=self::$config===null?array():self::$config->connection($name);
        if(empty($base)&&empty($config))
            throw new ConfigException('Database connection "'.$name.'" is not configured.',100801,array(
                'name'=>$name
            ));
        $merged=array_merge($base,$config);
        $middleware_config=self::$config===null?array():self::$config->middlewares();
        // 纯配置调用(无手动覆盖)按「连接名 + 连接配置 + 中间件配置」缓存单例:
        // - 同连接共享同一 Db → 同一连接池/编译器/方言, 连接真正复用
        // - 配置变化(含中间件实例)指纹随之变化, 自动失效重建
        // 手动覆盖($config 非空)视为一次性调用, 不缓存
        $cache_key=null;
        if(empty($config)) {
            $cache_key=$name.'|'.self::configFingerprint($merged).'|'.self::configFingerprint($middleware_config);
            if(isset(self::$instances[$cache_key]))
                return self::$instances[$cache_key];
        }
        $db_config=self::buildConfig($merged,$name);
        $factory=$db_config->sessionFactory();
        // 池经工厂创建, 携带配置的闲置上限
        $manager=new PdoConnectionManager($db_config->createPoolFactory()->create(),$factory);
        // 编译器可通过配置手动绑定, 未指定则使用 MySQL
        $compilerClass=$merged['compiler']??MysqlCompiler::class;
        // 类名不存在或未实现编译器接口在实例化前判定
        if(!is_string($compilerClass)||!is_a($compilerClass,SqlCompilerInterface::class,true))
            throw new ConfigException('Invalid compiler class.',100803,array(
                'class'=>$compilerClass
            ));
        $compiler=new $compilerClass();
        $middlewares=self::resolveMiddlewares($middleware_config);
        $instance=new static($manager,$compiler,$middlewares);
        if($cache_key!==null)
            self::$instances[$cache_key]=$instance;
        return $instance;
    }

    /**
     * 计算配置指纹(用于缓存键)
     *
     * - 标量/数组按值序列化, 对象按「类名 + 实例哈希」标记
     *   (实例变化即视为不同配置, 防止中间件实例差异被缓存掩盖)
     *
     * @access private
     * @param mixed $value 配置值
     * @return string 指纹
     */
    private static function configFingerprint(mixed $value): string {
        if(is_object($value))
            return 'obj:'.get_class($value).':'.spl_object_hash($value);
        if(!is_array($value))
            return serialize($value);
        $parts=array();
        foreach($value as $k=>$v)
            $parts[]=serialize($k).':'.self::configFingerprint($v);
        return '['.implode(',',$parts).']';
    }

    /**
     * 解析中间件配置
     *
     * - 支持类名(经数据库配置提供者解析, 可依赖注入)与已实例化对象
     * - 解析结果必须是 QueryMiddlewareInterface 实例
     *
     * @access private
     * @param array<class-string<QueryMiddlewareInterface>|QueryMiddlewareInterface> $middlewares 中间件配置(类名或实例列表)
     * @return QueryMiddlewareInterface[]
     * @throws ConfigException 中间件未实现 QueryMiddlewareInterface
     */
    private static function resolveMiddlewares(array $middlewares): array {
        $resolved=array();
        foreach($middlewares as $middleware) {
            if(is_string($middleware)) {
                if(self::$config===null)
                    throw new ConfigException('Middleware "'.$middleware.'" requires a database config provider.',100805,array(
                        'middleware'=>$middleware
                    ));
                $middleware=self::$config->resolveMiddleware($middleware);
            }
            if(!$middleware instanceof QueryMiddlewareInterface)
                throw new ConfigException('Invalid middleware.',100804,array(
                    'middleware'=>get_debug_type($middleware)
                ));
            $resolved[]=$middleware;
        }
        return $resolved;
    }

    /**
     * 从配置数组构建连接配置
     *
     * @access private
     * @param array<string,mixed> $config 连接配置
     * @param string $name 连接名称(错误消息用)
     * @return ConnectionConfig
     * @throws ConfigException port/pool 配置非法
     */
    private static function buildConfig(array $config,string $name): ConnectionConfig {
        $pool=$config['pool']??array();
        if(!is_array($pool))
            throw new ConfigException('Database connection "'.$name.'" option "pool" must be an array.',100806,array(
                'connection'=>$name,
                'key'=>'pool',
                'value'=>get_debug_type($pool)
            ));
        return new ConnectionConfig(
            $config['type']??'mysql',
            $config['host']??'localhost',
            self::intConfig($config,'port','port',$name,3306,1,65535),
            $config['user']??'',
            $config['password']??'',
            $config['dbname']??'',
            $config['charset']??'utf8mb4',
            $config['options']??array(),
            $config['prefix']??'',
            $config['dialect']??null,
            self::intConfig($pool,'max_idle','pool.max_idle',$name,20,0,null)
        );
    }

    /**
     * 读取整型连接配置项
     *
     * - 接受 int 与整数字符串; 缺省用默认值
     * - 类型不符或越界抛受控异常, 消息含连接名、配置键、实际值与期望范围
     *
     * @access private
     * @param array<string,mixed> $config 配置数组
     * @param string $key 配置键
     * @param string $label 错误消息中的配置键展示名
     * @param string $name 连接名称
     * @param int $default 缺省值
     * @param int $min 允许最小值(含)
     * @param int|null $max 允许最大值(含, 无上限时 null)
     * @return int
     * @throws ConfigException
     */
    private static function intConfig(
        array $config,
        string $key,
        string $label,
        string $name,
        int $default,
        int $min,
        ?int $max
    ): int {
        if(!array_key_exists($key,$config))
            return $default;
        $value=$config[$key];
        if(is_int($value))
            $int=$value;
        elseif(is_string($value)&&ctype_digit($value))
            $int=(int)$value;
        else
            $int=null;
        $range=$max!==null?'between '.$min.' and '.$max:'not less than '.$min;
        if($int===null||$int<$min||($max!==null&&$int>$max))
            throw new ConfigException(
                'Database connection "'.$name.'" option "'.$label.'" must be an integer '.$range.'.',
                100806,
                array(
                    'connection'=>$name,
                    'key'=>$label,
                    'value'=>is_scalar($value)?var_export($value,true):get_debug_type($value)
                )
            );
        return $int;
    }

    /**
     * 执行查询
     *
     * @access public
     * @param QueryInterface $query 查询对象
     * @return ResultInterface
     */
    public function query(QueryInterface $query): ResultInterface {
        $context=new QueryContext($query);
        $coordinator=new QueryCoordinator($context,$this->manager,$this->compiler,$this->middlewares);
        // 事务中传入绑定会话(复用不借还池), 否则走连接池, 单一流水线
        return $coordinator->query(new QueryStatementBuilder(),$this->currentSession());
    }

    /**
     * 执行原生 SQL
     *
     * - 适用于构建器无法表达的语句(DDL、SHOW、SET 等)
     * - 同样经过中间件链, 事务中复用当前会话
     *
     * @access public
     * @param string $sql SQL
     * @param array<mixed> $params 绑定参数
     * @return ResultInterface
     */
    public function raw(string $sql,array $params=array()): ResultInterface {
        $statement=new CompiledStatement($sql,$params);
        // 原生 SQL 无语句类型, 按首关键字判定读写; 会话状态修改型需标记脏
        $queryType=self::isWriteSql($sql)?QueryType::WRITE:QueryType::READ;
        $modifiesSession=self::modifiesSessionState($sql);
        // 原生 SQL 不携带查询对象, 上下文记录原生 SQL 供中间件读取
        $context=new QueryContext(null,$queryType,$sql);
        $coordinator=new QueryCoordinator($context,$this->manager,$this->compiler,$this->middlewares);
        // 事务中传入绑定会话(复用不借还池), 否则走连接池, 单一流水线
        return $coordinator->raw($statement,$this->currentSession(),$modifiesSession);
    }

    /**
     * 去除 SQL 前导空白与普通注释, 解开前导可执行注释
     *
     * - 支持 `/*..*\/`、`--` 行注释与 `#` 行注释
     * - MySQL 可执行注释 `/*!...*\/` 参与执行, 仅去除标记与版本号, 保留内容供关键字判定
     *
     * @access private
     * @param string $sql SQL
     * @return string 去除后的 SQL
     */
    private static function stripLeadingComments(string $sql): string {
        while(true) {
            $sql=ltrim($sql);
            if($sql==='')
                return '';
            // 可执行注释内容实际生效: 去掉标记与可选版本号后继续判定
            if(str_starts_with($sql,'/*!')) {
                $end=strpos($sql,'*/',3);
                $content=substr($sql,3,$end===false?null:$end-3);
                $content=(string)preg_replace('/^(?:\d{5,6})?\s*/','',$content,1);
                $rest=$end===false?'':substr($sql,$end+2);
                if(trim($content)==='') {
                    $sql=$rest;
                    continue;
                }
                $sql=$content.' '.$rest;
                continue;
            }
            if(str_starts_with($sql,'/*')) {
                $end=strpos($sql,'*/',2);
                if($end===false)
                    return '';
                $sql=substr($sql,$end+2);
                continue;
            }
            if((str_starts_with($sql,'--')&&(strlen($sql)===2||ctype_space($sql[2])||ord($sql[2])<32))
                ||str_starts_with($sql,'#')) {
                $end=strpos($sql,"\n");
                if($end===false)
                    return '';
                $sql=substr($sql,$end+1);
                continue;
            }
            return $sql;
        }
    }

    /**
     * 判断原生 SQL 是否为写语句(按首关键字)
     *
     * - `WITH` 前缀按 CTE 后的主语句 DML 关键字判定
     *
     * @access private
     * @param string $sql SQL
     * @return bool
     */
    private static function isWriteSql(string $sql): bool {
        $sql=self::stripLeadingComments($sql);
        if(preg_match(
            '/^(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE|GRANT|REVOKE|SET|USE|LOCK|UNLOCK|LOAD)\b/i',
            $sql
        )===1)
            return true;
        if(preg_match('/^WITH\b/i',$sql)===1)
            return self::cteMainStatementIsWrite($sql);
        return false;
    }

    /**
     * 判断 WITH 子句后的主语句是否为写语句
     *
     * - 跳过括号内 CTE 定义、字符串、带引号标识符与注释, 只看顶层第一个 DML 关键字
     *
     * @access private
     * @param string $sql 已去除前导注释的 SQL
     * @return bool
     */
    private static function cteMainStatementIsWrite(string $sql): bool {
        $length=strlen($sql);
        $depth=0;
        $i=0;
        while($i<$length) {
            $char=$sql[$i];
            if(ctype_space($char)) {
                $i++;
                continue;
            }
            // 字符串与带引号标识符
            if($char==="'"||$char==='"'||$char==='`') {
                $quote=$char;
                $i++;
                while($i<$length) {
                    if($quote!=='`'&&$sql[$i]==='\\') {
                        $i+=2;
                        continue;
                    }
                    if($sql[$i]===$quote) {
                        // 连续两个引号视为转义
                        if($quote!=='`'&&$i+1<$length&&$sql[$i+1]===$quote) {
                            $i+=2;
                            continue;
                        }
                        $i++;
                        break;
                    }
                    $i++;
                }
                continue;
            }
            // 块注释; 可执行注释内容参与执行, 只跳过标记与版本号
            if($char==='/'&&$i+1<$length&&$sql[$i+1]==='*') {
                if($i+2<$length&&$sql[$i+2]==='!') {
                    $i+=3;
                    while($i<$length&&ctype_digit($sql[$i]))
                        $i++;
                    continue;
                }
                $end=strpos($sql,'*/',$i+2);
                $i=$end===false?$length:$end+2;
                continue;
            }
            // 行注释: MySQL 的 -- 只有后跟空白或控制字符时才是注释
            if(($char==='-'&&$i+1<$length&&$sql[$i+1]==='-'
                &&($i+2>=$length||ctype_space($sql[$i+2])||ord($sql[$i+2])<32))||$char==='#') {
                $end=strpos($sql,"\n",$i+1);
                $i=$end===false?$length:$end+1;
                continue;
            }
            if($char==='(') {
                $depth++;
                $i++;
                continue;
            }
            if($char===')') {
                if($depth>0)
                    $depth--;
                $i++;
                continue;
            }
            if($depth===0&&(ctype_alpha($char)||$char==='_')) {
                $start=$i;
                while($i<$length&&(ctype_alnum($sql[$i])||$sql[$i]==='_'||$sql[$i]==='$'))
                    $i++;
                $word=strtoupper(substr($sql,$start,$i-$start));
                if($word==='UPDATE'||$word==='DELETE'||$word==='INSERT'||$word==='REPLACE')
                    return true;
                if($word==='SELECT')
                    return false;
                continue;
            }
            $i++;
        }
        return false;
    }

    /**
     * 判断原生 SQL 是否修改会话状态(归还连接池时须丢弃, 避免污染)
     *
     * - SET/USE/LOCK 变更会话变量与当前库; CREATE TEMPORARY 建立会话级临时表
     * - BEGIN/START TRANSACTION/COMMIT/ROLLBACK/SAVEPOINT/RELEASE 变更事务状态,
     *   同样不能把连接直接归还连接池复用
     *
     * @access private
     * @param string $sql SQL
     * @return bool
     */
    private static function modifiesSessionState(string $sql): bool {
        return preg_match(
            '/^(SET|USE|LOCK|UNLOCK|CREATE\s+TEMPORARY|BEGIN|START\s+TRANSACTION|COMMIT|ROLLBACK|SAVEPOINT|RELEASE\s+SAVEPOINT)\b/i',
            self::stripLeadingComments($sql)
        )===1;
    }

    /**
     * 事务作用域
     *
     * - 事务独占会话就地绑定到本实例: 回调内所有查询(含经本实例的模型写入)
     *   在同一会话上执行, 事务可跨模型覆盖
     * - 支持嵌套, 嵌套事务通过保存点模拟
     * - 回调抛出任何异常, 或直接返回失败 Result 时自动回滚
     * - 失败 Result 回滚后仍作为返回值, 不额外抛出异常
     * - 结束后恢复原会话(外层手动事务不受影响)
     *
     * @access public
     * @param callable $callback 回调(callable(Db $db): mixed)
     * @return mixed 回调返回值
     * @throws Throwable
     */
    public function transaction(callable $callback): mixed {
        $previous=$this->currentSession();
        $session=$previous;
        if($session===null) {
            $session=$this->manager->getExclusiveConnection();
            $this->setCurrentSession($session);
        }
        try {
            $tx=$session->getTransactionExecutor();
            $context=$session->getTransactionContext();
            $entry_level=$context->getLevel();
            $tx->begin();
            try {
                $result=$callback($this);
                // 回调内可能已手动提交/回滚, 仅在仍活跃时收尾
                if($context->isActive()) {
                    // 回调遗留未闭合的手动事务层: 静默提交只提交一层、剩余层随会话释放被回滚, 必须整体失败
                    if($context->getLevel()>$entry_level+1)
                        throw new TransactionException(
                            'Transaction callback left '.($context->getLevel()-$entry_level-1).
                            ' unclosed transaction layer(s); the scope has been rolled back.',
                            100607,
                            array('entry_level'=>$entry_level,'current_level'=>$context->getLevel())
                        );
                    // 直接返回失败 Result 视为事务失败, 避免部分写入被提交
                    if($result instanceof ResultInterface&&!$result->isSuccess())
                        $tx->rollback();
                    else
                        $tx->commit();
                }
                return $result;
            } catch(Throwable $e) {
                if($context->isActive()&&$context->getLevel()>$entry_level) {
                    try {
                        // 回滚到进入时的级别: 嵌套加入外层事务时不破坏外层
                        while($context->getLevel()>$entry_level)
                            $tx->rollback();
                    } catch(Throwable) {
                        // 回滚失败后事务状态未知, 标记污染: 归还连接池时丢弃, 不复用
                        $session->markDirty();
                    }
                }
                throw $e;
            }
        } finally {
            if($previous===null&&$this->currentSession()!==null) {
                $this->currentSession()->release();
                $this->setCurrentSession(null);
            }
        }
    }

    /**
     * 手动开启事务(本实例后续查询在事务会话上执行)
     *
     * @access public
     * @return static
     */
    public function beginTransaction(): static {
        if($this->currentSession()===null)
            $this->setCurrentSession($this->manager->getExclusiveConnection());
        $this->currentSession()->getTransactionExecutor()->begin();
        return $this;
    }

    /**
     * 提交手动开启的事务
     *
     * - 手动作用域可能嵌套开启多层, 提交时关闭全部未闭合层
     * - 无活动事务会话时抛出(与底层执行器一致), 不静默 no-op
     *
     * @access public
     * @return void
     * @throws TransactionException 无活动事务
     * @throws Throwable
     */
    public function commit(): void {
        $session=$this->currentSession();
        if($session===null)
            throw new TransactionException('Transaction has not been started.',100604);
        if($session!==null) {
            try {
                $tx=$session->getTransactionExecutor();
                $context=$session->getTransactionContext();
                while($context->isActive())
                    $tx->commit();
            } catch(Throwable $e) {
                $this->failManualTransaction($session,$e);
            }
            $session->release();
            $this->setCurrentSession(null);
        }
    }

    /**
     * 回滚手动开启的事务
     *
     * - 手动作用域可能嵌套开启多层, 回滚时关闭全部未闭合层
     * - 无活动事务会话时抛出(与底层执行器一致), 不静默 no-op
     *
     * @access public
     * @return void
     * @throws TransactionException 无活动事务
     * @throws Throwable
     */
    public function rollBack(): void {
        $session=$this->currentSession();
        if($session===null)
            throw new TransactionException('Transaction has not been started.',100604);
        if($session!==null) {
            try {
                $tx=$session->getTransactionExecutor();
                $context=$session->getTransactionContext();
                while($context->isActive())
                    $tx->rollback();
            } catch(Throwable $e) {
                $this->failManualTransaction($session,$e);
            }
            $session->release();
            $this->setCurrentSession(null);
        }
    }

    /**
     * 手动事务失败后的清理
     *
     * - 事务状态未知时标记会话为脏并解除绑定
     * - 释放会话会触发残留事务回滚, 回滚失败由会话自行标记
     *
     * @access private
     * @param ConnectionSessionInterface $session 会话
     * @param Throwable $exception 原始异常
     * @return never
     */
    private function failManualTransaction(ConnectionSessionInterface $session,Throwable $exception): never {
        $session->markDirty();
        $session->release();
        $this->setCurrentSession(null);
        throw $exception;
    }

    /**
     * 获取当前事务上下文
     *
     * @access public
     * @return TransactionContextInterface|null
     */
    public function getTransactionContext(): ?TransactionContextInterface {
        return $this->currentSession()?->getTransactionContext();
    }

}
