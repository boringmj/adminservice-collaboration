<?php

namespace app\demo\controller;

use app\demo\dto\ContactsDto;
use app\demo\dto\PaginationDto;
use app\demo\dto\RegisterDto;
use app\demo\dto\SceneUserDto;
use app\demo\dto\SourceDemoDto;
use app\demo\dto\UploadDemoDto;
use app\demo\dto\UserBindingRequestDto;
use app\demo\dto\UserBindingResponseDto;
use app\demo\dto\UserProfileDto;
use app\demo\dto\UserSummaryDto;
use base\Attribute\Produces;
use base\Attribute\Route;
use base\Attribute\Scene;
use base\Controller;

/**
 * 请求与响应 DTO 示例
 *
 * - 请求 DTO 从查询串、表单或 JSON 请求体装配并按规则校验
 * - 响应 DTO 通过 `toArray()` 决定输出字段
 */
class DtoDemo extends Controller {

    /**
     * DTO 示例索引
     *
     * - 列出可用路由与请求示例
     *
     * @access public
     * @return array<string,mixed>
     */
    #[Route('GET','/demo/dto',name:'demo.dto.index')]
    #[Produces('application/json')]
    public function index(): array {
        return array('examples'=>array(
            array(
                'method'=>'GET',
                'path'=>'/demo/dto/echo',
                'query'=>'page=2&page_size=20&keyword=框架',
                'feature'=>'字段名映射、规则校验与响应 DTO'
            ),
            array(
                'method'=>'GET',
                'path'=>'/demo/dto/nested',
                'query'=>'username=alice&contact[name]=张三&contact[phone]=13800000000',
                'feature'=>'嵌套请求 DTO 与嵌套规则'
            ),
            array(
                'method'=>'GET',
                'path'=>'/demo/dto/array',
                'query'=>'contacts[0][name]=张三&contacts[0][phone]=13800000000',
                'feature'=>'DTO 数组'
            ),
            array(
                'method'=>'GET',
                'path'=>'/demo/dto/nested-response',
                'query'=>'',
                'feature'=>'嵌套响应 DTO'
            ),
            array(
                'method'=>'POST',
                'path'=>'/demo/dto/scene/create',
                'body'=>'{"user_name":"alice","token":"t","status":"open"}',
                'feature'=>'create 场景与枚举转换'
            ),
            array(
                'method'=>'POST',
                'path'=>'/demo/dto/scene/update',
                'body'=>'{"user_name":"alice"}',
                'feature'=>'update 场景跳过令牌'
            ),
            array(
                'method'=>'POST',
                'path'=>'/demo/dto/source?from_get=Q',
                'body'=>'{"from_post":"P"}',
                'feature'=>'字段级数据区'
            ),
            array(
                'method'=>'POST',
                'path'=>'/demo/dto/upload',
                'body'=>'multipart/form-data, 文件字段 file',
                'feature'=>'上传文件装配'
            ),
            array(
                'method'=>'GET',
                'path'=>'/demo/dto/model',
                'query'=>'user_name=alice&age=20&status=1&token=ignored',
                'feature'=>'DTO 与模型绑定: 请求 DTO 转为模型, 响应 DTO 从模型构造'
            )
        ));
    }

    /**
     * 回显分页参数
     *
     * - 校验失败返回 422; JSON 请求的正文包含 `error.errors`
     * - 响应只输出 `toArray()` 声明的字段
     *
     * @access public
     * @param PaginationDto $query 分页参数
     * @return UserSummaryDto
     */
    #[Route('GET','/demo/dto/echo',name:'demo.dto.echo')]
    #[Produces('application/json')]
    public function echo(PaginationDto $query): UserSummaryDto {
        return new UserSummaryDto($query->page,$query->size,$query->keyword);
    }

    /**
     * 回显嵌套 DTO
     *
     * - `contact` 子对象按同名子数组装配
     *
     * @access public
     * @param RegisterDto $query 注册参数
     * @return array<string,mixed>
     */
    #[Route('GET','/demo/dto/nested',name:'demo.dto.nested')]
    #[Produces('application/json')]
    public function nested(RegisterDto $query): array {
        return array(
            'username'=>$query->username,
            'contact'=>array(
                'name'=>$query->contact->name,
                'phone'=>$query->contact->phone
            )
        );
    }

    /**
     * 回显 DTO 数组
     *
     * - `contacts` 是顺序数组, 每个元素按同名子数组装配
     *
     * @access public
     * @param ContactsDto $query 联系人参数
     * @return array<string,mixed>
     */
    #[Route('GET','/demo/dto/array',name:'demo.dto.array')]
    #[Produces('application/json')]
    public function dtoArray(ContactsDto $query): array {
        $contacts=array();
        foreach($query->contacts as $contact)
            $contacts[]=array('name'=>$contact->name,'phone'=>$contact->phone);
        return array('contacts'=>$contacts);
    }

    /**
     * 回显嵌套响应 DTO
     *
     * - 嵌套字段由 `JsonSerializable` 递归序列化
     *
     * @access public
     * @return UserProfileDto
     */
    #[Route('GET','/demo/dto/nested-response',name:'demo.dto.nested_response')]
    #[Produces('application/json')]
    public function nestedResponse(): UserProfileDto {
        return new UserProfileDto(
            new UserSummaryDto(1,10,'json'),
            array('a','b')
        );
    }

    /**
     * 场景: create
     *
     * - 校验用户名、令牌与枚举状态
     *
     * @access public
     * @param SceneUserDto $form 表单参数
     * @return array<string,mixed>
     */
    #[Route('POST','/demo/dto/scene/create',name:'demo.dto.scene.create')]
    #[Produces('application/json')]
    public function sceneCreate(#[Scene('create')] SceneUserDto $form): array {
        return array(
            'scene'=>'create',
            'name'=>$form->name,
            'status'=>$form->status?->value
        );
    }

    /**
     * 场景: update
     *
     * - 跳过令牌校验
     *
     * @access public
     * @param SceneUserDto $form 表单参数
     * @return array<string,mixed>
     */
    #[Route('POST','/demo/dto/scene/update',name:'demo.dto.scene.update')]
    #[Produces('application/json')]
    public function sceneUpdate(#[Scene('update')] SceneUserDto $form): array {
        return array(
            'scene'=>'update',
            'name'=>$form->name,
            'status'=>$form->status?->value
        );
    }

    /**
     * 字段级数据区
     *
     * - 类级只读查询串, `fromPost` 改读表单体
     *
     * @access public
     * @param SourceDemoDto $form 表单参数
     * @return array<string,mixed>
     */
    #[Route('POST','/demo/dto/source',name:'demo.dto.source')]
    #[Produces('application/json')]
    public function source(SourceDemoDto $form): array {
        return array('fromGet'=>$form->fromGet,'fromPost'=>$form->fromPost);
    }

    /**
     * 上传文件
     *
     * - 需使用 multipart/form-data, 文件字段名为 file
     *
     * @access public
     * @param UploadDemoDto $form 表单参数
     * @return array<string,mixed>
     */
    #[Route('POST','/demo/dto/upload',name:'demo.dto.upload')]
    #[Produces('application/json')]
    public function upload(UploadDemoDto $form): array {
        $names=array();
        foreach($form->file as $file)
            $names[]=$file->getName();
        return array('count'=>count($form->file),'names'=>$names);
    }

    /**
     * DTO 与模型绑定
     *
     * - 请求 DTO 将 `user_name` 映射到 DTO 字段 `displayName`, 再通过 `#[MapTo('name')]` 写入模型属性 `name`
     * - 响应 DTO 通过 `#[MapFrom('name')]` 从模型属性 `name` 读取到字段 `displayName`, 输出键仍为 `name`
     * - `token` 不在 `User::$fillable` 中, 不进入模型属性
     *
     * @access public
     * @param UserBindingRequestDto $form 请求参数
     * @return UserBindingResponseDto
     */
    #[Route('GET','/demo/dto/model',name:'demo.dto.model')]
    #[Produces('application/json')]
    public function modelBinding(UserBindingRequestDto $form): UserBindingResponseDto {
        return UserBindingResponseDto::fromModel($form->toModel());
    }

}
