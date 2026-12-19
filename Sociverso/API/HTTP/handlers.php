<?php
declare(strict_types=1);

use Sociverso\Core\Auth\Auth;
use Sociverso\Core\Crypto\Ed25519;
use Sociverso\Core\Crypto\Jcs;
use Sociverso\Core\Http\ApiException;
use Sociverso\Core\Http\Response;
use Sociverso\Core\Identity\Identity;
use Sociverso\Core\Ids\Ulid;
use Sociverso\Core\Storage\Database;


function auth_register(): never {
    $b = body();
    $username = trim((string)($b['username'] ?? ''));
    $password = (string)($b['password'] ?? '');
    $displayName = trim((string)($b['display_name'] ?? $username));
    $cfg = cfg();
    $allow = (bool)($cfg['allow_registration'] ?? true);
    $ic = instance_config_row();
    if ((int)($ic['configured'] ?? 0) === 1) {
        $allow = (int)($ic['public_registration'] ?? 1) === 1;
    }
    if (!$allow) {
        throw new ApiException('auth.forbidden', 'Registro desabilitado.', 403);
    }
    Identity::assertUsername($username);
    $domain = strtolower((string)$cfg['instance_domain']);
    $handle = Identity::fromParts($username, $domain);
    if (mb_strlen($displayName) < 1 || mb_strlen($displayName) > 64) {
        throw new ApiException('validation.invalid_field', 'display_name deve ter entre 1 e 64 caracteres.', 422, [['field'=>'display_name','code'=>'length.invalid','message'=>'Nome de exibição inválido.']]);
    }
    $pdo = db();
    $exists = $pdo->prepare('SELECT 1 FROM users WHERE username_norm = ? AND domain_norm = ?');
    $exists->execute([$handle->usernameNorm, $handle->domainNorm]);
    if ($exists->fetch()) {
        throw new ApiException('identity.taken', 'Username já em uso.', 409);
    }
    $uid = Ulid::generate();
    $now = \Sociverso\Core\now_utc();
    $passwordHash = Auth::hashPassword($password);
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('INSERT INTO users(id,username,username_norm,domain,domain_norm,display_name,summary,avatar_url,password_hash,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([$uid, $username, $handle->usernameNorm, $domain, $handle->domainNorm, $displayName, '', null, $passwordHash, $now, $now]);
        $profileId = Ulid::generate();
        $content = ['handle'=>$handle->canonical,'display_name'=>$displayName,'summary'=>'','avatar_url'=>null];
        $pdo->prepare('INSERT INTO objects(id,type,actor_id,actor_handle,created_at,updated_at,visibility,to_json,cc_json,content_json,local,deleted_at) VALUES(?,?,?,?,?,?,?,?,?,?,1,NULL)')
            ->execute([$profileId,'Profile',$uid,$handle->canonical,$now,$now,'public','["public"]','[]',json_encode($content, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $user = find_user_by_handle($handle->canonical);
    Response::json(['actor' => user_public($user)], 201);
}

function auth_login(): never {
    $b = body();
    $account = trim((string)($b['account'] ?? $b['handle'] ?? $b['username'] ?? ''));
    $password = (string)($b['password'] ?? '');
    $client = is_array($b['client'] ?? null) ? $b['client'] : [];
    if ($account === '' || $password === '') {
        throw new ApiException('validation.invalid_payload', 'Informe conta e senha.', 422);
    }
    $cfg = cfg();
    $domain = strtolower((string)$cfg['instance_domain']);
    if (str_starts_with($account, '#')) {
        $id = Identity::parse($account);
        if ($id->domainNorm !== $domain) {
            throw new ApiException('auth.invalid_credentials', 'Credenciais inválidas.', 401);
        }
        $usernameNorm = $id->usernameNorm;
    } else {
        Identity::assertUsername($account);
        $usernameNorm = strtolower($account);
    }
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM users WHERE username_norm = ? AND domain_norm = ? LIMIT 1');
    $stmt->execute([$usernameNorm, $domain]);
    $user = $stmt->fetch();
    if (!$user || !Auth::verifyPassword($password, $user['password_hash'])) {
        throw new ApiException('auth.invalid_credentials', 'Credenciais inválidas.', 401);
    }
    if (($user['status'] ?? 'active') !== 'active') {
        throw new ApiException('auth.forbidden', 'Conta suspensa.', 403);
    }
    $session = Auth::createSession($user['id'], isset($client['name']) ? (string)$client['name'] : null, isset($client['version']) ? (string)$client['version'] : null);
    Response::json(['session' => $session, 'actor' => user_public($user)]);
}

function auth_logout(): never {
    $token = Auth::bearerToken();
    if ($token) Auth::revokeCurrentSession($token);
    Response::json(['ok' => true]);
}

function auth_session(): never {
    $row = Auth::requireUser();
    $user = [
        'id'=>$row['uid'], 'username_norm'=>$row['username_norm'], 'domain_norm'=>$row['domain_norm'],
        'display_name'=>$row['display_name'], 'summary'=>$row['summary'], 'avatar_url'=>$row['avatar_url'],
        'created_at'=>$row['user_created_at']
    ];
    Response::json(['actor' => user_public($user), 'session' => ['id' => $row['id'], 'expires_at' => $row['expires_at']]]);
}

function get_my_profile(): never {
    $row = Auth::requireUser();
    $user = find_user_by_handle('#'.$row['username_norm'].'#'.$row['domain_norm']);
    $pdo = db();
    $followers = $pdo->prepare("SELECT COUNT(*) c FROM follows WHERE target_handle = ? AND status='accepted'");
    $followers->execute(['#'.$user['username_norm'].'#'.$user['domain_norm']]);
    $following = $pdo->prepare("SELECT COUNT(*) c FROM follows WHERE actor_handle = ? AND status='accepted'");
    $following->execute(['#'.$user['username_norm'].'#'.$user['domain_norm']]);
    $out = user_public($user);
    $out['followers_count'] = (int)$followers->fetch()['c'];
    $out['following_count'] = (int)$following->fetch()['c'];
    Response::json(['profile' => $out]);
}

function patch_my_profile(): never {
    $row = Auth::requireUser();
    $b = body();
    $pdo = db();
    $user = find_user_by_handle('#'.$row['username_norm'].'#'.$row['domain_norm']);
    $display = array_key_exists('display_name', $b) ? trim((string)$b['display_name']) : $user['display_name'];
    $summary = array_key_exists('summary', $b) ? trim((string)$b['summary']) : ($user['summary'] ?? '');
    $avatar = array_key_exists('avatar_url', $b) ? ($b['avatar_url'] === null ? null : trim((string)$b['avatar_url'])) : ($user['avatar_url'] ?? null);
    if ($display === '' || mb_strlen($display) > 64) throw new ApiException('validation.invalid_field','display_name inválido.',422);
    if (mb_strlen($summary) > 500) throw new ApiException('validation.invalid_field','summary muito longa.',422);
    if ($avatar !== null && $avatar !== '' && !str_starts_with($avatar, 'https://') && !str_starts_with($avatar, 'http://')) {
        throw new ApiException('validation.invalid_field','avatar_url inválida.',422);
    }
    $now = \Sociverso\Core\now_utc();
    $pdo->prepare('UPDATE users SET display_name=?, summary=?, avatar_url=?, updated_at=? WHERE id=?')->execute([$display,$summary,$avatar ?: null,$now,$user['id']]);
    $handle = '#'.$user['username_norm'].'#'.$user['domain_norm'];
    $content = ['handle'=>$handle,'display_name'=>$display,'summary'=>$summary,'avatar_url'=>$avatar ?: null];
    $pdo->prepare("UPDATE objects SET content_json=?, updated_at=? WHERE actor_id=? AND type='Profile' AND deleted_at IS NULL")->execute([json_encode($content,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$now,$user['id']]);
    $user = find_user_by_handle($handle);
    Response::json(['profile' => user_public($user)]);
}

function get_profile(string $handle): never {
    $user = find_user_by_handle($handle);
    if (!$user) {
        throw new ApiException('resource.not_found', 'Perfil não encontrado.', 404);
    }
    $pdo = db();
    $canon = '#'.$user['username_norm'].'#'.$user['domain_norm'];
    $followers = $pdo->prepare("SELECT COUNT(*) c FROM follows WHERE target_handle=? AND status='accepted'");
    $followers->execute([$canon]);
    $following = $pdo->prepare("SELECT COUNT(*) c FROM follows WHERE actor_handle=? AND status='accepted'");
    $following->execute([$canon]);
    $out = user_public($user);
    $out['followers_count'] = (int)$followers->fetch()['c'];
    $out['following_count'] = (int)$following->fetch()['c'];
    Response::json(['profile' => $out]);
}

function note_to_api(array $obj, ?array $actorRow = null, ?array $viewer = null): array {
    $content = json_decode($obj['content_json'] ?? '{}', true) ?: [];
    $pdo = db();
    $likes = $pdo->prepare('SELECT COUNT(*) c FROM likes WHERE object_id=?');
    $likes->execute([$obj['id']]);
    $likesCount = (int)($likes->fetch()['c'] ?? 0);
    $reposts = $pdo->prepare('SELECT COUNT(*) c FROM reposts WHERE object_id=?');
    $reposts->execute([$obj['id']]);
    $repostsCount = (int)($reposts->fetch()['c'] ?? 0);
    $replies = $pdo->prepare("SELECT COUNT(*) c FROM objects WHERE type='Note' AND deleted_at IS NULL AND json_extract(content_json,'$.in_reply_to')=?");
    $replies->execute([$obj['id']]);
    $repliesCount = (int)($replies->fetch()['c'] ?? 0);
    $likedByMe = false; $repostedByMe = false; $favoritedByMe = false;
    $viewerHandle = $viewer ? ('#'.$viewer['username_norm'].'#'.$viewer['domain_norm']) : null;
    if ($viewerHandle) {
        $s=$pdo->prepare('SELECT 1 FROM likes WHERE object_id=? AND actor_handle=? LIMIT 1'); $s->execute([$obj['id'],$viewerHandle]); $likedByMe=(bool)$s->fetch();
        $s=$pdo->prepare('SELECT 1 FROM reposts WHERE object_id=? AND actor_handle=? LIMIT 1'); $s->execute([$obj['id'],$viewerHandle]); $repostedByMe=(bool)$s->fetch();
        try { $s=$pdo->prepare('SELECT 1 FROM favorites f JOIN users u ON u.id=f.user_id WHERE f.object_id=? AND u.username_norm=? AND u.domain_norm=? LIMIT 1'); $s->execute([$obj['id'],$viewer['username_norm'],$viewer['domain_norm']]); $favoritedByMe=(bool)$s->fetch(); } catch (Throwable $e) { $favoritedByMe=false; }
    }
    $quote = null;
    $quoteOf = $content['quote_of'] ?? null;
    if (is_string($quoteOf) && $quoteOf !== '') {
        try {
            $qs=$pdo->prepare("SELECT id,actor_handle,content_json,visibility,created_at,deleted_at,type FROM objects WHERE id=? LIMIT 1");
            $qs->execute([$quoteOf]); $q=$qs->fetch();
            if ($q && $q['type']==='Note' && empty($q['deleted_at'])) {
                $qc = json_decode($q['content_json'] ?? '{}', true) ?: [];
                $quote = ['id'=>$q['id'],'actor'=>$q['actor_handle'],'created_at'=>$q['created_at'],'visibility'=>$q['visibility'],'content'=>$qc];
            }
        } catch (Throwable $e) { $quote=null; }
    }
    $poll = null;
    try {
        $ps=$pdo->prepare('SELECT * FROM polls WHERE object_id=? LIMIT 1'); $ps->execute([$obj['id']]); $prow=$ps->fetch();
        if ($prow) {
            $opts = json_decode($prow['options_json'] ?? '[]', true) ?: [];
            $counts = array_fill(0, count($opts), 0);
            $vs=$pdo->prepare('SELECT option_index, COUNT(*) c FROM poll_votes WHERE object_id=? GROUP BY option_index'); $vs->execute([$obj['id']]);
            foreach($vs->fetchAll() as $vr){ $i=(int)$vr['option_index']; if(isset($counts[$i])) $counts[$i]=(int)$vr['c']; }
            $myVote = null;
            if ($viewerHandle) {
                // need user id; resolve from viewer
                $vu=$pdo->prepare('SELECT id FROM users WHERE username_norm=? AND domain_norm=? LIMIT 1'); $vu->execute([$viewer['username_norm'],$viewer['domain_norm']]); $vurow=$vu->fetch();
                if ($vurow) { $mv=$pdo->prepare('SELECT option_index FROM poll_votes WHERE object_id=? AND user_id=? LIMIT 1'); $mv->execute([$obj['id'],$vurow['id']]); $mvr=$mv->fetch(); if($mvr) $myVote=(int)$mvr['option_index']; }
            }
            $closed = false;
            if (!empty($prow['closes_at'])) { $closed = strtotime($prow['closes_at']) <= time(); }
            $showResults = ((int)$prow['results_public']===1) || $closed || ($myVote !== null) || ($viewerHandle && $viewerHandle === $obj['actor_handle']);
            $poll = [
                'options'=>$opts,
                'counts'=>$showResults ? $counts : null,
                'total_votes'=>array_sum($counts),
                'closes_at'=>$prow['closes_at'],
                'results_public'=>((int)$prow['results_public']===1),
                'closed'=>$closed,
                'my_vote'=>$myVote,
            ];
        }
    } catch (Throwable $e) { $poll=null; }
    $out = [
        'id' => $obj['id'],
        'type' => $obj['type'],
        'actor' => $obj['actor_handle'],
        'created_at' => $obj['created_at'],
        'updated_at' => $obj['updated_at'] ?? null,
        'edited_at' => $obj['edited_at'] ?? null,
        'visibility' => $obj['visibility'],
        'in_reply_to' => $content['in_reply_to'] ?? null,
        'content' => $content,
        'quote' => $quote,
        'poll' => $poll,
        'counts' => ['likes'=>$likesCount,'reposts'=>$repostsCount,'replies'=>$repliesCount],
        'liked_by_me' => $likedByMe,
        'reposted_by_me' => $repostedByMe,
        'favorited_by_me' => $favoritedByMe,
    ];
    if ($actorRow) {
        $out['actor_profile'] = user_public($actorRow);
    }
    return $out;
}


function fetch_actor(string $handle): ?array {
    $pdo = db();
    try { $id = Identity::parse($handle); } catch (Throwable $e) { return null; }
    $stmt = $pdo->prepare('SELECT * FROM users WHERE username_norm=? AND domain_norm=? LIMIT 1');
    $stmt->execute([$id->usernameNorm, $id->domainNorm]);
    $r = $stmt->fetch();
    return $r ?: null;
}

function can_view_object(array $obj, ?array $viewer): bool {
    if ($obj['visibility'] === 'public' || $obj['visibility'] === 'unlisted') return true;
    $viewerHandle = $viewer ? ('#'.$viewer['username_norm'].'#'.$viewer['domain_norm']) : null;
    if ($viewerHandle && $viewerHandle === $obj['actor_handle']) return true;
    if ($obj['visibility'] === 'followers' && $viewerHandle) {
        $pdo = db();
        $stmt = $pdo->prepare("SELECT 1 FROM follows WHERE actor_handle=? AND target_handle=? AND status='accepted' LIMIT 1");
        $stmt->execute([$viewerHandle, $obj['actor_handle']]);
        return (bool)$stmt->fetch();
    }
    if ($obj['visibility'] === 'direct' && $viewerHandle) {
        $to = json_decode($obj['to_json'] ?? '[]', true) ?: [];
        $cc = json_decode($obj['cc_json'] ?? '[]', true) ?: [];
        return in_array($viewerHandle, array_merge($to,$cc), true);
    }
    return false;
}

function create_post(): never {
    $row = Auth::requireUser();
    $b = body();
    $text = trim((string)($b['text'] ?? ($b['content']['text'] ?? '')));
    $visibility = (string)($b['visibility'] ?? 'public');
    if ($text === '' || mb_strlen($text) > 5000) {
        throw new ApiException('validation.invalid_field', 'Texto da publicação deve ter entre 1 e 5000 caracteres.', 422);
    }
    $allowedVis = ['public','unlisted','followers','direct'];
    if (!in_array($visibility, $allowedVis, true)) {
        throw new ApiException('validation.invalid_field', 'Visibilidade inválida.', 422);
    }
    $to = is_array($b['to'] ?? null) ? array_values($b['to']) : ($visibility === 'public' ? ['public'] : []);
    $cc = is_array($b['cc'] ?? null) ? array_values($b['cc']) : [];
    if ($visibility === 'direct' && count($to) === 0) {
        throw new ApiException('validation.invalid_field', 'Publicação direta requer destinatários em "to".', 422);
    }
    $pdo = db();
    $id = Ulid::generate();
    $now = \Sociverso\Core\now_utc();
    $actorHandle = '#'.$row['username_norm'].'#'.$row['domain_norm'];
    $quoteOf = isset($b['quote_of']) && is_string($b['quote_of']) && trim($b['quote_of']) !== '' ? Ulid::normalize(trim($b['quote_of'])) : null;
    if ($quoteOf) {
        $qs = $pdo->prepare("SELECT id FROM objects WHERE id=? AND type='Note' AND deleted_at IS NULL LIMIT 1");
        $qs->execute([$quoteOf]);
        if (!$qs->fetch()) throw new ApiException('resource.not_found','Publica??o citada n?o encontrada.',404);
    }
    $content = ['text'=>$text,'in_reply_to'=>$b['in_reply_to'] ?? null,'quote_of'=>$quoteOf,'attachments'=>[]];
    $poll = null;
    if (isset($b['poll']) && is_array($b['poll'])) {
        $p = $b['poll'];
        $opts = array_values(array_filter(array_map(function($x){ return trim((string)$x); }, is_array($p['options'] ?? null) ? $p['options'] : []), function($x){ return $x !== ''; }));
        if (count($opts) < 2 || count($opts) > 6) throw new ApiException('validation.invalid_field','Enquete deve ter entre 2 e 6 op??es.',422);
        foreach ($opts as $o) { if (mb_strlen($o) > 120) throw new ApiException('validation.invalid_field','Op??o de enquete muito longa.',422); }
        $closesAt = null;
        if (!empty($p['closes_at'])) {
            $ts = strtotime((string)$p['closes_at']);
            if ($ts === false) throw new ApiException('validation.invalid_field','closes_at inv?lido.',422);
            if ($ts <= time()) throw new ApiException('validation.invalid_field','closes_at deve ser no futuro.',422);
            $closesAt = gmdate('Y-m-d\TH:i:s\Z', $ts);
        }
        $resultsPublic = array_key_exists('results_public',$p) ? (bool)$p['results_public'] : true;
        $poll = ['options'=>$opts,'closes_at'=>$closesAt,'results_public'=>$resultsPublic];
        $content['poll'] = ['options'=>$opts,'closes_at'=>$closesAt,'results_public'=>$resultsPublic];
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO objects(id,type,actor_id,actor_handle,created_at,updated_at,visibility,to_json,cc_json,content_json,local,deleted_at) VALUES(?,?,?,?,?,?,?, ?,?,?,1,NULL)')
            ->execute([$id,'Note',$row['uid'],$actorHandle,$now,null,$visibility,json_encode($to,JSON_UNESCAPED_UNICODE),json_encode($cc,JSON_UNESCAPED_UNICODE),json_encode($content,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
        if ($poll) {
            $pdo->prepare('INSERT INTO polls(object_id,options_json,closes_at,results_public,created_at) VALUES(?,?,?,?,?)')
                ->execute([$id, json_encode($poll['options'],JSON_UNESCAPED_UNICODE), $poll['closes_at'], $poll['results_public']?1:0, $now]);
        }
        $activityId = Ulid::generate();
        $activity = [
            'id'=>$activityId,'type'=>'Create','actor'=>$actorHandle,'published'=>$now,'to'=>$to,'cc'=>$cc,
            'object'=>[
                'id'=>$id,'type'=>'Note','actor'=>$actorHandle,'created_at'=>$now,'visibility'=>$visibility,'to'=>$to,'cc'=>$cc,'content'=>$content
            ]
        ];
        $pdo->prepare('INSERT INTO activities(id,type,actor_id,actor_handle,published,to_json,cc_json,object_id,object_type,object_json,target,local,processed_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$activityId,'Create',$row['uid'],$actorHandle,$now,json_encode($to),json_encode($cc),$id,'Note',json_encode($activity['object'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),null,1,$now]);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    try { index_post_terms($id, $text); } catch (Throwable $e) { /* non-fatal for legacy DBs */ }
    try { notify_mentions_from_text($text, $actorHandle, $id); } catch (Throwable $e) { }
    $obj = $pdo->query("SELECT * FROM objects WHERE id=".$pdo->quote($id))->fetch();
    $user = find_user_by_handle($actorHandle);
    Response::json(['post' => note_to_api($obj, $user, ['username_norm'=>$row['username_norm'],'domain_norm'=>$row['domain_norm']])], 201);
}

function get_post(string $postId): never {
    $postId = Ulid::normalize($postId);
    $pdo = db();
    $stmt = $pdo->prepare("SELECT * FROM objects WHERE id=? AND type='Note' AND deleted_at IS NULL LIMIT 1");
    $stmt->execute([$postId]);
    $obj = $stmt->fetch();
    if (!$obj) throw new ApiException('resource.not_found','Publicação não encontrada.',404);
    $viewer = null;
    try { $viewerRow = Auth::requireUser(); $viewer = ['username_norm'=>$viewerRow['username_norm'],'domain_norm'=>$viewerRow['domain_norm']]; } catch (Throwable $e) { $viewer = null; }
    if (!can_view_object($obj, $viewer)) throw new ApiException('resource.not_found','Publicação não encontrada.',404);
    $actor = fetch_actor($obj['actor_handle']);
    Response::json(['post'=>note_to_api($obj,$actor,$viewer)]);
}

function list_posts(): never {
    $pdo = db();
    $handle = trim((string)($_GET['handle'] ?? ''));
    $limit = max(1, min(50, (int)($_GET['limit'] ?? 20)));
    $viewer = null;
    try { $vr = Auth::requireUser(); $viewer = ['username_norm'=>$vr['username_norm'],'domain_norm'=>$vr['domain_norm']]; } catch (Throwable $e) { $viewer = null; }
    $viewerHandle = $viewer ? '#'.$viewer['username_norm'].'#'.$viewer['domain_norm'] : null;

    if ($handle !== '') {
        $id = Identity::parse($handle);
        $canon = $id->canonical;
        $stmt = $pdo->prepare("SELECT * FROM objects WHERE type='Note' AND deleted_at IS NULL AND actor_handle=? ORDER BY created_at DESC LIMIT ?");
        $stmt->bindValue(1, $canon);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();
    } else {
        $stmt = $pdo->prepare("SELECT * FROM objects WHERE type='Note' AND deleted_at IS NULL AND visibility='public' ORDER BY created_at DESC LIMIT ?");
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();
    }
    $items = [];
    foreach ($rows as $obj) {
        if (!can_view_object($obj, $viewer)) continue;
        $actor = fetch_actor($obj['actor_handle']);
        $items[] = note_to_api($obj, $actor, $viewer ?? null);
    }
    Response::json(['items'=>$items]);
}

function patch_post(string $postId): never {
    // Delegates to phase1 edit which records revision/history and indexes terms.
    edit_post($postId);
}

function delete_post(string $postId): never {
    $postId = Ulid::normalize($postId);
    $row = Auth::requireUser();
    $pdo = db();
    $stmt = $pdo->prepare("SELECT * FROM objects WHERE id=? AND type='Note' AND deleted_at IS NULL LIMIT 1");
    $stmt->execute([$postId]);
    $obj = $stmt->fetch();
    if (!$obj) throw new ApiException('resource.not_found','Publicação não encontrada.',404);
    $actorHandle = '#'.$row['username_norm'].'#'.$row['domain_norm'];
    if ($obj['actor_handle'] !== $actorHandle) throw new ApiException('auth.forbidden','Sem permissão.',403);
    $now = \Sociverso\Core\now_utc();
    $pdo->prepare('UPDATE objects SET deleted_at=?, updated_at=? WHERE id=?')->execute([$now,$now,$postId]);
    $activityId = Ulid::generate();
    $pdo->prepare('INSERT INTO activities(id,type,actor_id,actor_handle,published,to_json,cc_json,object_id,object_type,object_json,target,local,processed_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$activityId,'Delete',$row['uid'],$actorHandle,$now,'[]','[]',$postId,'Note',json_encode(['id'=>$postId,'type'=>'Note']),null,1,$now]);
    Response::json(['ok'=>true]);
}

function follow_user(): never {
    $row = Auth::requireUser();
    $b = body();
    $target = trim((string)($b['target'] ?? $b['handle'] ?? ''));
    if ($target === '') throw new ApiException('validation.invalid_field','Alvo inválido.',422);
    $targetId = Identity::parse($target);
    $actorHandle = '#'.$row['username_norm'].'#'.$row['domain_norm'];
    if ($targetId->canonical === $actorHandle) throw new ApiException('validation.invalid_field','Você não pode seguir a si mesmo.',422);
    $pdo = db();
    $targetUser = find_user_by_handle($targetId->canonical);
    $cfg = cfg();
    $isLocalTarget = $targetUser !== null;
    $now = \Sociverso\Core\now_utc();

    $existing = $pdo->prepare('SELECT * FROM follows WHERE actor_handle=? AND target_handle=? LIMIT 1');
    $existing->execute([$actorHandle, $targetId->canonical]);
    $ex = $existing->fetch();
    $status = $isLocalTarget ? 'accepted' : 'pending'; // local auto-accept for MVP
    if ($ex) {
        if ($ex['status'] === 'accepted' || $ex['status'] === 'pending') {
            Response::json(['ok'=>true,'status'=>$ex['status']]);
        }
        $pdo->prepare('UPDATE follows SET status=?, updated_at=? WHERE id=?')->execute([$status,$now,$ex['id']]);
        $followId = $ex['id'];
    } else {
        $followId = Ulid::generate();
        $pdo->prepare('INSERT INTO follows(id,actor_handle,target_handle,status,activity_id,created_at,updated_at) VALUES(?,?,?,?,?,?,?)')
            ->execute([$followId,$actorHandle,$targetId->canonical,$status,null,$now,$now]);
    }

    $activityId = Ulid::generate();
    $object = ['id'=>$followId,'type'=>'Follow','actor'=>$actorHandle,'created_at'=>$now,'visibility'=>'direct','to'=>[$targetId->canonical],'content'=>['target'=>$targetId->canonical,'status'=>$status]];
    $activity = ['id'=>$activityId,'type'=>'Follow','actor'=>$actorHandle,'published'=>$now,'to'=>[$targetId->canonical],'object'=>$object];
    $pdo->prepare('INSERT INTO activities(id,type,actor_id,actor_handle,published,to_json,cc_json,object_id,object_type,object_json,target,local,processed_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$activityId,'Follow',$row['uid'],$actorHandle,$now,json_encode([$targetId->canonical]),'[]',$followId,'Follow',json_encode($object,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$targetId->canonical,1,$now]);
    // notify local target
    try {
        $targetUser = find_user_by_handle($targetId->canonical);
        if ($targetUser) { create_notification($targetUser['id'], 'follow', $actorHandle, $followId, ['status'=>$status]); }
    } catch (Throwable $e) { }

    $pdo->prepare('UPDATE follows SET activity_id=? WHERE id=?')->execute([$activityId,$followId]);

    // If remote target, try to deliver (basic)
    if (!$isLocalTarget) {
        try { deliver_activity_to_remote_target($activity, $targetId->canonical); } catch (Throwable $e) { error_log('[sociverso] federation deliver failed: '.$e->getMessage()); }
    } else {
        // auto-accept recorded as accepted
        $acceptId = Ulid::generate();
        $accept = ['id'=>$acceptId,'type'=>'Accept','actor'=>$targetId->canonical,'published'=>$now,'to'=>[$actorHandle],'object'=>$activityId];
        $pdo->prepare('INSERT INTO activities(id,type,actor_id,actor_handle,published,to_json,cc_json,object_id,object_type,object_json,target,local,processed_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$acceptId,'Accept',$targetUser['id'],$targetId->canonical,$now,json_encode([$actorHandle]),'[]',$followId,'Follow',json_encode($accept,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$actorHandle,1,$now]);
    }

    Response::json(['ok'=>true,'status'=>$status]);
}

function unfollow_user(): never {
    $row = Auth::requireUser();
    $b = body();
    $target = trim((string)($b['target'] ?? $b['handle'] ?? ''));
    $targetId = Identity::parse($target);
    $actorHandle = '#'.$row['username_norm'].'#'.$row['domain_norm'];
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM follows WHERE actor_handle=? AND target_handle=? LIMIT 1');
    $stmt->execute([$actorHandle, $targetId->canonical]);
    $ex = $stmt->fetch();
    if (!$ex) { Response::json(['ok'=>true,'status'=>'none']); }
    $now = \Sociverso\Core\now_utc();
    $pdo->prepare("UPDATE follows SET status='cancelled', updated_at=? WHERE id=?")->execute([$now,$ex['id']]);
    $activityId = Ulid::generate();
    $undo = ['id'=>$activityId,'type'=>'Undo','actor'=>$actorHandle,'published'=>$now,'to'=>[$targetId->canonical],'object'=>$ex['activity_id'] ?: $ex['id']];
    $pdo->prepare('INSERT INTO activities(id,type,actor_id,actor_handle,published,to_json,cc_json,object_id,object_type,object_json,target,local,processed_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$activityId,'Undo',$row['uid'],$actorHandle,$now,json_encode([$targetId->canonical]),'[]',$ex['id'],'Follow',json_encode($undo,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$targetId->canonical,1,$now]);
    Response::json(['ok'=>true,'status'=>'cancelled']);
}

function list_followers(): never {
    $handle = trim((string)($_GET['handle'] ?? ''));
    if ($handle === '') throw new ApiException('validation.invalid_field','handle é obrigatório.',422);
    $id = Identity::parse($handle);
    $pdo = db();
    $stmt = $pdo->prepare("SELECT actor_handle, created_at FROM follows WHERE target_handle=? AND status='accepted' ORDER BY created_at DESC LIMIT 100");
    $stmt->execute([$id->canonical]);
    $items = [];
    foreach ($stmt->fetchAll() as $r) {
        $u = fetch_actor($r['actor_handle']);
        $items[] = $u ? user_public($u) : ['handle'=>$r['actor_handle']];
    }
    Response::json(['items'=>$items]);
}

function list_following(): never {
    $handle = trim((string)($_GET['handle'] ?? ''));
    if ($handle === '') throw new ApiException('validation.invalid_field','handle é obrigatório.',422);
    $id = Identity::parse($handle);
    $pdo = db();
    $stmt = $pdo->prepare("SELECT target_handle, created_at FROM follows WHERE actor_handle=? AND status='accepted' ORDER BY created_at DESC LIMIT 100");
    $stmt->execute([$id->canonical]);
    $items = [];
    foreach ($stmt->fetchAll() as $r) {
        $u = fetch_actor($r['target_handle']);
        $items[] = $u ? user_public($u) : ['handle'=>$r['target_handle']];
    }
    Response::json(['items'=>$items]);
}

function home_timeline(): never {
    $row = Auth::requireUser();
    $pdo = db();
    $actorHandle = '#'.$row['username_norm'].'#'.$row['domain_norm'];
    $limit = max(1, min(50, (int)($_GET['limit'] ?? 20)));
    // own posts + followed users' public/unlisted/followers posts
    $sql = "SELECT o.* FROM objects o
        WHERE o.type='Note' AND o.deleted_at IS NULL AND (
            o.actor_handle = :me
            OR (o.visibility IN ('public','followers') AND o.actor_handle IN (
                SELECT target_handle FROM follows WHERE actor_handle = :me2 AND status='accepted'
            ))
        )
        ORDER BY o.created_at DESC LIMIT :lim";
    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':me', $actorHandle);
    $stmt->bindValue(':me2', $actorHandle);
    $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
    $stmt->execute();
    $items = [];
    $viewer = ['username_norm'=>$row['username_norm'],'domain_norm'=>$row['domain_norm']];
    foreach ($stmt->fetchAll() as $obj) {
        if (!can_view_object($obj, $viewer)) continue;
        $actor = fetch_actor($obj['actor_handle']);
        $items[] = note_to_api($obj, $actor, $viewer ?? null);
    }
    Response::json(['items'=>$items]);
}

function public_timeline(): never {
    $pdo = db();
    $limit = max(1, min(50, (int)($_GET['limit'] ?? 20)));
    $viewer = null;
    try { $vr = Auth::requireUser(); $viewer = ['username_norm'=>$vr['username_norm'],'domain_norm'=>$vr['domain_norm']]; } catch (Throwable $e) { $viewer = null; }
    $stmt = $pdo->prepare("SELECT * FROM objects WHERE type='Note' AND deleted_at IS NULL AND visibility='public' ORDER BY created_at DESC LIMIT ?");
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    $items = [];
    foreach ($stmt->fetchAll() as $obj) {
        $actor = fetch_actor($obj['actor_handle']);
        $items[] = note_to_api($obj, $actor, $viewer);
    }
    Response::json(['items'=>$items]);
}

function sign_envelope(array $activity, array $serverKey): array {
    $cfg = cfg();
    $actorHandle = $activity['actor'];
    $envelope = [
        'type' => 'SignedActivity',
        'key_id' => $serverKey['key_id'],
        'algorithm' => 'Ed25519',
        'signed_at' => \Sociverso\Core\now_utc(),
        'actor' => $actorHandle,
        'payload' => $activity,
    ];
    $canonical = Jcs::canonicalize($envelope);
    $sig = Ed25519::sign($canonical, $serverKey['private_key_pem']);
    $envelope['signature'] = Ed25519::b64uEncode($sig);
    return $envelope;
}

function discover_remote(string $domain): array {
    $domain = strtolower(trim($domain));
    $url = 'https://' . $domain . '/.well-known/sociverso';
    // allow http for localhost dev
    if (str_starts_with($domain, 'localhost') || str_starts_with($domain, '127.0.0.1')) {
        $url = 'http://' . $domain . '/.well-known/sociverso';
    }
    $ctx = stream_context_create(['http'=>['method'=>'GET','timeout'=>5,'header'=>"Accept: application/json\r\n"], 'https'=>['timeout'=>5]]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) throw new ApiException('federation.invalid_envelope','Falha ao descobrir servidor remoto.',422);
    $doc = json_decode($raw, true);
    if (!is_array($doc) || ($doc['protocol'] ?? '') !== 'sociverso') throw new ApiException('federation.invalid_envelope','Documento de descoberta inválido.',422);
    return $doc;
}

function deliver_activity_to_remote_target(array $activity, string $targetHandle): void {
    $target = Identity::parse($targetHandle);
    $doc = discover_remote($target->domainNorm);
    $inbox = $doc['server']['inbox'] ?? null;
    if (!$inbox) return;
    $serverKey = ensure_server_key();
    $envelope = sign_envelope($activity, $serverKey);
    $payload = json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ctx = stream_context_create(['http'=>[
        'method'=>'POST',
        'timeout'=>5,
        'header'=>"Content-Type: application/json\r\nAccept: application/json\r\n",
        'content'=>$payload,
        'ignore_errors'=>true,
    ]]);
    @file_get_contents($inbox, false, $ctx);
}

function federation_inbox(): never {
    $b = body();
    if (($b['type'] ?? '') !== 'SignedActivity') {
        throw new ApiException('federation.invalid_envelope','Envelope inválido.',422);
    }
    foreach (['key_id','algorithm','signed_at','actor','payload','signature'] as $f) {
        if (!isset($b[$f])) throw new ApiException('federation.invalid_envelope',"Campo ausente: $f",422);
    }
    if ($b['algorithm'] !== 'Ed25519') throw new ApiException('federation.invalid_signature','Algoritmo não suportado.',401);
    $actor = Identity::parse((string)$b['actor']);
    $payload = $b['payload'];
    if (!is_array($payload)) throw new ApiException('federation.invalid_envelope','Payload inválido.',422);
    if (($payload['actor'] ?? '') !== $actor->canonical) {
        throw new ApiException('federation.invalid_signature','Ator do payload não confere.',403);
    }
    // signed_at window (+/- 10 minutes for MVP)
    $signedAt = strtotime((string)$b['signed_at']);
    if ($signedAt === false || abs(time() - $signedAt) > 600) {
        throw new ApiException('federation.invalid_signature','signed_at fora da janela aceita.',401);
    }

    // discover sender and verify key
    $doc = discover_remote($actor->domainNorm);
    $pub = null;
    foreach (($doc['public_keys'] ?? []) as $k) {
        if (($k['key_id'] ?? '') === $b['key_id'] && ($k['status'] ?? '') === 'active') { $pub = $k; break; }
    }
    if (!$pub) throw new ApiException('federation.unknown_key','Chave não encontrada.',401);
    $pubPem = Ed25519::rawToPublicPem(Ed25519::b64uDecode((string)$pub['public_key']));

    // verify signature over canonical envelope without signature field
    $verifyObj = $b;
    unset($verifyObj['signature']);
    $canonical = Jcs::canonicalize($verifyObj);
    $sig = Ed25519::b64uDecode((string)$b['signature']);
    if (!Ed25519::verify($canonical, $sig, $pubPem)) {
        throw new ApiException('federation.invalid_signature','Assinatura inválida.',401);
    }

    $pdo = db();
    $activityId = (string)($payload['id'] ?? '');
    if (!Ulid::isValid($activityId)) throw new ApiException('validation.invalid_field','ID de atividade inválido.',422);

    // idempotency
    $exists = $pdo->prepare('SELECT 1 FROM federation_inbox_log WHERE activity_id=?');
    $exists->execute([$activityId]);
    if ($exists->fetch()) {
        Response::json(['ok'=>true,'status'=>'duplicate'], 202);
    }

    $type = (string)($payload['type'] ?? '');
    $now = \Sociverso\Core\now_utc();

    $pdo->beginTransaction();
    try {
        // store remote actor basic
        $pdo->prepare('INSERT OR REPLACE INTO remote_actors(handle,actor_id,domain,inbox_url,profile_json,public_keys_json,fetched_at) VALUES(?,?,?,?,?,?,?)')
            ->execute([$actor->canonical, null, $actor->domainNorm, $doc['server']['inbox'] ?? null, null, json_encode($doc['public_keys'] ?? []), $now]);

        // minimal processing: Create Note
        if ($type === 'Create' && is_array($payload['object'] ?? null)) {
            $obj = $payload['object'];
            if (($obj['type'] ?? '') === 'Note') {
                $oid = (string)$obj['id'];
                if (Ulid::isValid($oid)) {
                    $content = json_encode($obj['content'] ?? [], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
                    $pdo->prepare('INSERT OR IGNORE INTO objects(id,type,actor_id,actor_handle,created_at,updated_at,visibility,to_json,cc_json,content_json,local,deleted_at) VALUES(?,?,?,?,?,?,?,?,?,?,0,NULL)')
                        ->execute([$oid,'Note','remote:'.$actor->canonical,$actor->canonical,(string)($obj['created_at'] ?? $now),null,(string)($obj['visibility'] ?? 'public'),json_encode($obj['to'] ?? []),json_encode($obj['cc'] ?? []),$content]);
                }
            }
        } elseif ($type === 'Follow') {
            $obj = $payload['object'] ?? [];
            $target = is_array($obj) ? ($obj['content']['target'] ?? ($payload['target'] ?? '')) : (string)$payload['object'];
            $targetHandle = (string)$target;
            $targetUser = find_user_by_handle($targetHandle);
            if ($targetUser) {
                $followId = is_array($obj) ? (string)($obj['id'] ?? Ulid::generate()) : Ulid::generate();
                $pdo->prepare('INSERT OR IGNORE INTO follows(id,actor_handle,target_handle,status,activity_id,created_at,updated_at) VALUES(?,?,?,?,?,?,?)')
                    ->execute([$followId,$actor->canonical,$targetHandle,'accepted',$activityId,$now,$now]);
                $pdo->prepare("UPDATE follows SET status='accepted', updated_at=? WHERE actor_handle=? AND target_handle=?")->execute([$now,$actor->canonical,$targetHandle]);
                // auto accept back
                $acceptId = Ulid::generate();
                $acceptActivity = ['id'=>$acceptId,'type'=>'Accept','actor'=>$targetHandle,'published'=>$now,'to'=>[$actor->canonical],'object'=>$activityId];
                $pdo->prepare('INSERT INTO activities(id,type,actor_id,actor_handle,published,to_json,cc_json,object_id,object_type,object_json,target,local,processed_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$acceptId,'Accept',$targetUser['id'],$targetHandle,$now,json_encode([$actor->canonical]),'[]',$followId,'Follow',json_encode($acceptActivity,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$actor->canonical,1,$now]);
                // deliver accept
                try { deliver_activity_to_remote_target($acceptActivity, $actor->canonical); } catch (Throwable $e) { error_log('[sociverso] accept deliver failed: '.$e->getMessage()); }
            }
        } elseif ($type === 'Accept') {
            $objId = is_string($payload['object']) ? $payload['object'] : ($payload['object']['id'] ?? null);
            if ($objId) {
                $pdo->prepare("UPDATE follows SET status='accepted', updated_at=? WHERE activity_id=?")->execute([$now,$objId]);
            }
        } elseif ($type === 'Like') {
            $objId = is_string($payload['object']) ? $payload['object'] : ($payload['object']['id'] ?? null);
            if ($objId) {
                $existsObj = $pdo->prepare("SELECT id FROM objects WHERE id=? AND deleted_at IS NULL LIMIT 1");
                $existsObj->execute([$objId]);
                if ($existsObj->fetch()) {
                    $likeId = Ulid::generate();
                    $pdo->prepare('INSERT OR IGNORE INTO likes(id,actor_handle,object_id,activity_id,created_at) VALUES(?,?,?,?,?)')
                        ->execute([$likeId,$actor->canonical,$objId,$activityId,$now]);
                }
            }
        } elseif ($type === 'Announce') {
            $objId = is_string($payload['object']) ? $payload['object'] : ($payload['object']['id'] ?? null);
            if ($objId) {
                $existsObj = $pdo->prepare("SELECT id FROM objects WHERE id=? AND deleted_at IS NULL LIMIT 1");
                $existsObj->execute([$objId]);
                if ($existsObj->fetch()) {
                    $rid = Ulid::generate();
                    $pdo->prepare('INSERT OR IGNORE INTO reposts(id,actor_handle,object_id,activity_id,created_at) VALUES(?,?,?,?,?)')
                        ->execute([$rid,$actor->canonical,$objId,$activityId,$now]);
                }
            }
        } elseif ($type === 'Undo') {
            $undoObj = $payload['object'] ?? null;
            $undoType = is_array($undoObj) ? ($undoObj['type'] ?? '') : '';
            $undoObjectId = is_array($undoObj) ? ($undoObj['object'] ?? null) : null;
            $undoActivityId = is_string($undoObj) ? $undoObj : ($undoObj['id'] ?? null);
            if ($undoType === 'Like') {
                if ($undoObjectId) {
                    $pdo->prepare('DELETE FROM likes WHERE actor_handle=? AND object_id=?')->execute([$actor->canonical, (string)$undoObjectId]);
                } elseif ($undoActivityId) {
                    $pdo->prepare('DELETE FROM likes WHERE actor_handle=? AND activity_id=?')->execute([$actor->canonical, (string)$undoActivityId]);
                }
            } elseif ($undoType === 'Announce') {
                if ($undoObjectId) {
                    $pdo->prepare('DELETE FROM reposts WHERE actor_handle=? AND object_id=?')->execute([$actor->canonical, (string)$undoObjectId]);
                } elseif ($undoActivityId) {
                    $pdo->prepare('DELETE FROM reposts WHERE actor_handle=? AND activity_id=?')->execute([$actor->canonical, (string)$undoActivityId]);
                }
            } else {
                $objId = $undoActivityId;
                if ($objId) {
                    $pdo->prepare("UPDATE follows SET status='cancelled', updated_at=? WHERE activity_id=?")->execute([$now,$objId]);
                }
            }
        } elseif ($type === 'Delete') {
            $objId = is_string($payload['object']) ? $payload['object'] : ($payload['object']['id'] ?? null);
            if ($objId && Ulid::isValid($objId)) {
                $pdo->prepare('UPDATE objects SET deleted_at=?, updated_at=? WHERE id=? AND actor_handle=?')->execute([$now,$now,$objId,$actor->canonical]);
            }
        }

        $pdo->prepare('INSERT INTO activities(id,type,actor_id,actor_handle,published,to_json,cc_json,object_id,object_type,object_json,target,local,processed_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$activityId,$type,null,$actor->canonical,(string)($payload['published'] ?? $now),json_encode($payload['to'] ?? []),json_encode($payload['cc'] ?? []),is_array($payload['object'] ?? null)?($payload['object']['id'] ?? null):null,is_array($payload['object'] ?? null)?($payload['object']['type'] ?? null):null,json_encode($payload['object'] ?? null,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$payload['target'] ?? null,0,$now]);
        $pdo->prepare('INSERT INTO federation_inbox_log(activity_id,actor_handle,received_at,status,error_code) VALUES(?,?,?,?,NULL)')
            ->execute([$activityId,$actor->canonical,$now,'accepted']);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    Response::json(['ok'=>true,'status'=>'accepted'], 202);
}


function get_post_or_404(string $postId): array {
    $postId = Ulid::normalize($postId);
    $pdo = db();
    $stmt = $pdo->prepare("SELECT * FROM objects WHERE id=? AND type='Note' AND deleted_at IS NULL LIMIT 1");
    $stmt->execute([$postId]);
    $obj = $stmt->fetch();
    if (!$obj) throw new ApiException('resource.not_found','PublicaÃ§Ã£o nÃ£o encontrada.',404);
    return $obj;
}

function viewer_or_null(): ?array {
    try {
        $row = Auth::requireUser();
        return ['username_norm'=>$row['username_norm'],'domain_norm'=>$row['domain_norm'],'id'=>$row['uid']];
    } catch (Throwable $e) { return null; }
}

function create_reply(string $postId): never {
    $row = Auth::requireUser();
    $parent = get_post_or_404($postId);
    $viewer = ['username_norm'=>$row['username_norm'],'domain_norm'=>$row['domain_norm']];
    if (!can_view_object($parent, $viewer)) throw new ApiException('auth.forbidden','Sem permissÃ£o para responder.',403);
    $b = body();
    $text = trim((string)($b['text'] ?? ($b['content']['text'] ?? '')));
    $visibility = (string)($b['visibility'] ?? $parent['visibility']);
    if ($text === '' || mb_strlen($text) > 5000) throw new ApiException('validation.invalid_field','Texto da resposta deve ter entre 1 e 5000 caracteres.',422);
    $allowedVis = ['public','unlisted','followers','direct'];
    if (!in_array($visibility, $allowedVis, true)) throw new ApiException('validation.invalid_field','Visibilidade invÃ¡lida.',422);
    // replies must not be more public than parent in a simple way: keep <= parent visibility rules by enforcing same or more restrictive
    $rank = ['public'=>0,'unlisted'=>1,'followers'=>2,'direct'=>3];
    if (($rank[$visibility] ?? 0) < ($rank[$parent['visibility']] ?? 0)) $visibility = $parent['visibility'];

    $pdo = db();
    $id = Ulid::generate();
    $now = \Sociverso\Core\now_utc();
    $actorHandle = '#'.$row['username_norm'].'#'.$row['domain_norm'];
    $content = ['text'=>$text,'in_reply_to'=>$parent['id'],'attachments'=>[]];
    $to = is_array($b['to'] ?? null) ? array_values($b['to']) : ($visibility === 'public' ? ['public'] : []);
    $cc = is_array($b['cc'] ?? null) ? array_values($b['cc']) : [];
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO objects(id,type,actor_id,actor_handle,created_at,updated_at,visibility,to_json,cc_json,content_json,local,deleted_at) VALUES(?,?,?,?,?,?,?, ?,?,?,1,NULL)')
            ->execute([$id,'Note',$row['uid'],$actorHandle,$now,null,$visibility,json_encode($to,JSON_UNESCAPED_UNICODE),json_encode($cc,JSON_UNESCAPED_UNICODE),json_encode($content,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
        $activityId = Ulid::generate();
        $activityObj = ['id'=>$id,'type'=>'Note','actor'=>$actorHandle,'created_at'=>$now,'visibility'=>$visibility,'to'=>$to,'cc'=>$cc,'content'=>$content];
        $activity = ['id'=>$activityId,'type'=>'Create','actor'=>$actorHandle,'published'=>$now,'to'=>$to,'cc'=>$cc,'object'=>$activityObj];
        $pdo->prepare('INSERT INTO activities(id,type,actor_id,actor_handle,published,to_json,cc_json,object_id,object_type,object_json,target,local,processed_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$activityId,'Create',$row['uid'],$actorHandle,$now,json_encode($to),json_encode($cc),$id,'Note',json_encode($activityObj,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$parent['id'],1,$now]);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    $obj = $pdo->query("SELECT * FROM objects WHERE id=".$pdo->quote($id))->fetch();
    $user = find_user_by_handle($actorHandle);
    try { index_post_terms($id, $text); } catch (Throwable $e) { }
    try { notify_post_owner($parent['id'], 'reply', $actorHandle); } catch (Throwable $e) { }
    try { notify_mentions_from_text($text, $actorHandle, $id); } catch (Throwable $e) { }
    // best-effort federation to parent actor if remote
    try { $parentActor = $parent['actor_handle']; $cfg=cfg(); $localDomain=strtolower((string)$cfg['instance_domain']); $pid=Identity::parse($parentActor); if($pid->domainNorm!==$localDomain){ deliver_activity_to_remote_target($activity,$parentActor); } } catch(Throwable $e) { /* best effort */ }
    Response::json(['post'=>note_to_api($obj,$user,$viewer)],201);
}

function list_replies(string $postId): never {
    $parent = get_post_or_404($postId);
    $viewer = viewer_or_null();
    if (!can_view_object($parent, $viewer)) throw new ApiException('resource.not_found','PublicaÃ§Ã£o nÃ£o encontrada.',404);
    $pdo = db();
    $limit = max(1, min(100, (int)($_GET['limit'] ?? 50)));
    $stmt = $pdo->prepare("SELECT * FROM objects WHERE type='Note' AND deleted_at IS NULL AND json_extract(content_json,'$.in_reply_to')=? ORDER BY created_at ASC LIMIT ?");
    $stmt->bindValue(1, $parent['id']);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->execute();
    $items = [];
    foreach ($stmt->fetchAll() as $obj) {
        if (!can_view_object($obj, $viewer)) continue;
        $actor = fetch_actor($obj['actor_handle']);
        $items[] = note_to_api($obj, $actor, $viewer);
    }
    Response::json(['items'=>$items, 'parent_id'=>$parent['id']]);
}

function get_thread(string $postId): never {
    $post = get_post_or_404($postId);
    $viewer = viewer_or_null();
    if (!can_view_object($post, $viewer)) throw new ApiException('resource.not_found','PublicaÃ§Ã£o nÃ£o encontrada.',404);
    $pdo = db();
    // ancestors
    $ancestors = [];
    $current = $post;
    $guard = 0;
    while ($guard++ < 20) {
        $content = json_decode($current['content_json'] ?? '{}', true) ?: [];
        $parentId = $content['in_reply_to'] ?? null;
        if (!$parentId || !Ulid::isValid((string)$parentId)) break;
        $stmt = $pdo->prepare("SELECT * FROM objects WHERE id=? AND type='Note' AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([$parentId]);
        $parent = $stmt->fetch();
        if (!$parent) break;
        if (!can_view_object($parent, $viewer)) break;
        array_unshift($ancestors, $parent);
        $current = $parent;
    }
    // replies (direct)
    $stmt = $pdo->prepare("SELECT * FROM objects WHERE type='Note' AND deleted_at IS NULL AND json_extract(content_json,'$.in_reply_to')=? ORDER BY created_at ASC LIMIT 100");
    $stmt->execute([$post['id']]);
    $replies = [];
    foreach ($stmt->fetchAll() as $obj) {
        if (!can_view_object($obj, $viewer)) continue;
        $actor = fetch_actor($obj['actor_handle']);
        $replies[] = note_to_api($obj, $actor, $viewer);
    }
    $map = function($obj) use ($viewer) { $actor = fetch_actor($obj['actor_handle']); return note_to_api($obj,$actor,$viewer); };
    Response::json([
        'ancestors' => array_map($map, $ancestors),
        'post' => $map($post),
        'replies' => $replies,
    ]);
}

function like_post(string $postId): never {
    $row = Auth::requireUser();
    $post = get_post_or_404($postId);
    $viewer = ['username_norm'=>$row['username_norm'],'domain_norm'=>$row['domain_norm']];
    if (!can_view_object($post, $viewer)) throw new ApiException('auth.forbidden','Sem permissÃ£o.',403);
    $actorHandle = '#'.$row['username_norm'].'#'.$row['domain_norm'];
    $pdo = db();
    $existing = $pdo->prepare('SELECT * FROM likes WHERE actor_handle=? AND object_id=? LIMIT 1');
    $existing->execute([$actorHandle, $post['id']]);
    if ($existing->fetch()) {
        $obj = get_post_or_404($postId);
        Response::json(['ok'=>true,'post'=>note_to_api($obj, fetch_actor($obj['actor_handle']), $viewer)]);
    }
    $now = \Sociverso\Core\now_utc();
    $likeId = Ulid::generate();
    $activityId = Ulid::generate();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO likes(id,actor_handle,object_id,activity_id,created_at) VALUES(?,?,?,?,?)')
            ->execute([$likeId,$actorHandle,$post['id'],$activityId,$now]);
        $activity = ['id'=>$activityId,'type'=>'Like','actor'=>$actorHandle,'published'=>$now,'to'=>[$post['actor_handle']],'object'=>$post['id']];
        $pdo->prepare('INSERT INTO activities(id,type,actor_id,actor_handle,published,to_json,cc_json,object_id,object_type,object_json,target,local,processed_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$activityId,'Like',$row['uid'],$actorHandle,$now,json_encode([$post['actor_handle']]),'[]',$post['id'],'Note',json_encode($post['id']),$post['actor_handle'],1,$now]);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    try { $cfg=cfg(); $localDomain=strtolower((string)$cfg['instance_domain']); $pid=Identity::parse($post['actor_handle']); if($pid->domainNorm!==$localDomain){ deliver_activity_to_remote_target($activity,$post['actor_handle']); } } catch(Throwable $e) {}
    try { notify_post_owner($post['id'], 'like', $actorHandle); } catch(Throwable $e) {}
    $obj = get_post_or_404($postId);
    Response::json(['ok'=>true,'post'=>note_to_api($obj, fetch_actor($obj['actor_handle']), $viewer)]);
}

function unlike_post(string $postId): never {
    $row = Auth::requireUser();
    $post = get_post_or_404($postId);
    $actorHandle = '#'.$row['username_norm'].'#'.$row['domain_norm'];
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM likes WHERE actor_handle=? AND object_id=? LIMIT 1');
    $stmt->execute([$actorHandle,$post['id']]);
    $like = $stmt->fetch();
    if ($like) {
        $now = \Sociverso\Core\now_utc();
        $pdo->prepare('DELETE FROM likes WHERE id=?')->execute([$like['id']]);
        $undoId = Ulid::generate();
        $undo = ['id'=>$undoId,'type'=>'Undo','actor'=>$actorHandle,'published'=>$now,'object'=>['id'=>$like['activity_id'],'type'=>'Like','actor'=>$actorHandle,'object'=>$post['id']]];
        $pdo->prepare('INSERT INTO activities(id,type,actor_id,actor_handle,published,to_json,cc_json,object_id,object_type,object_json,target,local,processed_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$undoId,'Undo',$row['uid'],$actorHandle,$now,json_encode([$post['actor_handle']]),'[]',$post['id'],'Note',json_encode($undo['object'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$post['actor_handle'],1,$now]);
        try { $cfg=cfg(); $localDomain=strtolower((string)$cfg['instance_domain']); $pid=Identity::parse($post['actor_handle']); if($pid->domainNorm!==$localDomain){ deliver_activity_to_remote_target($undo,$post['actor_handle']); } } catch(Throwable $e) {}
    }
    $viewer = ['username_norm'=>$row['username_norm'],'domain_norm'=>$row['domain_norm']];
    $obj = get_post_or_404($postId);
    Response::json(['ok'=>true,'post'=>note_to_api($obj, fetch_actor($obj['actor_handle']), $viewer)]);
}

function repost_post(string $postId): never {
    $row = Auth::requireUser();
    $post = get_post_or_404($postId);
    $viewer = ['username_norm'=>$row['username_norm'],'domain_norm'=>$row['domain_norm']];
    if (!can_view_object($post, $viewer)) throw new ApiException('auth.forbidden','Sem permissÃ£o.',403);
    $actorHandle = '#'.$row['username_norm'].'#'.$row['domain_norm'];
    $pdo = db();
    $existing = $pdo->prepare('SELECT * FROM reposts WHERE actor_handle=? AND object_id=? LIMIT 1');
    $existing->execute([$actorHandle, $post['id']]);
    if ($existing->fetch()) {
        $obj = get_post_or_404($postId);
        Response::json(['ok'=>true,'post'=>note_to_api($obj, fetch_actor($obj['actor_handle']), $viewer)]);
    }
    $now = \Sociverso\Core\now_utc();
    $rid = Ulid::generate();
    $activityId = Ulid::generate();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO reposts(id,actor_handle,object_id,activity_id,created_at) VALUES(?,?,?,?,?)')
            ->execute([$rid,$actorHandle,$post['id'],$activityId,$now]);
        $activity = ['id'=>$activityId,'type'=>'Announce','actor'=>$actorHandle,'published'=>$now,'to'=>['public',$post['actor_handle']],'cc'=>[],'object'=>$post['id']];
        $pdo->prepare('INSERT INTO activities(id,type,actor_id,actor_handle,published,to_json,cc_json,object_id,object_type,object_json,target,local,processed_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$activityId,'Announce',$row['uid'],$actorHandle,$now,json_encode($activity['to']),'[]',$post['id'],'Note',json_encode($post['id']),$post['actor_handle'],1,$now]);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    try { $cfg=cfg(); $localDomain=strtolower((string)$cfg['instance_domain']); $pid=Identity::parse($post['actor_handle']); if($pid->domainNorm!==$localDomain){ deliver_activity_to_remote_target($activity,$post['actor_handle']); } } catch(Throwable $e) {}
    try { notify_post_owner($post['id'], 'repost', $actorHandle); } catch(Throwable $e) {}
    $obj = get_post_or_404($postId);
    Response::json(['ok'=>true,'post'=>note_to_api($obj, fetch_actor($obj['actor_handle']), $viewer)]);
}

function unrepost_post(string $postId): never {
    $row = Auth::requireUser();
    $post = get_post_or_404($postId);
    $actorHandle = '#'.$row['username_norm'].'#'.$row['domain_norm'];
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM reposts WHERE actor_handle=? AND object_id=? LIMIT 1');
    $stmt->execute([$actorHandle,$post['id']]);
    $rp = $stmt->fetch();
    if ($rp) {
        $now = \Sociverso\Core\now_utc();
        $pdo->prepare('DELETE FROM reposts WHERE id=?')->execute([$rp['id']]);
        $undoId = Ulid::generate();
        $undo = ['id'=>$undoId,'type'=>'Undo','actor'=>$actorHandle,'published'=>$now,'object'=>['id'=>$rp['activity_id'],'type'=>'Announce','actor'=>$actorHandle,'object'=>$post['id']]];
        $pdo->prepare('INSERT INTO activities(id,type,actor_id,actor_handle,published,to_json,cc_json,object_id,object_type,object_json,target,local,processed_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$undoId,'Undo',$row['uid'],$actorHandle,$now,json_encode(['public',$post['actor_handle']]),'[]',$post['id'],'Note',json_encode($undo['object'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$post['actor_handle'],1,$now]);
        try { $cfg=cfg(); $localDomain=strtolower((string)$cfg['instance_domain']); $pid=Identity::parse($post['actor_handle']); if($pid->domainNorm!==$localDomain){ deliver_activity_to_remote_target($undo,$post['actor_handle']); } } catch(Throwable $e) {}
    }
    $viewer = ['username_norm'=>$row['username_norm'],'domain_norm'=>$row['domain_norm']];
    $obj = get_post_or_404($postId);
    Response::json(['ok'=>true,'post'=>note_to_api($obj, fetch_actor($obj['actor_handle']), $viewer)]);
}

