<?php
declare(strict_types=1);
require __DIR__.'/config.php';
studio_session();studio_db();
$provider=$_GET['provider']??'';$mode=$_GET['mode']??'connect';
$providers=['gmail','figma'];if(!in_array($provider,$providers,true)){http_response_code(400);exit('Unknown provider');}
$prefix=strtoupper($provider);
function redirect_back(string $message): never {header('Location: index.php?notice='.rawurlencode($message));exit;}
if($mode==='disconnect'){
    if($_SERVER['REQUEST_METHOD']!=='POST'||!hash_equals($_SESSION['studio_csrf']??'',$_POST['csrf']??'')){http_response_code(403);exit('Invalid session token');}
    $q=studio_db()->prepare('DELETE FROM integrations WHERE provider=?');$q->execute([$provider]);redirect_back(ucfirst($provider).' disconnected.');
}
if(isset($_GET['error']))redirect_back(ucfirst($provider).' authorization was not completed.');
if(isset($_GET['code'])){
    $state=$_GET['state']??'';if(!$state||!hash_equals($_SESSION['oauth_state_'.$provider]??'',(string)$state)){http_response_code(400);exit('Invalid OAuth state. Start the connection again.');}unset($_SESSION['oauth_state_'.$provider]);
    try{
        $redirect=studio_env($prefix.'_REDIRECT_URI');
        if($provider==='gmail'){
            $res=studio_http('https://oauth2.googleapis.com/token','POST',['Content-Type: application/x-www-form-urlencoded'],http_build_query(['code'=>$_GET['code'],'client_id'=>studio_env('GOOGLE_CLIENT_ID'),'client_secret'=>studio_env('GOOGLE_CLIENT_SECRET'),'redirect_uri'=>$redirect,'grant_type'=>'authorization_code']));
            $d=$res['body'];$access=$d['access_token']??'';if(!$access)throw new RuntimeException('Google did not return an access token.');
            $info=studio_http('https://www.googleapis.com/oauth2/v2/userinfo','GET',['Authorization: Bearer '.$access])['body'];
            studio_store_integration('gmail',$access,$d['refresh_token']??null,time()+(int)($d['expires_in']??3600),['email'=>$info['email']??'Gmail account']);
        }else{
            $res=studio_http('https://api.figma.com/v1/oauth/token','POST',['Content-Type: application/x-www-form-urlencoded'],http_build_query(['code'=>$_GET['code'],'client_id'=>studio_env('FIGMA_CLIENT_ID'),'client_secret'=>studio_env('FIGMA_CLIENT_SECRET'),'redirect_uri'=>$redirect,'grant_type'=>'authorization_code']));
            $d=$res['body'];$access=$d['access_token']??'';if(!$access)throw new RuntimeException('Figma did not return an access token.');
            $info=studio_http('https://api.figma.com/v1/me','GET',['Authorization: Bearer '.$access])['body'];
            studio_store_integration('figma',$access,$d['refresh_token']??null,isset($d['expires_in'])?time()+(int)$d['expires_in']:null,['handle'=>$info['handle']??$info['email']??'Figma account']);
        }
        redirect_back(ucfirst($provider).' connected successfully.');
    }catch(Throwable $e){redirect_back('Could not connect '.$provider.': '.$e->getMessage());}
}
if(($_GET['action']??'')==='start'){
    $client=studio_env($prefix.'_CLIENT_ID');$redirect=studio_env($prefix.'_REDIRECT_URI');
    if(!$client||!$redirect)redirect_back('Configure '.$prefix.'_CLIENT_ID and '.$prefix.'_REDIRECT_URI on the server first.');
    $state=bin2hex(random_bytes(24));$_SESSION['oauth_state_'.$provider]=$state;
    if($provider==='gmail'){$params=['client_id'=>$client,'redirect_uri'=>$redirect,'response_type'=>'code','scope'=>'openid email https://www.googleapis.com/auth/gmail.send','access_type'=>'offline','prompt'=>'consent','include_granted_scopes'=>'true','state'=>$state];$url='https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query($params);}
    else{$params=['client_id'=>$client,'redirect_uri'=>$redirect,'response_type'=>'code','scope'=>'file_content:read file_metadata:read','state'=>$state];$url='https://www.figma.com/oauth?'.http_build_query($params);}
    header('Location: '.$url);exit;
}
http_response_code(400);echo 'Invalid OAuth request.';
