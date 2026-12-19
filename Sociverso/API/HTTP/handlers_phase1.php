<?php
declare(strict_types=1);

use Sociverso\Core\Auth\Auth;
use Sociverso\Core\Http\ApiException;
use Sociverso\Core\Http\Response;
use Sociverso\Core\Identity\Identity;
use Sociverso\Core\Ids\Ulid;

function extract_mentions(string $text): array {
    preg_match_all('/#[A-Za-z0-9._-]{3,32}#[A-Za-z0-9.-]+(?::[0-9]{2,5})?/', $text, $m);
    $out = [];
    foreach (array_unique($m[0] ?? []) as $h) { $out[] = $h; }
    return $out;
}
function extract_hashtags(string $text): array {
    preg_match_all('/(?<!&)#([A-Za-z0-9_]{2,64})/u', $text, $m);
    $out = [];
    foreach (array_unique($m[1] ?? []) as $t) { $out[] = $t; }
    return $out;
}
function index_post_terms(string $objectId, string $text): void {
    $pdo = db();
    $pdo->prepare('DELETE FROM post_mentions WHERE object_id=?')->execute([$objectId]);
    $pdo->prepare('DELETE FROM post_hashtags WHERE object_id=?')->execute([$objectId]);
    foreach (extract_mentions($text) as $h) {
        $pdo->prepare('INSERT OR IGNORE INTO post_mentions(object_id,handle,handle_norm) VALUES(?,?,?)')->execute([$objectId,$h,strtolower($h)]);
    }
    foreach (extract_hashtags($text) as $t) {
        $pdo->prepare('INSERT OR IGNORE INTO post_hashtags(object_id,tag,tag_norm) VALUES(?,?,?)')->execute([$objectId,$t,strtolower($t)]);
    }
}

function ensure_post_owner(array $row, array $obj): void {
    $handle = '#'.$row['username_norm'].'#'.$row['domain_norm'];
    if (($obj['actor_handle'] ?? '') !== $handle) throw new ApiException('auth.forbidden','Sem permissão.',403);
}

function get_note_or_404(string $postId): array {
    $postId = Ulid::normalize($postId);
    $pdo=db(); $stmt=$pdo->prepare("SELECT * FROM objects WHERE id=? AND type='Note' AND deleted_at IS NULL LIMIT 1");
    $stmt->execute([$postId]); $obj=$stmt->fetch();
    if (!$obj) throw new ApiException('resource.not_found','Publicação não encontrada.',404);
    return $obj;
}

function edit_post(string $postId): never {
    $row = Auth::requireUser(); $obj = get_note_or_404($postId); ensure_post_owner($row,$obj);
    $b = body(); $text = trim((string)($b['text'] ?? ($b['content']['text'] ?? '')));
    if ($text==='' || mb_strlen($text)>5000) throw new ApiException('validation.invalid_field','Texto inválido.',422);
    $pdo=db(); $now=\Sociverso\Core\now_utc(); $handle='#'.$row['username_norm'].'#'.$row['domain_norm'];
    $revNo = (int)($pdo->query("SELECT COALESCE(MAX(revision_no),0) c FROM object_revisions WHERE object_id=".$pdo->quote($obj['id']))->fetch()['c'] ?? 0) + 1;
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO object_revisions(id,object_id,revision_no,editor_handle,content_json,visibility,created_at) VALUES(?,?,?,?,?,?,?)')
            ->execute([Ulid::generate(),$obj['id'],$revNo,$handle,$obj['content_json'],$obj['visibility'],$now]);
        $content = json_decode($obj['content_json'] ?? '{}', true) ?: [];
        $content['text'] = $text;
        if (array_key_exists('quote_of',$b)) $content['quote_of'] = $b['quote_of'] ?: null;
        $pdo->prepare("UPDATE objects SET content_json=?, updated_at=?, edited_at=? WHERE id=?")
            ->execute([json_encode($content,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$now,$now,$obj['id']]);
        index_post_terms($obj['id'],$text);
        try { notify_mentions_from_text($text, $handle, $obj['id']); } catch (Throwable $e) { }
        // record Update activity
        $activityId = Ulid::generate();
        $to = json_decode($obj['to_json'] ?? '[]', true) ?: [];
        $cc = json_decode($obj['cc_json'] ?? '[]', true) ?: [];
        $activityObj = ['id'=>$obj['id'],'type'=>'Note','actor'=>$handle,'content'=>$content,'visibility'=>$obj['visibility'],'edited_at'=>$now];
        $pdo->prepare('INSERT INTO activities(id,type,actor_id,actor_handle,published,to_json,cc_json,object_id,object_type,object_json,target,local,processed_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$activityId,'Update',$row['uid'],$handle,$now,json_encode($to),json_encode($cc),$obj['id'],'Note',json_encode($activityObj,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),null,1,$now]);
        $pdo->commit();
    } catch(Throwable $e){ $pdo->rollBack(); throw $e; }
    $obj = get_note_or_404($postId);
    Response::json(['ok'=>true,'post'=>note_to_api($obj, fetch_actor($obj['actor_handle']), ['username_norm'=>$row['username_norm'],'domain_norm'=>$row['domain_norm']])]);
}

function list_post_revisions(string $postId): never {
    $obj = get_note_or_404($postId);
    $pdo=db(); $stmt=$pdo->prepare('SELECT id,object_id,revision_no,editor_handle,content_json,visibility,created_at FROM object_revisions WHERE object_id=? ORDER BY revision_no DESC LIMIT 50');
    $stmt->execute([$obj['id']]);
    $items = array_map(function($r){ $r['content']=json_decode($r['content_json'] ?? '{}',true); unset($r['content_json']); return $r; }, $stmt->fetchAll());
    Response::json(['items'=>$items]);
}

function pin_post(string $postId): never {
    $row=Auth::requireUser(); $obj=get_note_or_404($postId); ensure_post_owner($row,$obj);
    $pdo=db(); $now=\Sociverso\Core\now_utc();
    $count = (int)($pdo->prepare('SELECT COUNT(*) c FROM pinned_posts WHERE user_id=?') ?: $pdo->query('SELECT 0'))->execute([$row['uid']]) ? 0 : 0;
    $stmt=$pdo->prepare('SELECT COUNT(*) c FROM pinned_posts WHERE user_id=?'); $stmt->execute([$row['uid']]); $count=(int)($stmt->fetch()['c']??0);
    if ($count >= 3) throw new ApiException('conflict.limit','Limite de publicações fixadas atingido (3).',409);
    $pdo->prepare('INSERT OR REPLACE INTO pinned_posts(user_id,object_id,position,created_at) VALUES(?,?,?,?)')->execute([$row['uid'],$obj['id'],$count,$now]);
    Response::json(['ok'=>true]);
}
function unpin_post(string $postId): never {
    $row=Auth::requireUser(); $obj=get_note_or_404($postId); ensure_post_owner($row,$obj);
    $pdo=db(); $pdo->prepare('DELETE FROM pinned_posts WHERE user_id=? AND object_id=?')->execute([$row['uid'],$obj['id']]);
    Response::json(['ok'=>true]);
}
function list_pins(string $handle): never {
    $user=find_user_by_handle($handle); if(!$user) throw new ApiException('resource.not_found','Perfil não encontrado.',404);
    $pdo=db(); $stmt=$pdo->prepare("SELECT o.* FROM pinned_posts p JOIN objects o ON o.id=p.object_id WHERE p.user_id=? AND o.deleted_at IS NULL ORDER BY p.position DESC, p.created_at DESC LIMIT 20");
    $stmt->execute([$user['id']]);
    $viewer=null; try{$vr=Auth::requireUser(); $viewer=['username_norm'=>$vr['username_norm'],'domain_norm'=>$vr['domain_norm']];}catch(Throwable $e){}
    $items=[]; foreach($stmt->fetchAll() as $obj){ if(!can_view_object($obj,$viewer)) continue; $items[]=note_to_api($obj, fetch_actor($obj['actor_handle']), $viewer); }
    Response::json(['items'=>$items]);
}

function favorite_post(string $postId): never {
    $row=Auth::requireUser(); $obj=get_note_or_404($postId);
    $viewer=['username_norm'=>$row['username_norm'],'domain_norm'=>$row['domain_norm']];
    if(!can_view_object($obj,$viewer)) throw new ApiException('auth.forbidden','Sem permissão.',403);
    $pdo=db(); $pdo->prepare('INSERT OR IGNORE INTO favorites(user_id,object_id,created_at) VALUES(?,?,?)')->execute([$row['uid'],$obj['id'],\Sociverso\Core\now_utc()]);
    Response::json(['ok'=>true]);
}
function unfavorite_post(string $postId): never {
    $row=Auth::requireUser(); $obj=get_note_or_404($postId);
    $pdo=db(); $pdo->prepare('DELETE FROM favorites WHERE user_id=? AND object_id=?')->execute([$row['uid'],$obj['id']]);
    Response::json(['ok'=>true]);
}
function list_favorites(): never {
    $row=Auth::requireUser(); $pdo=db();
    $stmt=$pdo->prepare("SELECT o.* FROM favorites f JOIN objects o ON o.id=f.object_id WHERE f.user_id=? AND o.deleted_at IS NULL ORDER BY f.created_at DESC LIMIT 100");
    $stmt->execute([$row['uid']]);
    $viewer=['username_norm'=>$row['username_norm'],'domain_norm'=>$row['domain_norm']];
    $items=[]; foreach($stmt->fetchAll() as $obj){ if(!can_view_object($obj,$viewer)) continue; $items[]=note_to_api($obj, fetch_actor($obj['actor_handle']), $viewer); }
    Response::json(['items'=>$items]);
}

// Drafts
function create_draft(): never {
    $row=Auth::requireUser(); $b=body(); $text=(string)($b['text'] ?? ''); $vis=(string)($b['visibility'] ?? 'public');
    $id=Ulid::generate(); $now=\Sociverso\Core\now_utc(); $pdo=db();
    $pdo->prepare('INSERT INTO drafts(id,user_id,content_json,visibility,updated_at,created_at) VALUES(?,?,?,?,?,?)')
        ->execute([$id,$row['uid'],json_encode(['text'=>$text],JSON_UNESCAPED_UNICODE),$vis,$now,$now]);
    Response::json(['ok'=>true,'draft'=>['id'=>$id,'text'=>$text,'visibility'=>$vis,'created_at'=>$now,'updated_at'=>$now]],201);
}
function list_drafts(): never {
    $row=Auth::requireUser(); $pdo=db(); $stmt=$pdo->prepare('SELECT * FROM drafts WHERE user_id=? ORDER BY updated_at DESC LIMIT 100'); $stmt->execute([$row['uid']]);
    $items=array_map(function($d){ $c=json_decode($d['content_json']??'{}',true)?:[]; return ['id'=>$d['id'],'text'=>$c['text']??'','visibility'=>$d['visibility'],'created_at'=>$d['created_at'],'updated_at'=>$d['updated_at']]; }, $stmt->fetchAll());
    Response::json(['items'=>$items]);
}
function update_draft(string $id): never {
    $row=Auth::requireUser(); $pdo=db(); $stmt=$pdo->prepare('SELECT * FROM drafts WHERE id=? AND user_id=? LIMIT 1'); $stmt->execute([$id,$row['uid']]); $d=$stmt->fetch();
    if(!$d) throw new ApiException('resource.not_found','Rascunho não encontrado.',404);
    $b=body(); $text=(string)($b['text'] ?? ''); $vis=(string)($b['visibility'] ?? $d['visibility']); $now=\Sociverso\Core\now_utc();
    $pdo->prepare('UPDATE drafts SET content_json=?, visibility=?, updated_at=? WHERE id=?')->execute([json_encode(['text'=>$text],JSON_UNESCAPED_UNICODE),$vis,$now,$id]);
    Response::json(['ok'=>true]);
}
function delete_draft(string $id): never {
    $row=Auth::requireUser(); $pdo=db(); $pdo->prepare('DELETE FROM drafts WHERE id=? AND user_id=?')->execute([$id,$row['uid']]);
    Response::json(['ok'=>true]);
}

// Bookmarks / collections
function create_collection(): never {
    $row=Auth::requireUser(); $b=body(); $name=trim((string)($b['name'] ?? ''));
    if($name===''||mb_strlen($name)>80) throw new ApiException('validation.invalid_field','Nome inválido.',422);
    $id=Ulid::generate(); $now=\Sociverso\Core\now_utc(); $pdo=db();
    $pdo->prepare('INSERT INTO bookmark_collections(id,user_id,name,created_at,updated_at) VALUES(?,?,?,?,?)')->execute([$id,$row['uid'],$name,$now,$now]);
    Response::json(['ok'=>true,'collection'=>['id'=>$id,'name'=>$name,'created_at'=>$now,'updated_at'=>$now]],201);
}
function list_collections(): never {
    $row=Auth::requireUser(); $pdo=db(); $stmt=$pdo->prepare('SELECT * FROM bookmark_collections WHERE user_id=? ORDER BY updated_at DESC LIMIT 100'); $stmt->execute([$row['uid']]);
    Response::json(['items'=>$stmt->fetchAll()]);
}
function delete_collection(string $id): never {
    $row=Auth::requireUser(); $pdo=db(); $pdo->prepare('DELETE FROM bookmark_collections WHERE id=? AND user_id=?')->execute([$id,$row['uid']]);
    Response::json(['ok'=>true]);
}
function add_bookmark(string $collectionId): never {
    $row=Auth::requireUser(); $pdo=db(); $stmt=$pdo->prepare('SELECT id FROM bookmark_collections WHERE id=? AND user_id=? LIMIT 1'); $stmt->execute([$collectionId,$row['uid']]); if(!$stmt->fetch()) throw new ApiException('resource.not_found','Coleção não encontrada.',404);
    $b=body(); $obj=get_note_or_404((string)($b['post_id'] ?? ''));
    $pdo->prepare('INSERT OR IGNORE INTO bookmark_items(collection_id,object_id,created_at) VALUES(?,?,?)')->execute([$collectionId,$obj['id'],\Sociverso\Core\now_utc()]);
    Response::json(['ok'=>true]);
}
function list_bookmarks(string $collectionId): never {
    $row=Auth::requireUser(); $pdo=db(); $stmt=$pdo->prepare('SELECT id FROM bookmark_collections WHERE id=? AND user_id=? LIMIT 1'); $stmt->execute([$collectionId,$row['uid']]); if(!$stmt->fetch()) throw new ApiException('resource.not_found','Coleção não encontrada.',404);
    $stmt=$pdo->prepare("SELECT o.* FROM bookmark_items bi JOIN objects o ON o.id=bi.object_id WHERE bi.collection_id=? AND o.deleted_at IS NULL ORDER BY bi.created_at DESC LIMIT 100");
    $stmt->execute([$collectionId]);
    $viewer=['username_norm'=>$row['username_norm'],'domain_norm'=>$row['domain_norm']];
    $items=[]; foreach($stmt->fetchAll() as $obj){ if(!can_view_object($obj,$viewer)) continue; $items[]=note_to_api($obj, fetch_actor($obj['actor_handle']), $viewer); }
    Response::json(['items'=>$items]);
}

// Hashtag search
function search_hashtag(string $tag): never {
    $tagNorm = strtolower(ltrim(trim($tag),'#'));
    $pdo=db(); $limit=max(1,min(50,(int)($_GET['limit'] ?? 20)));
    $stmt=$pdo->prepare("SELECT o.* FROM post_hashtags h JOIN objects o ON o.id=h.object_id WHERE h.tag_norm=? AND o.deleted_at IS NULL AND o.visibility='public' ORDER BY o.created_at DESC LIMIT ?");
    $stmt->bindValue(1,$tagNorm); $stmt->bindValue(2,$limit,PDO::PARAM_INT); $stmt->execute();
    $items=[]; foreach($stmt->fetchAll() as $obj){ $items[]=note_to_api($obj, fetch_actor($obj['actor_handle']), null); }
    Response::json(['tag'=>$tagNorm,'items'=>$items]);
}


function default_notification_prefs(): array {
    return ['mention'=>true,'like'=>true,'repost'=>true,'reply'=>true,'follow'=>true,'poll'=>true];
}
function get_notification_prefs(string $userId): array {
    $pdo=db();
    try {
        $stmt=$pdo->prepare('SELECT prefs_json FROM notification_prefs WHERE user_id=? LIMIT 1');
        $stmt->execute([$userId]); $r=$stmt->fetch();
        if ($r) { $p=json_decode($r['prefs_json'] ?? '{}', true); if (is_array($p)) return array_merge(default_notification_prefs(), $p); }
    } catch (Throwable $e) {}
    return default_notification_prefs();
}
function save_notification_prefs(string $userId, array $prefs): array {
    $pdo=db(); $now=\Sociverso\Core\now_utc(); $cur=get_notification_prefs($userId);
    foreach ($prefs as $k=>$v) { if (array_key_exists($k,$cur)) $cur[$k]=(bool)$v; }
    $pdo->prepare('INSERT INTO notification_prefs(user_id,prefs_json,updated_at) VALUES(?,?,?) ON CONFLICT(user_id) DO UPDATE SET prefs_json=excluded.prefs_json, updated_at=excluded.updated_at')
        ->execute([$userId, json_encode($cur,JSON_UNESCAPED_UNICODE), $now]);
    return $cur;
}
function notification_type_enabled(string $userId, string $type): bool {
    $prefs=get_notification_prefs($userId);
    if (!array_key_exists($type,$prefs)) return true;
    return (bool)$prefs[$type];
}

function create_notification(string $userId, string $type, ?string $actorHandle, ?string $objectId, array $data=[]): void {
    try {
        if (!notification_type_enabled($userId,$type)) return;
        $pdo=db(); $id=Ulid::generate(); $now=\Sociverso\Core\now_utc();
        $pdo->prepare('INSERT INTO notifications(id,user_id,type,actor_handle,object_id,data_json,read_at,created_at) VALUES(?,?,?,?,?,?,NULL,?)')
            ->execute([$id,$userId,$type,$actorHandle,$objectId,json_encode($data,JSON_UNESCAPED_UNICODE),$now]);
    } catch (Throwable $e) { /* non-fatal */ }
}

function notify_mentions_from_text(string $text, string $actorHandle, string $objectId): void {
    $pdo=db();
    foreach (extract_mentions($text) as $h) {
        try { $id = \Sociverso\Core\Identity\Identity::parse($h); } catch(Throwable $e) { continue; }
        $stmt=$pdo->prepare('SELECT id FROM users WHERE username_norm=? AND domain_norm=? LIMIT 1');
        $stmt->execute([$id->usernameNorm,$id->domainNorm]); $u=$stmt->fetch();
        if (!$u) continue;
        // don't notify self
        $actorUser = find_user_by_handle($actorHandle);
        if ($actorUser && $actorUser['id'] === $u['id']) continue;
        create_notification($u['id'], 'mention', $actorHandle, $objectId, ['handle'=>$h]);
    }
}

function notify_post_owner(string $objectId, string $type, string $actorHandle): void {
    $pdo=db(); $stmt=$pdo->prepare("SELECT actor_handle FROM objects WHERE id=? LIMIT 1"); $stmt->execute([$objectId]); $o=$stmt->fetch();
    if (!$o) return;
    $owner = find_user_by_handle($o['actor_handle']);
    $actor = find_user_by_handle($actorHandle);
    if (!$owner || ($actor && $actor['id']===$owner['id'])) return;
    create_notification($owner['id'], $type, $actorHandle, $objectId, []);
}

// Polls
function vote_poll(string $postId): never {
    $row=Auth::requireUser(); $obj=get_note_or_404($postId);
    $viewer=['username_norm'=>$row['username_norm'],'domain_norm'=>$row['domain_norm']];
    if(!can_view_object($obj,$viewer)) throw new ApiException('auth.forbidden','Sem permiss?o.',403);
    $pdo=db(); $stmt=$pdo->prepare('SELECT * FROM polls WHERE object_id=? LIMIT 1'); $stmt->execute([$obj['id']]); $poll=$stmt->fetch();
    if(!$poll) throw new ApiException('resource.not_found','Enquete n?o encontrada.',404);
    if (!empty($poll['closes_at']) && strtotime($poll['closes_at']) <= time()) throw new ApiException('conflict.closed','Enquete encerrada.',409);
    $b=body(); $idx = $b['option_index'] ?? null;
    if (!is_int($idx)) throw new ApiException('validation.invalid_field','option_index inv?lido.',422);
    $opts = json_decode($poll['options_json'] ?? '[]', true) ?: [];
    if ($idx < 0 || $idx >= count($opts)) throw new ApiException('validation.invalid_field','Op??o inv?lida.',422);
    $now=\Sociverso\Core\now_utc();
    try {
        $pdo->prepare('INSERT INTO poll_votes(object_id,user_id,option_index,created_at) VALUES(?,?,?,?)')->execute([$obj['id'],$row['uid'],$idx,$now]);
    } catch (Throwable $e) {
        // duplicate
        throw new ApiException('conflict.already_voted','Voc? j? votou nesta enquete.',409);
    }
    Response::json(['ok'=>true]);
}

function close_poll(string $postId): never {
    $row=Auth::requireUser(); $obj=get_note_or_404($postId); ensure_post_owner($row,$obj);
    $pdo=db(); $stmt=$pdo->prepare('SELECT * FROM polls WHERE object_id=? LIMIT 1'); $stmt->execute([$obj['id']]); $poll=$stmt->fetch();
    if(!$poll) throw new ApiException('resource.not_found','Enquete n?o encontrada.',404);
    $now=\Sociverso\Core\now_utc();
    $pdo->prepare('UPDATE polls SET closes_at=? WHERE object_id=?')->execute([$now,$obj['id']]);
    Response::json(['ok'=>true]);
}

function get_poll(string $postId): never {
    $obj=get_note_or_404($postId);
    $viewer=null; try{$vr=Auth::requireUser(); $viewer=['username_norm'=>$vr['username_norm'],'domain_norm'=>$vr['domain_norm']];}catch(Throwable $e){}
    if(!can_view_object($obj,$viewer)) throw new ApiException('resource.not_found','Publica??o n?o encontrada.',404);
    $pdo=db(); $stmt=$pdo->prepare('SELECT * FROM polls WHERE object_id=? LIMIT 1'); $stmt->execute([$obj['id']]); $prow=$stmt->fetch();
    if(!$prow) throw new ApiException('resource.not_found','Enquete n?o encontrada.',404);
    // reuse note_to_api for consistent shape
    $full = note_to_api($obj, fetch_actor($obj['actor_handle']), $viewer);
    Response::json(['poll'=>$full['poll'], 'post_id'=>$obj['id']]);
}

// Notifications
function list_notifications(): never {
    $row=Auth::requireUser(); $pdo=db();
    $stmt=$pdo->prepare('SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 100');
    $stmt->execute([$row['uid']]);
    $items = array_map(function($n){ $n['data']=json_decode($n['data_json']??'{}',true); unset($n['data_json']); $n['read'] = !empty($n['read_at']); return $n; }, $stmt->fetchAll());
    Response::json(['items'=>$items]);
}
function mark_notification_read(string $id): never {
    $row=Auth::requireUser(); $pdo=db(); $now=\Sociverso\Core\now_utc();
    $pdo->prepare('UPDATE notifications SET read_at=COALESCE(read_at,?) WHERE id=? AND user_id=?')->execute([$now,$id,$row['uid']]);
    Response::json(['ok'=>true]);
}
function mark_all_notifications_read(): never {
    $row=Auth::requireUser(); $pdo=db(); $now=\Sociverso\Core\now_utc();
    $pdo->prepare('UPDATE notifications SET read_at=? WHERE user_id=? AND read_at IS NULL')->execute([$now,$row['uid']]);
    Response::json(['ok'=>true]);
}
function delete_notification(string $id): never {
    $row=Auth::requireUser(); $pdo=db();
    $pdo->prepare('DELETE FROM notifications WHERE id=? AND user_id=?')->execute([$id,$row['uid']]);
    Response::json(['ok'=>true]);
}

// Collection edit/remove item
function rename_collection(string $id): never {
    $row=Auth::requireUser(); $pdo=db(); $stmt=$pdo->prepare('SELECT * FROM bookmark_collections WHERE id=? AND user_id=? LIMIT 1'); $stmt->execute([$id,$row['uid']]); $c=$stmt->fetch();
    if(!$c) throw new ApiException('resource.not_found','Cole??o n?o encontrada.',404);
    $b=body(); $name=trim((string)($b['name'] ?? ''));
    if($name===''||mb_strlen($name)>80) throw new ApiException('validation.invalid_field','Nome inv?lido.',422);
    $pdo->prepare('UPDATE bookmark_collections SET name=?, updated_at=? WHERE id=?')->execute([$name,\Sociverso\Core\now_utc(),$id]);
    Response::json(['ok'=>true]);
}
function remove_bookmark_item(string $collectionId, string $postId): never {
    $row=Auth::requireUser(); $pdo=db(); $stmt=$pdo->prepare('SELECT id FROM bookmark_collections WHERE id=? AND user_id=? LIMIT 1'); $stmt->execute([$collectionId,$row['uid']]); if(!$stmt->fetch()) throw new ApiException('resource.not_found','Cole??o n?o encontrada.',404);
    $postId = Ulid::normalize($postId);
    $pdo->prepare('DELETE FROM bookmark_items WHERE collection_id=? AND object_id=?')->execute([$collectionId,$postId]);
    Response::json(['ok'=>true]);
}


function get_my_notification_prefs(): never {
    $row=Auth::requireUser();
    Response::json(['prefs'=>get_notification_prefs($row['uid'])]);
}
function update_my_notification_prefs(): never {
    $row=Auth::requireUser(); $b=body();
    $prefs = is_array($b['prefs'] ?? null) ? $b['prefs'] : $b;
    $saved = save_notification_prefs($row['uid'], is_array($prefs)?$prefs:[]);
    Response::json(['ok'=>true,'prefs'=>$saved]);
}
