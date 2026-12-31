<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use base\Database\Exception\QueryException;
use base\Database\Query\Query;
use base\Database\Sql\Builder\QueryStatementBuilder;
use base\Database\Sql\Compiler\CompiledStatement;
use base\Database\Sql\Compiler\CompileModeSet;
use base\Database\Sql\Compiler\CompilerContext;
use base\Database\Sql\Compiler\MysqlCompiler;
use base\Database\Sql\Definition\Field;
use base\Database\Sql\Definition\Join;
use base\Database\Sql\Definition\StatementDefinition;
use base\Database\Sql\Definition\Table;
use base\Database\Sql\Definition\Where;
use base\Database\Sql\Dialect\MysqlDialect;
use base\Database\Type\JoinType;
use base\Database\Type\LockType;
use base\Database\Type\Operator;
use base\Database\Type\OrderDirection;
use base\Database\Type\QueryType;
use base\Database\Type\StatementType;

/**
 * DBAL / ORM 常量枚举兼容测试
 */
class DatabaseEnumTest extends TestCase {

    /**
     * 编译查询对象
     *
     * @access private
     * @param Query $query 查询对象
     * @return CompiledStatement
     * @throws QueryException
     */
    private function compile(Query $query): CompiledStatement {
        $context=new CompilerContext(new MysqlDialect(),new CompileModeSet(0),'');
        $builder=new QueryStatementBuilder();
        $compiler=new MysqlCompiler();
        return $compiler->compile($builder->build($query),$context);
    }

    /**
     * 测试: 操作符枚举与字符串字面量兼容
     *
     * @return void
     */
    public function testOperatorEnumAndStringCompatibility(): void {
        $statement=$this->compile(Query::select()->from('users')->where('age',18,Operator::GTE));
        $this->assertSame('SELECT * FROM `users` WHERE `age` >= ?',$statement->getSql());
        $statement=$this->compile(Query::select()->from('users')->where('name','张%','like'));
        $this->assertSame('SELECT * FROM `users` WHERE `name` LIKE ?',$statement->getSql());
        $statement=$this->compile(Query::select()->from('users')->where('age',18,Operator::EQ_ALT));
        $this->assertSame('SELECT * FROM `users` WHERE `age` = ?',$statement->getSql());
        $statement=$this->compile(Query::select()->from('users')->where('deleted_at',null,Operator::EQ));
        $this->assertSame('SELECT * FROM `users` WHERE `deleted_at` IS NULL',$statement->getSql());
        $statement=$this->compile(Query::select()->from('users')->where('deleted_at',null,Operator::NEQ));
        $this->assertSame('SELECT * FROM `users` WHERE `deleted_at` IS NOT NULL',$statement->getSql());
        $statement=$this->compile(Query::select()->from('users')->whereIn('status',array(1,2)));
        $this->assertSame('SELECT * FROM `users` WHERE `status` IN (?, ?)',$statement->getSql());

        $where=Where::leaf(Field::column('name'),Operator::LIKE,'张%');
        $this->assertSame('LIKE',$where->getOperator());
        $where=Where::leaf(Field::column('status'),'in',array(1));
        $this->assertSame('IN',$where->getOperator());
    }

    /**
     * 测试: 非法操作符仍抛异常
     *
     * @return void
     */
    public function testInvalidOperatorThrows(): void {
        try {
            Query::select()->from('users')->where('age',18,'BOGUS');
            $this->fail('非法操作符应抛出异常');
        } catch(QueryException $e) {
            $this->assertSame('Unsupported where operator.',$e->getMessage());
            $this->assertSame('BOGUS',$e->getData()['operator']??null);
        }
    }

    /**
     * 测试: 关联类型枚举与字符串兼容
     *
     * @return void
     */
    public function testJoinTypeEnumAndStringCompatibility(): void {
        $statement=$this->compile(Query::select()->from('users','u')->join(
            JoinType::Left,
            'orders o',
            array(array('u.id',Operator::EQ,'orders.user_id'))
        ));
        $this->assertSame(
            'SELECT * FROM `users` `u` LEFT JOIN `orders` `o` ON `u`.`id` = `o`.`user_id`',
            $statement->getSql()
        );
        $statement=$this->compile(Query::select()->from('users','u')->join(
            'inner',
            'orders o',
            array(array('u.status',Operator::GTE,1))
        ));
        $this->assertSame(
            'SELECT * FROM `users` `u` INNER JOIN `orders` `o` ON `u`.`status` >= ?',
            $statement->getSql()
        );
        $join=new Join(JoinType::Left,Table::name('orders'),array(array(Field::column('id'),Operator::EQ,1)));
        $this->assertSame('left',$join->getType());
        $this->assertSame('LEFT JOIN',$join->getKeyword());
        $this->assertSame('=', $join->getConditions()[0][1]);
    }

    /**
     * 测试: 非法关联类型与关联操作符仍抛异常
     *
     * @return void
     */
    public function testInvalidJoinTypeThrows(): void {
        try {
            Query::select()->from('users')->join('sideways','orders',array(array('users.id','=','orders.user_id')));
            $this->fail('非法关联类型应抛出异常');
        } catch(QueryException $e) {
            $this->assertSame('Unsupported join type.',$e->getMessage());
            $this->assertSame('sideways',$e->getData()['type']??null);
        }
    }

    /**
     * 测试: 非法关联操作符仍抛异常
     *
     * @return void
     */
    public function testInvalidJoinOperatorThrows(): void {
        try {
            Query::select()->from('users')->join(JoinType::Inner,'orders',array(array('users.id','BOGUS','orders.user_id')));
            $this->fail('非法关联操作符应抛出异常');
        } catch(QueryException $e) {
            $this->assertSame('Unsupported join operator.',$e->getMessage());
            $this->assertSame('BOGUS',$e->getData()['operator']??null);
        }
    }

    /**
     * 测试: 排序方向枚举与字符串兼容
     *
     * @return void
     */
    public function testOrderDirectionEnumAndStringCompatibility(): void {
        $statement=$this->compile(Query::select()->from('users')->order('id',OrderDirection::DESC));
        $this->assertSame('SELECT * FROM `users` ORDER BY `id` DESC',$statement->getSql());
        $statement=$this->compile(Query::select()->from('users')->orderBy('id','asc'));
        $this->assertSame('SELECT * FROM `users` ORDER BY `id` ASC',$statement->getSql());
        $query=Query::select()->from('users')->order('id',OrderDirection::DESC);
        $order=$query->getOrder();
        $this->assertSame('DESC',$order[0][1]);
    }

    /**
     * 测试: 非法排序方向仍抛异常
     *
     * @return void
     */
    public function testInvalidOrderDirectionThrows(): void {
        try {
            Query::select()->from('users')->order('id','sideways');
            $this->fail('非法排序方向应抛出异常');
        } catch(QueryException $e) {
            $this->assertSame('Invalid order direction.',$e->getMessage());
            $this->assertSame('SIDEWAYS',$e->getData()['direction']??null);
        }
    }

    /**
     * 测试: 语句类型枚举与整数兼容, 公开访问器仍返回整数
     *
     * @return void
     */
    public function testStatementTypeEnumAndIntCompatibility(): void {
        $this->assertSame(1,StatementType::SELECT->value);
        $query=Query::select();
        $this->assertSame(StatementType::SELECT->value,$query->getType());
        $query=Query::select()->from('users')->type(StatementType::COUNT);
        $this->assertSame(StatementType::COUNT->value,$query->getType());
        $statement=$this->compile($query);
        $this->assertSame('SELECT COUNT(*) AS `__count` FROM `users`',$statement->getSql());
        $query=Query::select()->from('users')->type(StatementType::FIND);
        $this->assertSame('SELECT * FROM `users` LIMIT 1',$this->compile($query)->getSql());
        $query=Query::select()->from('users')->type(StatementType::UPDATE->value);
        $this->assertSame(5,$query->getType());
        $definition=new StatementDefinition(StatementType::DELETE);
        $this->assertSame(StatementType::DELETE->value,$definition->getType());
    }

    /**
     * 测试: 非法语句类型仍抛异常
     *
     * @return void
     */
    public function testInvalidStatementTypeThrows(): void {
        try {
            $this->compile(Query::select()->from('users')->type(99));
            $this->fail('非法语句类型应抛出异常');
        } catch(QueryException $e) {
            $this->assertSame('Invalid statement type.',$e->getMessage());
            $this->assertSame(99,$e->getData()['type']??null);
        }
    }

    /**
     * 测试: 行锁类型枚举与字符串兼容, 访问器仍返回字符串
     *
     * @return void
     */
    public function testLockTypeEnumAndStringCompatibility(): void {
        $this->assertSame('shared',LockType::Shared->value);
        $this->assertSame('update',LockType::Update->value);
        $query=Query::select()->from('users')->where('id',1)->lock(LockType::Shared);
        $this->assertSame('shared',$query->getLock());
        $this->assertSame(
            'SELECT * FROM `users` WHERE `id` = ? LOCK IN SHARE MODE',
            $this->compile($query)->getSql()
        );
        $query=Query::select()->from('users')->where('id',1)->lock(LockType::Update);
        $this->assertSame(
            'SELECT * FROM `users` WHERE `id` = ? FOR UPDATE',
            $this->compile($query)->getSql()
        );
        $query=Query::select()->from('users')->where('id',1)->lock('SHARED');
        $this->assertSame('shared',$query->getLock());
        $definition=new StatementDefinition(StatementType::SELECT,lock:LockType::Update);
        $this->assertSame('update',$definition->getLock());
        $definition=new StatementDefinition(StatementType::SELECT,lock:'SHARED');
        $this->assertSame('shared',$definition->getLock());
    }

    /**
     * 测试: 语句定义构造拒绝非法行锁类型
     *
     * @return void
     */
    public function testStatementDefinitionInvalidLockThrows(): void {
        try {
            new StatementDefinition(StatementType::SELECT,lock:'sideways');
            $this->fail('非法行锁类型应抛出异常');
        } catch(QueryException $e) {
            $this->assertSame('Invalid lock type.',$e->getMessage());
            $this->assertSame('sideways',$e->getData()['type']??null);
        }
    }

    /**
     * 测试: 非法行锁类型仍抛异常
     *
     * @return void
     */
    public function testInvalidLockTypeThrows(): void {
        try {
            Query::select()->from('users')->lock('sideways');
            $this->fail('非法行锁类型应抛出异常');
        } catch(QueryException $e) {
            $this->assertSame('Invalid lock type.',$e->getMessage());
            $this->assertSame('sideways',$e->getData()['type']??null);
        }
    }

    /**
     * 测试: 查询类型位掩码保留整数常量
     *
     * @return void
     */
    public function testQueryTypeBitmaskChangesNothing(): void {
        $this->assertSame(2,QueryType::READ);
        $this->assertSame(4,QueryType::WRITE);
        $this->assertSame(QueryType::READ|QueryType::WRITE,QueryType::READ_WRITE);
    }

}
