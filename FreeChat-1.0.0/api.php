<?php
declare(strict_types=1);

$action = $_GET['action'] ?? '';
$pdo = db();
function find_conversation(int $id, int $uid): ?array {
    $s=db()->prepare('SELECT c.*, u.username AS peer_username, u.display_name AS peer_name, COALESCE(ic.display_name, linked_ic.display_name) AS import_name, COALESCE(ic.kind, linked_ic.kind) AS import_kind, COALESCE(ic.id, linked_ic.id) AS import_contact_id, CASE WHEN linked_ic.id IS NOT NULL AND ic.id IS NULL THEN 1 ELSE 0 END AS is_linked_import FROM conversations c LEFT JOIN users u ON u.id=c.peer_user_id LEFT JOIN import_contacts ic ON ic.user_id=c.owner_id AND ic.source_key=c.import_source_key LEFT JOIN conversation_history_links chl ON chl.conversation_id=c.id LEFT JOIN import_contacts linked_ic ON linked_ic.id=chl.import_contact_id AND linked_ic.user_id=c.owner_id WHERE c.id=? AND c.owner_id=?');
    $s->execute([$id,$uid]); return $s->fetch() ?: null;
}
function conversation_for_peer(int $uid, ?int $peer, ?string $source): int {
    $pdo=db();
    if ($peer) { $s=$pdo->prepare('SELECT id FROM conversations WHERE owner_id=? AND peer_user_id=?'); $s->execute([$uid,$peer]); }
    else { $s=$pdo->prepare('SELECT id FROM conversations WHERE owner_id=? AND import_source_key=?'); $s->execute([$uid,$source]); }
    $id=$s->fetchColumn(); if ($id) return (int)$id;
    $s=$pdo->prepare('INSERT INTO conversations(owner_id,peer_user_id,import_source_key) VALUES(?,?,?)'); $s->execute([$uid,$peer,$source]); return (int)$pdo->lastInsertId();
}
function session_files(string $root): array {
    $files=[]; if (is_file($root.'/session.json')) $files[]=(realpath($root.'/session.json') ?: $root.'/session.json');
    if (!is_dir($root)) return $files;
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach($it as $f) if($f->isFile() && strtolower($f->getFilename())==='session.json') $files[]=(realpath($f->getPathname()) ?: $f->getPathname());
    return array_values(array_unique($files));
}
function path_under(string $base, string $path): bool { $b=realpath($base); $p=realpath($path); if(!$b||!$p)return false; $b=rtrim(str_replace('\\','/',$b),'/').'/'; $p=str_replace('\\','/',$p); return $p===rtrim($b,'/') || str_starts_with($p,$b); }
function relative_from(string $base, string $path): string { $b=rtrim(str_replace('\\','/',realpath($base) ?: $base),'/').'/'; $p=str_replace('\\','/',realpath($path) ?: $path); return ltrim(str_starts_with($p,$b)?substr($p,strlen($b)):$p,'/'); }
function scan_sessions(string $root): array {
    $result=[];
    foreach(session_files($root) as $file) {
        $meta=json_decode((string)@file_get_contents($file),true); if(!is_array($meta))continue;
        $dir=dirname($file); $key=relative_from(IMPORT_ROOT,$dir);
        $result[]=['source_key'=>$key,'name'=>(string)($meta['name']??basename($dir)),'username'=>(string)($meta['username']??''),'kind'=>(string)($meta['kind']??'聊天'),'count'=>(int)($meta['count']??0),'first'=>(string)($meta['first']??''),'last'=>(string)($meta['last']??''),'days'=>(int)($meta['days']??0)];
    }
    usort($result,fn($a,$b)=>strnatcasecmp($a['name'],$b['name'])); return $result;
}
function extract_zip_safe(string $zipFile): ?string {
    if(!class_exists('ZipArchive')) return null; $zip=new ZipArchive(); if($zip->open($zipFile)!==true)return null;
    $dest=IMPORT_ROOT.'/upload_'.date('Ymd_His').'_'.bin2hex(random_bytes(4)); @mkdir($dest,0775,true);
    for($i=0;$i<$zip->numFiles;$i++){ $name=str_replace('\\','/',$zip->getNameIndex($i)); if($name===''||str_ends_with($name,'/'))continue; $safe=safe_relative($name); if(!$safe)continue; $target=$dest.'/'.$safe; @mkdir(dirname($target),0775,true); $in=$zip->getStream($zip->getNameIndex($i)); if(!$in)continue; $out=@fopen($target,'wb'); if(!$out){fclose($in);continue;} stream_copy_to_stream($in,$out); fclose($in);fclose($out); }
    $zip->close(); return $dest;
}
function message_body(array $m): string { $o=is_array($m['o']??null)?$m['o']:[]; $text=trim((string)($o['text']??'')); if($text!=='')return clean_text($text,10000); $k=(string)($m['k']??'text'); $x=trim((string)($m['x']??'')); if($x!=='')return clean_text($x,10000); return match($k){'image'=>'[图片]','video'=>'[视频]','voice'=>'[语音]','file'=>'[文件]','sticker'=>'[表情]','system'=>'[系统消息]',default=>'[不支持的消息]'}; }
function message_media(array $m): ?string { $o=is_array($m['o']??null)?$m['o']:[]; foreach(['img','full','image','video','voice','file'] as $key){$v=$o[$key]??null; if(is_string($v)&&$v!=='') { $v=safe_relative($v); if($v && str_starts_with($v,'media/'))return $v; }} return null; }
function import_one_session(int $uid,string $sessionFile,string $only,string $from,string $to,bool $includeMedia,?string $archiveId=null): array {
    $meta=json_decode((string)@file_get_contents($sessionFile),true); if(!is_array($meta))return [0,0,''];
    $dir=dirname($sessionFile); $key=relative_from(IMPORT_ROOT,$dir); $name=(string)($meta['name']??basename($dir)); $username=(string)($meta['username']??'');
    if($only!=='' && $only!==$key && $only!==$username && $only!==$name && basename($key)!==$only)return [0,0,$key];
    $pdo=db(); $s=$pdo->prepare('INSERT INTO import_contacts(user_id,source_key,root_path,username,display_name,kind,avatar_path,message_count,archive_id) VALUES(?,?,?,?,?,?,?,0,?) ON CONFLICT(user_id,source_key) DO UPDATE SET username=excluded.username,display_name=excluded.display_name,kind=excluded.kind,root_path=excluded.root_path,archive_id=excluded.archive_id');
    $avatar=safe_relative((string)($meta['avatar']??'')); $s->execute([$uid,$key,$key,$username,$name,(string)($meta['kind']??'聊天'),$avatar,$archiveId]);
    $s=$pdo->prepare('SELECT id FROM import_contacts WHERE user_id=? AND source_key=?');$s->execute([$uid,$key]);$contact=(int)$s->fetchColumn();
    $insert=$pdo->prepare('INSERT INTO history_messages(import_contact_id,external_id,sender_key,sender_name,body,kind,media_path,occurred_at,raw_json) VALUES(?,?,?,?,?,?,?,?,?) ON CONFLICT(import_contact_id,external_id) DO UPDATE SET sender_key=excluded.sender_key,sender_name=excluded.sender_name,body=excluded.body,kind=excluded.kind,media_path=excluded.media_path,occurred_at=excluded.occurred_at'); $total=0; $days=0; $dayDir=$dir.'/days'; if(!is_dir($dayDir))return [0,0,$key];
    $dayFiles=glob($dayDir.'/*.js')?:[]; sort($dayFiles,SORT_STRING);
    foreach($dayFiles as $dayFile){
        $day=pathinfo($dayFile,PATHINFO_FILENAME); if(!preg_match('/^\d{8}$/',$day))continue; if($from!==''&&$day<$from)continue; if($to!==''&&$day>$to)continue;
        $raw=(string)@file_get_contents($dayFile); $a=strpos($raw,'[');$b=strrpos($raw,']');if($a===false||$b===false||$b<=$a)continue; $arr=json_decode(substr($raw,$a,$b-$a+1),true,512,JSON_INVALID_UTF8_SUBSTITUTE);if(!is_array($arr))continue;
        $pdo->beginTransaction(); foreach($arr as $m){if(!is_array($m))continue; $ts=(int)($m['t']??0); if(!$ts)continue; $o=is_array($m['o']??null)?$m['o']:[]; $media=$includeMedia?message_media($m):null; $insert->execute([$contact,(string)($m['id']??($m['sid']??$day.'-'.$total)),(string)($m['u']??$o['usr']??''),(string)($m['sn']??$o['snd']??''),message_body($m),(string)($m['k']??'text'),$media?($key.'/'.$media):null,$ts,null]);$total++;} $pdo->commit(); $days++;
    }
    $s=$pdo->prepare('UPDATE import_contacts SET message_count=(SELECT COUNT(*) FROM history_messages WHERE import_contact_id=?) WHERE id=?');$s->execute([$contact,$contact]); return [$total,$days,$key];
}
function archive_id_valid(string $id): bool { return (bool)preg_match('/^[A-Za-z0-9_-]{16,80}$/', $id); }
function archive_row(int $uid,string $id): ?array { if(!archive_id_valid($id)) return null; $s=db()->prepare('SELECT * FROM import_archives WHERE user_id=? AND archive_id=?');$s->execute([$uid,$id]);return $s->fetch()?:null; }
function archive_dir(int $uid,string $id): string { return STORAGE_ROOT.'/import_uploads/'.$uid.'/'.$id; }
function archive_zip_path(array $row): ?string { $rel=safe_relative((string)$row['zip_path']); if(!$rel)return null; $full=realpath(STORAGE_ROOT.'/'.$rel); $root=realpath(STORAGE_ROOT); return ($full&&$root&&path_under($root,$full))?$full:null; }

if ($action==='me') { $u=current_user(); json_response(['ok'=>true,'user'=>$u,'csrf'=>csrf_token()]); }
if ($action==='register') { $d=request_data(); $username=trim((string)($d['username']??''));$display=clean_text($d['display_name']??'',40);$password=(string)($d['password']??''); if(!preg_match('/^[A-Za-z0-9_-]{3,32}$/',$username)||$display===''||strlen($password)<6)json_response(['ok'=>false,'error'=>'请检查用户名、显示名称和密码'],422); try{$s=$pdo->prepare('INSERT INTO users(username,password_hash,display_name) VALUES(?,?,?)');$s->execute([$username,password_hash($password,PASSWORD_DEFAULT),$display]);$_SESSION['user_id']=(int)$pdo->lastInsertId();session_regenerate_id(true);json_response(['ok'=>true,'user'=>current_user(),'csrf'=>csrf_token()]);}catch(PDOException $e){json_response(['ok'=>false,'error'=>'用户名已存在'],409);} }
if ($action==='login') { $d=request_data();$s=$pdo->prepare('SELECT * FROM users WHERE username=?');$s->execute([trim((string)($d['username']??''))]);$u=$s->fetch();if(!$u||!password_verify((string)($d['password']??''),$u['password_hash']))json_response(['ok'=>false,'error'=>'用户名或密码错误'],401);session_regenerate_id(true);$_SESSION['user_id']=(int)$u['id'];json_response(['ok'=>true,'user'=>current_user(),'csrf'=>csrf_token()]); }
if ($action==='logout') { require_csrf(); $_SESSION=[]; if(ini_get('session.use_cookies')){ $p=session_get_cookie_params();setcookie(session_name(),'',['expires'=>time()-42000,'path'=>$p['path'],'domain'=>$p['domain'],'secure'=>$p['secure'],'httponly'=>$p['httponly'],'samesite'=>'Lax']); } session_destroy();json_response(['ok'=>true]); }

$user=require_auth(); $uid=(int)$user['id'];
if (in_array($action,['send_request','respond_request','open_conversation','link_import','send_message','import_export','delete_import','upload_import_init','upload_import_chunk','upload_import_complete','scan_archive'],true)) require_csrf();
if ($action==='friends') {
    $s=$pdo->prepare('SELECT u.id,u.username,u.display_name,(SELECT id FROM conversations c WHERE c.owner_id=? AND c.peer_user_id=u.id) conversation_id FROM friendships f JOIN users u ON u.id=f.friend_id WHERE f.user_id=? ORDER BY u.display_name');$s->execute([$uid,$uid]);$friends=$s->fetchAll();
    $s=$pdo->prepare('SELECT r.id,u.username,u.display_name,r.created_at FROM friend_requests r JOIN users u ON u.id=r.from_user_id WHERE r.to_user_id=? AND r.status="pending" ORDER BY r.id DESC');$s->execute([$uid]);$requests=$s->fetchAll();
    $s=$pdo->prepare('SELECT id,source_key,username,display_name,kind,message_count,(SELECT id FROM conversations c WHERE c.owner_id=? AND c.import_source_key=ic.source_key) conversation_id FROM import_contacts ic WHERE user_id=? ORDER BY display_name');$s->execute([$uid,$uid]);json_response(['ok'=>true,'friends'=>$friends,'requests'=>$requests,'imported'=>$s->fetchAll()]);
}
if ($action==='search_users') { $q=clean_text($_GET['q']??'',32);if($q==='')json_response(['ok'=>true,'users'=>[]]);$s=$pdo->prepare('SELECT id,username,display_name FROM users WHERE id<>? AND (username LIKE ? OR display_name LIKE ?) ORDER BY username LIMIT 20');$like='%'.$q.'%';$s->execute([$uid,$like,$like]);json_response(['ok'=>true,'users'=>$s->fetchAll()]); }
if ($action==='send_request') { $d=request_data();$to=(int)($d['user_id']??0);if($to<=0||$to===$uid)json_response(['ok'=>false,'error'=>'无效的用户'],422);$s=$pdo->prepare('SELECT id FROM users WHERE id=?');$s->execute([$to]);if(!$s->fetchColumn())json_response(['ok'=>false,'error'=>'用户不存在'],404);$s=$pdo->prepare('SELECT status FROM friend_requests WHERE from_user_id=? AND to_user_id=?');$s->execute([$uid,$to]);$old=$s->fetchColumn();if($old==='accepted')json_response(['ok'=>false,'error'=>'你们已经是好友']);$s=$pdo->prepare('INSERT INTO friend_requests(from_user_id,to_user_id,status) VALUES(?,?,"pending") ON CONFLICT(from_user_id,to_user_id) DO UPDATE SET status="pending",updated_at=CURRENT_TIMESTAMP');$s->execute([$uid,$to]);json_response(['ok'=>true]); }
if ($action==='respond_request') { $d=request_data();$rid=(int)($d['request_id']??0);$decision=($d['decision']??'')==='accept'?'accepted':'rejected';$s=$pdo->prepare('SELECT * FROM friend_requests WHERE id=? AND to_user_id=? AND status="pending"');$s->execute([$rid,$uid]);$r=$s->fetch();if(!$r)json_response(['ok'=>false,'error'=>'申请不存在或已处理'],404);$pdo->beginTransaction();$s=$pdo->prepare('UPDATE friend_requests SET status=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');$s->execute([$decision,$rid]);if($decision==='accepted'){$s=$pdo->prepare('INSERT OR IGNORE INTO friendships(user_id,friend_id) VALUES(?,?),(?,?)');$s->execute([$uid,$r['from_user_id'],$r['from_user_id'],$uid]);}$pdo->commit();json_response(['ok'=>true]); }
if ($action==='open_conversation') { $d=request_data();$peer=(int)($d['peer_user_id']??0);$source=clean_text($d['import_source_key']??'',500);if($peer){$s=$pdo->prepare('SELECT 1 FROM friendships WHERE user_id=? AND friend_id=?');$s->execute([$uid,$peer]);if(!$s->fetchColumn())json_response(['ok'=>false,'error'=>'只能和好友聊天'],403);$id=conversation_for_peer($uid,$peer,null);}else{$s=$pdo->prepare('SELECT id FROM import_contacts WHERE user_id=? AND source_key=?');$s->execute([$uid,$source]);$contact=(int)$s->fetchColumn();if(!$contact)json_response(['ok'=>false,'error'=>'导入联系人不存在'],404);$s=$pdo->prepare('SELECT c.id FROM conversations c JOIN conversation_history_links chl ON chl.conversation_id=c.id WHERE c.owner_id=? AND chl.import_contact_id=? LIMIT 1');$s->execute([$uid,$contact]);$id=(int)($s->fetchColumn()?:conversation_for_peer($uid,null,$source));}json_response(['ok'=>true,'conversation'=>find_conversation($id,$uid)]); }
if ($action==='link_import') {
    $d=request_data(); $source=clean_text($d['import_source_key']??'',500); $peer=(int)($d['peer_user_id']??0);
    if ($source==='') json_response(['ok'=>false,'error'=>'缺少导入联系人'],422);
    $s=$pdo->prepare('SELECT id FROM import_contacts WHERE user_id=? AND source_key=?'); $s->execute([$uid,$source]); $contact=(int)$s->fetchColumn();
    if (!$contact) json_response(['ok'=>false,'error'=>'导入联系人不存在'],404);
    if ($peer<=0) json_response(['ok'=>false,'error'=>'请选择一个好友'],422);
    $s=$pdo->prepare('SELECT 1 FROM friendships WHERE user_id=? AND friend_id=?'); $s->execute([$uid,$peer]);
    if (!$s->fetchColumn()) json_response(['ok'=>false,'error'=>'只能迁移到已添加的好友'],403);
    $conversationId=conversation_for_peer($uid,$peer,null);
    $pdo->beginTransaction();
    // Keep one clear owner for a migrated history contact. Re-migrating moves it.
    $s=$pdo->prepare('DELETE FROM conversation_history_links WHERE import_contact_id=? AND conversation_id<>?'); $s->execute([$contact,$conversationId]);
    $s=$pdo->prepare('DELETE FROM conversation_history_links WHERE conversation_id=? AND import_contact_id<>?'); $s->execute([$conversationId,$contact]);
    $s=$pdo->prepare('INSERT OR IGNORE INTO conversation_history_links(conversation_id,import_contact_id) VALUES(?,?)'); $s->execute([$conversationId,$contact]);
    $pdo->commit();
    json_response(['ok'=>true,'conversation'=>find_conversation($conversationId,$uid),'message'=>'历史记录已绑定到好友会话']);
}
if ($action==='messages') {
    $cid=(int)($_GET['conversation_id']??0);$c=find_conversation($cid,$uid);if(!$c)json_response(['ok'=>false,'error'=>'会话不存在'],404);$limit=min(100,max(1,(int)($_GET['limit']??80)));$after=(int)($_GET['after']??0);
    $s=$pdo->prepare('SELECT m.id,m.sender_id,u.display_name,u.username,m.body,m.kind,m.attachment_path,m.attachment_name,m.attachment_mime,m.attachment_size,m.created_at,0 AS is_history FROM messages m JOIN users u ON u.id=m.sender_id WHERE m.conversation_id=? AND m.id>? ORDER BY m.id DESC LIMIT ?');$s->bindValue(1,$cid,PDO::PARAM_INT);$s->bindValue(2,$after,PDO::PARAM_INT);$s->bindValue(3,$limit,PDO::PARAM_INT);$s->execute();$live=array_reverse($s->fetchAll());
    if($after===0&&$c['import_contact_id']){$s=$pdo->prepare('SELECT id,0 AS sender_id,sender_name AS display_name,sender_key AS username,body,kind,media_path AS attachment_path,NULL AS attachment_name,NULL AS attachment_mime,NULL AS attachment_size,datetime(occurred_at,"unixepoch","localtime") AS created_at,1 AS is_history FROM history_messages WHERE import_contact_id=? ORDER BY occurred_at DESC,id DESC LIMIT ?');$s->bindValue(1,$c['import_contact_id'],PDO::PARAM_INT);$s->bindValue(2,$limit,PDO::PARAM_INT);$s->execute();$history=array_reverse($s->fetchAll());$out=array_merge($history,$live);}else$out=$live;json_response(['ok'=>true,'messages'=>$out,'conversation'=>$c]);
}
if ($action==='send_message') {
    $cid=(int)($_POST['conversation_id']??0);$c=find_conversation($cid,$uid);if(!$c)json_response(['ok'=>false,'error'=>'会话不存在'],404);$body=clean_text($_POST['body']??'',4000);$file=$_FILES['attachment']??null;$path=$name=$mime=null;$size=null;$kind='text';
    if($file&&($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){if($file['error']!==UPLOAD_ERR_OK||$file['size']>MAX_UPLOAD_BYTES)json_response(['ok'=>false,'error'=>'文件上传失败或超过 50MB'],422);$mime=detect_mime($file['tmp_name']);$allowed=['image/jpeg','image/png','image/gif','image/webp','application/pdf','text/plain','text/csv','application/zip','application/x-7z-compressed','application/x-rar-compressed','application/vnd.openxmlformats-officedocument.wordprocessingml.document','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','application/vnd.openxmlformats-officedocument.presentationml.presentation'];if(!in_array($mime,$allowed,true))json_response(['ok'=>false,'error'=>'暂不支持此文件类型'],422);$extMap=['image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp','application/pdf'=>'pdf','text/plain'=>'txt','text/csv'=>'csv','application/zip'=>'zip'];$ext=$extMap[$mime]??'bin';$safe=bin2hex(random_bytes(16)).'.'.$ext;$dir=UPLOAD_ROOT.'/'.date('Y/m');@mkdir($dir,0775,true);if(!move_uploaded_file($file['tmp_name'],$dir.'/'.$safe))json_response(['ok'=>false,'error'=>'无法保存上传文件'],500);$path='uploads/'.date('Y/m').'/'.$safe;$name=clean_text(basename((string)$file['name']),180);$size=(int)$file['size'];$kind=str_starts_with($mime,'image/')?'image':'file';}
    if($body===''&&!$path)json_response(['ok'=>false,'error'=>'请输入消息或选择文件'],422);$s=$pdo->prepare('INSERT INTO messages(conversation_id,sender_id,body,kind,attachment_path,attachment_name,attachment_mime,attachment_size,client_id) VALUES(?,?,?,?,?,?,?,?,?)');$s->execute([$cid,$uid,$body,$kind,$path,$name,$mime,$size,clean_text($_POST['client_id']??'',80)]);$id=(int)$pdo->lastInsertId();$s=$pdo->prepare('SELECT m.id,m.sender_id,u.display_name,u.username,m.body,m.kind,m.attachment_path,m.attachment_name,m.attachment_mime,m.attachment_size,m.created_at,0 AS is_history FROM messages m JOIN users u ON u.id=m.sender_id WHERE m.id=?');$s->execute([$id]);json_response(['ok'=>true,'message'=>$s->fetch()]);
}
if ($action==='scan_import') { $d=request_data();$root=relative_import_path((string)($d['relative_path']??''));if(!$root)json_response(['ok'=>false,'error'=>'目录必须是 storage/imports/ 下的相对路径'],422);json_response(['ok'=>true,'sessions'=>scan_sessions($root)]); }
if ($action==='upload_import_init') {
    $d=request_data(); $original=clean_text($d['original_name']??'',180); $bytes=(int)($d['total_bytes']??0); $chunks=(int)($d['total_chunks']??0);
    if($original===''||$bytes<=0||$bytes>MAX_IMPORT_ARCHIVE_BYTES||$chunks<1||$chunks>10000)json_response(['ok'=>false,'error'=>'上传文件大小或分片参数无效'],422);
    $archiveId=bin2hex(random_bytes(20)); $dir=archive_dir($uid,$archiveId).'/chunks'; @mkdir($dir,0775,true); if(!is_dir($dir))json_response(['ok'=>false,'error'=>'服务器无法创建上传目录'],500);
    $zipRel='import_uploads/'.$uid.'/'.$archiveId.'.zip'; $s=$pdo->prepare('INSERT INTO import_archives(user_id,archive_id,original_name,total_bytes,total_chunks,zip_path) VALUES(?,?,?,?,?,?)');$s->execute([$uid,$archiveId,$original,$bytes,$chunks,$zipRel]);
    json_response(['ok'=>true,'archive_id'=>$archiveId,'chunk_size'=>IMPORT_CHUNK_BYTES]);
}
if ($action==='upload_import_chunk') {
    $archiveId=clean_text($_SERVER['HTTP_X_ARCHIVE_ID']??($_POST['archive_id']??''),80);$row=archive_row($uid,$archiveId);$index=(int)($_SERVER['HTTP_X_CHUNK_INDEX']??($_POST['chunk_index']??-1));$total=(int)($_SERVER['HTTP_X_CHUNK_TOTAL']??($_POST['total_chunks']??0));$file=$_FILES['chunk']??null;
    if(!$row||$row['status']!=='uploading'||$total!==(int)$row['total_chunks']||$index<0||$index>=$total)json_response(['ok'=>false,'error'=>'上传分片参数无效'],422);
    $target=archive_dir($uid,$archiveId).'/chunks/'.sprintf('%06d.part',$index);$size=0;
    if($file){if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||$file['size']>IMPORT_CHUNK_BYTES)json_response(['ok'=>false,'error'=>'上传分片大小无效'],422);if(!move_uploaded_file($file['tmp_name'],$target))json_response(['ok'=>false,'error'=>'服务器无法保存上传分片'],500);$size=(int)$file['size'];}
    else{$in=fopen('php://input','rb');$out=@fopen($target,'wb');if(!$in||!$out){if(is_resource($in))fclose($in);if(is_resource($out))fclose($out);json_response(['ok'=>false,'error'=>'服务器无法保存上传分片'],500);}$size=(int)stream_copy_to_stream($in,$out);fclose($in);fclose($out);if($size<=0||$size>IMPORT_CHUNK_BYTES){@unlink($target);json_response(['ok'=>false,'error'=>'上传分片大小无效'],422);}}
    $count=count(glob(archive_dir($uid,$archiveId).'/chunks/*.part')?:[]);json_response(['ok'=>true,'received'=>$count,'total'=>$total,'bytes'=>$size]);
}
if ($action==='upload_import_complete') {
    $archiveId=clean_text(request_data()['archive_id']??'',80);$row=archive_row($uid,$archiveId);if(!$row||$row['status']!=='uploading')json_response(['ok'=>false,'error'=>'上传任务不存在或已完成'],404);$dir=archive_dir($uid,$archiveId);$zipPath=STORAGE_ROOT.'/'.$row['zip_path'];@mkdir(dirname($zipPath),0775,true);$out=@fopen($zipPath,'wb');if(!$out)json_response(['ok'=>false,'error'=>'服务器无法创建 ZIP 文件'],500);$bytes=0;for($i=0;$i<(int)$row['total_chunks'];$i++){ $part=$dir.'/chunks/'.sprintf('%06d.part',$i);if(!is_file($part)){fclose($out);@unlink($zipPath);json_response(['ok'=>false,'error'=>'上传分片不完整'],422);}$in=fopen($part,'rb');$bytes+=stream_copy_to_stream($in,$out);fclose($in);}fclose($out);if($bytes<=0||$bytes>MAX_IMPORT_ARCHIVE_BYTES){@unlink($zipPath);json_response(['ok'=>false,'error'=>'ZIP 文件大小无效'],422);}if(!class_exists('ZipArchive'))json_response(['ok'=>false,'error'=>'服务器未启用 PHP ZipArchive 扩展。请在 php.ini 启用 extension=zip，重启 PHP/Nginx 后再试。'],500);$zip=new ZipArchive();if($zip->open($zipPath)!==true){@unlink($zipPath);json_response(['ok'=>false,'error'=>'ZIP 文件损坏或格式不受支持'],422);}$zip->close();$s=$pdo->prepare('UPDATE import_archives SET status="ready",total_bytes=?,completed_at=CURRENT_TIMESTAMP WHERE id=?');$s->execute([$bytes,$row['id']]);json_response(['ok'=>true,'archive_id'=>$archiveId,'bytes'=>$bytes]);
}
if ($action==='scan_archive') {
    set_time_limit(0);$archiveId=clean_text(request_data()['archive_id']??'',80);$archiveRow=archive_row($uid,$archiveId);$archivePath=$archiveRow?archive_zip_path($archiveRow):null;if(!$archiveRow||!$archivePath||!in_array($archiveRow['status'],['ready','imported'],true))json_response(['ok'=>false,'error'=>'上传 ZIP 不存在或尚未完成'],422);if(!class_exists('ZipArchive'))json_response(['ok'=>false,'error'=>'服务器未启用 PHP ZipArchive 扩展。请在 php.ini 启用 extension=zip，重启 PHP/Nginx 后再试。'],500);$existing=$archiveRow['extract_path']?realpath(IMPORT_ROOT.'/'.safe_relative((string)$archiveRow['extract_path'])):false;$root=($existing&&path_under(IMPORT_ROOT,$existing))?$existing:extract_zip_safe($archivePath);if(!$root)json_response(['ok'=>false,'error'=>'ZIP 无法读取'],500);$s=$pdo->prepare('UPDATE import_archives SET status="ready",extract_path=? WHERE id=?');$s->execute([relative_from(IMPORT_ROOT,$root),$archiveRow['id']]);json_response(['ok'=>true,'archive_id'=>$archiveId,'sessions'=>scan_sessions($root)]);
}
if ($action==='import_export') {
    set_time_limit(0);$d=request_data();$root=null;$archiveId=clean_text($d['archive_id']??'',80);$archiveRow=null;$zip=$_FILES['zip_file']??null;
    if($archiveId!==''){ $archiveRow=archive_row($uid,$archiveId);$archivePath=$archiveRow?archive_zip_path($archiveRow):null;if(!$archiveRow||!$archivePath||!in_array($archiveRow['status'],['ready','imported'],true))json_response(['ok'=>false,'error'=>'上传 ZIP 不存在或尚未完成'],422);$existing=$archiveRow['extract_path']?realpath(IMPORT_ROOT.'/'.safe_relative((string)$archiveRow['extract_path'])):false;$root=($existing&&path_under(IMPORT_ROOT,$existing))?$existing:extract_zip_safe($archivePath);if(!$root)json_response(['ok'=>false,'error'=>'ZIP 无法读取'],500); }
    elseif($zip&&($zip['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){if($zip['error']!==UPLOAD_ERR_OK||$zip['size']>MAX_IMPORT_ZIP_BYTES)json_response(['ok'=>false,'error'=>'ZIP 上传失败或超过 512MB'],422);$root=extract_zip_safe($zip['tmp_name']);if(!$root)json_response(['ok'=>false,'error'=>'服务器未启用 ZipArchive，或 ZIP 无法读取'],500);}else{$root=relative_import_path((string)($d['relative_path']??''));}
    if(!$root)json_response(['ok'=>false,'error'=>'请输入有效的相对导入目录'],422);$only=clean_text($d['source_filter']??'',500);$normaliseDate=static function(mixed $value): string { $value=preg_replace('/[^0-9]/','',(string)$value); return preg_match('/^\d{8}$/',$value)?$value:''; };$from=$normaliseDate($d['date_from']??'');$to=$normaliseDate($d['date_to']??'');if($from!==''&&$to!==''&&$from>$to)json_response(['ok'=>false,'error'=>'开始日期不能晚于结束日期'],422);$include=!empty($d['include_media']);$total=0;$sessions=0;
    foreach(session_files($root) as $file){[$n,$days,$key]=import_one_session($uid,$file,$only,$from,$to,$include,$archiveId!==''?$archiveId:null);if($key!==''&&($n>0||$only===''||$only===$key||$only===basename($key))){$sessions++;$total+=$n;}}
    if($archiveRow){$s=$pdo->prepare('UPDATE import_archives SET status="imported",extract_path=?,completed_at=COALESCE(completed_at,CURRENT_TIMESTAMP) WHERE id=?');$s->execute([relative_from(IMPORT_ROOT,$root),$archiveRow['id']]);}
    json_response(['ok'=>true,'sessions'=>$sessions,'messages'=>$total,'include_media'=>$include,'message'=>'导入完成']);
}
if ($action==='delete_import') {
    $d=request_data(); $source=clean_text($d['source_key']??'',500);
    if ($source==='' || !safe_relative($source)) json_response(['ok'=>false,'error'=>'缺少要删除的导入内容'],422);
    $s=$pdo->prepare('SELECT id,source_key,archive_id FROM import_contacts WHERE user_id=? AND source_key=?'); $s->execute([$uid,$source]); $contact=$s->fetch();
    if (!$contact) json_response(['ok'=>false,'error'=>'导入内容不存在'],404);
    $target=realpath(IMPORT_ROOT.'/'.$contact['source_key']); $importRoot=realpath(IMPORT_ROOT); $canDeleteFiles=$target&&$importRoot&&strcasecmp($target,$importRoot)!==0&&path_under($importRoot,$target);
    $s=$pdo->prepare('SELECT COUNT(*) FROM import_contacts WHERE source_key=? AND id<>?'); $s->execute([$source,(int)$contact['id']]); $shared=(int)$s->fetchColumn()>0;
    $pdo->beginTransaction();
    $s=$pdo->prepare('DELETE FROM conversation_history_links WHERE import_contact_id=?'); $s->execute([(int)$contact['id']]);
    $s=$pdo->prepare('DELETE FROM conversations WHERE owner_id=? AND import_source_key=?'); $s->execute([$uid,$source]);
    $s=$pdo->prepare('DELETE FROM history_messages WHERE import_contact_id=?'); $s->execute([(int)$contact['id']]);
    $s=$pdo->prepare('DELETE FROM import_contacts WHERE id=? AND user_id=?'); $s->execute([(int)$contact['id'],$uid]);
    $pdo->commit();
    $filesDeleted=true;
    if ($canDeleteFiles && !$shared) { $filesDeleted=delete_tree($target); if ($filesDeleted) remove_empty_import_parents(dirname($target)); }
    $archiveDeleted=false;
    if (!empty($contact['archive_id'])) {
        $s=$pdo->prepare('SELECT COUNT(*) FROM import_contacts WHERE user_id=? AND archive_id=?');$s->execute([$uid,$contact['archive_id']]);$archiveContacts=(int)$s->fetchColumn();
        if($archiveContacts===0){$archive=archive_row($uid,(string)$contact['archive_id']);if($archive){$zipPath=archive_zip_path($archive);$archiveDeleted=$zipPath?@unlink($zipPath):true;$archiveDir=archive_dir($uid,(string)$contact['archive_id']);$archiveDeleted=delete_tree($archiveDir)&&$archiveDeleted;if($archive['extract_path']&&safe_relative((string)$archive['extract_path'])){$extract=realpath(IMPORT_ROOT.'/'.safe_relative((string)$archive['extract_path']));$importRoot=realpath(IMPORT_ROOT);if($extract&&$importRoot&&path_under($importRoot,$extract))$archiveDeleted=delete_tree($extract)&&$archiveDeleted;}$s=$pdo->prepare('DELETE FROM import_archives WHERE id=? AND user_id=?');$s->execute([(int)$archive['id'],$uid]);}}
    }
    json_response(['ok'=>true,'files_deleted'=>$filesDeleted&&($archiveDeleted||empty($contact['archive_id'])),'message'=>$filesDeleted?'导入内容和服务器文件已永久删除':'数据库记录已删除，文件因被其他账号使用而保留']);
}
if ($action==='media') { $rel=safe_relative((string)($_GET['path']??''));if(!$rel){http_response_code(404);exit;}$isUpload=str_starts_with($rel,'uploads/');$base=$isUpload?UPLOAD_ROOT:IMPORT_ROOT;$inner=$isUpload?substr($rel,strlen('uploads/')):$rel;$full=realpath($base.'/'.$inner);$root=realpath($base);if(!$full||!$root||!path_under($root,$full)||!is_file($full)){http_response_code(404);exit;}$mime=detect_mime($full);header('Content-Type: '.$mime);header('Content-Length',filesize($full));header('X-Content-Type-Options: nosniff');readfile($full);exit;}
json_response(['ok'=>false,'error'=>'未知操作'],404);




