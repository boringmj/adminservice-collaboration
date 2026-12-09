<?php

namespace AdminService\View\Compiler;

use AdminService\View\Parser\Expression\Binary;
use AdminService\View\Parser\Expression\ExpressionInterface;
use AdminService\View\Parser\Expression\Literal;
use AdminService\View\Parser\Expression\Unary;
use AdminService\View\Parser\Expression\Variable;
use AdminService\View\Parser\Node\EchoNode;
use AdminService\View\Parser\Node\ForeachNode;
use AdminService\View\Parser\Node\IfNode;
use AdminService\View\Parser\Node\TextNode;
use AdminService\View\Parser\Parser;
use base\View\CodeTemplateCompilerInterface;
use base\View\CompiledTemplateInterface;
use base\View\TemplateSourceInterface;

use function count;
use function var_export;

/**
 * PHP 模板编译器
 *
 * - 同一棵 AST 可生成解释产物或 PHP 闭包代码
 * - 循环变量以覆盖层传递, 不生成逐轮复制数据的代码
 *
 * @access public
 * @package AdminService\View\Compiler
 * @version 1.1.0
 */
final class PhpCompiler implements CodeTemplateCompilerInterface {

    /**
     * 编译器版本
     */
    public const VERSION='3';

    /**
     * 解析器
     * @var Parser
     */
    private Parser $parser;

    /**
     * 临时变量序号
     * @var int
     */
    private int $counter=0;

    /**
     * 构造方法
     *
     * @access public
     * @param Parser|null $parser 解析器(null = 新建)
     */
    public function __construct(?Parser $parser=null) {
        $this->parser=$parser??new Parser();
    }

    /**
     * 编译为解释产物
     *
     * @access public
     * @param TemplateSourceInterface $source 模板来源
     * @return CompiledTemplateInterface
     */
    public function compile(TemplateSourceInterface $source): CompiledTemplateInterface {
        return new InterpretedTemplate($this->parser->parse(
            $source->content(),
            $source->path()??'string template'
        ));
    }

    /**
     * 生成 PHP 闭包代码
     *
     * @access public
     * @param TemplateSourceInterface $source 模板来源
     * @return string
     */
    public function code(TemplateSourceInterface $source): string {
        $this->counter=0;
        $nodes=$this->parser->parse($source->content(),$source->path()??'string template');
        return "static function(array \$data): string {\n"
            ."\$out='';\n"
            ."\$__scope0=array();\n"
            .$this->compileNodes($nodes,'$data','$__scope0',false)
            ."return \$out;\n"
            ."}";
    }

    /**
     * 生成节点代码
     *
     * @access private
     * @param array<int,mixed> $nodes 节点
     * @param string $dataVar 数据变量名
     * @param string $scopeVar 循环变量覆盖层变量名
     * @param bool $scoped 当前是否处于循环变量作用域
     * @return string
     */
    private function compileNodes(array $nodes,string $dataVar,string $scopeVar,bool $scoped): string {
        $code='';
        foreach($nodes as $node) {
            if($node instanceof TextNode) {
                $code.='$out.='.var_export($node->text,true).";\n";
                continue;
            }
            if($node instanceof EchoNode) {
                $method=$node->escape?'escape':'raw';
                $code.='$out.=\AdminService\View\Runtime::'.$method
                    .'('.$this->readCode($node->path,$dataVar,$scopeVar,$scoped).");\n";
                continue;
            }
            if($node instanceof IfNode) {
                $code.='if('.$this->compileExpression($node->condition,$dataVar,$scopeVar,$scoped)."){\n"
                    .$this->compileNodes($node->then,$dataVar,$scopeVar,$scoped)
                    ."}\n";
                if($node->else!==array())
                    $code.="else{\n".$this->compileNodes($node->else,$dataVar,$scopeVar,$scoped)."}\n";
                continue;
            }
            if($node instanceof ForeachNode) {
                $index=++$this->counter;
                $items='$__items'.$index;
                $key='$__key'.$index;
                $value='$__value'.$index;
                $childScope='$__scope'.$index;
                $code.=$items.'=\AdminService\View\Runtime::iterable('
                    .$this->readCode($node->source,$dataVar,$scopeVar,$scoped).");\n";
                $code.='foreach('.$items.' as '.$key.'=>'.$value."){\n";
                if(count($node->item)===1&&($node->key===null||count($node->key)===1)) {
                    $code.=$childScope.'='.($scoped?$scopeVar:'array()').";\n";
                    $code.=$childScope.'['.var_export($node->item[0],true).']='.$value.";\n";
                    if($node->key!==null)
                        $code.=$childScope.'['.var_export($node->key[0],true).']='.$key.";\n";
                    $code.=$this->compileNodes($node->body,$dataVar,$childScope,true)."}\n";
                    continue;
                }
                $child='$__data'.$index;
                $code.=$child.'='.$dataVar.";\n";
                if($scoped)
                    $code.='\AdminService\View\Runtime::applyScope('.$child.','.$scopeVar.");\n";
                $code.='\AdminService\View\Runtime::assign('.$child.','
                    .var_export($node->item,true).','.$value.");\n";
                if($node->key!==null)
                    $code.='\AdminService\View\Runtime::assign('.$child.','
                        .var_export($node->key,true).','.$key.");\n";
                $code.=$this->compileNodes($node->body,$child,$scopeVar,false)."}\n";
            }
        }
        return $code;
    }

    /**
     * 生成按路径读取的代码
     *
     * @access private
     * @param array<int,int|string> $path 路径段
     * @param string $dataVar 数据变量名
     * @param string $scopeVar 循环变量覆盖层变量名
     * @param bool $scoped 当前是否处于循环变量作用域
     * @return string
     */
    private function readCode(array $path,string $dataVar,string $scopeVar,bool $scoped): string {
        return '\AdminService\View\Runtime::get('.$dataVar.','.var_export($path,true)
            .($scoped?','.$scopeVar:'').')';
    }

    /**
     * 生成表达式代码
     *
     * @access private
     * @param ExpressionInterface $expression 表达式
     * @param string $dataVar 数据变量名
     * @param string $scopeVar 循环变量覆盖层变量名
     * @param bool $scoped 当前是否处于循环变量作用域
     * @return string
     */
    private function compileExpression(ExpressionInterface $expression,string $dataVar,string $scopeVar,bool $scoped): string {
        if($expression instanceof Literal)
            return var_export($expression->value,true);
        if($expression instanceof Variable)
            return $this->readCode($expression->path,$dataVar,$scopeVar,$scoped);
        if($expression instanceof Unary) {
            $operand=$this->compileExpression($expression->operand,$dataVar,$scopeVar,$scoped);
            if($expression->operator==='!')
                return '(!'.$operand.')';
            return '(-\AdminService\View\Runtime::number('.$operand.'))';
        }
        if($expression instanceof Binary)
            return '('.$this->compileExpression($expression->left,$dataVar,$scopeVar,$scoped)
                .' '.$expression->operator.' '
                .$this->compileExpression($expression->right,$dataVar,$scopeVar,$scoped).')';
        return 'false';
    }

}
