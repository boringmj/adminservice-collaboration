<?php

/**
 * 本地 HTTP 测试桩
 *
 * - 绑定 127.0.0.1 随机端口并向 stdout 输出端口后接受一次连接
 * - 读取请求方法与请求体, 以 JSON 回显 {"method":...,"body":...} 后退出
 */

$server=stream_socket_server('tcp://127.0.0.1:0',$errno,$errstr);
if($server===false) {
    fwrite(STDERR,'bind failed: '.$errstr."\n");
    exit(1);
}
$name=(string)stream_socket_get_name($server,false);
$port=(int)substr($name,(int)strrpos($name,':')+1);
fwrite(STDOUT,$port."\n");
fflush(STDOUT);
$conn=stream_socket_accept($server,5);
if($conn===false) {
    fclose($server);
    exit(2);
}
stream_set_timeout($conn,5);
$request='';
while(strpos($request,"\r\n\r\n")===false) {
    $chunk=fread($conn,8192);
    if($chunk===false||$chunk==='')
        break;
    $request.=$chunk;
}
$headerEnd=strpos($request,"\r\n\r\n");
$headerBlock=$headerEnd===false?$request:substr($request,0,$headerEnd);
$body=$headerEnd===false?'':substr($request,$headerEnd+4);
$contentLength=0;
foreach(explode("\r\n",$headerBlock) as $line) {
    if(stripos($line,'content-length:')===0)
        $contentLength=(int)trim(substr($line,strlen('content-length:')));
}
while(strlen($body)<$contentLength) {
    $chunk=fread($conn,$contentLength-strlen($body));
    if($chunk===false||$chunk==='')
        break;
    $body.=$chunk;
}
$parts=explode(' ',explode("\r\n",$headerBlock)[0]);
$method=$parts[0]??'';
$payload=(string)json_encode(array('method'=>$method,'body'=>$body));
fwrite($conn,"HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($payload)."\r\nConnection: close\r\n\r\n".$payload);
fflush($conn);
fclose($conn);
fclose($server);
