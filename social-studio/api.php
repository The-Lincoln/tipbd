<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
studio_session();

function studio_body(): array { $data=json_decode(file_get_contents('php://input') ?: '{}',true); return is_array($data)?$data:[]; }
function studio_llm(string $system, string $prompt): string {
    $key=studio_env('LLM_API_KEY'); $url=studio_env('LLM_API_URL','https://api.openai.com/v1/chat/completions'); $model=studio_env('LLM_MODEL','gpt-4o-mini');
    if (!$key) throw new RuntimeException('AI writing is not configured yet. Add LLM_API_KEY and LLM_MODEL to the server environment.');
    $payload=json_encode(['model'=>$model,'temperature'=>0.75,'messages'=>[['role'=>'system','content'=>$system],['role'=>'user','content'=>$prompt]]]);
    $res=studio_http($url,'POST',['Authorization: Bearer '.$key,'Content-Type: application/json'],$payload);
    $text=$res['body']['choices'][0]['message']['content'] ?? ''; if (!is_string($text)||trim($text)==='') throw new RuntimeException('The AI provider returned an empty response.'); return trim($text);
}
function studio_send_gmail(string $to, string $subject, string $content): void {
    if (!filter_var($to,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Enter a valid recipient email address.');
    $row=studio_integration('gmail'); if (!$row) throw new RuntimeException('Connect Gmail before sending.');
    $token=studio_google_token($row); $from=$row['metadata']['email'] ?? 'me';
    $safeSubject='=?UTF-8?B?'.base64_encode($subject).'?=';
    $message="To: {$to}\r\nFrom: {$from}\r\nSubject: {$safeSubject}\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n".$content;
    $raw=rtrim(strtr(base64_encode($message),'+/','-_'),'=');
    studio_http('https://gmail.googleapis.com/gmail/v1/users/me/messages/send','POST',['Authorization: Bearer '.$token,'Content-Type: application/json'],json_encode(['raw'=>$raw]));
}
try {
    studio_db();
    $action=$_GET['action'] ?? '';
    if ($action==='state') {
        $posts=studio_db()->query('SELECT * FROM posts ORDER BY CASE status WHEN "scheduled" THEN 0 ELSE 1 END, scheduled_at ASC, updated_at DESC LIMIT 100')->fetchAll();
        $integrations=[]; foreach(['gmail','figma'] as $name){$r=studio_integration($name);$integrations[$name]=['connected'=>(bool)$r,'label'=>$r['metadata']['email'] ?? $r['metadata']['handle'] ?? null];}
        studio_json(['csrf'=>studio_csrf(),'posts'=>$posts,'integrations'=>$integrations]);
    }
    if ($action==='generate') {
        studio_require_post(); $b=studio_body();
        $brief=trim((string)($b['brief']??'')); if ($brief==='') studio_json(['error'=>'Add a short brief first.'],422);
        $platform=substr(trim((string)($b['platform']??'LinkedIn')),0,40); $tone=substr(trim((string)($b['tone']??'Clear and engaging')),0,80); $skill=(string)($b['skill']??'draft');
        $skills=['draft'=>'Write an original social post from the brief.','rewrite'=>'Improve the supplied draft while preserving its key facts.','hooks'=>'Write five concise opening hooks, one per line.','hashtags'=>'Suggest relevant, non-spammy hashtags after a concise caption.','shorten'=>'Make the supplied draft more concise while preserving meaning.'];
        if(!isset($skills[$skill])) studio_json(['error'=>'Unknown writing skill.'],422);
        $system='You are a careful social-media copywriting assistant. Follow the requested platform and tone. Do not invent claims, statistics, testimonials, or links. Return only usable copy; do not claim to publish anything.';
        $prompt="Task: {$skills[$skill]}\nPlatform: {$platform}\nTone: {$tone}\nBrand/context: ".substr((string)($b['brand']??''),0,1000)."\nBrief or existing draft:\n".substr($brief,0,5000);
        studio_json(['content'=>studio_llm($system,$prompt)]);
    }
    if ($action==='save') {
        studio_require_post();$b=studio_body();$title=trim((string)($b['title']??''));$content=trim((string)($b['content']??''));$platform=substr(trim((string)($b['platform']??'LinkedIn')),0,40);$status=(string)($b['status']??'draft');$date=trim((string)($b['scheduled_at']??''));
        if($title===''||$content==='')studio_json(['error'=>'Title and post copy are required.'],422);
        if(!in_array($status,['draft','scheduled'],true))studio_json(['error'=>'Invalid post status.'],422);
        if($status==='scheduled'){ $dt=DateTime::createFromFormat('Y-m-d\TH:i',$date);if(!$dt||$dt->getTimestamp()<=time())studio_json(['error'=>'Choose a future schedule date and time.'],422);$date=$dt->format('Y-m-d H:i:s'); } else $date=null;
        if(!empty($b['id'])){$q=studio_db()->prepare('UPDATE posts SET title=?,content=?,platform=?,status=?,scheduled_at=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');$q->execute([$title,$content,$platform,$status,$date,(int)$b['id']]);$id=(int)$b['id'];}
        else{$q=studio_db()->prepare('INSERT INTO posts(title,content,platform,status,scheduled_at) VALUES(?,?,?,?,?)');$q->execute([$title,$content,$platform,$status,$date]);$id=(int)studio_db()->lastInsertId();}
        studio_json(['ok'=>true,'id'=>$id]);
    }
    if ($action==='delete') {studio_require_post();$b=studio_body();$q=studio_db()->prepare('DELETE FROM posts WHERE id=?');$q->execute([(int)($b['id']??0)]);studio_json(['ok'=>true]);}
    if ($action==='gmail_send') {studio_require_post();$b=studio_body();studio_send_gmail(trim((string)($b['to']??'')),substr(trim((string)($b['subject']??'Social post draft')),0,180),(string)($b['content']??''));studio_json(['ok'=>true]);}
    if ($action==='figma_import') {
        studio_require_post();$b=studio_body();$row=studio_integration('figma');if(!$row)throw new RuntimeException('Connect Figma first.');
        $url=trim((string)($b['url']??''));if(!preg_match('~figma\.com/(?:file|design|proto)/([A-Za-z0-9]+)~',$url,$m))studio_json(['error'=>'Paste a valid Figma file or design URL.'],422);
        $res=studio_http('https://api.figma.com/v1/files/'.rawurlencode($m[1]).'?depth=1','GET',['Authorization: Bearer '.$row['access_token']]);$file=$res['body'];
        studio_json(['name'=>$file['name']??'Figma design','last_modified'=>$file['lastModified']??null,'thumbnail'=>$file['thumbnailUrl']??null,'url'=>$url,'summary'=>'Design reference: '.($file['name']??'Figma file').'. Use the layout, visual hierarchy, colors, and product details as context; do not infer unsupported product claims.']);
    }
    studio_json(['error'=>'Unknown action.'],404);
} catch(Throwable $e) { studio_json(['error'=>$e->getMessage()],500); }
