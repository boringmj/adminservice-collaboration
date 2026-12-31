<?php

namespace Tests;

use PDOException;
use PHPUnit\Framework\TestCase;

use base\Database\Connection\PdoConnectionManager;
use base\Database\Connection\PdoConnectionPool;
use base\Database\Connection\PdoConnectionSession;
use base\Database\Db;
use base\Database\Exception\QueryException;
use base\Database\Query\Query;
use base\Database\Query\QueryBuilder;
use base\Database\Sql\Builder\QueryStatementBuilder;
use base\Database\Sql\Compiler\CompiledStatement;
use base\Database\Sql\Compiler\CompilerContext;
use base\Database\Sql\Compiler\MysqlCompiler;
use base\Database\Sql\Dialect\MysqlDialect;
use Tests\Fixtures\FakePdo;

/**
 * DBAL 高风险与低风险修复回归测试
 *
 * - 覆盖更新/删除拒绝不支持子句、插入表别名、反引号字段取值与最近执行 SQL
 */
class DbalHighLowFixTest extends TestCase {

    /**
     * 编译查询对象
     *
     * @access private
     * @param Query $query 查询对象
     * @param string $prefix 表前缀
     * @return CompiledStatement
     */
    private function compile(Query $query,string $prefix=''): CompiledStatement {
        $context=new CompilerContext(new MysqlDialect(),null,$prefix);
        $builder=new QueryStatementBuilder();
        $compiler=new MysqlCompiler();
        return $compiler->compile($builder->build($query),$context);
    }

    /**
     * 创建基于 FakePdo 的数据库入口
     *
     * @access private
     * @param FakePdo $pdo 假连接
     * @return Db
     */
    private function createDb(FakePdo $pdo): Db {
        $factory=function() use ($pdo) {
            return new PdoConnectionSession($pdo,new MysqlDialect());
        };
        $manager=new PdoConnectionManager(new PdoConnectionPool($factory),$factory);
        return new Db($manager);
    }

    /**
     * 断言写语句带不支持子句时在编译期抛 QueryException
     *
     * @access private
     * @param string $clause 子句名称
     * @param Query $query 查询对象
     * @return void
     */
    private function assertWriteClauseRejected(string $clause,Query $query): void {
        try {
            $this->compile($query);
            $this->fail('Expected QueryException for '.$clause);
        } catch(QueryException $e) {
            $this->assertSame('Unsupported clause for this statement type.',$e->getMessage(),$clause);
            $this->assertStringContainsString(strtoupper($clause),$e->getData()['clause']??'',$clause);
        }
    }

    /**
     * 测试更新语句拒绝不支持子句
     * @return void
     */
    public function testUpdateRejectsUnsupportedClauses(): void {
        $base=fn(): Query => Query::update(['name'=>'b'])->from('users')->where('id',1);
        $this->assertWriteClauseRejected('limit',$base()->limit(10));
        $this->assertWriteClauseRejected('offset',$base()->offset(5));
        $this->assertWriteClauseRejected('join',$base()->join('inner','orders o',[
            ['users.id','=','orders.user_id'],
        ]));
        $this->assertWriteClauseRejected('order',$base()->order('id'));
        $this->assertWriteClauseRejected('group',$base()->group('id'));
        $this->assertWriteClauseRejected('distinct',$base()->distinct());
    }

    /**
     * 测试删除语句拒绝不支持子句
     * @return void
     */
    public function testDeleteRejectsUnsupportedClauses(): void {
        $base=fn(): Query => Query::delete()->from('users')->where('id',1);
        $this->assertWriteClauseRejected('limit',$base()->limit(10));
        $this->assertWriteClauseRejected('offset',$base()->offset(5));
        $this->assertWriteClauseRejected('join',$base()->join('left','orders o',[
            ['users.id','=','orders.user_id'],
        ]));
        $this->assertWriteClauseRejected('order',$base()->order('id','DESC'));
        $this->assertWriteClauseRejected('group',$base()->group('id'));
        $this->assertWriteClauseRejected('distinct',$base()->distinct());
    }

    /**
     * 测试合法更新与删除的编译结果不变
     * @return void
     */
    public function testLegalUpdateAndDeleteUnchanged(): void {
        $update=$this->compile(Query::update(['name'=>'b'])->from('users')->where('id',1));
        $this->assertSame('UPDATE `users` SET `name` = ? WHERE `id` = ?',$update->getSql());
        $this->assertSame(['b',1],$update->getParams());
        $delete=$this->compile(Query::delete()->from('users')->where('id',1));
        $this->assertSame('DELETE FROM `users` WHERE `id` = ?',$delete->getSql());
        $this->assertSame([1],$delete->getParams());
    }

    /**
     * 测试插入语句同样拒绝不支持的查询子句
     * @return void
     */
    public function testInsertRejectsUnsupportedClauses(): void {
        $this->assertWriteClauseRejected('limit',Query::insert(['name'=>'a'])->from('users')->limit(1));
        $this->assertWriteClauseRejected('order',Query::insert(['name'=>'a'])->from('users')->order('id'));
        $this->assertWriteClauseRejected('join',Query::insert(['name'=>'a'])->from('users')->join('inner','orders o',[
            ['users.id','=','orders.user_id'],
        ]));
    }

    /**
     * 测试插入忽略表别名并保留表前缀
     * @return void
     */
    public function testInsertStripsTableAlias(): void {
        $statement=$this->compile(Query::insert(['name'=>'a'])->from('users u'));
        $this->assertSame('INSERT INTO `users` (`name`) VALUES (?)',$statement->getSql());
        $this->assertSame(['a'],$statement->getParams());
        $statement=$this->compile(Query::insert(['name'=>'a'])->from('users','u'),'pre_');
        $this->assertSame('INSERT INTO `pre_users` (`name`) VALUES (?)',$statement->getSql());
    }

    /**
     * 测试查询构建器插入带别名的表时生成合法 SQL
     * @return void
     */
    public function testQueryBuilderInsertWithAliasedTable(): void {
        $pdo=new FakePdo();
        $pdo->affectedRows=1;
        $builder=new QueryBuilder($this->createDb($pdo),'users u');
        $builder->insert(['name'=>'a']);
        $this->assertSame('INSERT INTO `users` (`name`) VALUES (?)',$pdo->executed[0]);
    }

    /**
     * 测试 value/pluck 对反引号字段名去除反引号后取值
     * @return void
     */
    public function testValueAndPluckStripBackticks(): void {
        $pdo=new FakePdo();
        $pdo->selectRows=[['name'=>'a']];
        $builder=new QueryBuilder($this->createDb($pdo),'users');
        $this->assertSame('a',$builder->value('`name`'));
        $this->assertSame('SELECT `name` FROM `users` LIMIT 1',$pdo->executed[0]);
        $pdo->selectRows=[['name'=>'a'],['name'=>'b']];
        $this->assertSame(['a','b'],(new QueryBuilder($this->createDb($pdo),'users'))->pluck('`name`'));
        $pdo->selectRows=[['name'=>'c']];
        $this->assertSame(
            'c',
            (new QueryBuilder($this->createDb($pdo),'users','u'))->value('`u`.`name`')
        );
    }

    /**
     * 测试 result() 更新最近执行结果供 getSql 读取
     * @return void
     */
    public function testResultUpdatesLastResult(): void {
        $pdo=new FakePdo();
        $pdo->selectRows=[['id'=>1]];
        $builder=new QueryBuilder($this->createDb($pdo),'users');
        $result=$builder->where('id',1)->result();
        $this->assertSame('SELECT * FROM `users` WHERE `id` = ?',$builder->getSql());
        $this->assertSame($result->getSql(),$builder->getSql());
    }

    /**
     * 测试 insert() 更新最近执行结果供 getSql 读取
     * @return void
     */
    public function testInsertUpdatesLastResult(): void {
        $pdo=new FakePdo();
        $pdo->affectedRows=1;
        $builder=new QueryBuilder($this->createDb($pdo),'users');
        $builder->insert(['name'=>'a']);
        $this->assertSame('INSERT INTO `users` (`name`) VALUES (?)',$builder->getSql());
    }

    /**
     * 测试查询执行失败时 QueryException 保留原始 PDOException 与错误文本
     * @return void
     */
    public function testQueryBuilderFailurePreservesPdoException(): void {
        $pdo=new FakePdo();
        $pdo->error='syntax error';
        $builder=new QueryBuilder($this->createDb($pdo),'users');
        try {
            $builder->get();
            $this->fail('执行失败应抛出 QueryException');
        } catch(QueryException $e) {
            $previous=$e->getPrevious();
            $this->assertInstanceOf(PDOException::class,$previous);
            if($previous instanceof PDOException)
                $this->assertSame('syntax error',$previous->getMessage());
            $this->assertSame('syntax error',$e->getMessage());
            $this->assertSame('syntax error',$e->getData()['error']??null);
        }
    }

}
