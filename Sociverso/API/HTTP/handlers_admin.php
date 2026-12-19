<?php
declare(strict_types=1);

use Sociverso\Core\Auth\Auth;
use Sociverso\Core\Http\ApiException;
use Sociverso\Core\Http\Response;
use Sociverso\Core\Identity\Identity;
use Sociverso\Core\Ids\Ulid;
use Sociverso\Core\Storage\Database;

function instance_config_row(): array {
    $pdo = db();
    $row = $pdo->query("SELECT * FROM instance_config WHERE id=1")->fetch();
    if (!$row) {
        $pdo->exec("INSERT OR IGNORE INTO instance_config(id, configured) VALUES(1,0)");
        $row = $pdo->query("SELECT * FROM instance_config WHERE id=1")->fetch();
    }
    return $row ?: ['id'=>1,'configured'=>0];
}

function instance_is_configured(): bool {
    $row = instance_config_row();
    return (int)($row['configured'] ?? 0) === 1;
}

function require_unconfigured(): void {
    if (instance_is_configured()) {
        throw new ApiException('setup.locked', 'Setup indisponível: instância já configurada.', 410);
    }
}

function audit_log(string $action, ?array $actor, ?string $targetType=null, ?string $targetId=null, ?string $targetHandle=null, array $details=[], bool $ok=true): void {
    try {
        $pdo = db();
        $id = Ulid::generate();
        $now = \Sociverso\Core\now_utc();
        $actorId = $actor['uid'] ?? $actor['id'] ?? null;
        $actorHandle = null;
        if ($actor) {
            $actorHandle = isset($actor['username_norm']) ? ('#'.$actor['username_norm'].'#'.$actor['domain_norm']) : ($actor['handle'] ?? null);
        }
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $stmt = $pdo->prepare('INSERT INTO admin_audit_log(id,actor_user_id,actor_handle,action,target_type,target_id,target_handle,details_json,ip,ok,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([$id,$actorId,$actorHandle,$action,$targetType,$targetId,$targetHandle,json_encode($details, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$ip,$ok?1:0,$now]);
    } catch (Throwable $e) {
        error_log('[sociverso] audit_log failed: '.$e->getMessage());
    }
}

function user_roles(string $userId): array {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT role FROM user_roles WHERE user_id=? ORDER BY role');
    $stmt->execute([$userId]);
    return array_values(array_map(fn($r)=>$r['role'], $stmt->fetchAll()));
}

function user_has_role(string $userId, array $roles): bool {
    $mine = user_roles($userId);
    foreach ($roles as $r) { if (in_array($r, $mine, true)) return true; }
    return false;
}

function require_admin(array $roles=['owner','admin','moderator']): array {
    $row = Auth::requireUser();
    $uid = $row['uid'] ?? $row['id'];
    if (($row['status'] ?? 'active') !== 'active') {
        throw new ApiException('auth.forbidden', 'Conta suspensa.', 403);
    }
    if (!user_has_role($uid, $roles)) {
        audit_log('admin.denied', $row, 'user', $uid, null, ['required'=>$roles, 'path'=>($_SERVER['REQUEST_URI'] ?? '')], false);
        throw new ApiException('auth.forbidden', 'Permissão administrativa insuficiente.', 403);
    }
    return $row;
}

function instance_status(): never {
    $cfg = cfg();
    $row = instance_config_row();
    $configured = (int)($row['configured'] ?? 0) === 1;
    $out = [
        'configured' => $configured,
        'setup_available' => !$configured,
        'instance' => [
            'name' => $row['instance_name'] ?: ($cfg['instance_name'] ?? 'Sociverso'),
            'domain' => $row['instance_domain'] ?: ($cfg['instance_domain'] ?? ''),
            'base_url' => $row['base_url'] ?: ($cfg['base_url'] ?? ''),
            'description' => $row['instance_description'] ?? '',
            'default_language' => $row['default_language'] ?: 'pt-BR',
            'timezone' => $row['timezone'] ?: 'UTC',
            'version' => '0.1.0-draft',
        ],
        'registration_enabled' => (int)($row['public_registration'] ?? ($cfg['allow_registration'] ? 1 : 0)) === 1,
        'federation_enabled' => (int)($row['federation_enabled'] ?? 1) === 1,
    ];
    Response::json($out);
}


function effective_setting(string $key, $default=null) {
    $row = instance_config_row();
    if (array_key_exists($key, $row) && $row[$key] !== null && $row[$key] !== '') return $row[$key];
    $cfg = cfg();
    return $cfg[$key] ?? $default;
}

function setup_validate(): never {
    require_unconfigured();
    $b = body();
    $errors = validate_setup_payload($b, false);
    Response::json(['ok'=>count($errors)===0, 'errors'=>$errors]);
}

function validate_setup_payload(array $b, bool $requireAll=true): array {
    $errors = [];
    $inst = is_array($b['instance'] ?? null) ? $b['instance'] : [];
    $admin = is_array($b['admin'] ?? null) ? $b['admin'] : [];
    $settings = is_array($b['settings'] ?? null) ? $b['settings'] : [];

    $name = trim((string)($inst['name'] ?? ''));
    $domain = strtolower(trim((string)($inst['domain'] ?? '')));
    $baseUrl = trim((string)($inst['base_url'] ?? ''));
    $lang = trim((string)($inst['default_language'] ?? 'pt-BR'));
    $tz = trim((string)($inst['timezone'] ?? 'UTC'));

    if ($name === '' || mb_strlen($name) > 80) $errors[] = ['field'=>'instance.name','message'=>'Nome da inst?ncia ? obrigat?rio (m?x. 80).'];
    if ($domain === '' || mb_strlen($domain) > 255 || !preg_match('/^[a-z0-9.-]+(?::[0-9]{2,5})?$/', $domain)) $errors[] = ['field'=>'instance.domain','message'=>'Dom?nio inv?lido.'];
    if ($baseUrl === '' || !filter_var($baseUrl, FILTER_VALIDATE_URL)) $errors[] = ['field'=>'instance.base_url','message'=>'URL base inv?lida.'];
    else {
        $parts = parse_url($baseUrl);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http','https'], true)) $errors[] = ['field'=>'instance.base_url','message'=>'URL base deve usar http ou https.'];
    }
    if ($lang === '' || mb_strlen($lang) > 16) $errors[] = ['field'=>'instance.default_language','message'=>'Idioma inv?lido.'];
    if ($tz === '' || mb_strlen($tz) > 64) $errors[] = ['field'=>'instance.timezone','message'=>'Fuso hor?rio inv?lido.'];

    $username = trim((string)($admin['username'] ?? ''));
    $password = (string)($admin['password'] ?? '');
    $confirm = (string)($admin['password_confirm'] ?? '');
    $display = trim((string)($admin['display_name'] ?? $username));
    if ($username === '' || !preg_match('/^[A-Za-z0-9._-]{3,32}$/', $username)) $errors[] = ['field'=>'admin.username','message'=>'Usu?rio inv?lido (3-32, letras/n?meros/._-).'];
    if (mb_strlen($display) < 1 || mb_strlen($display) > 64) $errors[] = ['field'=>'admin.display_name','message'=>'Nome de exibi??o inv?lido.'];
    if (strlen($password) < 8) $errors[] = ['field'=>'admin.password','message'=>'Senha deve ter pelo menos 8 caracteres.'];
    if ($password !== $confirm) $errors[] = ['field'=>'admin.password_confirm','message'=>'Confirma??o de senha n?o confere.'];

    // settings (booleans)
    foreach (['public_registration','federation_enabled','public_instance','show_public_stats'] as $k) {
        if (array_key_exists($k, $settings) && !is_bool($settings[$k]) && !in_array($settings[$k],[0,1,'0','1'],true)) $errors[]=['field'=>"settings.$k",'message'=>'Valor inv?lido.'];
    }
    if (isset($settings['max_post_chars'])) {
        $m = (int)$settings['max_post_chars'];
        if ($m < 100 || $m > 50000) $errors[]=['field'=>'settings.max_post_chars','message'=>'Limite de caracteres inv?lido.'];
    }
    return $errors;
}

function setup_complete(): never {
    $b = body();
    $errors = validate_setup_payload($b, true);
    if ($errors) throw new ApiException('validation.invalid_input','Dados de setup inv?lidos.',422,$errors);

    $inst = $b['instance'];
    $admin = $b['admin'];
    $settings = is_array($b['settings'] ?? null) ? $b['settings'] : [];

    $name = trim((string)$inst['name']);
    $description = trim((string)($inst['description'] ?? ''));
    $domain = strtolower(trim((string)$inst['domain']));
    $baseUrl = rtrim(trim((string)$inst['base_url']), '/');
    $lang = trim((string)($inst['default_language'] ?? 'pt-BR'));
    $tz = trim((string)($inst['timezone'] ?? 'UTC'));

    $username = trim((string)$admin['username']);
    $password = (string)$admin['password'];
    $display = trim((string)($admin['display_name'] ?? $username));

    $publicRegistration = array_key_exists('public_registration',$settings) ? (int)!!$settings['public_registration'] : 1;
    $federationEnabled = array_key_exists('federation_enabled',$settings) ? (int)!!$settings['federation_enabled'] : 1;
    $publicInstance = array_key_exists('public_instance',$settings) ? (int)!!$settings['public_instance'] : 1;
    $showPublicStats = array_key_exists('show_public_stats',$settings) ? (int)!!$settings['show_public_stats'] : 1;
    $maxPostChars = isset($settings['max_post_chars']) ? max(100,min(50000,(int)$settings['max_post_chars'])) : 5000;

    $pdo = db();
    try {
        $pdo->exec('BEGIN IMMEDIATE');
    } catch (Throwable $e) {
        throw new ApiException('setup.locked', 'Setup em andamento ou inst?ncia j? configurada.', 409);
    }
    try {
        // lock setup row
        $stmt = $pdo->prepare("SELECT configured FROM instance_config WHERE id=1");
        $stmt->execute();
        $row = $stmt->fetch();
        if (!$row) {
            $pdo->exec("INSERT OR IGNORE INTO instance_config(id, configured) VALUES(1,0)");
            $stmt = $pdo->prepare("SELECT configured FROM instance_config WHERE id=1");
            $stmt->execute();
            $row = $stmt->fetch();
        }
        if ((int)($row['configured'] ?? 0) === 1) {
            $pdo->rollBack();
            throw new ApiException('setup.locked', 'Setup indispon?vel: inst?ncia j? configurada.', 410);
        }

        // ensure no double init
        $ownerExists = $pdo->query("SELECT 1 FROM user_roles WHERE role='owner' LIMIT 1")->fetch();
        if ($ownerExists) {
            $pdo->rollBack();
            throw new ApiException('setup.locked', 'Setup indispon?vel: administrador principal j? existe.', 409);
        }

        // create admin user (local domain = configured domain)
        Identity::assertUsername($username);
        $normUser = strtolower($username);
        $normDomain = strtolower($domain);
        $exists = $pdo->prepare('SELECT 1 FROM users WHERE username_norm=? AND domain_norm=?');
        $exists->execute([$normUser,$normDomain]);
        if ($exists->fetch()) {
            $pdo->rollBack();
            throw new ApiException('conflict.username_taken','Usu?rio j? existe.',409,[['field'=>'admin.username','code'=>'conflict','message'=>'Usu?rio j? existe.']]);
        }
        $userId = Ulid::generate();
        $now = \Sociverso\Core\now_utc();
        $hash = password_hash($password, PASSWORD_ARGON2ID);
        $ins = $pdo->prepare('INSERT INTO users(id,username,username_norm,domain,domain_norm,display_name,summary,avatar_url,password_hash,created_at,updated_at,status) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
        $ins->execute([$userId,$username,$normUser,$domain,$normDomain,$display,'',null,$hash,$now,$now,'active']);
        $pdo->prepare("INSERT INTO user_roles(user_id,role,granted_by,granted_at) VALUES(?,?,?,?)")->execute([$userId,'owner',$userId,$now]);

        // store config and lock setup
        $upd = $pdo->prepare("UPDATE instance_config SET configured=1, configured_at=?, configured_by_user_id=?, instance_name=?, instance_description=?, instance_domain=?, base_url=?, default_language=?, timezone=?, public_registration=?, federation_enabled=?, public_instance=?, show_public_stats=?, max_post_chars=?, setup_locked_at=?, updated_at=? WHERE id=1 AND configured=0");
        $upd->execute([$now,$userId,$name,$description,$domain,$baseUrl,$lang,$tz,$publicRegistration,$federationEnabled,$publicInstance,$showPublicStats,$maxPostChars,$now,$now]);
        if ($upd->rowCount() < 1) {
            $pdo->rollBack();
            throw new ApiException('setup.locked', 'Setup j? foi conclu?do por outra solicita??o.', 409);
        }

        // session for admin
        $session = Auth::issueSession($userId, 'setup', '0.1.0');

        $pdo->prepare("INSERT INTO admin_audit_log(id,actor_user_id,actor_handle,action,target_type,target_id,target_handle,details_json,ip,ok,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([Ulid::generate(),$userId,'#'.$normUser.'#'.$normDomain,'setup.complete','instance','1',null,json_encode(['domain'=>$domain,'base_url'=>$baseUrl],JSON_UNESCAPED_UNICODE),$_SERVER['REMOTE_ADDR'] ?? null,1,$now]);

        $pdo->commit();
    } catch (ApiException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } catch (ApiException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $msg = $e->getMessage();
        if (stripos($msg,'locked') !== false || stripos($msg,'busy') !== false) {
            throw new ApiException('setup.locked', 'Setup em andamento ou inst?ncia j? configurada.', 409);
        }
        throw $e;
    }

    $user = find_user_by_handle('#'.$normUser.'#'.$normDomain);
    Response::json([
        'ok'=>true,
        'configured'=>true,
        'actor'=>user_public($user),
        'session'=>$session,
        'redirect'=>'/admin'
    ], 201);
}


function serve_setup_page(): never {
    // /setup must be unavailable after configuration (backend-enforced)
    if (instance_is_configured()) {
        sociverso_ascii(404);
    }
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $html = <<<'HTML'
<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Setup ? Sociverso</title>
<style>
:root{color-scheme:light;--bg:#fff;--fg:#1a1f19;--muted:#4f5a4d;--line:#b9c5b6;--green:#7fbe69;--soft:#f3f7f2}
*{box-sizing:border-box}body{margin:0;font-family:Inter,system-ui,sans-serif;background:var(--bg);color:var(--fg);line-height:1.45}
.wrap{max-width:860px;margin:0 auto;padding:24px}.card{border:1px solid var(--line);border-radius:14px;padding:20px;margin:14px 0;background:#fff}
h1,h2{font-family:MuseoModerno,Inter,sans-serif;margin:0 0 8px}h1{font-size:32px;font-weight:400}h2{font-size:20px;font-weight:500}
.muted{color:var(--muted)}label{display:block;margin:10px 0}label span{display:block;font-size:13px;color:var(--muted);margin-bottom:4px}
input,textarea,select{width:100%;padding:10px 12px;border:1px solid var(--line);border-radius:10px;font:inherit;background:#fff}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}.row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
button{font:inherit;padding:10px 16px;border-radius:10px;border:1px solid var(--line);background:var(--soft);cursor:pointer}
button.primary{background:var(--green);color:#10210d;border-color:#6aa85a;font-weight:600}
.step{display:none}.step.active{display:block}.badge{display:inline-block;padding:4px 10px;border:1px solid var(--line);border-radius:999px;font-size:12px;color:var(--muted)}
.err{color:#8a2f2f;font-size:13px;margin-top:8px;white-space:pre-wrap}.ok{color:#2f6a2f;font-size:13px;margin-top:8px}
pre{background:var(--soft);padding:12px;border-radius:10px;overflow:auto}
@media(max-width:700px){.grid{grid-template-columns:1fr}}
</style>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=MuseoModerno:wght@400;500&display=swap" rel="stylesheet">
</head><body><div class="wrap">
  <div style="display:flex;justify-content:space-between;gap:12px;align-items:center;flex-wrap:wrap">
    <div><div class="badge">Sociverso</div><h1>Configura??o inicial</h1><p class="muted">Inicialize esta inst?ncia. Ap?s concluir, o setup ser? desativado.</p></div>
    <div class="badge" id="stepBadge">Etapa 1/5</div>
  </div>

  <div class="card step active" data-step="1">
    <h2>1. Informa??es da inst?ncia</h2>
    <div class="grid">
      <label><span>Nome da inst?ncia</span><input id="i_name" value="Sociverso"></label>
      <label><span>Dom?nio principal</span><input id="i_domain" placeholder="localhost:8000"></label>
      <label><span>URL p?blica/base</span><input id="i_base" placeholder="http://localhost:8000"></label>
      <label><span>Idioma padr?o</span><input id="i_lang" value="pt-BR"></label>
      <label><span>Fuso hor?rio</span><input id="i_tz" value="UTC"></label>
      <label><span>Vers?o</span><input id="i_ver" value="0.1.0-draft" disabled></label>
    </div>
    <label><span>Descri??o</span><textarea id="i_desc" rows="3" placeholder="Descri??o da inst?ncia"></textarea></label>
  </div>

  <div class="card step" data-step="2">
    <h2>2. Administrador inicial</h2>
    <div class="grid">
      <label><span>Nome de usu?rio</span><input id="a_user" placeholder="admin"></label>
      <label><span>Nome de exibi??o</span><input id="a_name" placeholder="Administrador"></label>
      <label><span>Senha</span><input id="a_pass" type="password"></label>
      <label><span>Confirmar senha</span><input id="a_pass2" type="password"></label>
    </div>
    <p class="muted">Esta conta ser? o administrador principal (owner).</p>
  </div>

  <div class="card step" data-step="3">
    <h2>3. Configura??es da inst?ncia</h2>
    <label><input type="checkbox" id="s_reg" checked style="width:auto"> Registro p?blico de contas</label>
    <label><input type="checkbox" id="s_fed" checked style="width:auto"> Federa??o habilitada</label>
    <label><input type="checkbox" id="s_pub" checked style="width:auto"> Inst?ncia p?blica</label>
    <label><input type="checkbox" id="s_stats" checked style="width:auto"> Exibir informa??es p?blicas da inst?ncia</label>
    <label><span>Limite de caracteres por publica??o</span><input id="s_max" type="number" min="100" max="50000" value="5000"></label>
  </div>

  <div class="card step" data-step="4">
    <h2>4. Revis?o</h2>
    <pre id="review"></pre>
  </div>

  <div class="card step" data-step="5">
    <h2>5. Finaliza??o</h2>
    <p class="muted">Ao confirmar, a inst?ncia ser? configurada e o setup ser? bloqueado.</p>
    <div id="done" class="ok"></div>
  </div>

  <div class="card">
    <div class="row">
      <button id="prev">Voltar</button>
      <button id="next" class="primary">Continuar</button>
    </div>
    <div id="msg" class="err"></div>
  </div>
</div>
<script>
(function(){
  let step=1;
  const $=id=>document.getElementById(id);
  function show(){ document.querySelectorAll('.step').forEach(el=>el.classList.toggle('active', Number(el.dataset.step)===step)); $('stepBadge').textContent='Etapa '+step+'/5'; $('prev').disabled=step===1; $('next').textContent=step===5?'Concluir setup':'Continuar'; if(step===4) $('review').textContent=JSON.stringify(payload(),null,2); $('msg').textContent=''; }
  function payload(){ return {
    instance:{name:$('i_name').value.trim(), description:$('i_desc').value.trim(), domain:$('i_domain').value.trim(), base_url:$('i_base').value.trim(), default_language:$('i_lang').value.trim(), timezone:$('i_tz').value.trim(), version:'0.1.0-draft'},
    admin:{username:$('a_user').value.trim(), display_name:$('a_name').value.trim(), password:$('a_pass').value, password_confirm:$('a_pass2').value},
    settings:{public_registration:$('s_reg').checked, federation_enabled:$('s_fed').checked, public_instance:$('s_pub').checked, show_public_stats:$('s_stats').checked, max_post_chars:Number($('s_max').value||5000)}
  }; }
  async function validate(){
    const r=await fetch('/api/v1/setup/validate',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(payload())});
    const d=await r.json().catch(()=>({}));
    if(!r.ok) throw new Error((d.error&&d.error.message)||'Erro de valida??o');
    if(d.errors && d.errors.length){ throw new Error(d.errors.map(e=>e.field+': '+e.message).join('\n')); }
    return true;
  }
  async function complete(){
    const r=await fetch('/api/v1/setup/complete',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(payload())});
    const d=await r.json().catch(()=>({}));
    if(!r.ok) throw new Error((d.error&&d.error.message)|| (d.errors?d.errors.map(e=>e.field+': '+e.message).join('\n'):'Erro ao concluir setup'));
    $('done').textContent='Inst?ncia configurada com sucesso. Conta owner: '+(d.actor&&d.actor.handle||'')+'. O setup foi bloqueado.';
    $('next').disabled=true; $('prev').disabled=true;
  }
  $('prev').onclick=()=>{ if(step>1){step--; show();} };
  $('next').onclick=async()=>{ try{
    if(step<4){ await validate(); step++; show(); return; }
    if(step===4){ step++; show(); return; }
    if(step===5){ await complete(); }
  }catch(e){ $('msg').textContent=e.message||String(e); } };
  // prefill domain/base
  const loc = location.origin; $('i_base').value=loc; $('i_domain').value=location.host;
  show();
})();
</script></body></html>
HTML;
    echo $html;
    exit;
}


function admin_dashboard(): never {
    $admin = require_admin(['owner','admin','moderator']);
    $pdo = db();
    $users = (int)($pdo->query("SELECT COUNT(*) c FROM users")->fetch()['c'] ?? 0);
    $active = (int)($pdo->query("SELECT COUNT(*) c FROM users WHERE status='active'")->fetch()['c'] ?? 0);
    $posts = (int)($pdo->query("SELECT COUNT(*) c FROM objects WHERE type='Note' AND deleted_at IS NULL")->fetch()['c'] ?? 0);
    $federated = (int)($pdo->query("SELECT COUNT(*) c FROM remote_actors")->fetch()['c'] ?? 0);
    $pendingReports = (int)($pdo->query("SELECT COUNT(*) c FROM moderation_reports WHERE status='pending'")->fetch()['c'] ?? 0);
    $cfg = instance_config_row();
    Response::json(['ok'=>true,'dashboard'=>[
        'users_total'=>$users,
        'users_active'=>$active,
        'posts_total'=>$posts,
        'federated_instances_known'=>$federated,
        'reports_pending'=>$pendingReports,
        'federation_enabled'=>(int)($cfg['federation_enabled'] ?? 1)===1,
        'db_ok'=>true,
        'version'=>'0.1.0-draft',
        'configured'=>(int)($cfg['configured'] ?? 0)===1,
        'instance_name'=>$cfg['instance_name'] ?? '',
    ]]);
}

function admin_list_users(): never {
    $admin = require_admin(['owner','admin']);
    $pdo = db();
    $q = trim((string)($_GET['q'] ?? ''));
    $limit = max(1,min(100,(int)($_GET['limit'] ?? 50)));
    if ($q !== '') {
        $like = '%'.strtolower($q).'%';
        $stmt = $pdo->prepare("SELECT id,username,username_norm,domain,domain_norm,display_name,summary,status,created_at,updated_at FROM users WHERE lower(username_norm) LIKE ? OR lower(display_name) LIKE ? ORDER BY created_at DESC LIMIT ?");
        $stmt->bindValue(1,$like); $stmt->bindValue(2,$like); $stmt->bindValue(3,$limit,PDO::PARAM_INT); $stmt->execute();
        $rows = $stmt->fetchAll();
    } else {
        $stmt = $pdo->prepare("SELECT id,username,username_norm,domain,domain_norm,display_name,summary,status,created_at,updated_at FROM users ORDER BY created_at DESC LIMIT ?");
        $stmt->bindValue(1,$limit,PDO::PARAM_INT); $stmt->execute(); $rows=$stmt->fetchAll();
    }
    $items = [];
    foreach ($rows as $u) {
        $roles = user_roles($u['id']);
        $items[] = [
            'id'=>$u['id'],
            'handle'=>'#'.$u['username_norm'].'#'.$u['domain_norm'],
            'display_name'=>$u['display_name'],
            'status'=>$u['status'] ?? 'active',
            'roles'=>$roles,
            'created_at'=>$u['created_at'],
        ];
    }
    Response::json(['items'=>$items]);
}

function admin_get_user(string $id): never {
    $admin = require_admin(['owner','admin']);
    $pdo = db();
    $stmt = $pdo->prepare("SELECT id,username,username_norm,domain,domain_norm,display_name,summary,status,suspended_at,suspension_reason,created_at,updated_at FROM users WHERE id=? LIMIT 1");
    $stmt->execute([$id]);
    $u = $stmt->fetch();
    if (!$u) throw new ApiException('resource.not_found','Usu?rio n?o encontrado.',404);
    $roles = user_roles($u['id']);
    $reports = $pdo->prepare("SELECT * FROM moderation_actions WHERE target_id=? OR target_handle=? ORDER BY created_at DESC LIMIT 50");
    $handle = '#'.$u['username_norm'].'#'.$u['domain_norm'];
    $reports->execute([$u['id'],$handle]);
    Response::json(['user'=>[
        'id'=>$u['id'],'handle'=>$handle,'display_name'=>$u['display_name'],'summary'=>$u['summary'],'status'=>$u['status'] ?? 'active',
        'suspended_at'=>$u['suspended_at'] ?? null,'suspension_reason'=>$u['suspension_reason'] ?? null,
        'roles'=>$roles,'created_at'=>$u['created_at'],'updated_at'=>$u['updated_at']
    ], 'moderation_history'=>$reports->fetchAll()]);
}

function admin_suspend_user(string $id): never {
    $admin = require_admin(['owner','admin']);
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id=? LIMIT 1'); $stmt->execute([$id]); $u=$stmt->fetch();
    if (!$u) throw new ApiException('resource.not_found','Usu?rio n?o encontrado.',404);
    if (user_has_role($id,['owner'])) throw new ApiException('auth.forbidden','N?o ? poss?vel suspender o administrador principal.',403);
    $reason = trim((string)(body()['reason'] ?? ''));
    $now = \Sociverso\Core\now_utc();
    $pdo->prepare("UPDATE users SET status='suspended', suspended_at=?, suspension_reason=?, updated_at=? WHERE id=?")->execute([$now,$reason,$now,$id]);
    $pdo->prepare("UPDATE sessions SET revoked_at=? WHERE user_id=? AND revoked_at IS NULL")->execute([$now,$id]);
    audit_log('user.suspend',$admin,'user',$id,'#'.$u['username_norm'].'#'.$u['domain_norm'],['reason'=>$reason],true);
    $pdo->prepare("INSERT INTO moderation_actions(id,report_id,actor_user_id,action_type,target_type,target_id,target_handle,reason,created_at) VALUES(?,?,?,?,?,?,?,?,?)")
        ->execute([Ulid::generate(),null,$admin['uid'] ?? $admin['id'],'suspend','user',$id,'#'.$u['username_norm'].'#'.$u['domain_norm'],$reason,$now]);
    Response::json(['ok'=>true]);
}

function admin_reactivate_user(string $id): never {
    $admin = require_admin(['owner','admin']);
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id=? LIMIT 1'); $stmt->execute([$id]); $u=$stmt->fetch();
    if (!$u) throw new ApiException('resource.not_found','Usu?rio n?o encontrado.',404);
    $now = \Sociverso\Core\now_utc();
    $pdo->prepare("UPDATE users SET status='active', suspended_at=NULL, suspension_reason=NULL, updated_at=? WHERE id=?")->execute([$now,$id]);
    audit_log('user.reactivate',$admin,'user',$id,'#'.$u['username_norm'].'#'.$u['domain_norm'],[],true);
    $pdo->prepare("INSERT INTO moderation_actions(id,report_id,actor_user_id,action_type,target_type,target_id,target_handle,reason,created_at) VALUES(?,?,?,?,?,?,?,?,?)")
        ->execute([Ulid::generate(),null,$admin['uid'] ?? $admin['id'],'reactivate','user',$id,'#'.$u['username_norm'].'#'.$u['domain_norm'],null,$now]);
    Response::json(['ok'=>true]);
}

function admin_set_user_role(string $id): never {
    $admin = require_admin(['owner']);
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id=? LIMIT 1'); $stmt->execute([$id]); $u=$stmt->fetch();
    if (!$u) throw new ApiException('resource.not_found','Usu?rio n?o encontrado.',404);
    $role = (string)(body()['role'] ?? '');
    $action = (string)(body()['action'] ?? 'grant'); // grant|revoke
    if (!in_array($role,['admin','moderator'],true)) throw new ApiException('validation.invalid_field','Role inv?lida.',422);
    if ($id === ($admin['uid'] ?? $admin['id'])) throw new ApiException('auth.forbidden','N?o ? poss?vel alterar as pr?prias permiss?es.',403);
    if (user_has_role($id,['owner'])) throw new ApiException('auth.forbidden','N?o ? poss?vel alterar o administrador principal.',403);
    $now = \Sociverso\Core\now_utc();
    if ($action === 'revoke') {
        $pdo->prepare('DELETE FROM user_roles WHERE user_id=? AND role=?')->execute([$id,$role]);
        audit_log('user.role_revoke',$admin,'user',$id,'#'.$u['username_norm'].'#'.$u['domain_norm'],['role'=>$role],true);
    } else {
        $pdo->prepare('INSERT OR IGNORE INTO user_roles(user_id,role,granted_by,granted_at) VALUES(?,?,?,?)')->execute([$id,$role,$admin['uid'] ?? $admin['id'],$now]);
        audit_log('user.role_grant',$admin,'user',$id,'#'.$u['username_norm'].'#'.$u['domain_norm'],['role'=>$role],true);
    }
    // ensure at least one owner remains
    $owners = (int)($pdo->query("SELECT COUNT(*) c FROM user_roles WHERE role='owner'")->fetch()['c'] ?? 0);
    if ($owners < 1) throw new ApiException('server.error','Estado inv?lido: inst?ncia sem owner.',500);
    Response::json(['ok'=>true,'roles'=>user_roles($id)]);
}

function admin_create_report(): never {
    $user = Auth::requireUser();
    $b = body();
    $targetType = (string)($b['target_type'] ?? '');
    $targetId = trim((string)($b['target_id'] ?? ''));
    $reason = trim((string)($b['reason'] ?? ''));
    $details = trim((string)($b['details'] ?? ''));
    if (!in_array($targetType,['post','user'],true)) throw new ApiException('validation.invalid_field','target_type inv?lido.',422);
    if ($targetId === '' || $reason === '') throw new ApiException('validation.invalid_field','target_id e reason s?o obrigat?rios.',422);
    $pdo=db(); $now=\Sociverso\Core\now_utc(); $id=Ulid::generate();
    $targetHandle = null;
    if ($targetType==='user') { $targetHandle = $targetId; }
    $pdo->prepare('INSERT INTO moderation_reports(id,reporter_user_id,target_type,target_id,target_handle,reason,details,status,created_at) VALUES(?,?,?,?,?,?,?,?,?)')
        ->execute([$id,$user['uid'] ?? $user['id'],$targetType,$targetId,$targetHandle,$reason,$details,'pending',$now]);
    Response::json(['ok'=>true,'report_id'=>$id],201);
}

function admin_list_reports(): never {
    $admin = require_admin(['owner','admin','moderator']);
    $pdo=db();
    $status = trim((string)($_GET['status'] ?? ''));
    $limit=max(1,min(100,(int)($_GET['limit'] ?? 50)));
    if ($status !== '') {
        $stmt=$pdo->prepare("SELECT * FROM moderation_reports WHERE status=? ORDER BY created_at DESC LIMIT ?");
        $stmt->bindValue(1,$status); $stmt->bindValue(2,$limit,PDO::PARAM_INT); $stmt->execute();
    } else {
        $stmt=$pdo->prepare("SELECT * FROM moderation_reports ORDER BY created_at DESC LIMIT ?");
        $stmt->bindValue(1,$limit,PDO::PARAM_INT); $stmt->execute();
    }
    Response::json(['items'=>$stmt->fetchAll()]);
}

function admin_resolve_report(string $id): never { admin_finish_report($id,'resolved'); }
function admin_reject_report(string $id): never { admin_finish_report($id,'rejected'); }

function admin_finish_report(string $id, string $status): never {
    $admin = require_admin(['owner','admin','moderator']);
    $pdo=db();
    $stmt=$pdo->prepare('SELECT * FROM moderation_reports WHERE id=? LIMIT 1'); $stmt->execute([$id]); $r=$stmt->fetch();
    if(!$r) throw new ApiException('resource.not_found','Den?ncia n?o encontrada.',404);
    $note = trim((string)(body()['note'] ?? ''));
    $now=\Sociverso\Core\now_utc();
    $pdo->prepare("UPDATE moderation_reports SET status=?, reviewed_at=?, reviewed_by=?, resolution_note=? WHERE id=?")
        ->execute([$status,$now,$admin['uid'] ?? $admin['id'],$note,$id]);
    $pdo->prepare("INSERT INTO moderation_actions(id,report_id,actor_user_id,action_type,target_type,target_id,target_handle,reason,created_at) VALUES(?,?,?,?,?,?,?,?,?)")
        ->execute([Ulid::generate(),$id,$admin['uid'] ?? $admin['id'],$status,'report',$id,null,$note,$now]);
    audit_log('report.'.$status,$admin,'report',$id,null,['note'=>$note],true);
    Response::json(['ok'=>true]);
}

function admin_get_settings(): never {
    $admin = require_admin(['owner','admin']);
    Response::json(['ok'=>true,'settings'=>instance_config_row()]);
}

function admin_update_settings(): never {
    $admin = require_admin(['owner','admin']);
    $pdo=db(); $b=body(); $cfg=instance_config_row();
    $name = array_key_exists('instance_name',$b) ? trim((string)$b['instance_name']) : ($cfg['instance_name'] ?? '');
    $desc = array_key_exists('instance_description',$b) ? trim((string)$b['instance_description']) : ($cfg['instance_description'] ?? '');
    $lang = array_key_exists('default_language',$b) ? trim((string)$b['default_language']) : ($cfg['default_language'] ?? 'pt-BR');
    $tz = array_key_exists('timezone',$b) ? trim((string)$b['timezone']) : ($cfg['timezone'] ?? 'UTC');
    $reg = array_key_exists('public_registration',$b) ? (int)!!$b['public_registration'] : (int)($cfg['public_registration'] ?? 1);
    $fed = array_key_exists('federation_enabled',$b) ? (int)!!$b['federation_enabled'] : (int)($cfg['federation_enabled'] ?? 1);
    $pub = array_key_exists('public_instance',$b) ? (int)!!$b['public_instance'] : (int)($cfg['public_instance'] ?? 1);
    $stats = array_key_exists('show_public_stats',$b) ? (int)!!$b['show_public_stats'] : (int)($cfg['show_public_stats'] ?? 1);
    $max = array_key_exists('max_post_chars',$b) ? max(100,min(50000,(int)$b['max_post_chars'])) : (int)($cfg['max_post_chars'] ?? 5000);

    // domain/base_url changes are sensitive: only owner, and only if explicit
    $domain = $cfg['instance_domain'] ?? '';
    $baseUrl = $cfg['base_url'] ?? '';
    if (array_key_exists('instance_domain',$b) || array_key_exists('base_url',$b)) {
        if (!user_has_role($admin['uid'] ?? $admin['id'], ['owner'])) {
            throw new ApiException('auth.forbidden','Apenas o administrador principal pode alterar dom?nio/URL.',403);
        }
        if (array_key_exists('instance_domain',$b)) $domain = strtolower(trim((string)$b['instance_domain']));
        if (array_key_exists('base_url',$b)) $baseUrl = rtrim(trim((string)$b['base_url']),'/');
        if ($domain==='' || !preg_match('/^[a-z0-9.-]+(?::[0-9]{2,5})?$/',$domain)) throw new ApiException('validation.invalid_field','Dom?nio inv?lido.',422);
        if ($baseUrl==='' || !filter_var($baseUrl,FILTER_VALIDATE_URL)) throw new ApiException('validation.invalid_field','URL base inv?lida.',422);
    }
    if ($name==='') throw new ApiException('validation.invalid_field','Nome da inst?ncia ? obrigat?rio.',422);
    $now=\Sociverso\Core\now_utc();
    $pdo->prepare("UPDATE instance_config SET instance_name=?, instance_description=?, instance_domain=?, base_url=?, default_language=?, timezone=?, public_registration=?, federation_enabled=?, public_instance=?, show_public_stats=?, max_post_chars=?, updated_at=? WHERE id=1")
        ->execute([$name,$desc,$domain,$baseUrl,$lang,$tz,$reg,$fed,$pub,$stats,$max,$now]);
    audit_log('settings.update',$admin,'instance','1',null,['keys'=>array_keys($b)],true);
    Response::json(['ok'=>true,'settings'=>instance_config_row()]);
}

function admin_federation(): never {
    $admin = require_admin(['owner','admin','moderator']);
    $pdo=db();
    $remote=[]; $inbox=[]; $outbox=[];
    try { $remote=$pdo->query("SELECT handle,domain,inbox_url,fetched_at FROM remote_actors ORDER BY fetched_at DESC LIMIT 50")->fetchAll(); } catch(Throwable $e) {}
    try { $inbox=$pdo->query("SELECT activity_id,actor_handle,received_at,status,error_code FROM federation_inbox_log ORDER BY received_at DESC LIMIT 50")->fetchAll(); } catch(Throwable $e) {}
    try { $outbox=$pdo->query("SELECT id,activity_id,target_inbox,status,attempts,last_error,created_at,updated_at FROM federation_outbox_queue ORDER BY created_at DESC LIMIT 50")->fetchAll(); } catch(Throwable $e) {}
    $cfg=instance_config_row();
    Response::json(['ok'=>true,'federation'=>[
        'enabled'=>(int)($cfg['federation_enabled'] ?? 1)===1,
        'domain'=>$cfg['instance_domain'] ?? '',
        'base_url'=>$cfg['base_url'] ?? '',
        'discovery'=>discovery_doc(),
        'remote_actors'=>$remote,
        'inbox_recent'=>$inbox,
        'outbox_recent'=>$outbox,
        'notes'=>'Entrega federada best-effort; sem worker de retry em background.'
    ]]);
}

function admin_audit_log_list(): never {
    $admin = require_admin(['owner','admin']);
    $pdo=db(); $limit=max(1,min(200,(int)($_GET['limit'] ?? 100)));
    $stmt=$pdo->prepare("SELECT id,actor_user_id,actor_handle,action,target_type,target_id,target_handle,details_json,ok,created_at FROM admin_audit_log ORDER BY created_at DESC LIMIT ?");
    $stmt->bindValue(1,$limit,PDO::PARAM_INT); $stmt->execute();
    $items = array_map(function($r){
        $r['details'] = json_decode($r['details_json'] ?? '{}', true);
        unset($r['details_json']);
        $r['ok'] = (int)$r['ok']===1;
        return $r;
    }, $stmt->fetchAll());
    Response::json(['items'=>$items]);
}
