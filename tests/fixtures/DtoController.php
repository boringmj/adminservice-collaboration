<?php

namespace Tests\Fixtures;

use base\Attribute\Scene;
use base\Dto\RequestDtoInterface;

/**
 * 请求 DTO 控制器
 *
 * - 不继承控制器基类, 用例直接构造后经容器执行
 */
final class DtoController {

    /**
     * 基础 DTO
     *
     * @access public
     * @param QueryFilterDto $filter 过滤条件
     * @return array<string,mixed>
     */
    public function filter(QueryFilterDto $filter): array {
        return array(
            'page'=>$filter->page,
            'size'=>$filter->size,
            'keyword'=>$filter->keyword,
            'email'=>$filter->email
        );
    }

    /**
     * 路由占位符字段
     *
     * @access public
     * @param RouteIdDto $dto 参数
     * @return array<string,mixed>
     */
    public function routeId(RouteIdDto $dto): array {
        return array('id'=>$dto->id,'keyword'=>$dto->keyword);
    }

    /**
     * 限定数据区
     *
     * @access public
     * @param SourceRestrictedDto $dto 参数
     * @return array<string,mixed>
     */
    public function restricted(SourceRestrictedDto $dto): array {
        return array('page'=>$dto->page);
    }

    /**
     * 枚举字段
     *
     * @access public
     * @param EnumDto $dto 参数
     * @return array<string,mixed>
     */
    public function enums(EnumDto $dto): array {
        return array('status'=>$dto->status->value,'priority'=>$dto->priority->value);
    }

    /**
     * 规则校验
     *
     * @access public
     * @param LoginDto $dto 参数
     * @return array<string,mixed>
     */
    public function login(LoginDto $dto): array {
        return array('username'=>$dto->username,'password'=>$dto->password);
    }

    /**
     * 必填字段
     *
     * @access public
     * @param RequiredDto $dto 参数
     * @return array<string,mixed>
     */
    public function required(RequiredDto $dto): array {
        return array('name'=>$dto->name);
    }

    /**
     * 无 backing 枚举
     *
     * @access public
     * @param UnitEnumDto $dto 参数
     * @return array<string,mixed>
     */
    public function unitEnum(UnitEnumDto $dto): array {
        return array('status'=>$dto->status->name);
    }

    /**
     * 可空枚举
     *
     * @access public
     * @param NullableEnumDto $dto 参数
     * @return array<string,mixed>
     */
    public function nullableEnum(NullableEnumDto $dto): array {
        return array('status'=>$dto->status?->value);
    }

    /**
     * 枚举联合类型
     *
     * @access public
     * @param UnionEnumDto $dto 参数
     * @return array<string,mixed>
     */
    public function unionEnum(UnionEnumDto $dto): array {
        return array('status'=>$dto->status instanceof OrderStatus?$dto->status->value:$dto->status);
    }

    /**
     * 继承构造函数的 self 参数
     *
     * @access public
     * @param ChildRefDto $dto 参数
     * @return array<string,mixed>
     */
    public function inheritedRef(ChildRefDto $dto): array {
        return array('ref'=>$dto->ref);
    }

    /**
     * 枚举接口类型
     *
     * @access public
     * @param BackedEnumInterfaceDto $dto 参数
     * @return array<string,mixed>
     */
    public function backedEnumInterface(BackedEnumInterfaceDto $dto): array {
        return array('status'=>$dto->status);
    }

    /**
     * 请求 DTO 接口类型
     *
     * @access public
     * @param UserDtoInterface $dto 参数
     * @return array<string,mixed>
     */
    public function interfaceDto(UserDtoInterface $dto): array {
        return array('page'=>$dto->page);
    }

    /**
     * 规则包含非构造字段
     *
     * @access public
     * @param ConfirmPasswordDto $dto 参数
     * @return array<string,mixed>
     */
    public function confirmPassword(ConfirmPasswordDto $dto): array {
        return array('password'=>$dto->password);
    }

    /**
     * 默认值参与校验
     *
     * @access public
     * @param DefaultRuleDto $dto 参数
     * @return array<string,mixed>
     */
    public function defaultRule(DefaultRuleDto $dto): array {
        return array('page'=>$dto->page);
    }

    /**
     * 无构造参数的规则 DTO
     *
     * @access public
     * @param RulesOnlyDto $dto 参数
     * @return array<string,mixed>
     */
    public function rulesOnly(RulesOnlyDto $dto): array {
        return array('ok'=>true);
    }

    /**
     * 枚举默认值参与校验
     *
     * @access public
     * @param EnumRuleDto $dto 参数
     * @return array<string,mixed>
     */
    public function enumRule(EnumRuleDto $dto): array {
        return array('status'=>$dto->status->value);
    }

    /**
     * 可变参数 DTO
     *
     * @access public
     * @param VariadicDto $dto 参数
     * @return array<string,mixed>
     */
    public function variadic(VariadicDto $dto): array {
        return array('ok'=>true);
    }

    /**
     * 整数边界枚举
     *
     * @access public
     * @param BoundaryEnumDto $dto 参数
     * @return array<string,mixed>
     */
    public function boundaryEnum(BoundaryEnumDto $dto): array {
        return array('status'=>$dto->status->value);
    }

    /**
     * 字段名映射
     *
     * @access public
     * @param MappedDto $dto 参数
     * @return array<string,mixed>
     */
    public function mapped(MappedDto $dto): array {
        return array('userName'=>$dto->userName,'page'=>$dto->page);
    }

    /**
     * 映射字段必填
     *
     * @access public
     * @param MappedRequiredDto $dto 参数
     * @return array<string,mixed>
     */
    public function mappedRequired(MappedRequiredDto $dto): array {
        return array('userName'=>$dto->userName);
    }

    /**
     * 规则字段来自属性区
     *
     * @access public
     * @param RuleEnumDto $dto 参数
     * @return array<string,mixed>
     */
    public function ruleEnum(RuleEnumDto $dto): array {
        return array('name'=>$dto->name);
    }

    /**
     * 标量整数字段
     *
     * @access public
     * @param ScalarIntDto $dto 参数
     * @return array<string,mixed>
     */
    public function scalarInt(ScalarIntDto $dto): array {
        return array('page'=>$dto->page);
    }

    /**
     * 嵌套 DTO
     *
     * @access public
     * @param NestedOrderDto $dto 参数
     * @return array<string,mixed>
     */
    public function nested(NestedOrderDto $dto): array {
        return array(
            'uuid'=>$dto->uuid,
            'name'=>$dto->user->name,
            'id'=>$dto->user->id
        );
    }

    /**
     * 嵌套 DTO 必填
     *
     * @access public
     * @param NestedRequiredDto $dto 参数
     * @return array<string,mixed>
     */
    public function nestedRequired(NestedRequiredDto $dto): array {
        return array('name'=>$dto->user->name);
    }

    /**
     * 嵌套 DTO 规则
     *
     * @access public
     * @param NestedRuleDto $dto 参数
     * @return array<string,mixed>
     */
    public function nestedRule(NestedRuleDto $dto): array {
        return array('name'=>$dto->user->name);
    }

    /**
     * 可空嵌套 DTO
     *
     * @access public
     * @param NestedNullableDto $dto 参数
     * @return array<string,mixed>
     */
    public function nestedNullable(NestedNullableDto $dto): array {
        return array('name'=>$dto->user?->name);
    }

    /**
     * 自引用嵌套 DTO
     *
     * @access public
     * @param NestedDepthDto $dto 参数
     * @return array<string,mixed>
     */
    public function nestedDepth(NestedDepthDto $dto): array {
        return array('ok'=>true);
    }

    /**
     * 嵌套默认对象带规则
     *
     * @access public
     * @param NestedDefaultRuleDto $dto 参数
     * @return array<string,mixed>
     */
    public function nestedDefaultRule(NestedDefaultRuleDto $dto): array {
        return array('name'=>$dto->user->name);
    }

    /**
     * 形参声明为 DTO 根接口
     *
     * @access public
     * @param RequestDtoInterface $dto 参数
     * @return array<string,mixed>
     */
    public function directInterface(RequestDtoInterface $dto): array {
        return array('ok'=>true);
    }

    /**
     * DTO 数组
     *
     * @access public
     * @param DtoArrayListDto $dto 参数
     * @return array<string,mixed>
     */
    public function dtoArray(DtoArrayListDto $dto): array {
        $items=array();
        foreach($dto->items as $item)
            $items[]=array('name'=>$item->name,'id'=>$item->id);
        return array('items'=>$items);
    }

    /**
     * 带规则的 DTO 数组
     *
     * @access public
     * @param DtoArrayRuleListDto $dto 参数
     * @return array<string,mixed>
     */
    public function dtoArrayRule(DtoArrayRuleListDto $dto): array {
        return array('count'=>count($dto->items));
    }

    /**
     * DTO 数组必填
     *
     * @access public
     * @param DtoArrayRequiredDto $dto 参数
     * @return array<string,mixed>
     */
    public function dtoArrayRequired(DtoArrayRequiredDto $dto): array {
        return array('count'=>count($dto->items));
    }

    /**
     * DTO 数组嵌套深度
     *
     * @access public
     * @param DtoArrayDepthDto $dto 参数
     * @return array<string,mixed>
     */
    public function dtoArrayDepth(DtoArrayDepthDto $dto): array {
        return array('count'=>count($dto->items));
    }

    /**
     * 默认 DTO 数组带规则
     *
     * @access public
     * @param DtoArrayDefaultRuleDto $dto 参数
     * @return array<string,mixed>
     */
    public function dtoArrayDefaultRule(DtoArrayDefaultRuleDto $dto): array {
        return array('count'=>count($dto->items));
    }

    /**
     * 可空 DTO 数组
     *
     * @access public
     * @param DtoArrayNullableDto $dto 参数
     * @return array<string,mixed>
     */
    public function dtoArrayNullable(DtoArrayNullableDto $dto): array {
        return array('count'=>$dto->items===null?null:count($dto->items));
    }

    /**
     * 默认子对象参数没有对应属性
     *
     * @access public
     * @param NestedPlainDefaultDto $dto 参数
     * @return array<string,mixed>
     */
    public function nestedPlain(NestedPlainDefaultDto $dto): array {
        return array('ok'=>true);
    }

    /**
     * 字段级数据区
     *
     * @access public
     * @param FieldSourceDto $dto 参数
     * @return array<string,mixed>
     */
    public function fieldSource(FieldSourceDto $dto): array {
        return array('fromGet'=>$dto->fromGet,'fromPost'=>$dto->fromPost);
    }

    /**
     * 字段级 ALL_PARAM 覆盖
     *
     * @access public
     * @param FieldSourceOverrideDto $dto 参数
     * @return array<string,mixed>
     */
    public function fieldSourceOverride(FieldSourceOverrideDto $dto): array {
        return array('queryOnly'=>$dto->queryOnly,'anywhere'=>$dto->anywhere);
    }

    /**
     * 来源枚举与掩码组合
     *
     * @access public
     * @param EnumSourceDto $dto 参数
     * @return array<string,mixed>
     */
    public function enumSource(EnumSourceDto $dto): array {
        return array(
            'fromGet'=>$dto->fromGet,
            'fromPost'=>$dto->fromPost,
            'fromBoth'=>$dto->fromBoth
        );
    }

    /**
     * 嵌套 DTO 的字段级数据区
     *
     * @access public
     * @param NestedSourceParentDto $dto 参数
     * @return array<string,mixed>
     */
    public function nestedSource(NestedSourceParentDto $dto): array {
        return array('value'=>$dto->child->value);
    }

    /**
     * 场景: create
     *
     * @access public
     * @param SceneDto $dto 参数
     * @return array<string,mixed>
     */
    public function sceneCreate(#[Scene('create')] SceneDto $dto): array {
        return array('name'=>$dto->name);
    }

    /**
     * 场景: update
     *
     * @access public
     * @param SceneDto $dto 参数
     * @return array<string,mixed>
     */
    public function sceneUpdate(#[Scene('update')] SceneDto $dto): array {
        return array('name'=>$dto->name);
    }

    /**
     * 未知场景
     *
     * @access public
     * @param SceneDto $dto 参数
     * @return array<string,mixed>
     */
    public function sceneUnknown(#[Scene('nope')] SceneDto $dto): array {
        return array('name'=>$dto->name);
    }

    /**
     * 不支持场景的 DTO
     *
     * @access public
     * @param QueryFilterDto $dto 参数
     * @return array<string,mixed>
     */
    public function sceneNoSupport(#[Scene('create')] QueryFilterDto $dto): array {
        return array('keyword'=>$dto->keyword);
    }

    /**
     * 场景字段缺少规则
     *
     * @access public
     * @param SceneBadRulesDto $dto 参数
     * @return array<string,mixed>
     */
    public function sceneBadRules(#[Scene('create')] SceneBadRulesDto $dto): array {
        return array('name'=>$dto->name);
    }

    /**
     * 单字段上传
     *
     * @access public
     * @param UploadDto $dto 参数
     * @return array<string,mixed>
     */
    public function upload(UploadDto $dto): array {
        return array('count'=>count($dto->files));
    }

    /**
     * 上传表单
     *
     * @access public
     * @param UploadFormDto $dto 参数
     * @return array<string,mixed>
     */
    public function uploadForm(UploadFormDto $dto): array {
        return array('fields'=>count($dto->form));
    }

    /**
     * 可空上传
     *
     * @access public
     * @param NullableUploadDto $dto 参数
     * @return array<string,mixed>
     */
    public function uploadNullable(NullableUploadDto $dto): array {
        return array('null'=>$dto->files===null);
    }

    /**
     * 嵌套 DTO 中的上传字段
     *
     * @access public
     * @param NestedUploadParentDto $dto 参数
     * @return array<string,mixed>
     */
    public function nestedUpload(NestedUploadParentDto $dto): array {
        return array('ok'=>true);
    }

}
