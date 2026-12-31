<?php

namespace Tests\Fixtures;

use PDO;
use PDOException;
use PDOStatement;

use function array_key_exists;
use function array_shift;
use function count;
use function preg_match;

/**
 * 测试用假 PDO
 *
 * - 不建立真实连接, 记录调用供断言
 * - 可配置 SELECT 返回行、写语句受影响行数、执行错误、事务调用记录
 */
final class FakePdo extends PDO {

    /**
     * SELECT 语句返回的数据行
     * @var array
     */
    public array $selectRows=array();

    /**
     * SELECT 语句返回的数据行队列(按执行顺序依次弹出, 优先于 selectRows)
     * @var array
     */
    public array $selectRowsQueue=array();

    /**
     * 写语句受影响的行数
     * @var int
     */
    public int $affectedRows=0;

    /**
     * 设置后执行语句时抛出该错误
     * @var string|null
     */
    public ?string $error=null;

    /**
     * 第 N 次执行语句时抛错(从 1 开始计数), null 表示不启用
     * @var int|null
     */
    public ?int $errorOnExecution=null;

    /**
     * 设置后开始事务时抛出该错误
     * @var string|null
     */
    public ?string $beginError=null;

    /**
     * 设置后提交事务时抛出该错误
     * @var string|null
     */
    public ?string $commitError=null;

    /**
     * 设置后回滚事务时抛出该错误
     * @var string|null
     */
    public ?string $rollbackError=null;

    /**
     * 已执行语句计数
     * @var int
     */
    public int $executionCount=0;

    /**
     * 已执行的 SQL 列表
     * @var array
     */
    public array $executed=array();

    /**
     * 已绑定的参数
     * @var array
     */
    public array $bound=array();

    /**
     * 已绑定的参数类型
     * @var array
     */
    public array $boundTypes=array();

    /**
     * 事务调用记录(begin/commit/rollback)
     * @var array
     */
    public array $transactionCalls=array();

    /**
     * 无结果 SQL 调用记录(保存点等)
     * @var array
     */
    public array $execCalls=array();

    /**
     * 是否处于事务中
     * @var bool
     */
    public bool $inTransactionFlag=false;

    /**
     * 构造方法(不建立连接)
     */
    public function __construct() {
    }

    /**
     * 准备语句
     *
     * @access public
     * @param string $query SQL
     * @param array $options 选项
     * @return PDOStatement|false
     */
    public function prepare(string $query,array $options=array()): PDOStatement|false {
        $fake=$this;
        return new class($fake,$query) extends PDOStatement {

            private FakePdo $fake;

            private string $query;

            public array $bound=array();

            public array $boundTypes=array();

            public function __construct(FakePdo $fake,string $query) {
                $this->fake=$fake;
                $this->query=$query;
            }

            public function bindValue(object|string|int $param,mixed $value,int $type=PDO::PARAM_STR): bool {
                $this->bound[$param]=$value;
                $this->boundTypes[$param]=$type;
                return true;
            }

            public function execute(?array $params=null): bool {
                $this->fake->executionCount++;
                if($this->fake->error!==null)
                    throw new PDOException($this->fake->error);
                if($this->fake->errorOnExecution!==null&&$this->fake->executionCount===$this->fake->errorOnExecution)
                    throw new PDOException('Simulated execution failure.');
                $this->fake->executed[]=$this->query;
                // 跨语句合并绑定参数: 位置参数每条语句都从 1 开始,
                // 用递增键合并, 避免后执行的语句覆盖/丢弃先前语句的参数
                foreach($this->bound as $param=>$value) {
                    $key=$param;
                    while(array_key_exists($key,$this->fake->bound))
                        $key++;
                    $this->fake->bound[$key]=$value;
                }
                foreach($this->boundTypes as $param=>$type) {
                    $key=$param;
                    while(array_key_exists($key,$this->fake->boundTypes))
                        $key++;
                    $this->fake->boundTypes[$key]=$type;
                }
                return true;
            }

            public function columnCount(): int {
                // 写语句与真实 PDO 一样返回 0; SELECT/SHOW 等查询仍按结果集处理
                if(preg_match('/^\s*(?:INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE)\b/i',$this->query)===1)
                    return 0;
                // 以第一行列数近似结果集列数(空结果视为无列), 队列优先
                $rows=!empty($this->fake->selectRowsQueue)
                    ? $this->fake->selectRowsQueue[0]
                    : $this->fake->selectRows;
                return count($rows[0]??array());
            }

            public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args): array {
                if(!empty($this->fake->selectRowsQueue))
                    return array_shift($this->fake->selectRowsQueue);
                return $this->fake->selectRows;
            }

            public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0): mixed {
                return $this->fake->selectRows[0]??false;
            }

            public function rowCount(): int {
                return $this->fake->affectedRows;
            }

            public function closeCursor(): bool {
                return true;
            }

            public function errorInfo(): array {
                return $this->fake->error!==null?array('','',$this->fake->error):array();
            }
        };
    }

    /**
     * 开始事务
     *
     * @access public
     * @return bool
     */
    public function beginTransaction(): bool {
        $this->transactionCalls[]='begin';
        if($this->beginError!==null)
            throw new PDOException($this->beginError);
        $this->inTransactionFlag=true;
        return true;
    }

    /**
     * 提交事务
     *
     * @access public
     * @return bool
     */
    public function commit(): bool {
        $this->transactionCalls[]='commit';
        if($this->commitError!==null)
            throw new PDOException($this->commitError);
        $this->inTransactionFlag=false;
        return true;
    }

    /**
     * 回滚事务
     *
     * @access public
     * @return bool
     */
    public function rollBack(): bool {
        $this->transactionCalls[]='rollback';
        if($this->rollbackError!==null)
            throw new PDOException($this->rollbackError);
        $this->inTransactionFlag=false;
        return true;
    }

    /**
     * 是否处于事务中
     *
     * @access public
     * @return bool
     */
    public function inTransaction(): bool {
        return $this->inTransactionFlag;
    }

    /**
     * 执行无结果 SQL
     *
     * @access public
     * @param string $statement SQL
     * @return int|false
     */
    public function exec(string $statement): int|false {
        $this->execCalls[]=$statement;
        return 0;
    }

    /**
     * 获取最后插入的 ID
     *
     * @access public
     * @param string|null $name 序列名称
     * @return string|false
     */
    public function lastInsertId(?string $name=null): string|false {
        return '1';
    }

}
