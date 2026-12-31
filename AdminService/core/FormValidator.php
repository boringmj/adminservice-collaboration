<?php

namespace AdminService;

use base\SceneValidator;

use function array_map;
use function count;
use function explode;
use function filter_var;
use function function_exists;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_null;
use function is_numeric;
use function is_object;
use function is_scalar;
use function is_string;
use function json_decode;
use function json_last_error;
use function mb_strlen;
use function mb_substr;
use function method_exists;
use function preg_match;
use function preg_match_all;
use function str_repeat;
use function str_replace;
use function strpos;
use function strtolower;
use function strtotime;
use function trim;
use function ucwords;

/**
 * 表单验证器类
 * 
 * @access public
 * @package AdminService
 * @version 1.0.3
 */
class FormValidator extends SceneValidator {

    /**
     * 待脱敏数据字段
     * @var array
     */
    protected array $sanitize_field=[];

    /**
     * 支持的脱敏方式
     * @var array
     */
    protected array $sensitive_patterns=[
        'only_first',
        'only_last',
        'hide',
        'replace',
        'hint'
    ];

    /**
     * 仅接受标量值的规则
     *
     * - 数组/对象进入这些规则时直接产生校验错误
     * - 避免 strtotime()/preg_match() 的 TypeError、警告或静默通过
     *
     * @var array<string>
     */
    protected array $scalar_rules=[
        'email','min','max','min_length','max_length','numeric','integer','url',
        'regex','in','not_in','date','after','before','between','not_between','ip','phone','json'
    ];

    /**
     * 验证规则对应的错误消息默认模板
     * @var array
     */
    protected array $messages_default=[
        'required'      => '{field} 不能为空',
        'email'         => '{field} 必须是有效的邮箱地址',
        'min'           => '{field} 必须大于等于{param}',
        'max'           => '{field} 必须小于等于{param}',
        'min_length'    => '{field} 长度不能小于{param}',
        'max_length'    => '{field} 长度不能大于{param}',
        'numeric'       => '{field} 必须是数字',
        'integer'       => '{field} 必须是整数',
        'url'           => '{field} 必须是有效的URL',
        'regex'         => '{field} 格式不正确',
        'in'            => '{field} 必须在{param}之中',
        'not_in'        => '{field} 不能在{param}之中',
        'same'          => '{field} 必须和{param}相同',
        'different'     => '{field} 必须和{param}不同',
        'date'          => '{field} 必须是有效的日期',
        'after'         => '{field} 必须在{param}之后',
        'before'        => '{field} 必须在{param}之前',
        'between'       => '{field} 必须在{min}和{max}之间',
        'not_between'   => '{field} 不能在{min}和{max}之间',
        'ip'            => '{field} 必须是有效的IP地址',
        'phone'         => '{field} 必须是有效的手机号',
        'json'          => '{field} 必须是有效的JSON字符串',
        'array'         => '{field} 必须是数组',
        'sensitive'     => '', // 脱敏标记
    ];

    /**
     * 实现验证规则检查
     * 
     * @param string $field 字段名称
     * @param string $rule 规则名称
     * @param mixed $value 字段值
     * @param mixed $param 规则参数
     * @return bool
     */
    protected function checkRule(string $field,string $rule,mixed $value,mixed $param=null): bool {
        // 规则名大小写不敏感; 空白归一为下划线, 保证标量保护与消息模板命中
        $rule=str_replace(' ','_',strtolower(trim($rule)));
        $method='validate'.str_replace(' ','',ucwords(str_replace('_',' ',$rule)));
        // 未知规则属于声明错误, 空值跳过前也必须报错
        if(!method_exists($this,$method)) {
            $this->error($field,[
                'rule'=>$rule,
                'param'=>$param,
                'value'=>$this->data[$field]??null,
                'msg'=>"验证规则 '{$rule}' 不存在"
            ]);
            return false;
        }
        // 非 required 字段值为 null 时, 格式规则一律跳过(可选字段可不填); 脱敏标记不受影响
        if($value===null&&$rule!=='required'&&$rule!=='sensitive')
            return true;
        if(in_array($rule,$this->scalar_rules,true)&&(is_array($value)||is_object($value)))
            return $this->addError($field,$rule,$param);
        return $this->$method($field,$value,$param);
    }

    /**
     * 替换消息模板中的占位符
     * 
     * @param string $template 消息模板
     * @param array<string,mixed> $context 替换上下文
     * @return string
     */
    protected function replacePlaceholders(string $template,array $context): string {
        foreach($context as $key=>$val) {
            $placeholder='{'.$key.'}';
            if(strpos($template,$placeholder)!==false) {
                $template=str_replace($placeholder,$this->stringify($val),$template);
            }
        }
        return $template;
    }

    /**
     * 将值转换为可读字符串
     * 
     * @param mixed $value
     * @return string
     */
    protected function stringify(mixed $value): string {
        if(is_array($value)) {
            return implode(',',$value);
        }
        if($value===null) {
            return '空';
        }
        if(is_bool($value)) {
            return $value?'是':'否';
        }
        return (string)$value;
    }

    /**
     * 寻找错误模板
     * 
     * @param string $field 字段名
     * @param string $rule 规则名
     * @return string
     */
    protected function findErrorMessage(string $field,string $rule): string {
        return $this->messages[$field.'.'.$rule]
            ??$this->messages[$field]
            ??$this->messages_default[$rule]
            ??'{field} 验证失败';
    }

    /**
     * 添加验证错误
     * 
     * @param string $field 字段名
     * @param string $rule 规则名
     * @param mixed $param 规则参数
     * @param ?string $template 错误模板
     * @return false
     */
    protected function addError(string $field,string $rule,mixed $param=null,?string $template=null): bool {
        if($template===null) $template=$this->findErrorMessage($field,$rule);
        $context=[
            'field'=>$field,
            'param'=>$param,
            'value'=>$this->data[$field]??null
        ];
        // 特殊处理between规则
        if(in_array($rule,['between','not_between'])&&$param!==null) {
            $range=explode(',',(string)$param);
            if(count($range)===2) {
                $context['min']=trim($range[0]);
                $context['max']=trim($range[1]);
            }
        }
        $message=$this->replacePlaceholders($template,$context);
        $this->error($field,[
            'rule'=>$rule,
            'param'=>$param,
            'value'=>$this->data[$field]??null,
            'msg'=>$message
        ]);
        return false;
    }

    /**
     * 脱敏数据
     * 
     * @param array<string,mixed> $data 待脱敏的数据
     * @return array
     */
    public function sanitize(array $data): array {
        foreach($data as $field=>&$items) {
            // 检查字段是否需要脱敏
            if(!isset($this->sanitize_field[$field]))
                continue;
            // 获取脱敏方式(默认为 hide)
            $pattern=$this->sanitize_field[$field];
            if(!in_array($pattern,$this->sensitive_patterns,true))
                $pattern='hide';
            // 处理每个条目
            foreach($items as &$item) {
                if(isset($item['value']))
                    $item['value']=$this->applySanitization($item['value'],$pattern);
            }
        }
        return $data;
    }
    
    /**
     * 添加待脱敏数据字段(覆盖原则)
     * 
     * @param string $field 字段名
     * @param ?string $pattern 脱敏方式
     * @return bool
     */
    public function addSensitiveField(string $field,?string $pattern=null): bool {
        $this->sanitize_field[$field]=$pattern??'hide';
        return true;
    }
    
    /**
     * 应用脱敏规则
     * 
     * @param mixed $value 原始值
     * @param string $pattern 脱敏方式
     * @return string 脱敏后的值
     */
    protected function applySanitization(mixed $value,string $pattern): string {
        // 非字符串值转为字符串
        $strValue=is_scalar($value)?(string)$value:'';
        $length=$this->stringLength($strValue);
        // 空值直接返回
        if($length===0)
            return '';
        // 应用脱敏规则
        switch($pattern) {
            case 'only_first':
                return $length===1?'*':mb_substr($strValue,0,1).str_repeat('*',$length-1);
            case 'only_last':
                return $length===1?'*':str_repeat('*',$length-1).mb_substr($strValue,-1);
            case 'replace':
                return str_repeat('*',$length);
            case 'hint':
                return '**已脱敏**';
            case 'hide':
            default:
                return '***';
        }
    }

    /**
     * 获取字符长度
     * 
     * @param string $value 字符串
     * @return int
     */
    protected function stringLength(string $value): int {
        // 判断是否支持mbstring函数
        if(function_exists('mb_strlen'))
            return mb_strlen($value);
        // 检查是否为有效的 UTF-8 字符串(正则方式)
        if(!preg_match('//u',$value))
            throw new Exception('The given string is not valid UTF-8.');
        // 使用正则统计字符数量
        preg_match_all('/./u',$value,$matches);
        return count($matches[0]);
    }

    // ===================== 验证规则实现 =====================

    protected function validateRequired(string $field,mixed $value,mixed $_): bool {
        if(is_null($value)) {
            return $this->addError($field,'required');
        }
        
        if(is_string($value)&&trim($value)==='') {
            return $this->addError($field,'required');
        }
        
        if(is_array($value)&&count($value)<1) {
            return $this->addError($field,'required');
        }
        
        return true;
    }

    protected function validateEmail(string $field,mixed $value,mixed $_): bool {
        // 空串视为未填(可选字段); 其余值(含 "0")一律参与校验
        if($value!==''&&!filter_var($value,FILTER_VALIDATE_EMAIL)) {
            return $this->addError($field,'email');
        }
        return true;
    }

    protected function validateMin(string $field,mixed $value,mixed $param): bool {
        if(!is_numeric($param))
            return $this->addError($field,'min',$param,'{field} 的区间参数无效');
        if(is_numeric($value)&&$value<$param) {
            return $this->addError($field,'min',$param);
        }
        return true;
    }

    protected function validateMax(string $field,mixed $value,mixed $param): bool {
        if(!is_numeric($param))
            return $this->addError($field,'max',$param,'{field} 的区间参数无效');
        if(is_numeric($value)&&$value>$param) {
            return $this->addError($field,'max',$param);
        }
        return true;
    }

    protected function validateMinLength(string $field,mixed $value,mixed $param): bool {
        if(!is_numeric($param))
            return $this->addError($field,'min_length',$param,'{field} 的区间参数无效');
        if(is_string($value)&&$this->stringLength($value)<$param) {
            return $this->addError($field,'min_length',$param);
        }
        return true;
    }

    protected function validateMaxLength(string $field,mixed $value,mixed $param): bool {
        if(!is_numeric($param))
            return $this->addError($field,'max_length',$param,'{field} 的区间参数无效');
        if(is_string($value)&&$this->stringLength($value)>$param) {
            return $this->addError($field,'max_length',$param);
        }
        return true;
    }

    protected function validateNumeric(string $field,mixed $value,mixed $_): bool {
        if(!is_numeric($value)) {
            return $this->addError($field,'numeric');
        }
        return true;
    }

    protected function validateInteger(string $field,mixed $value,mixed $_): bool {
        // 布尔值不是整数; 与 numeric 规则保持一致
        if(is_bool($value)||filter_var($value,FILTER_VALIDATE_INT)===false) {
            return $this->addError($field,'integer');
        }
        return true;
    }

    protected function validateUrl(string $field,mixed $value,mixed $_): bool {
        // 空串视为未填(可选字段); 其余值(含 "0")一律参与校验
        if($value!==''&&!filter_var($value,FILTER_VALIDATE_URL)) {
            return $this->addError($field,'url');
        }
        return true;
    }

    protected function validateRegex(string $field,mixed $value,mixed $param): bool {
        if(!is_string($param)||$param===''||@preg_match($param,(string)$value)!==1) {
            return $this->addError($field,'regex',$param);
        }
        return true;
    }

    protected function validateIn(string $field,mixed $value,mixed $param): bool {
        $options=array_map('trim',explode(',',(string)$param));
        if(is_bool($value)||!in_array((string)$value,$options,true)) {
            return $this->addError($field,'in',$param);
        }
        return true;
    }

    protected function validateNotIn(string $field,mixed $value,mixed $param): bool {
        $options=array_map('trim',explode(',',(string)$param));
        if(is_bool($value)||in_array((string)$value,$options,true)) {
            return $this->addError($field,'not_in',$param);
        }
        return true;
    }

    protected function validateSame(string $field,mixed $value,mixed $param): bool {
        $otherValue=$this->data[$param]??null;
        if($value!==$otherValue) {
            return $this->addError($field,'same',$param);
        }
        return true;
    }

    protected function validateDifferent(string $field,mixed $value,mixed $param): bool {
        $otherValue=$this->data[$param]??null;
        if($value===$otherValue) {
            return $this->addError($field,'different',$param);
        }
        return true;
    }

    protected function validateDate(string $field,mixed $value,mixed $_): bool {
        if(strtotime($value)===false) {
            return $this->addError($field,'date');
        }
        return true;
    }

    protected function validateAfter(string $field,mixed $value,mixed $param): bool {
        $time=strtotime($value);
        $paramTime=strtotime($param);
        if($time===false||$paramTime===false||$time<=$paramTime) {
            return $this->addError($field,'after',$param);
        }
        return true;
    }

    protected function validateBefore(string $field,mixed $value,mixed $param): bool {
        $time=strtotime($value);
        $paramTime=strtotime($param);
        if($time===false||$paramTime===false||$time>=$paramTime) {
            return $this->addError($field,'before',$param);
        }
        return true;
    }

    /**
     * 解析 between / not_between 的区间参数
     *
     * @param mixed $param 规则参数
     * @return array{0:string,1:string}|null 解析失败返回 null
     */
    protected function parseRange(mixed $param): ?array {
        if(!is_string($param)||$param==='')
            return null;
        $parts=explode(',',$param);
        if(count($parts)!==2)
            return null;
        $min=trim($parts[0]);
        $max=trim($parts[1]);
        if($min===''||$max===''||!is_numeric($min)||!is_numeric($max))
            return null;
        if((float)$min>(float)$max)
            return null;
        return array($min,$max);
    }

    protected function validateBetween(string $field,mixed $value,mixed $param): bool {
        $range=$this->parseRange($param);
        if($range===null) {
            return $this->addError($field,'between',$param,'{field} 的区间参数无效');
        }
        list($min,$max)=$range;
        if(is_numeric($value)) {
            if($value<$min||$value>$max) {
                return $this->addError($field,'between',$param);
            }
        } elseif(is_string($value)) {
            $length=$this->stringLength($value);
            if($length<$min||$length>$max) {
                return $this->addError($field,'between',$param);
            }
        }
        return true;
    }

    protected function validateNotBetween(string $field,mixed $value,mixed $param): bool {
        $range=$this->parseRange($param);
        if($range===null) {
            return $this->addError($field,'not_between',$param,'{field} 的区间参数无效');
        }
        list($min,$max)=$range;
        if(is_numeric($value)) {
            if($value>=$min&&$value<=$max) {
                return $this->addError($field,'not_between',$param);
            }
        } elseif(is_string($value)) {
            $length=$this->stringLength($value);
            if($length>=$min&&$length<=$max) {
                return $this->addError($field,'not_between',$param);
            }
        }
        return true;
    }

    protected function validateIp(string $field,mixed $value,mixed $_): bool {
        if(!filter_var($value,FILTER_VALIDATE_IP)) {
            return $this->addError($field,'ip');
        }
        return true;
    }

    protected function validatePhone(string $field,mixed $value,mixed $_): bool {
        if(!preg_match('/^1[3-9]\d{9}\z/',$value)) {
            return $this->addError($field,'phone');
        }
        return true;
    }

    protected function validateJson(string $field,mixed $value,mixed $_): bool {
        if(!is_string($value)) {
            return $this->addError($field,'json');
        }
        json_decode($value);
        if(json_last_error()!==JSON_ERROR_NONE) {
            return $this->addError($field,'json');
        }
        return true;
    }

    protected function validateArray(string $field,mixed $value,mixed $_): bool {
        if(!is_array($value)) {
            return $this->addError($field,'array');
        }
        return true;
    }

    protected function validateSensitive(string $field,mixed $_,mixed $param): bool {
        return $this->addSensitiveField($field,$param);
    }

}