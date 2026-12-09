<?php

namespace AdminService\View\Parser\Expression;

/**
 * 二元表达式
 *
 * @access public
 * @package AdminService\View\Parser\Expression
 * @version 1.1.0
 */
final class Binary implements ExpressionInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $operator 运算符
     * @param ExpressionInterface $left 左操作数
     * @param ExpressionInterface $right 右操作数
     */
    public function __construct(
        public string $operator,
        public ExpressionInterface $left,
        public ExpressionInterface $right
    ) {
    }

    /**
     * 计算表达式
     *
     * @access public
     * @param array<string,mixed> $data 模板数据
     * @param array<string,mixed> $scope 循环变量覆盖层
     * @return mixed
     */
    public function evaluate(array $data,array $scope=array()): mixed {
        // 与编译后的 PHP 表达式一致: 逻辑运算短路, 不计算未选中分支
        if($this->operator==='&&')
            return (bool)$this->left->evaluate($data,$scope)&&(bool)$this->right->evaluate($data,$scope);
        if($this->operator==='||')
            return (bool)$this->left->evaluate($data,$scope)||(bool)$this->right->evaluate($data,$scope);
        $left=$this->left->evaluate($data,$scope);
        $right=$this->right->evaluate($data,$scope);
        return match($this->operator) {
            '==' => $left==$right,
            '!=' => $left!=$right,
            '<' => $left<$right,
            '>' => $left>$right,
            '<=' => $left<=$right,
            '>=' => $left>=$right,
            default => null
        };
    }

}
