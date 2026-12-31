<?php

namespace base\Orm;

use base\Database\Db;
use base\Database\Exception\QueryException;
use base\Database\Query\Query;
use base\Database\Result\ResultInterface;
use ReflectionMethod;
use ReflectionNamedType;
use Throwable;

use function array_key_exists;
use function basename;
use function date;
use function implode;
use function in_array;
use function is_a;
use function method_exists;
use function preg_replace;
use function sort;
use function str_replace;
use function strtolower;

/**
 * 模型基类(实体)
 *
 * - 代表数据库中的一行记录, 纯数据职责
 * - 查询通过静态入口(如 Model::query() / Model::where())委托给 ModelQueryBuilder
 * - 行与对象的映射由构建器与 newFromRow 完成
 * - 关系: 通过 hasMany/hasOne/belongsTo 声明, $model->relation 惰性加载
 *
 * @method static ModelQueryBuilder from(string|\base\Database\Sql\Definition\Table $table, ?string $alias=null)
 * @method static ModelQueryBuilder field(string|\base\Database\Sql\Definition\Field|array $columns, ?string $alias=null)
 * @method static ModelQueryBuilder distinct()
 * @method static ModelQueryBuilder where(string|\base\Database\Sql\Definition\Field $field, mixed $value=null, \base\Database\Type\Operator|string $operator='=')
 * @method static ModelQueryBuilder whereIn(string|\base\Database\Sql\Definition\Field $field, array $values, bool $not=false)
 * @method static ModelQueryBuilder whereNotIn(string|\base\Database\Sql\Definition\Field $field, array $values)
 * @method static ModelQueryBuilder whereBetween(string|\base\Database\Sql\Definition\Field $field, mixed $min, mixed $max, bool $not=false)
 * @method static ModelQueryBuilder whereNull(string|\base\Database\Sql\Definition\Field $field, bool $not=false)
 * @method static ModelQueryBuilder whereGroup(string $connector, callable $callback)
 * @method static ModelQueryBuilder join(\base\Database\Type\JoinType|string $type, string|\base\Database\Sql\Definition\Table $table, array $on)
 * @method static ModelQueryBuilder order(string|\base\Database\Sql\Definition\Field $field, \base\Database\Type\OrderDirection|string $direction='ASC')
 * @method static ModelQueryBuilder orderBy(string|\base\Database\Sql\Definition\Field $field, \base\Database\Type\OrderDirection|string $direction='ASC')
 * @method static ModelQueryBuilder group(string|\base\Database\Sql\Definition\Field $field)
 * @method static ModelQueryBuilder groupBy(string|\base\Database\Sql\Definition\Field $field)
 * @method static ModelQueryBuilder limit(int $limit, ?int $offset=null)
 * @method static ModelQueryBuilder offset(int $offset)
 * @method static ModelQueryBuilder lock(\base\Database\Type\LockType|string $type='update')
 * @method static ModelQueryBuilder alias(string $alias)
 * @method static ModelQueryBuilder with(array|string $relations)
 * @method static ModelQueryBuilder withTrashed()
 * @method static ModelQueryBuilder onlyTrashed()
 * @method static ModelCollection get()
 * @method static ?Model first()
 * @method static int count()
 * @method static mixed value(string $field)
 * @method static array<mixed> pluck(string $field)
 * @method static Paginator paginate(int $perPage=15, int $page=1)
 * @method static string getLastSql()
 */
abstract class Model {

    /**
     * 按类名注入的数据库入口缓存(setDb 专用, 测试注入 FakePdo)
     *
     * - 使用 self::(而非 static::)确保所有模型共享这一块存储, 按类名区分
     * - 模型自身的连接经 Db::fromConfig(static::$connection) 解析(每类独立)
     * - 写入仅限没有请求作用域时; 读取时作为请求作用域注入之后的回落
     *
     * @var array<string,Db>
     */
    private static array $dbCache=array();

    /**
     * 请求作用域内的注入缓存
     *
     * - 结构: 请求作用域 → 模型类名 → 数据库入口
     * - 请求结束由 `Application` 调用 `releaseRequestScope()` 释放
     *
     * @var array<string,array<string,Db>>
     */
    private static array $scopedDbCache=array();

    /**
     * 数据库连接名(经 Db::fromConfig 注册表解析, 同名连接共享单例)
     * @var string
     */
    protected static string $connection='default';

    /**
     * 数据表名(为空时由类名自动推导)
     * @var string
     */
    protected static string $table='';

    /**
     * 主键字段名
     * @var string
     */
    protected static string $primaryKey='id';

    /**
     * 批量赋值白名单(为空时全部字段可批量赋值)
     * @var array<string>
     */
    protected array $fillable=array();

    /**
     * 属性(数据库行数据)
     * @var array<string,mixed>
     */
    protected array $attributes=array();

    /**
     * 原始属性快照(加载/插入时的值, 用于脏检查)
     * @var array<string,mixed>
     */
    protected array $original=array();

    /**
     * 已加载的关系
     * @var array<string,mixed>
     */
    protected array $relations=array();

    /**
     * 是否已存在于数据库中
     * @var bool
     */
    protected bool $exists=false;

    /**
     * 最近一次保存操作的执行结果
     * @var ResultInterface|null
     */
    private ?ResultInterface $lastSaveResult=null;

    /**
     * 是否自动维护时间戳
     * @var bool
     */
    protected static bool $timestamps=true;

    /**
     * 是否启用软删除
     * @var bool
     */
    protected static bool $softDelete=false;

    /**
     * 创建时间字段名
     * @var string
     */
    protected static string $createdAtField='created_at';

    /**
     * 更新时间字段名
     * @var string
     */
    protected static string $updatedAtField='updated_at';

    /**
     * 软删除字段名
     * @var string
     */
    protected static string $deletedAtField='deleted_at';

    /**
     * 注入数据库入口(供测试/自定义连接)
     *
     * - 请求作用域内只对当前请求生效; 请求外为进程级注入
     *
     * @access public
     * @param Db|null $db 数据库入口
     * @return void
     */
    public static function setDb(?Db $db): void {
        $scope=Db::requestScope();
        if($scope===null) {
            if($db===null)
                unset(self::$dbCache[static::class]);
            else
                self::$dbCache[static::class]=$db;
            return;
        }
        if($db!==null) {
            self::$scopedDbCache[$scope][static::class]=$db;
            return;
        }
        unset(self::$scopedDbCache[$scope][static::class]);
        if((self::$scopedDbCache[$scope]??array())===array())
            unset(self::$scopedDbCache[$scope]);
    }

    /**
     * 释放指定请求作用域的注入缓存
     *
     * @access public
     * @param string|null $scope 请求作用域(null = 当前作用域)
     * @return void
     */
    public static function releaseRequestScope(?string $scope=null): void {
        $scope??=Db::requestScope();
        if($scope!==null)
            unset(self::$scopedDbCache[$scope]);
    }

    /**
     * 清空模型注入的数据库入口缓存
     *
     * - 测试复位、配置替换或常驻 worker 重启时调用
     * - 同时清空进程级与请求作用域缓存; 清除后模型回落到 `Db::fromConfig(static::$connection)`
     *
     * @access public
     * @return void
     */
    public static function resetDbCache(): void {
        self::$dbCache=array();
        self::$scopedDbCache=array();
    }

    /**
     * 获取数据库入口(未注入时经注册表按连接名解析, 同名连接共享单例)
     *
     * - 解析顺序: 请求作用域注入 → 进程级注入 → Db::fromConfig(static::$connection)
     * - 共享单例意味着模型写入与 Db::transaction() 落在同一连接, 可跨模型进事务
     *   (此处 Db 为底层 base\Database\Db; 用户侧事务请通过数据库门面开启)
     *
     * @access protected
     * @return Db
     */
    protected static function db(): Db {
        $scope=Db::requestScope();
        if($scope!==null&&isset(self::$scopedDbCache[$scope][static::class]))
            return self::$scopedDbCache[$scope][static::class];
        if(isset(self::$dbCache[static::class]))
            return self::$dbCache[static::class];
        return Db::fromConfig(static::$connection);
    }

    /**
     * 获取数据表名
     *
     * - 已设置 $table 则直接返回, 否则由类名转为下划线小写
     *
     * @access public
     * @return string
     */
    public static function tableName(): string {
        if(static::$table!=='')
            return static::$table;
        return self::classToTable(static::class);
    }

    /**
     * 获取主键字段名
     *
     * @access public
     * @return string
     */
    public static function primaryKey(): string {
        return static::$primaryKey;
    }

    /**
     * 是否自动维护时间戳
     *
     * @access public
     * @return bool
     */
    public static function usesTimestamps(): bool {
        return static::$timestamps;
    }

    /**
     * 是否启用软删除
     *
     * @access public
     * @return bool
     */
    public static function usesSoftDelete(): bool {
        return static::$softDelete;
    }

    /**
     * 获取创建时间字段名
     *
     * @access public
     * @return string
     */
    public static function createdAtField(): string {
        return static::$createdAtField;
    }

    /**
     * 获取更新时间字段名
     *
     * @access public
     * @return string
     */
    public static function updatedAtField(): string {
        return static::$updatedAtField;
    }

    /**
     * 获取软删除字段名
     *
     * @access public
     * @return string
     */
    public static function deletedAtField(): string {
        return static::$deletedAtField;
    }

    /**
     * 生成当前时间戳(可覆盖以自定义格式/时区)
     *
     * @access public
     * @return string
     */
    public static function freshTimestamp(): string {
        return date('Y-m-d H:i:s');
    }

    /**
     * 创建模型查询构建器(核心实现)
     *
     * @access public
     * @return ModelQueryBuilder
     */
    public static function query(): ModelQueryBuilder {
        return new ModelQueryBuilder(static::db(),static::class);
    }

    /**
     * 按主键查找
     *
     * @access public
     * @param mixed $id 主键值
     * @return static|null
     */
    public static function find(mixed $id): ?static {
        return static::query()->find($id);
    }

    /**
     * 创建并保存一条记录
     *
     * @access public
     * @param array<string,mixed> $data 数据
     * @return static
     */
    public static function create(array $data): static {
        return static::query()->create($data);
    }

    /**
     * 从数据库重新加载当前记录(原地刷新)
     *
     * - 覆盖本实例属性为库中最新的值, 并同步脏检查快照
     * - 已加载的关系一并清空: 旧关系可能指向已被替换的行, 再访问时按需重载
     * - 记录已删除(或被软删)时返回 null, 本实例保持原状
     *
     * @access public
     * @return static|null
     */
    public function refresh(): ?static {
        $query=Query::select()
            ->from(static::tableName())
            ->where(static::$primaryKey,$this->getKey())
            ->limit(1);
        if(static::usesSoftDelete())
            $query->whereNull(static::deletedAtField());
        $result=static::db()->query($query);
        if(!$result->isSuccess())
            throw new QueryException(
                $result->getError(),
                0,
                array('error'=>$result->getError()),
                $result->getErrorException()
            );
        $rows=$result->getResults()->toArray();
        if(empty($rows))
            return null;
        $this->attributes=$rows[0];
        $this->syncOriginal();
        $this->relations=array();
        return $this;
    }

    /**
     * 获取数据库中当前状态的实例(不修改本实例)
     *
     * - 与 find() 一致, 软删记录返回 null
     *
     * @access public
     * @return static|null
     */
    public function fresh(): ?static {
        return static::find($this->getKey());
    }

    /**
     * 静态调用转发到查询构建器
     *
     * - 支持 Model::where(...)->get() 等链式写法
     *
     * @access public
     * @param string $name 方法名
     * @param array<mixed> $arguments 参数
     * @return mixed
     */
    public static function __callStatic(string $name,array $arguments): mixed {
        return static::query()->$name(...$arguments);
    }

    /**
     * 构造方法
     *
     * @access public
     * @param array<string,mixed> $attributes 属性
     * @param bool $exists 是否已存在于数据库
     */
    public function __construct(array $attributes=array(),bool $exists=false) {
        $this->attributes=$attributes;
        $this->exists=$exists;
    }

    /**
     * 从数据库行创建模型实例
     *
     * @access public
     * @param array<string,mixed> $row 数据库行
     * @return static
     */
    public static function newFromRow(array $row): static {
        $model=new static($row,true);
        $model->syncOriginal();
        return $model;
    }

    /**
     * 获取属性(已加载的关系直接返回, 同名关系方法则惰性加载)
     *
     * - 仅当方法返回类型为 Relation 或其子类时才调用(避免误调用非关系方法)
     *
     * @access public
     * @param string $name 属性名
     * @return mixed
     */
    public function __get(string $name): mixed {
        if(array_key_exists($name,$this->relations))
            return $this->relations[$name];
        if(method_exists($this,$name)&&$this->isRelationMethod($name)) {
            $relation=$this->{$name}();
            if($relation instanceof Relation) {
                $this->setRelation($name,$relation->getResults());
                return $this->relations[$name];
            }
        }
        return $this->attributes[$name]??null;
    }

    /**
     * 判断方法是否为关系声明(返回类型是 Relation 或其子类)
     *
     * @access public
     * @param string $name 方法名
     * @return bool
     */
    public function isRelationMethod(string $name): bool {
        try {
            $type=(new ReflectionMethod($this,$name))->getReturnType();
            return $type instanceof ReflectionNamedType
                && is_a($type->getName(),Relation::class,true);
        } catch(Throwable $e) {
            return false;
        }
    }

    /**
     * 判断关系是否由父模型主键约束(hasMany / hasOne)
     *
     * @access private
     * @param string $name 方法名
     * @return bool
     */
    private function isOwnedRelation(string $name): bool {
        try {
            $type=(new ReflectionMethod($this,$name))->getReturnType();
            if(!$type instanceof ReflectionNamedType)
                return false;
            $class=$type->getName();
            return is_a($class,HasMany::class,true)||is_a($class,HasOne::class,true);
        } catch(Throwable $e) {
            return false;
        }
    }

    /**
     * 判断关系是否为 belongsTo
     *
     * @access private
     * @param string $name 方法名
     * @return bool
     */
    private function isBelongsToRelation(string $name): bool {
        try {
            $type=(new ReflectionMethod($this,$name))->getReturnType();
            if(!$type instanceof ReflectionNamedType)
                return false;
            return is_a($type->getName(),BelongsTo::class,true);
        } catch(Throwable $e) {
            return false;
        }
    }

    /**
     * 设置属性
     *
     * @access public
     * @param string $name 属性名
     * @param mixed $value 值
     * @return void
     */
    public function __set(string $name,mixed $value): void {
        $this->attributes[$name]=$value;
    }

    /**
     * 判断属性是否存在(与 __get 语义一致: 关系/属性均参与判断)
     *
     * @access public
     * @param string $name 属性名
     * @return bool
     */
    public function __isset(string $name): bool {
        if(array_key_exists($name,$this->relations))
            return $this->relations[$name]!==null;
        if(array_key_exists($name,$this->attributes))
            return $this->attributes[$name]!==null;
        if(method_exists($this,$name)&&$this->isRelationMethod($name)) {
            // 未持久化的父模型没有 hasMany/hasOne 关联, 不能为了 isset 触发查询
            if(!$this->exists()&&$this->isOwnedRelation($name))
                return false;
            // belongsTo 外键为 null 时无关联, 不能为了 isset 触发 __get 异常
            if($this->isBelongsToRelation($name)) {
                $relation=$this->{$name}();
                if($relation instanceof BelongsTo&&!$relation->hasForeignKey())
                    return false;
            }
            return $this->__get($name)!==null;
        }
        return false;
    }

    /**
     * 获取属性
     *
     * @access public
     * @param string $name 属性名
     * @return mixed
     */
    public function getAttribute(string $name): mixed {
        return $this->attributes[$name]??null;
    }

    /**
     * 设置属性
     *
     * @access public
     * @param string $name 属性名
     * @param mixed $value 值
     * @return static
     */
    public function setAttribute(string $name,mixed $value): static {
        $this->attributes[$name]=$value;
        return $this;
    }

    /**
     * 批量赋值(受 fillable 白名单约束)
     *
     * @access public
     * @param array<string,mixed> $data 数据
     * @return static
     */
    public function fill(array $data): static {
        foreach($data as $key=>$value) {
            if($this->isFillable($key))
                $this->attributes[$key]=$value;
        }
        return $this;
    }

    /**
     * 判断字段是否可批量赋值
     *
     * @access protected
     * @param string $key 字段名
     * @return bool
     */
    protected function isFillable(string $key): bool {
        return empty($this->fillable)||in_array($key,$this->fillable,true);
    }

    /**
     * 获取全部属性
     *
     * @access public
     * @return array
     */
    public function getAttributes(): array {
        return $this->attributes;
    }

    /**
     * 转为数组
     *
     * @access public
     * @return array
     */
    public function toArray(): array {
        return $this->attributes;
    }

    /**
     * 获取主键值
     *
     * @access public
     * @return mixed
     */
    public function getKey(): mixed {
        return $this->attributes[static::$primaryKey]??null;
    }

    /**
     * 是否已存在于数据库
     *
     * @access public
     * @return bool
     */
    public function exists(): bool {
        return $this->exists;
    }

    /**
     * 标记为已存在(构建器插入后调用)
     *
     * @access public
     * @return void
     */
    public function markExists(): void {
        $this->exists=true;
    }

    /**
     * 声明一对多关系
     *
     * - 默认外键 = 当前模型类名 snake + _id, 默认主键 = 当前模型主键
     * - 例: $this->hasMany(Post::class)  →  posts.user_id = users.id
     *
     * @access protected
     * @param class-string<Model> $related 关联模型类名
     * @param string|null $foreignKey 外键字段
     * @param string|null $ownerKey 主键字段
     * @return HasMany
     */
    protected function hasMany(string $related,?string $foreignKey=null,?string $ownerKey=null): HasMany {
        $ownerKey=$ownerKey??static::$primaryKey;
        $foreignKey=$foreignKey??self::classToTable(static::class).'_id';
        // 关系查询走相关模型自身的连接(支持跨库关系查询)
        return new HasMany($related::db(),$related,$this,$foreignKey,$ownerKey);
    }

    /**
     * 声明一对一关系
     *
     * - 默认外键 = 当前模型类名 snake + _id, 默认主键 = 当前模型主键
     *
     * @access protected
     * @param class-string<Model> $related 关联模型类名
     * @param string|null $foreignKey 外键字段
     * @param string|null $ownerKey 主键字段
     * @return HasOne
     */
    protected function hasOne(string $related,?string $foreignKey=null,?string $ownerKey=null): HasOne {
        $ownerKey=$ownerKey??static::$primaryKey;
        $foreignKey=$foreignKey??self::classToTable(static::class).'_id';
        // 关系查询走相关模型自身的连接(支持跨库关系查询)
        return new HasOne($related::db(),$related,$this,$foreignKey,$ownerKey);
    }

    /**
     * 声明多对一关系(属于)
     *
     * - 默认外键 = 关联模型类名 snake + _id, 默认主键 = 关联模型主键
     * - 例: $this->belongsTo(User::class)  →  posts.user_id = users.id
     *
     * @access protected
     * @param class-string<Model> $related 关联模型类名
     * @param string|null $foreignKey 外键字段
     * @param string|null $ownerKey 主键字段
     * @return BelongsTo
     */
    protected function belongsTo(string $related,?string $foreignKey=null,?string $ownerKey=null): BelongsTo {
        $ownerKey=$ownerKey??$related::primaryKey();
        $foreignKey=$foreignKey??self::classToTable($related).'_id';
        // 关系查询走相关模型自身的连接(支持跨库关系查询)
        return new BelongsTo($related::db(),$related,$this,$foreignKey,$ownerKey);
    }

    /**
     * 声明多对多关系(通过中间表)
     *
     * - 默认中间表 = 双方表名(类名 snake)按字母序拼接, 例: User↔Role → role_user
     * - 默认中间表外键 = 当前模型类名 snake + _id, 关联键 = 关联模型类名 snake + _id
     * - 例: $this->belongsToMany(Role::class) → role_user(user_id, role_id)
     *
     * @access protected
     * @param class-string<Model> $related 关联模型类名
     * @param string|null $pivotTable 中间表名
     * @param string|null $foreignPivotKey 中间表外键(父侧)
     * @param string|null $relatedPivotKey 中间表关联键(相关侧)
     * @param string|null $parentKey 父模型主键
     * @param string|null $relatedKey 相关模型主键
     * @return BelongsToMany
     */
    protected function belongsToMany(
        string $related,
        ?string $pivotTable=null,
        ?string $foreignPivotKey=null,
        ?string $relatedPivotKey=null,
        ?string $parentKey=null,
        ?string $relatedKey=null
    ): BelongsToMany {
        $parentKey=$parentKey??static::$primaryKey;
        $relatedKey=$relatedKey??$related::primaryKey();
        $foreignPivotKey=$foreignPivotKey??self::classToTable(static::class).'_id';
        $relatedPivotKey=$relatedPivotKey??self::classToTable($related).'_id';
        $pivotTable=$pivotTable??$this->pivotTableName($related);
        // 中间表与相关查询均走相关模型自身的连接(支持跨库关系查询)
        return new BelongsToMany(
            $related::db(),$related,$this,
            $pivotTable,$foreignPivotKey,$relatedPivotKey,$parentKey,$relatedKey
        );
    }

    /**
     * 计算默认中间表名(双方表名按字母序用下划线拼接)
     *
     * @access protected
     * @param class-string<Model> $related 关联模型类名
     * @return string
     */
    protected function pivotTableName(string $related): string {
        $tables=array(self::classToTable(static::class),self::classToTable($related));
        sort($tables);
        return implode('_',$tables);
    }

    /**
     * 设置已加载的关系
     *
     * @access public
     * @param string $name 关系名
     * @param mixed $value 关系值
     * @return static
     */
    public function setRelation(string $name,mixed $value): static {
        $this->relations[$name]=$value;
        return $this;
    }

    /**
     * 获取已加载的关系
     *
     * @access public
     * @param string $name 关系名
     * @return mixed
     */
    public function getRelation(string $name): mixed {
        return $this->relations[$name]??null;
    }

    /**
     * 获取最近一次保存操作的执行结果
     *
     * @access public
     * @return ResultInterface|null
     */
    public function getLastSaveResult(): ?ResultInterface {
        return $this->lastSaveResult;
    }

    /**
     * 保存(已存在则更新, 否则插入)
     *
     * @access public
     * @return bool
     */
    public function save(): bool {
        $this->lastSaveResult=null;
        if($this->exists)
            return $this->updateExisting();
        return $this->insertNew();
    }

    /**
     * 批量赋值并保存
     *
     * - 等价于 fill($data)->save(), 受 fillable 白名单约束
     * - 已存在记录走脏检查更新, 否则插入
     *
     * @access public
     * @param array<string,mixed> $data 数据
     * @return bool
     */
    public function update(array $data): bool {
        return $this->fill($data)->save();
    }

    /**
     * 删除当前记录
     *
     * - 启用软删除时标记 deleted_at, 否则物理删除
     * - 软删除只更新当前未删除记录, 0 行受影响时返回 false 并回滚内存状态
     *
     * @access public
     * @return bool
     */
    public function delete(): bool {
        if(!$this->exists)
            return false;
        if(static::usesSoftDelete()) {
            $field=static::deletedAtField();
            $hadField=array_key_exists($field,$this->attributes);
            $previous=$hadField?$this->attributes[$field]:null;
            $this->attributes[$field]=static::freshTimestamp();
            $result=static::db()->query(
                Query::update(array($field=>$this->attributes[$field]))
                    ->from(static::tableName())
                    ->where(static::$primaryKey,$this->getKey())
                    ->whereNull($field)
            );
            if(!$result->isSuccess()||$result->getAffectedRows()<1) {
                // 写入失败或并发下状态已变化时回滚内存状态, 避免"看似已删除实则未删除"
                if($hadField)
                    $this->attributes[$field]=$previous;
                else
                    unset($this->attributes[$field]);
                return false;
            }
            // 同步快照, 后续无脏字段的 save() 不再以新时间戳重写 deleted_at
            $this->syncOriginal();
            return true;
        }
        return $this->forceDelete();
    }

    /**
     * 物理删除当前记录(无视软删除)
     *
     * @access public
     * @return bool
     */
    public function forceDelete(): bool {
        if(!$this->exists)
            return false;
        $result=static::db()->query(
            Query::delete()
                ->from(static::tableName())
                ->where(static::$primaryKey,$this->getKey())
        );
        if(!$result->isSuccess()||$result->getAffectedRows()<1)
            return false;
        $this->exists=false;
        return true;
    }

    /**
     * 是否已软删除
     *
     * @access public
     * @return bool
     */
    public function trashed(): bool {
        return static::usesSoftDelete()&&$this->getAttribute(static::deletedAtField())!==null;
    }

    /**
     * 恢复软删除的记录
     *
     * - 只更新当前已软删记录, 0 行受影响时返回 false 并回滚内存状态
     *
     * @access public
     * @return bool
     */
    public function restore(): bool {
        if(!static::usesSoftDelete()||!$this->exists)
            return false;
        $field=static::deletedAtField();
        $hadField=array_key_exists($field,$this->attributes);
        $previous=$hadField?$this->attributes[$field]:null;
        $this->attributes[$field]=null;
        $result=static::db()->query(
            Query::update(array($field=>null))
                ->from(static::tableName())
                ->where(static::$primaryKey,$this->getKey())
                ->whereNull($field,true)
        );
        if(!$result->isSuccess()||$result->getAffectedRows()<1) {
            // 写入失败或并发下状态已变化时保持原来的软删除状态
            if($hadField)
                $this->attributes[$field]=$previous;
            else
                unset($this->attributes[$field]);
            return false;
        }
        // 只把恢复的字段标为干净, 保留其他未保存字段的脏状态
        $this->original[$field]=null;
        return true;
    }

    /**
     * 更新已存在的记录
     *
     * @access private
     * @return bool
     */
    private function updateExisting(): bool {
        // 仅更新实际变更的字段(脏检查); 无变更则不发查询, 也不刷新 updated_at
        $dirty=$this->getDirty();
        unset($dirty[static::$primaryKey]);
        if(empty($dirty))
            return true;
        $updatedField=static::usesTimestamps()?static::updatedAtField():null;
        $hadUpdated=$updatedField!==null&&array_key_exists($updatedField,$this->attributes);
        $previousUpdated=$hadUpdated?$this->attributes[$updatedField]:null;
        if($updatedField!==null) {
            $this->attributes[$updatedField]=static::freshTimestamp();
            $dirty[$updatedField]=$this->attributes[$updatedField];
        }
        $query=Query::update($dirty)
            ->from(static::tableName())
            ->where(static::$primaryKey,$this->getKey());
        // 已软删记录不再被 save() 改写, 与 delete()/restore() 的守卫一致
        if(static::usesSoftDelete())
            $query->whereNull(static::deletedAtField());
        $result=static::db()->query($query);
        $this->lastSaveResult=$result;
        // 0 行受影响(记录已不存在或并发下状态已变化)返回 false 并回滚内存刷新, 与 delete()/restore() 一致
        if(!$result->isSuccess()||$result->getAffectedRows()<1) {
            if($updatedField!==null) {
                if($hadUpdated)
                    $this->attributes[$updatedField]=$previousUpdated;
                else
                    unset($this->attributes[$updatedField]);
            }
            return false;
        }
        $this->syncOriginal();
        return true;
    }

    /**
     * 计算变更字段(当前属性与原始快照的差异)
     *
     * @access private
     * @return array
     */
    private function getDirty(): array {
        $dirty=array();
        foreach($this->attributes as $key=>$value) {
            if(!array_key_exists($key,$this->original)||$this->original[$key]!==$value)
                $dirty[$key]=$value;
        }
        return $dirty;
    }

    /**
     * 以当前属性覆盖原始快照(加载/插入/更新成功后调用)
     *
     * @access private
     * @return void
     */
    private function syncOriginal(): void {
        $this->original=$this->attributes;
    }

    /**
     * 插入新记录并设置主键
     *
     * @access private
     * @return bool
     */
    private function insertNew(): bool {
        if(static::usesTimestamps()) {
            $now=static::freshTimestamp();
            if(($this->attributes[static::createdAtField()]??null)===null)
                $this->attributes[static::createdAtField()]=$now;
            if(($this->attributes[static::updatedAtField()]??null)===null)
                $this->attributes[static::updatedAtField()]=$now;
        }
        $result=static::db()->query(
            Query::insert($this->attributes)->from(static::tableName())
        );
        $this->lastSaveResult=$result;
        if(!$result->isSuccess())
            return false;
        $primaryKey=static::$primaryKey;
        if(!array_key_exists($primaryKey,$this->attributes)||$this->attributes[$primaryKey]===null||$this->attributes[$primaryKey]==='')
            $this->attributes[$primaryKey]=$result->getLastInsertId();
        $this->exists=true;
        $this->syncOriginal();
        return true;
    }

    /**
     * 类名转为下划线小写表名
     *
     * @access protected
     * @param class-string $class 类名
     * @return string
     */
    protected static function classToTable(string $class): string {
        $base=basename(str_replace('\\','/',$class));
        $converted=preg_replace(array(
            '/(?<=[a-z])(?=[A-Z])/',
            '/(?<=[A-Z])(?=[A-Z][a-z])/',
            '/(?<=[a-zA-Z])(?=\d)|(?<=\d)(?=[a-zA-Z])/',
        ),'_',$base);
        return strtolower($converted);
    }

}
