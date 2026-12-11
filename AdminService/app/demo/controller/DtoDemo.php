<?php

namespace app\demo\controller;

use app\demo\dto\ContactsDto;
use app\demo\dto\PaginationDto;
use app\demo\dto\RegisterDto;
use app\demo\dto\UserProfileDto;
use app\demo\dto\UserSummaryDto;
use base\Attribute\Produces;
use base\Attribute\Route;
use base\Controller;

/**
 * 请求与响应 DTO 示例
 *
 * - 请求 DTO 从查询串、表单或 JSON 请求体装配并按规则校验
 * - 响应 DTO 通过 `toArray()` 决定输出字段
 */
class DtoDemo extends Controller {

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

}
