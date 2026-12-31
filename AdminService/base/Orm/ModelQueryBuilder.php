<?php

namespace base\Orm;

use base\Database\Db;
use base\Database\Exception\QueryException;
use base\Database\Query\Query;
use base\Database\Result\ResultInterface;
use base\Database\Sql\Definition\Field;
use base\Database\Sql\Definition\Table;
use base\Database\Type\JoinType;
use base\Database\Type\LockType;
use base\Database\Type\Operator;
use base\Database\Type\OrderDirection;
use base\Database\Type\StatementType;
use base\Orm\Exception\OrmException;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function get_class;
use function is_string;
use function max;
use function strpos;
use function strrpos;
use function substr;

/**
 * 模型查询构建器
 *
 * - 包装 DBAL 查询对象, 为模型提供链式查询与结果映射
 * - 终端操作: get() 返回模型集合, first()/find() 返回单个模型
 */
class ModelQueryBuilder {

    /**
     * DBAL 查询对象
     * @var Query
     */
    protected Query $query;

    /**
     * 模型类名
     * @var string
     */
    protected string $modelClass;

    /**
     * 数据库入口
     * @var Db
     */
    protected Db $db;

    /**
     * 上一次执行结果
     * @var ResultInterface|null
     */
    protected ?ResultInterface $lastResult=null;

    /**
     * 主表别名
     * @var string|null
     */
    protected ?string $alias=null;

    /**
     * 是否包含软删除记录
     * @var bool
     */
    protected bool $withTrashed=false;

    /**
     * 是否仅查询软删除记录
     * @var bool
     */
    protected bool $onlyTrashed=false;

    /**
     * 需预加载的关系名
     * @var array<string>
     */
    protected array $eagerRelations=array();

    /**
     * 构造方法
     *
     * @access public
     * @param Db $db 数据库入口
     * @param class-string<Model> $modelClass 模型类名
     */
    public function __construct(Db $db,string $modelClass) {
        $this->db=$db;
        $this->modelClass=$modelClass;
        $this->query=Query::select();
    }

    /**
     * 获取 DBAL 查询对象(高级用法/调试)
     *
     * @access public
     * @return Query
     */
    public function getQuery(): Query {
        return $this->query;
    }

    /**
     * 设置主表
     *
     * @access public
     * @param string|Table $table 表名
     * @param string|null $alias 别名
     * @return static
     */
    public function from(string|Table $table,?string $alias=null): static {
        $this->query->from($table,$alias);
        return $this;
    }

    /**
     * 设置查询字段
     *
     * @access public
     * @param string|Field|array $columns 字段
     * @param string|null $alias 别名
     * @return static
     */
    public function field(string|Field|array $columns,?string $alias=null): static {
        $this->query->field($columns,$alias);
        return $this;
    }

    /**
     * 去重
     *
     * @access public
     * @return static
     */
    public function distinct(): static {
        $this->query->distinct();
        return $this;
    }

    /**
     * 追加条件
     *
     * @access public
     * @param string|Field $field 字段
     * @param mixed $value 值
     * @param Operator|string $operator 操作符(枚举或字符串)
     * @return static
     */
    public function where(string|Field $field,mixed $value=null,Operator|string $operator=Operator::EQ): static {
        $this->query->where($field,$value,$operator);
        return $this;
    }

    /**
     * 追加 IN 条件
     *
     * @access public
     * @param string|Field $field 字段
     * @param array<mixed> $values 值列表
     * @param bool $not 是否取反
     * @return static
     */
    public function whereIn(string|Field $field,array $values,bool $not=false): static {
        $this->query->whereIn($field,$values,$not);
        return $this;
    }

    /**
     * 追加 NOT IN 条件
     *
     * @access public
     * @param string|Field $field 字段
     * @param array<mixed> $values 值列表
     * @return static
     */
    public function whereNotIn(string|Field $field,array $values): static {
        $this->query->whereNotIn($field,$values);
        return $this;
    }

    /**
     * 追加 BETWEEN 条件
     *
     * @access public
     * @param string|Field $field 字段
     * @param mixed $min 最小值
     * @param mixed $max 最大值
     * @param bool $not 是否取反
     * @return static
     */
    public function whereBetween(string|Field $field,mixed $min,mixed $max,bool $not=false): static {
        $this->query->whereBetween($field,$min,$max,$not);
        return $this;
    }

    /**
     * 追加 IS NULL 条件
     *
     * @access public
     * @param string|Field $field 字段
     * @param bool $not 是否取反
     * @return static
     */
    public function whereNull(string|Field $field,bool $not=false): static {
        $this->query->whereNull($field,$not);
        return $this;
    }

    /**
     * 追加分组条件
     *
     * @access public
     * @param string $connector 连接符号
     * @param callable $callback 回调
     * @return static
     */
    public function whereGroup(string $connector,callable $callback): static {
        $this->query->whereGroup($connector,$callback);
        return $this;
    }

    /**
     * 追加关联查询
     *
     * @access public
     * @param JoinType|string $type 关联类型(枚举或字符串)
     * @param string|Table $table 关联表
     * @param array<array{0:string,1:Operator|string,2:mixed}> $on 关联条件([左字段, 操作符, 右字段])
     * @return static
     */
    public function join(JoinType|string $type,string|Table $table,array $on): static {
        $this->query->join($type,$table,$on);
        return $this;
    }

    /**
     * 追加排序
     *
     * @access public
     * @param string|Field $field 字段
     * @param OrderDirection|string $direction 方向(枚举或字符串)
     * @return static
     */
    public function order(string|Field $field,OrderDirection|string $direction=OrderDirection::ASC): static {
        $this->query->order($field,$direction);
        return $this;
    }

    /**
     * 追加排序(别名)
     *
     * @access public
     * @param string|Field $field 字段
     * @param OrderDirection|string $direction 方向
     * @return static
     */
    public function orderBy(string|Field $field,OrderDirection|string $direction=OrderDirection::ASC): static {
        return $this->order($field,$direction);
    }

    /**
     * 追加分组
     *
     * @access public
     * @param string|Field $field 字段
     * @return static
     */
    public function group(string|Field $field): static {
        $this->query->group($field);
        return $this;
    }

    /**
     * 追加分组(别名)
     *
     * @access public
     * @param string|Field $field 字段
     * @return static
     */
    public function groupBy(string|Field $field): static {
        return $this->group($field);
    }

    /**
     * 设置数量限制
     *
     * @access public
     * @param int $limit 限制
     * @param int|null $offset 偏移
     * @return static
     */
    public function limit(int $limit,?int $offset=null): static {
        $this->query->limit($limit,$offset);
        return $this;
    }

    /**
     * 设置偏移量
     *
     * @access public
     * @param int $offset 偏移
     * @return static
     */
    public function offset(int $offset): static {
        $this->query->offset($offset);
        return $this;
    }

    /**
     * 设置行锁
     *
     * @access public
     * @param LockType|string $type 锁类型(枚举或字符串)
     * @return static
     */
    public function lock(LockType|string $type=LockType::Update): static {
        $this->query->lock($type);
        return $this;
    }

    /**
     * 设置主表别名
     *
     * - 在终端操作 prepareTable 时应用到模型表名
     *
     * @access public
     * @param string $alias 别名
     * @return static
     */
    public function alias(string $alias): static {
        $this->alias=$alias;
        return $this;
    }

    /**
     * 包含软删除记录
     *
     * @access public
     * @return static
     */
    public function withTrashed(): static {
        $this->withTrashed=true;
        return $this;
    }

    /**
     * 仅查询软删除记录
     *
     * @access public
     * @return static
     */
    public function onlyTrashed(): static {
        $this->onlyTrashed=true;
        return $this;
    }

    /**
     * 指定预加载的关系
     *
     * - 在 get()/first() 时批量加载, 避免 N+1 查询
     *
     * @access public
     * @param array|string $relations 关系名(可多个)
     * @return static
     */
    public function with(array|string $relations): static {
        $relations=is_string($relations)?array($relations):$relations;
        $this->eagerRelations=array_merge($this->eagerRelations,$relations);
        return $this;
    }

    /**
     * 查询并返回模型集合
     *
     * @access public
     * @return ModelCollection
     */
    public function get(): ModelCollection {
        $this->prepareTable();
        $this->query->type(StatementType::SELECT);
        $this->applySoftDeleteFilter();
        $result=$this->run();
        $models=array();
        foreach($result->getResults() as $row)
            $models[]=($this->modelClass)::newFromRow($row);
        $collection=new ModelCollection($this->modelClass,$models);
        $this->loadEager($collection);
        return $collection;
    }

    /**
     * 查询单条
     *
     * @access public
     * @return Model|null
     */
    public function first(): ?Model {
        $this->prepareTable();
        $this->query->type(StatementType::FIND);
        $this->applySoftDeleteFilter();
        $result=$this->run();
        $rows=$result->getResults()->toArray();
        if(empty($rows))
            return null;
        $model=($this->modelClass)::newFromRow($rows[0]);
        $this->loadEager(new ModelCollection($this->modelClass,array($model)));
        return $model;
    }

    /**
     * 按主键查询单条
     *
     * @access public
     * @param mixed $id 主键值
     * @return Model|null
     */
    public function find(mixed $id): ?Model {
        return $this->where(($this->modelClass)::primaryKey(),$id)->first();
    }

    /**
     * 统计数量
     *
     * @access public
     * @return int
     */
    public function count(): int {
        $this->prepareTable();
        $this->query->type(StatementType::COUNT);
        $this->applySoftDeleteFilter();
        $result=$this->run();
        $rows=$result->getResults()->toArray();
        // 分组统计每组一行, 总数为分组数
        if(!empty($this->query->getGroup()))
            return count($rows);
        return (int)($rows[0]['__count']??0);
    }

    /**
     * 查询单个字段的值
     *
     * @access public
     * @param string $field 字段名(支持 "col" 与 "table.col" 限定名)
     * @return mixed
     */
    public function value(string $field): mixed {
        $model=$this->field($field)->first();
        return $model?->getAttribute(self::attributeKey($field));
    }

    /**
     * 查询某字段的值列表
     *
     * @access public
     * @param string $field 字段名(支持 "col" 与 "table.col" 限定名)
     * @return array
     */
    public function pluck(string $field): array {
        $key=self::attributeKey($field);
        return array_map(function($model) use ($key) {
            return $model->getAttribute($key);
        },$this->get()->all());
    }

    /**
     * 字段名对应的模型属性名
     *
     * - 限定名(table.col)的属性名为列段
     *
     * @access private
     * @param string $field 字段名
     * @return string
     */
    private static function attributeKey(string $field): string {
        $pos=strrpos($field,'.');
        return $pos===false?$field:substr($field,$pos+1);
    }

    /**
     * 分页查询
     *
     * - 查询能力(与 get()/count() 同层), 返回分页结果对象
     * - 统计总数与当前页数据在独立查询上执行, 互不污染
     *
     * @access public
     * @param int $perPage 每页条数
     * @param int $page 当前页码(从 1 开始)
     * @return Paginator
     * @throws QueryException perPage 小于 1
     */
    public function paginate(int $perPage=15,int $page=1): Paginator {
        if($perPage<1)
            throw new QueryException('Invalid per page.',0,array(
                'per_page'=>$perPage
            ));
        $page=max(1,$page);
        // 统计总数(克隆当前条件, 避免影响分页查询; 保留模型表别名)
        $this->prepareTable();
        $countQuery=clone $this->query;
        $countQuery->type(StatementType::COUNT);
        $this->applySoftDeleteFilter($countQuery);
        $countRows=$this->run($countQuery)->getResults()->toArray();
        // 分组统计每组一行, 总数为分组数
        $total=!empty($countQuery->getGroup())
            ?count($countRows)
            :(int)($countRows[0]['__count']??0);
        // 当前页数据
        $items=$this->limit($perPage)->offset(($page-1)*$perPage)->get();
        return new Paginator($items,$total,$perPage,$page);
    }

    /**
     * 创建并保存一条记录
     *
     * @access public
     * @param array<string,mixed> $data 数据
     * @return Model
     */
    public function create(array $data): Model {
        $model=new ($this->modelClass)();
        $model->fill($data);
        // 复用模型的插入逻辑(自动时间戳/主键回填)
        if(!$model->save()) {
            $result=$model->getLastSaveResult();
            $data=array(
                'model'=>$this->modelClass,
                'table'=>($this->modelClass)::tableName()
            );
            if($result!==null)
                $data['error']=$result->getError();
            throw new OrmException('Model create failed.',0,$data,$result?->getErrorException());
        }
        return $model;
    }

    /**
     * 按当前条件更新
     *
     * - 自动刷新 updated_at(时间戳模型), 已显式传入则不覆盖
     * - 无任何条件时抛 QueryException(防止全表更新), 需全表操作请显式补条件
     *
     * @access public
     * @param array<string,mixed> $data 数据
     * @return int 受影响行数
     * @throws QueryException 缺少查询条件时抛出
     */
    public function update(array $data): int {
        $this->prepareTable();
        $this->assertWriteScope();
        if(($this->modelClass)::usesTimestamps()&&!array_key_exists(($this->modelClass)::updatedAtField(),$data))
            $data[($this->modelClass)::updatedAtField()]=($this->modelClass)::freshTimestamp();
        $this->query->type(StatementType::UPDATE)->sets($data);
        $this->applySoftDeleteFilter();
        return $this->run()->getAffectedRows();
    }

    /**
     * 按当前条件删除
     *
     * - 启用软删除时标记 deleted_at, 否则物理删除
     * - 无任何条件时抛 QueryException(防止全表删除), 需全表操作请显式补条件
     *
     * @access public
     * @return int 受影响行数
     * @throws QueryException 缺少查询条件时抛出
     */
    public function delete(): int {
        $this->prepareTable();
        $this->assertWriteScope();
        $this->applySoftDeleteFilter();
        if(($this->modelClass)::usesSoftDelete()) {
            $this->query->type(StatementType::UPDATE)->sets(array(
                ($this->modelClass)::deletedAtField()=>($this->modelClass)::freshTimestamp()
            ));
            return $this->run()->getAffectedRows();
        }
        $this->query->type(StatementType::DELETE);
        return $this->run()->getAffectedRows();
    }

    /**
     * 按当前条件物理删除(无视软删除)
     *
     * - 无任何条件时抛 QueryException(防止全表删除), 需全表操作请显式补条件
     *
     * @access public
     * @return int 受影响行数
     * @throws QueryException 缺少查询条件时抛出
     */
    public function forceDelete(): int {
        $this->prepareTable();
        $this->assertWriteScope();
        $this->applySoftDeleteFilter();
        $this->query->type(StatementType::DELETE);
        return $this->run()->getAffectedRows();
    }

    /**
     * 获取上一次执行的 SQL
     *
     * @access public
     * @return string
     */
    public function getLastSql(): string {
        return $this->lastResult?->getSql()??'';
    }

    /**
     * 为主表设置模型对应表名
     *
     * - 用户显式 `from()` 指定的主表优先, 不被模型默认表覆盖
     *
     * @access private
     * @return void
     */
    private function prepareTable(): void {
        if($this->query->getTable()!==null)
            return;
        $this->query->from(($this->modelClass)::tableName(),$this->alias);
    }

    /**
     * 校验批量写操作必须携带显式条件(防止全表更新/删除)
     *
     * - 必须放在 applySoftDeleteFilter 之前调用, 软删过滤是自动附加的内部条件,
     *   不能替代用户显式 where, 否则软删过滤会成为唯一条件, 批量删除会命中所有未软删记录
     * - 需要全表操作时请显式补条件(如 where('id','>',0))或使用底层 raw SQL
     *
     * @access private
     * @return void
     * @throws QueryException 缺少条件时抛出
     */
    private function assertWriteScope(): void {
        if(!$this->query->hasWhere())
            throw new QueryException('Update/Delete must have where condition.');
    }

    /**
     * 应用软删除过滤条件
     *
     * - 默认排除已软删除记录; withTrashed 包含全部; onlyTrashed 仅查询已删除
     *
     * @access private
     * @param Query|null $query 目标查询对象(默认当前查询)
     * @return void
     */
    private function applySoftDeleteFilter(?Query $query=null): void {
        $query=$query??$this->query;
        if(!($this->modelClass)::usesSoftDelete())
            return;
        if($this->withTrashed)
            return;
        if($this->onlyTrashed)
            $query->whereNull(($this->modelClass)::deletedAtField(),true);
        else
            $query->whereNull(($this->modelClass)::deletedAtField());
    }

    /**
     * 执行查询
     *
     * @access private
     * @param Query|null $query 目标查询对象(默认当前查询)
     * @return ResultInterface
     * @throws QueryException 执行失败
     */
    private function run(?Query $query=null): ResultInterface {
        $result=$this->db->query($query??$this->query);
        $this->lastResult=$result;
        if(!$result->isSuccess())
            throw new QueryException(
                $result->getError(),
                0,
                array('error'=>$result->getError()),
                $result->getErrorException()
            );
        return $result;
    }

    /**
     * 预加载关系
     *
     * - 支持点号嵌套: with('orders.user') 先加载 orders, 再在订单集合上加载 user
     *
     * @access private
     * @param ModelCollection $parents 父模型集合
     * @return void
     */
    private function loadEager(ModelCollection $parents): void {
        $this->eagerLoadLevel($parents,$this->eagerRelations);
    }

    /**
     * 递归预加载一层关系
     *
     * - 每层先按顶层关系名批量加载, 再收集关联模型集合递归处理嵌套段
     *
     * @access private
     * @param ModelCollection $parents 父模型集合
     * @param array<string> $relations 关系名列表(可能含点号)
     * @return void
     */
    private function eagerLoadLevel(ModelCollection $parents,array $relations): void {
        if(empty($relations)||$parents->isEmpty())
            return;
        $grouped=array();
        foreach($relations as $name) {
            $dot=strpos($name,'.');
            if($dot===false)
                $grouped[$name][]=null;
            else
                $grouped[substr($name,0,$dot)][]=substr($name,$dot+1);
        }
        foreach(array_keys($grouped) as $top)
            $this->loadTopRelation($top,$parents);
        foreach($grouped as $top=>$subs) {
            $subs=array_values(array_filter($subs,function($sub) {
                return $sub!==null;
            }));
            if(empty($subs))
                continue;
            $this->eagerLoadLevel($this->collectRelation($parents,$top),$subs);
        }
    }

    /**
     * 加载单个顶层关系(委托 Relation::eagerLoad 批量加载)
     *
     * @access private
     * @param string $name 关系名
     * @param ModelCollection $parents 父模型集合
     * @return void
     */
    private function loadTopRelation(string $name,ModelCollection $parents): void {
        if($parents->isEmpty())
            return;
        $first=$parents->first();
        // 必须先确认是关系方法再调用: 非关系方法可能有副作用(如 delete)
        if(!$first->isRelationMethod($name))
            throw new OrmException(
                'Invalid eager load relation "'.$name.'" on model "'.get_class($first).
                '": the method does not declare a Relation return type.',
                0,
                array('relation'=>$name,'model'=>get_class($first))
            );
        $relation=$first->{$name}();
        $relation->eagerLoad($name,$parents);
    }

    /**
     * 收集父模型集合中某个已加载关系对应的关联模型
     *
     * - 集合关系展开为多条, 单模型关系(hasOne/belongsTo)展开为一条
     *
     * @access private
     * @param ModelCollection $parents 父模型集合
     * @param string $name 关系名
     * @return ModelCollection
     */
    private function collectRelation(ModelCollection $parents,string $name): ModelCollection {
        $models=array();
        $class='';
        foreach($parents as $parent) {
            $rel=$parent->getRelation($name);
            if($rel instanceof ModelCollection) {
                if($class===''&&$rel->getModelClass()!=='')
                    $class=$rel->getModelClass();
                foreach($rel->all() as $model)
                    $models[]=$model;
            } elseif($rel instanceof Model) {
                if($class==='')
                    $class=get_class($rel);
                $models[]=$rel;
            }
        }
        return new ModelCollection($class,$models);
    }

}
