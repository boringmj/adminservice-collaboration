<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use base\Database\Connection\PdoConnectionManager;
use base\Database\Connection\PdoConnectionPool;
use base\Database\Connection\PdoConnectionSession;
use base\Database\Db;
use base\Database\Exception\QueryException;
use base\Database\Middleware\QueryHandlerInterface;
use base\Database\Middleware\QueryMiddlewareInterface;
use base\Database\Query\Query;
use base\Database\Query\QueryBuilder;
use base\Database\Query\QueryContextInterface;
use base\Database\Result\ResultInterface;
use base\Database\Sql\Builder\QueryStatementBuilder;
use base\Database\Sql\Compiler\CompiledStatement;
use base\Database\Sql\Compiler\CompilerContext;
use base\Database\Sql\Compiler\MysqlCompiler;
use base\Database\Sql\Compiler\NamingStrategyInterface;
use base\Database\Sql\Definition\Field;
use base\Database\Sql\Definition\StatementDefinition;
use base\Database\Sql\Definition\Table;
use base\Database\Sql\Definition\Where;
use base\Database\Sql\Dialect\MysqlDialect;
use base\Database\Type\QueryType;
use base\Database\Type\StatementType;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Fixtures\FakePdo;

/**
 * DBAL 中风险修复回归测试
 *
 * - 覆盖 BETWEEN 关联数组校验、非缓存入口事务会话释放、原生 SQL 可执行注释/CTE/LOAD 分类、
 *   别名限定字段命名策略
 */
class DbalMediumFixTest extends TestCase {

    /**
     * 每个测试前加载真实配置
     * @return void
     */
    protected function setUp(): void {
        load_framework_config();
    }

    /**
     * 每个测试后清理静态会话与实例缓存
     * @return void
     */
    protected function tearDown(): void {
        try {
            Db::releaseCurrentSessions();
        } catch(\Throwable) {
        }
        Db::clearInstances();
        load_framework_config();
    }

    /**
     * 编译查询对象
     *
     * @access private
     * @param Query $query 查询对象
     * @param string $prefix 表前缀
     * @param NamingStrategyInterface|null $naming 命名策略
     * @return CompiledStatement
     */
    private function compile(Query $query,string $prefix='',?NamingStrategyInterface $naming=null): CompiledStatement {
        $context=new CompilerContext(new MysqlDialect(),null,$prefix,$naming);
        $builder=new QueryStatementBuilder();
        $compiler=new MysqlCompiler();
        return $compiler->compile($builder->build($query),$context);
    }

    /**
     * 创建基于 FakePdo 的数据库入口
     *
     * @access private
     * @param FakePdo $pdo 假连接
     * @param NamingStrategyInterface|null $naming 命名策略
     * @return Db
     */
    private function createDb(FakePdo $pdo,?NamingStrategyInterface $naming=null): Db {
        $factory=function() use ($pdo,$naming) {
            return new PdoConnectionSession($pdo,new MysqlDialect(),'',$naming);
        };
        $manager=new PdoConnectionManager(new PdoConnectionPool($factory),$factory);
        return new Db($manager);
    }

    /**
     * 创建按会话工厂计数统计建连次数的数据库入口
     *
     * @access private
     * @param FakePdo $pdo 假连接
     * @param int $factoryCalls 会话工厂调用次数
     * @return Db
     */
    private function createTrackedDb(FakePdo $pdo,int &$factoryCalls): Db {
        $factory=function() use ($pdo,&$factoryCalls) {
            $factoryCalls++;
            return new PdoConnectionSession($pdo,new MysqlDialect());
        };
        $manager=new PdoConnectionManager(new PdoConnectionPool($factory),$factory);
        return new Db($manager);
    }

    /**
     * 执行原生 SQL 并记录每条语句的查询上下文类型
     *
     * @access private
     * @param array<string> $statements 原生 SQL 列表
     * @return array<int,int> 与输入顺序一致的 QueryType
     */
    private function rawQueryTypes(array $statements): array {
        $seen=array();
        $middleware=new class($seen) implements QueryMiddlewareInterface {
            private array $seen;
            public function __construct(array &$seen) {
                $this->seen=&$seen;
            }
            public function process(QueryContextInterface $context,QueryHandlerInterface $next): ResultInterface {
                $this->seen[]=$context->getQueryType();
                return $next->handle($context);
            }
        };
        $pdo=new FakePdo();
        $factory=function() use ($pdo) {
            return new PdoConnectionSession($pdo,new MysqlDialect());
        };
        $manager=new PdoConnectionManager(new PdoConnectionPool($factory),$factory);
        $db=new Db($manager,null,array($middleware));
        foreach($statements as $sql)
            $db->raw($sql);
        return $seen;
    }

    /**
     * 构造自定义命名策略(表名、别名、列名分别加不同前缀)
     *
     * @access private
     * @return NamingStrategyInterface
     */
    private function customNaming(): NamingStrategyInterface {
        return new class implements NamingStrategyInterface {
            public function table(string $name): string {
                return 't_'.$name;
            }
            public function column(string $name): string {
                return 'c_'.$name;
            }
            public function alias(string $name): string {
                return 'a_'.$name;
            }
        };
    }

    // ========== 1. BETWEEN 值校验 ==========

    /**
     * 测试 BETWEEN / NOT BETWEEN 拒绝非顺序数组与非法长度
     *
     * @return void
     */
    public function testBetweenRejectsAssociativeAndUnorderedValues(): void {
        $badValues=array(
            'assoc' => array('min'=>18,'max'=>60),
            'assoc-reverse' => array('max'=>60,'min'=>18),
            'numeric-reverse' => array(1=>18,0=>60),
            'short' => array(18),
            'long' => array(18,60,90),
            'not-array' => 18,
        );
        foreach(array('BETWEEN','NOT BETWEEN') as $operator) {
            foreach($badValues as $label=>$values) {
                try {
                    Query::select()->from('users')->where('age',$values,$operator);
                    $this->fail($operator.' 应拒绝 '.$label);
                } catch(QueryException $e) {
                    $this->assertSame('BETWEEN operator requires an ordered array of two values.',$e->getMessage(),$operator.' '.$label);
                    $this->assertSame($operator,$e->getData()['operator']??null,$operator.' '.$label);
                }
            }
        }
    }

    /**
     * 测试顺序键的 BETWEEN 值仍可正常编译
     *
     * @return void
     */
    public function testBetweenAcceptsOrderedList(): void {
        $statement=$this->compile(
            Query::select()->from('users')->where('age',array(0=>18,1=>60),'BETWEEN')
        );
        $this->assertSame('SELECT * FROM `users` WHERE `age` BETWEEN ? AND ?',$statement->getSql());
        $this->assertSame(array(18,60),$statement->getParams());
    }

    /**
     * 测试编译器对直接构造的非顺序 BETWEEN 条件仍抛出受控异常
     *
     * @return void
     */
    public function testCompilerRejectsUnorderedBetweenDefinition(): void {
        $where=Where::leaf(Field::column('age'),'BETWEEN',array(18,60));
        $value=new ReflectionProperty(Where::class,'value');
        $value->setAccessible(true);
        $value->setValue($where,array('min'=>18,'max'=>60));
        $definition=new StatementDefinition(
            StatementType::SELECT,
            Table::name('users'),
            array(),
            false,
            array(),
            $where
        );
        try {
            (new MysqlCompiler())->compile($definition,new CompilerContext(new MysqlDialect()));
            $this->fail('编译器应拒绝非顺序 BETWEEN 值');
        } catch(QueryException $e) {
            $this->assertSame('BETWEEN requires an ordered array of two values.',$e->getMessage());
            $this->assertSame('BETWEEN',$e->getData()['operator']??null);
        }
    }

    // ========== 2. 非缓存入口事务会话释放 ==========

    /**
     * 测试直接 new Db 的入口在请求边界释放未提交事务
     *
     * @return void
     */
    public function testReleaseCurrentSessionsCoversDirectDbInstance(): void {
        $pdo=new FakePdo();
        $db=$this->createDb($pdo);
        $db->beginTransaction();
        $this->assertTrue($db->getTransactionContext()?->isActive());

        Db::releaseCurrentSessions();
        $this->assertNull($db->getTransactionContext());
        $this->assertSame(array('begin','rollback'),$pdo->transactionCalls);
    }

    /**
     * 测试 fromConfig 带手动覆盖的非缓存入口同样在请求边界释放事务
     *
     * @return void
     */
    public function testReleaseCurrentSessionsCoversFromConfigOverrideInstance(): void {
        set_config(array(
            'database'=>array(
                'connections'=>array(
                    'default'=>array('type'=>'mysql','dbname'=>'main'),
                ),
            ),
        ));
        $db=Db::fromConfig('default',array('dbname'=>'override'));
        $pdo=new FakePdo();
        $session=new PdoConnectionSession($pdo,new MysqlDialect());
        $session->getTransactionExecutor()->begin();
        $bind=new ReflectionMethod(Db::class,'setCurrentSession');
        $bind->setAccessible(true);
        $bind->invoke($db,$session);
        $this->assertTrue($db->getTransactionContext()?->isActive());

        Db::releaseCurrentSessions();
        $this->assertNull($db->getTransactionContext());
        $this->assertSame(array('begin','rollback'),$pdo->transactionCalls);
    }

    // ========== 3. 原生 SQL 读写与会话状态判定 ==========

    /**
     * 测试 MySQL 可执行注释修改会话状态时连接被丢弃
     *
     * @return void
     */
    public function testExecutableCommentSessionModificationDiscardsConnection(): void {
        $statements=array(
            "/*!40101 SET NAMES utf8mb4*/",
            "/* hint */ /*!40101 SET NAMES utf8mb4*/",
            "/*!80000 SET SESSION sql_mode = 'STRICT_ALL_TABLES' */",
        );
        foreach($statements as $sql) {
            $pdo=new FakePdo();
            $factoryCalls=0;
            $db=$this->createTrackedDb($pdo,$factoryCalls);
            $db->raw($sql);
            $db->raw('SHOW TABLES');
            $this->assertSame(2,$factoryCalls,$sql);
        }
    }

    /**
     * 测试可执行注释、CTE 前缀 DML 与 LOAD DATA 的写语句判定
     *
     * @return void
     */
    public function testRawSqlWriteClassification(): void {
        $statements=array(
            "SELECT 1",
            "/*!40101 SET NAMES utf8mb4*/",
            "/*!50000 UPDATE users SET a = 1 */",
            "WITH cte AS (SELECT 1) UPDATE users SET a = 1",
            "WITH RECURSIVE cte (n) AS (SELECT 1) DELETE FROM users WHERE id = 1",
            "WITH cte AS (SELECT 1) INSERT INTO users (a) VALUES (1)",
            "WITH cte AS (SELECT 1--1) DELETE FROM users WHERE id = 1",
            "WITH cte AS (SELECT 1 -- comment\n) DELETE FROM users WHERE id = 1",
            "WITH cte AS (SELECT 1--1) SELECT * FROM cte",
            "WITH cte AS (SELECT 'UPDATE 1' AS s) SELECT * FROM cte",
            "WITH cte AS (SELECT 1 /* UPDATE */) SELECT * FROM cte",
            "LOAD DATA LOCAL INFILE 'x.csv' INTO TABLE users",
            "LOAD DATA INFILE 'x.csv' INTO TABLE users FIELDS TERMINATED BY ','",
        );
        $expected=array(
            QueryType::READ,
            QueryType::WRITE,
            QueryType::WRITE,
            QueryType::WRITE,
            QueryType::WRITE,
            QueryType::WRITE,
            QueryType::WRITE,
            QueryType::WRITE,
            QueryType::READ,
            QueryType::READ,
            QueryType::READ,
            QueryType::WRITE,
            QueryType::WRITE,
        );
        $this->assertSame($expected,$this->rawQueryTypes($statements));
    }

    // ========== 4. 别名限定字段命名策略 ==========

    /**
     * 测试自定义命名策略下别名限定字段按别名规则编译
     *
     * @return void
     */
    public function testQualifiedFieldForAliasedTableUsesAliasNamingStrategy(): void {
        $naming=$this->customNaming();
        $statement=$this->compile(
            Query::select()->from('users','u')
                ->field('users.id')
                ->where('users.id',1),
            '',
            $naming
        );
        $this->assertSame(
            'SELECT `a_u`.`c_id` FROM `t_users` `a_u` WHERE `a_u`.`c_id` = ?',
            $statement->getSql()
        );
        $this->assertSame(array(1),$statement->getParams());

        // 直接用别名限定字段同样按别名规则应用命名策略
        $statement=$this->compile(
            Query::select()->from('users','u')->field('u.id'),
            '',
            $naming
        );
        $this->assertSame('SELECT `a_u`.`c_id` FROM `t_users` `a_u`',$statement->getSql());

        // 无别名限定字段仍按表规则应用命名策略
        $statement=$this->compile(
            Query::select()->from('users')->field('users.id'),
            '',
            $naming
        );
        $this->assertSame('SELECT `t_users`.`c_id` FROM `t_users`',$statement->getSql());
    }

    /**
     * 测试关联查询中经别名重写的限定字段按别名规则编译
     *
     * @return void
     */
    public function testJoinQualifiedFieldsUseAliasNamingStrategy(): void {
        $naming=$this->customNaming();
        $statement=$this->compile(
            Query::select()->from('users','u')
                ->field('users.id')
                ->join('left','orders o',array(
                    array('users.id','=','orders.user_id'),
                )),
            '',
            $naming
        );
        $this->assertSame(
            'SELECT `a_u`.`c_id` FROM `t_users` `a_u` LEFT JOIN `t_orders` `a_o` ON `a_u`.`c_id` = `a_o`.`c_user_id`',
            $statement->getSql()
        );
    }

    /**
     * 测试经 Db 与 QueryBuilder 执行时别名限定字段与 FROM 别名一致
     *
     * @return void
     */
    public function testQueryBuilderQualifiedFieldUsesSessionNamingStrategy(): void {
        $pdo=new FakePdo();
        $db=$this->createDb($pdo,$this->customNaming());
        (new QueryBuilder($db,'users','u'))->field('users.id')->where('users.id',1)->get();
        $this->assertSame(
            'SELECT `a_u`.`c_id` FROM `t_users` `a_u` WHERE `a_u`.`c_id` = ?',
            $pdo->executed[0]
        );
    }

}
