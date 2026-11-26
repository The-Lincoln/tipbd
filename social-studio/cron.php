<?php
// CLI-only scheduled task: sends due post reminders to the connected Gmail account. It does not publish to social networks.
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/config.php';studio_db();
$recipient=studio_env('STUDIO_REMINDER_EMAIL');if(!$recipient){fwrite(STDERR,"Set STUDIO_REMINDER_EMAIL to enable scheduled email reminders.\n");exit(1);}
$q=studio_db()->query("SELECT * FROM posts WHERE status='scheduled' AND scheduled_at <= datetime('now','localtime') AND reminder_sent_at IS NULL ORDER BY scheduled_at ASC LIMIT 25");$update=studio_db()->prepare('UPDATE posts SET reminder_sent_at=CURRENT_TIMESTAMP WHERE id=?');
foreach($q->fetchAll() as $post){try{studio_send_gmail($recipient,'Social post reminder: '.$post['title'],$post['platform']." post is ready for review/publishing.\n\nScheduled: ".$post['scheduled_at']."\n\n".$post['content']);$update->execute([$post['id']]);echo "Reminder sent for post #{$post['id']}\n";}catch(Throwable $e){fwrite(STDERR,"Post #{$post['id']}: {$e->getMessage()}\n");}}
