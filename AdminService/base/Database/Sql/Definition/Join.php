<?php

namespace base\Database\Sql\Definition;

use base\Database\Exception\QueryException;
use base\Database\Type\JoinType;
use base\Database\Type\Operator;

use function in_array;
use function is_string;
use function strtolower;
use function strtoupper;

/**
 * 关联查询节点
 *
 * - 不可变值对象
 * - 关联条件为 [左字段, 操作符, 右字段或标量] 的数组
 */
final class Join {

    /**
     * 支持的关联类型
     * @var array<string,string>
     */
    public const TYPES=array(
        JoinType::Inner->value=>'INNER JOIN',
        JoinType::Left->value=>'LEFT JOIN',
        JoinType::Right->value=>'RIGHT JOIN',
        JoinType::Full->value=>'FULL JOIN',
    );

    /**
     * 关联类型(小写)
     * @var string
     */
    private string $type;

    /**
     * 关联表
     * @var Table
     */
    private Table $table;

    /**
     * 关联条件列表
     * @var array<int,array{0:Field,1:string,2:Field|scalar|Literal}>
     */
    private array $conditions;

    /**
     * 允许的操作符
     * @var list<string>
     */
    public const OPERATORS=array(
        Operator::EQ->value,
        Operator::NEQ->value,
        Operator::NEQ_ANSI->value,
        Operator::GT->value,
        Operator::LT->value,
        Operator::GTE->value,
        Operator::LTE->value,
        Operator::LIKE->value,
        Operator::NOT_LIKE->value,
    );

    /**
     * 构造方法
     *
     * @access public
     * @param JoinType|string $type 关联类型(枚举或 inner/left/right/full, 不区分大小写)
     * @param Table $table 关联表
     * @param array<array{0:Field,1:Operator|string,2:mixed}> $conditions 关联条件列表
     * @throws QueryException
     */
    public function __construct(JoinType|string $type,Table $table,array $conditions) {
        $type=$type instanceof JoinType?$type->value:strtolower($type);
        if(JoinType::tryFrom($type)===null)
            throw new QueryException('Unsupported join type.',100511,array(
                'type'=>$type
            ));
        if(empty($conditions))
            throw new QueryException('Join requires at least one condition.',100512);
        $normalized=array();
        foreach($conditions as $condition) {
            $operator=$condition[1]??null;
            if($operator instanceof Operator)
                $operator=$operator->value;
            elseif(is_string($operator))
                $operator=strtoupper($operator);
            else
                $operator=null;
            if($operator===null||!in_array($operator,self::OPERATORS,true))
                throw new QueryException('Unsupported join operator.',100512,array(
                    'condition'=>$condition
                ));
            $condition[1]=$operator;
            $normalized[]=$condition;
        }
        $this->type=$type;
        $this->table=$table;
        $this->conditions=$normalized;
    }

    /**
     * 获取关联类型(小写)
     *
     * @access public
     * @return string
     */
    public function getType(): string {
        return $this->type;
    }

    /**
     * 获取 SQL 关联关键字
     *
     * @access public
     * @return string
     */
    public function getKeyword(): string {
        return self::TYPES[$this->type];
    }

    /**
     * 获取关联表
     *
     * @access public
     * @return Table
     */
    public function getTable(): Table {
        return $this->table;
    }

    /**
     * 获取关联条件列表
     *
     * - 每个条件为 array{0: Field, 1: string, 2: Field|scalar|Literal}, 标量/Literal 右值在编译时作为参数绑定
     *
     * @access public
     * @return array<int,array{0:Field,1:string,2:Field|scalar|Literal}>
     */
    public function getConditions(): array {
        return $this->conditions;
    }

}
