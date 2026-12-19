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

require dirname(__DIR__, 2) . '/Core/bootstrap.php';
require __DIR__ . '/handlers.php';
require __DIR__ . '/handlers_admin.php';
require __DIR__ . '/handlers_phase1.php';

if (!defined('SOCIVERSO_NO_AUTO_HANDLE')) {
    try {
        handle();
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        if (($uri === '/api/v1/setup/complete') && (stripos($msg,'locked') !== false || stripos($msg,'busy') !== false)) {
            Response::error('setup.locked', 'Setup em andamento ou inst?ncia j? configurada.', 409);
        }
        Response::fromException($e);
    }
}

function handle(): never {
    cors();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'OPTIONS') {
        http_response_code(204);
        exit;
    }

    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $uri = rtrim($uri, '/') ?: '/';
    $pathForGate = $uri;

    // Central pre-setup lock: only setup/status endpoints are allowed before configuration.
    if (!instance_is_configured()) {
        $allowed = false;
        if ($method === 'GET' && $uri === '/setup') $allowed = true;
        if ($method === 'GET' && $uri === '/') $allowed = true; // harmless banner
        if ($uri === '/api/v1/instance/status' && $method === 'GET') $allowed = true;
        if ($uri === '/api/v1/setup/validate' && $method === 'POST') $allowed = true;
        if ($uri === '/api/v1/setup/complete' && $method === 'POST') $allowed = true;
        if ($method === 'OPTIONS') $allowed = true; // CORS preflight
        if (!$allowed) {
            Response::error('instance.not_configured', 'Inst?ncia n?o configurada. Conclua o setup para continuar.', 503);
        }
    }

    // Setup web UI
    if ($method === 'GET' && $uri === '/setup') {
        serve_setup_page();
    }

    // Discovery
    if ($method === 'GET' && $uri === '/.well-known/sociverso') {
        Response::json(discovery_doc());
    }

    // Federation inbox
    if ($method === 'POST' && $uri === '/federation/inbox') {
        federation_inbox();
    }

    // API v1
    if ($method === 'GET' && $uri === '/') {
        sociverso_ascii(200);
    }

    if (!str_starts_with($uri, '/api/v1')) {
        sociverso_ascii(404);
    }
    $path = substr($uri, strlen('/api/v1')) ?: '/';
    $path = '/' . ltrim($path, '/');

    route_api($method, $path);
}

function cors(): void {
    $cfg = \Sociverso\Core\config();
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowed = $cfg['cors_origins'] ?? [];
    if ($origin && in_array($origin, $allowed, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
        header('Access-Control-Allow-Headers: Content-Type, Authorization');
        header('Access-Control-Allow-Methods: GET, POST, PATCH, DELETE, OPTIONS');
        header('Access-Control-Max-Age: 600');
    }
}

function cfg(): array { return \Sociverso\Core\config(); }

function db(): PDO { Database::migrate(); return Database::pdo(); }

function body(): array { return \Sociverso\Core\json_input(); }

function effective_instance(): array {
    $cfg = cfg();
    $row = instance_config_row();
    $configured = (int)($row['configured'] ?? 0) === 1;
    return [
        'domain' => ($configured && !empty($row['instance_domain'])) ? $row['instance_domain'] : ($cfg['instance_domain'] ?? 'localhost:8000'),
        'name' => ($configured && !empty($row['instance_name'])) ? $row['instance_name'] : ($cfg['instance_name'] ?? ($cfg['instance_domain'] ?? 'Sociverso')),
        'base_url' => ($configured && !empty($row['base_url'])) ? $row['base_url'] : ($cfg['base_url'] ?? 'http://localhost:8000'),
        'description' => ($configured ? ($row['instance_description'] ?? '') : ''),
        'configured' => $configured,
    ];
}

function discovery_doc(): array {
    $cfg = cfg();
    db(); // ensure db/migrations
    $inst = effective_instance();
    $keys = get_active_public_keys();
    return [
        'protocol' => 'sociverso',
        'version' => '0.1.0-draft',
        'server' => [
            'domain' => $inst['domain'],
            'name' => $inst['name'],
            'api_base' => rtrim($inst['base_url'], '/') . '/api/v1',
            'inbox' => rtrim($inst['base_url'], '/') . '/federation/inbox',
        ],
        'public_keys' => $keys,
        'capabilities' => [
            'activities' => ['Create','Update','Delete','Follow','Accept','Reject','Undo','Like','Announce'],
            'objects' => ['Profile','Note','Follow'],
        ],
    ];
}

function ensure_server_key(): array {
    $pdo = db();
    $row = $pdo->query("SELECT * FROM server_keys WHERE status='active' ORDER BY created_at DESC LIMIT 1")->fetch();
    if ($row) return $row;
    $kp = Ed25519::generateKeyPair();
    $id = Ulid::generate();
    $keyId = 'ed25519-' . strtolower(substr($id, 0, 10));
    $now = \Sociverso\Core\now_utc();
    $stmt = $pdo->prepare('INSERT INTO server_keys(id,key_id,algorithm,public_key_pem,private_key_pem,status,created_at,revoked_at) VALUES(?,?,?,?,?,?,?,NULL)');
    $stmt->execute([$id, $keyId, 'Ed25519', $kp['public_pem'], $kp['private_pem'], 'active', $now]);
    return [
        'id'=>$id,'key_id'=>$keyId,'algorithm'=>'Ed25519','public_key_pem'=>$kp['public_pem'],'private_key_pem'=>$kp['private_pem'],'status'=>'active','created_at'=>$now
    ];
}

function get_active_public_keys(): array {
    ensure_server_key();
    $pdo = Database::pdo();
    $rows = $pdo->query("SELECT key_id, algorithm, public_key_pem, status, created_at FROM server_keys WHERE status='active' ORDER BY created_at DESC")->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $raw = Ed25519::publicPemToRaw($r['public_key_pem']);
        $out[] = [
            'key_id' => $r['key_id'],
            'algorithm' => $r['algorithm'],
            'public_key' => Ed25519::b64uEncode($raw),
            'status' => $r['status'],
            'created_at' => $r['created_at'],
        ];
    }
    return $out;
}

function user_public(array $u): array {
    $cfg = cfg();
    $handle = '#' . $u['username_norm'] . '#' . $u['domain_norm'];
    return [
        'id' => $u['id'],
        'handle' => $handle,
        'username' => $u['username_norm'],
        'domain' => $u['domain_norm'],
        'display_name' => $u['display_name'],
        'summary' => $u['summary'] ?? '',
        'avatar_url' => $u['avatar_url'] ?? null,
        'created_at' => $u['created_at'],
        'is_local' => $u['domain_norm'] === strtolower($cfg['instance_domain']),
    ];
}

function find_user_by_handle(string $handle): ?array {
    $id = Identity::parse($handle);
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM users WHERE username_norm = ? AND domain_norm = ? LIMIT 1');
    $stmt->execute([$id->usernameNorm, $id->domainNorm]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function require_local_handle(string $handle): array {
    $id = Identity::parse($handle);
    $cfg = cfg();
    $localDomain = strtolower($cfg['instance_domain']);
    if ($id->domainNorm !== $localDomain) {
        // try without port match issues; allow exact
    }
    $user = find_user_by_handle($id->canonical);
    if (!$user) throw new ApiException('resource.not_found', 'Perfil não encontrado.', 404);
    return $user;
}


function sociverso_ascii(int $status = 200): never {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo <<<'ART'
________  ________  ________  ___  ___      ___ _______   ________  ________  ________     
|\   ____\|\   __  \|\   ____\|\  \|\  \    /  /|\  ___ \ |\   __  \|\   ____\|\   __  \    
\ \  \___|\ \  \|\  \ \  \___|\ \  \ \  \  /  / | \   __/|\ \  \|\  \ \  \___|\ \  \|\  \   
 \ \_____  \ \  \\\  \ \  \    \ \  \ \  \/  / / \ \  \_|/_\ \   _  _\ \_____  \ \  \\\  \  
  \|____|\  \ \  \\\  \ \  \____\ \  \ \    / /   \ \  \_|\ \ \  \\  \\|____|\  \ \  \\\  \ 
    ____\_\  \ \_______\ \_______\ \__\ \__/ /     \ \_______\ \__\\ _\ ____\_\  \ \_______\
   |\_________\|_______|\|_______|\|__|\|__|/       \|_______|\|__|\|__|\_________\|_______|
   \|_________|                                                        \|_________| 

ART;
    exit;
}
function route_api(string $method, string $path): never {
    // health
    if ($method === 'GET' && $path === '/health') {
        Response::json(['ok' => true, 'service' => 'sociverso', 'version' => '0.1.0-draft']);
    }

    // instance/setup
    if ($method === 'GET' && $path === '/instance/status') instance_status();
    if ($method === 'POST' && $path === '/setup/validate') setup_validate();
    if ($method === 'POST' && $path === '/setup/complete') setup_complete();

    // auth
    if ($method === 'POST' && $path === '/auth/register') auth_register();
    if ($method === 'POST' && $path === '/auth/login') auth_login();
    if ($method === 'POST' && $path === '/auth/logout') auth_logout();
    if ($method === 'GET' && $path === '/session') auth_session();

    // admin
    if ($method === 'GET' && $path === '/admin/dashboard') admin_dashboard();
    if ($method === 'GET' && $path === '/admin/users') admin_list_users();
    if (preg_match('#^/admin/users/([^/]+)$#', $path, $m)) { if ($method==='GET') admin_get_user(urldecode($m[1])); }
    if (preg_match('#^/admin/users/([^/]+)/suspend$#', $path, $m)) { if ($method==='POST') admin_suspend_user(urldecode($m[1])); }
    if (preg_match('#^/admin/users/([^/]+)/reactivate$#', $path, $m)) { if ($method==='POST') admin_reactivate_user(urldecode($m[1])); }
    if (preg_match('#^/admin/users/([^/]+)/role$#', $path, $m)) { if ($method==='POST') admin_set_user_role(urldecode($m[1])); }
    if ($method === 'GET' && $path === '/admin/reports') admin_list_reports();
    if ($method === 'POST' && $path === '/admin/reports') admin_create_report();
    if (preg_match('#^/admin/reports/([^/]+)/resolve$#', $path, $m)) { if ($method==='POST') admin_resolve_report(urldecode($m[1])); }
    if (preg_match('#^/admin/reports/([^/]+)/reject$#', $path, $m)) { if ($method==='POST') admin_reject_report(urldecode($m[1])); }
    if ($method === 'GET' && $path === '/admin/settings') admin_get_settings();
    if ($method === 'PATCH' && $path === '/admin/settings') admin_update_settings();
    if ($method === 'GET' && $path === '/admin/federation') admin_federation();
    if ($method === 'GET' && $path === '/admin/audit') admin_audit_log_list();

    // profile
    if ($method === 'GET' && $path === '/profile') get_my_profile();
    if ($method === 'PATCH' && $path === '/profile') patch_my_profile();
    if (preg_match('#^/profiles/([^/]+)/pins$#', $path, $m)) {
        $handle = urldecode($m[1]);
        if ($method === 'GET') list_pins($handle);
    }
    if ($method === 'GET' && str_starts_with($path, '/profiles/')) {
        $handle = urldecode(substr($path, strlen('/profiles/')));
        get_profile($handle);
    }

    // posts
    if ($method === 'POST' && $path === '/posts') create_post();
    if ($method === 'GET' && $path === '/posts') list_posts();
    if (preg_match('#^/posts/([^/]+)/replies$#', $path, $m)) {
        $postId = urldecode($m[1]);
        if ($method === 'POST') create_reply($postId);
        if ($method === 'GET') list_replies($postId);
    }
    if (preg_match('#^/posts/([^/]+)/thread$#', $path, $m)) {
        $postId = urldecode($m[1]);
        if ($method === 'GET') get_thread($postId);
    }
    if (preg_match('#^/posts/([^/]+)/like$#', $path, $m)) {
        $postId = urldecode($m[1]);
        if ($method === 'POST') like_post($postId);
        if ($method === 'DELETE') unlike_post($postId);
    }
    if (preg_match('#^/posts/([^/]+)/repost$#', $path, $m)) {
        $postId = urldecode($m[1]);
        if ($method === 'POST') repost_post($postId);
        if ($method === 'DELETE') unrepost_post($postId);
    }
    if (preg_match('#^/posts/([^/]+)$#', $path, $m)) {
        $postId = urldecode($m[1]);
        if ($method === 'GET') get_post($postId);
        if ($method === 'PATCH') patch_post($postId);
        if ($method === 'DELETE') delete_post($postId);
    }

    // follow
    if ($method === 'POST' && $path === '/follow') follow_user();
    if ($method === 'POST' && $path === '/unfollow') unfollow_user();
    if ($method === 'GET' && $path === '/followers') list_followers();
    if ($method === 'GET' && $path === '/following') list_following();

    // timelines
    if ($method === 'GET' && $path === '/timeline') home_timeline();
    if ($method === 'GET' && $path === '/timeline/public') public_timeline();

    // Phase 1: favorites
    if ($method === 'GET' && $path === '/favorites') list_favorites();
    if (preg_match('#^/posts/([^/]+)/favorite$#', $path, $m)) {
        $postId = urldecode($m[1]);
        if ($method === 'POST') favorite_post($postId);
        if ($method === 'DELETE') unfavorite_post($postId);
    }

    // Phase 1: drafts
    if ($method === 'GET' && $path === '/drafts') list_drafts();
    if ($method === 'POST' && $path === '/drafts') create_draft();
    if (preg_match('#^/drafts/([^/]+)$#', $path, $m)) {
        $id = urldecode($m[1]);
        if ($method === 'PATCH') update_draft($id);
        if ($method === 'DELETE') delete_draft($id);
    }

    // Phase 1: collections/bookmarks
    if ($method === 'GET' && $path === '/collections') list_collections();
    if ($method === 'POST' && $path === '/collections') create_collection();
    if (preg_match('#^/collections/([^/]+)$#', $path, $m)) {
        $id = urldecode($m[1]);
        if ($method === 'DELETE') delete_collection($id);
        if ($method === 'GET') list_bookmarks($id);
    }
    if (preg_match('#^/collections/([^/]+)/items$#', $path, $m)) {
        $id = urldecode($m[1]);
        if ($method === 'POST') add_bookmark($id);
        if ($method === 'GET') list_bookmarks($id);
    }

    // Phase 1: pins
    if (preg_match('#^/posts/([^/]+)/pin$#', $path, $m)) {
        $postId = urldecode($m[1]);
        if ($method === 'POST') pin_post($postId);
        if ($method === 'DELETE') unpin_post($postId);
    }

    // Phase 1: revisions / hashtag search
    if (preg_match('#^/posts/([^/]+)/revisions$#', $path, $m)) {
        $postId = urldecode($m[1]);
        if ($method === 'GET') list_post_revisions($postId);
    }
    if ($method === 'GET' && $path === '/search/hashtag') {
        $tag = (string)($_GET['tag'] ?? '');
        search_hashtag($tag);
    }

    // Phase 1: polls
    if (preg_match('#^/posts/([^/]+)/vote$#', $path, $m)) {
        $postId = urldecode($m[1]);
        if ($method === 'POST') vote_poll($postId);
    }
    if (preg_match('#^/posts/([^/]+)/poll/close$#', $path, $m)) {
        $postId = urldecode($m[1]);
        if ($method === 'POST') close_poll($postId);
    }
    if (preg_match('#^/posts/([^/]+)/poll$#', $path, $m)) {
        $postId = urldecode($m[1]);
        if ($method === 'GET') get_poll($postId);
    }

    // Phase 1: notifications
    if ($method === 'GET' && $path === '/notifications') list_notifications();
    if ($method === 'POST' && $path === '/notifications/read-all') mark_all_notifications_read();
    if ($method === 'GET' && $path === '/notifications/prefs') get_my_notification_prefs();
    if ($method === 'PATCH' && $path === '/notifications/prefs') update_my_notification_prefs();
    if (preg_match('#^/notifications/([^/]+)/read$#', $path, $m)) {
        $id = urldecode($m[1]);
        if ($method === 'POST') mark_notification_read($id);
    }
    if (preg_match('#^/notifications/([^/]+)$#', $path, $m)) {
        $id = urldecode($m[1]);
        if ($method === 'DELETE') delete_notification($id);
    }

    // Phase 1: collection rename / remove item
    if (preg_match('#^/collections/([^/]+)$#', $path, $m)) {
        $id = urldecode($m[1]);
        if ($method === 'PATCH') rename_collection($id);
    }
    if (preg_match('#^/collections/([^/]+)/items/([^/]+)$#', $path, $m)) {
        $cid = urldecode($m[1]); $pid = urldecode($m[2]);
        if ($method === 'DELETE') remove_bookmark_item($cid, $pid);
    }

    sociverso_ascii(404);
}

