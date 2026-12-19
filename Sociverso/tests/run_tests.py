#!/usr/bin/env python3
import json, os, subprocess, sys, urllib.request, urllib.error, urllib.parse, time

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
PHP = 'php'
BASE = os.environ.get('SOCIVERSO_BASE', 'http://localhost:8000/api/v1')

passed = 0
failed = 0

def ok(name, cond, detail=''):
    global passed, failed
    if cond:
        passed += 1
        print(f'[PASS] {name}')
    else:
        failed += 1
        print(f'[FAIL] {name} {detail}')

def php(code):
    r = subprocess.run([PHP, '-r', code], cwd=ROOT, capture_output=True, text=True)
    return r.returncode, r.stdout.strip(), r.stderr.strip()

def api(method, path, body=None, token=None):
    data = None if body is None else json.dumps(body).encode()
    headers = {'Content-Type':'application/json'}
    if token: headers['Authorization']='Bearer '+token
    req = urllib.request.Request(BASE+path, data=data, headers=headers, method=method)
    try:
        r = urllib.request.urlopen(req)
        return r.status, json.loads(r.read().decode())
    except urllib.error.HTTPError as e:
        try:
            return e.code, json.loads(e.read().decode())
        except Exception:
            raw = e.read().decode()
            return e.code, {'raw': raw}

# 1) Identity validation via PHP bootstrap
rc, out, err = php(r"""
require 'Sociverso/Core/bootstrap.php';
use Sociverso\Core\Identity\Identity;
$valid = json_decode(file_get_contents('Sociverso/tests/fixtures/identity/valid.json'), true);
$invalid = json_decode(file_get_contents('Sociverso/tests/fixtures/identity/invalid.json'), true);
$ok=0; $bad=0;
foreach($valid as $row){ $h = is_array($row)?($row['input']??''):$row; try{ $p=Identity::parse($h); $canon=is_array($row)?($row['canonical']??$p->canonical):$p->canonical; if($p->canonical===$canon) $ok++; } catch(Throwable $e){} }
foreach($invalid as $h){ $v = is_array($h)?($h['input']??''):$h; try{ Identity::parse($v); } catch(Throwable $e){ $bad++; } }
echo json_encode(['ok'=>$ok,'bad'=>$bad,'validCount'=>count($valid),'invalidCount'=>count($invalid)]);
""")
if rc==0 and out:
    d=json.loads(out)
    ok('identity valid fixtures', d['ok']==d['validCount'], d)
    ok('identity invalid fixtures', d['bad']==d['invalidCount'], d)
else:
    ok('identity fixtures runnable', False, err or out)

# 2) ULID
rc,out,err = php(r"""
require 'Sociverso/Core/bootstrap.php';
use Sociverso\Core\Ids\Ulid;
$ids=[]; for($i=0;$i<5;$i++){ $ids[] = Ulid::generate(); usleep(2000);} 
$valid = array_reduce($ids, fn($c,$id)=>$c && Ulid::isValid($id), true);
$uniq = count(array_unique($ids)) === count($ids);
echo json_encode(['valid'=>$valid,'uniq'=>$uniq,'ids'=>$ids]);
""")
if rc==0 and out:
    d=json.loads(out); ok('ulid valid', d['valid'], d); ok('ulid unique', d['uniq'], d)
else:
    ok('ulid runnable', False, err or out)

# 3) JCS (basic sanity via PHP)
rc,out,err = php(r"""
require 'Sociverso/Core/bootstrap.php';
use Sociverso\Core\Crypto\Jcs;
$cases = [
  ['input'=>['b'=>2,'a'=>1], 'expected'=>'{"a":1,"b":2}'],
  ['input'=>['z'=>[3,2,1],'a'=>'x'], 'expected'=>'{"a":"x","z":[3,2,1]}'],
];
$ok=0; foreach($cases as $c){ if(Jcs::canonicalize($c['input'])===$c['expected']) $ok++; }
echo json_encode(['ok'=>$ok,'total'=>count($cases)]);
""")
if rc==0 and out:
    d=json.loads(out); ok('jcs canonicalization', d['ok']==d['total'], d)
else:
    ok('jcs runnable', False, err or out)

# 4) Ed25519 sign/verify
rc,out,err = php(r"""
require 'Sociverso/Core/bootstrap.php';
use Sociverso\Core\Crypto\Ed25519; use Sociverso\Core\Crypto\Jcs;
$kp = Ed25519::generateKeypair();
$msg = Jcs::canonicalize(['b'=>2,'a'=>1]);
$sig = Ed25519::sign($msg, $kp['private_pem']);
$ok = Ed25519::verify($msg, $sig, $kp['public_pem']) ? 1 : 0;
$bad = Ed25519::verify($msg.'x', $sig, $kp['public_pem']) ? 1 : 0;
echo json_encode(['ok'=>$ok,'bad'=>$bad,'pub'=>$kp['public_key_b64u']]);
""")
if rc==0 and out:
    d=json.loads(out); ok('ed25519 verify ok', d['ok']==1, d); ok('ed25519 verify bad fails', d['bad']==0, d)
else:
    ok('ed25519 runnable', False, err or out)

# 5) API integration (requires local server running at BASE)
def server_up():
    try:
        req = urllib.request.Request(BASE+'/health', method='GET')
        r = urllib.request.urlopen(req, timeout=2)
        return r.status == 200
    except Exception:
        return False

if not server_up():
    print('[SKIP] API integration tests (server not running at '+BASE+')')
    print(f'\nResult (core): {passed} passed, {failed} failed')
    print('\n== Admin/Setup tests ==')
    import subprocess as _sp
    _admin = _sp.run([sys.executable, os.path.join(os.path.dirname(__file__), 'run_admin_tests.py')], cwd=ROOT)
    if _admin.returncode != 0:
        failed += 1
        print('[FAIL] admin/setup tests failed')
    print(f'\nResult: {passed} passed, {failed} failed (core suite) + admin suite above')
    sys.exit(1 if failed else 0)

# auth/register/login
uname = 'test' + str(int(time.time()))[-6:]
s, reg = api('POST','/auth/register', {'username':uname,'password':'password123','display_name':'Test User'})
ok('api register 201', s==201 and reg.get('actor',{}).get('handle','').startswith('#'+uname+'#'), (s, reg))
s, login = api('POST','/auth/login', {'account':uname,'password':'password123'})
ok('api login 200', s==200 and 'token' in login.get('session',{}), (s, str(login)[:200]))
token = login.get('session',{}).get('token')
s, sess = api('GET','/session', token=token)
ok('api session 200', s==200 and sess.get('actor',{}).get('username')==uname, (s, str(sess)[:200]))

# posts
s, post = api('POST','/posts', {'text':'Publicação de teste de integração','visibility':'public'}, token)
ok('api create post 201', s==201 and post.get('post',{}).get('content',{}).get('text')=='Publicação de teste de integração', (s, str(post)[:200]))
post_id = post.get('post',{}).get('id')
s, got = api('GET','/posts/'+urllib.parse.quote(post_id))
ok('api get post 200', s==200 and got.get('post',{}).get('id')==post_id, (s, str(got)[:200]))
s, tl = api('GET','/timeline/public')
ok('api public timeline has post', s==200 and any(i.get('id')==post_id for i in tl.get('items',[])), (s, len(tl.get('items',[]))))
s, prof = api('GET','/profile', token=token)
ok('api my profile', s==200 and prof.get('profile',{}).get('handle','').startswith('#'+uname+'#'), (s, str(prof)[:200]))
s, upd = api('PATCH','/profile', {'summary':'Bio de teste'}, token)
ok('api update profile', s==200 and upd.get('profile',{}).get('summary')=='Bio de teste', (s, str(upd)[:200]))

# second user + follow
uname2 = 'other' + str(int(time.time()))[-6:]
api('POST','/auth/register', {'username':uname2,'password':'password123','display_name':'Other'})
s2, login2 = api('POST','/auth/login', {'account':uname2,'password':'password123'})
token2 = login2.get('session',{}).get('token')
me_handle = reg.get('actor',{}).get('handle')
s, fol = api('POST','/follow', {'target':me_handle}, token2)
ok('api follow', s==200 and fol.get('ok') is True, (s, fol))
s, home = api('GET','/timeline', token=token2)
ok('api home timeline includes followed user post', s==200 and any(i.get('id')==post_id for i in home.get('items',[])), (s, len(home.get('items',[]))))

# unauthorized create
s, nope = api('POST','/posts', {'text':'nope','visibility':'public'})
ok('api unauthorized post rejected', s==401, (s, str(nope)[:120]))

# replies
s, r1 = api('POST', f'/posts/{post_id}/replies', {'text':'Resposta 1'}, token)
ok('create reply auth', s==201 and r1.get('post',{}).get('in_reply_to')==post_id, (s, str(r1)[:200]))
reply1 = r1.get('post') if s==201 else None
s, rno = api('POST', f'/posts/{post_id}/replies', {'text':'Resposta sem auth'})
ok('reply requires auth', s==401, s)
if reply1:
    s, r2 = api('POST', f"/posts/{reply1['id']}/replies", {'text':'Resposta 2 aninhada'}, token)
    ok('reply to reply', s==201 and r2.get('post',{}).get('in_reply_to')==reply1['id'], (s,str(r2)[:200]))
    reply2 = r2.get('post') if s==201 else None
else:
    ok('reply to reply', False, 'missing reply1'); reply2=None
s, lrep = api('GET', f'/posts/{post_id}/replies')
ok('list replies', s==200 and len(lrep.get('items',[]))>=1, (s, len(lrep.get('items',[])) if isinstance(lrep,dict) else lrep))
s, th = api('GET', f'/posts/{post_id}/thread')
ok('thread has post+replies', s==200 and th.get('post',{}).get('id')==post_id and len(th.get('replies',[]))>=1, (s, str(th)[:200]))
if reply2:
    s, th2 = api('GET', f"/posts/{reply2['id']}/thread")
    ok('thread shows ancestors', s==200 and len(th2.get('ancestors',[]))>=1, (s, len(th2.get('ancestors',[])) if isinstance(th2,dict) else th2))
    s, dno = api('DELETE', f"/posts/{reply2['id']}", token=token2)
    ok('cannot delete others reply', s==403, s)
    s, dok = api('DELETE', f"/posts/{reply2['id']}", token=token)
    ok('delete own reply', s==200, s)

# likes
s, lk = api('POST', f'/posts/{post_id}/like', {}, token)
ok('like post', s==200 and lk.get('post',{}).get('liked_by_me')==True and lk.get('post',{}).get('counts',{}).get('likes')==1, (s,str(lk)[:200]))
s, lk2 = api('POST', f'/posts/{post_id}/like', {}, token)
ok('like idempotent', s==200 and lk2.get('post',{}).get('counts',{}).get('likes')==1, (s,str(lk2)[:200]))
s, lk3 = api('POST', f'/posts/{post_id}/like', {}, token2)
ok('second user like', s==200 and lk3.get('post',{}).get('counts',{}).get('likes')==2, (s,str(lk3)[:200]))
s, ul = api('DELETE', f'/posts/{post_id}/like', token=token)
ok('unlike', s==200 and ul.get('post',{}).get('liked_by_me')==False and ul.get('post',{}).get('counts',{}).get('likes')==1, (s,str(ul)[:200]))
s, ul2 = api('DELETE', f'/posts/{post_id}/like', token=token)
ok('unlike idempotent', s==200 and ul2.get('post',{}).get('counts',{}).get('likes')==1, (s,str(ul2)[:200]))
s, ul3 = api('POST', f'/posts/{post_id}/like', {}, token=None)
ok('like requires auth', s==401, s)

# reposts
s, rp = api('POST', f'/posts/{post_id}/repost', {}, token)
ok('repost post', s==200 and rp.get('post',{}).get('reposted_by_me')==True and rp.get('post',{}).get('counts',{}).get('reposts')==1, (s,str(rp)[:200]))
s, rp2 = api('POST', f'/posts/{post_id}/repost', {}, token)
ok('repost idempotent', s==200 and rp2.get('post',{}).get('counts',{}).get('reposts')==1, (s,str(rp2)[:200]))
s, rp3 = api('POST', f'/posts/{post_id}/repost', {}, token2)
ok('second user repost', s==200 and rp3.get('post',{}).get('counts',{}).get('reposts')==2, (s,str(rp3)[:200]))
s, ur = api('DELETE', f'/posts/{post_id}/repost', token=token)
ok('unrepost', s==200 and ur.get('post',{}).get('reposted_by_me')==False and ur.get('post',{}).get('counts',{}).get('reposts')==1, (s,str(ur)[:200]))
s, ur2 = api('DELETE', f'/posts/{post_id}/repost', token=token)
ok('unrepost idempotent', s==200 and ur2.get('post',{}).get('counts',{}).get('reposts')==1, (s,str(ur2)[:200]))
s, ur3 = api('POST', f'/posts/{post_id}/repost', {}, token=None)
ok('repost requires auth', s==401, s)

# counts/states visible to other client perspective
s, got2 = api('GET', f'/posts/{post_id}', token=token2)
ok('get post shows counts/states', s==200 and got2.get('post',{}).get('counts',{}).get('likes')==1 and got2.get('post',{}).get('counts',{}).get('reposts')==1 and got2.get('post',{}).get('liked_by_me')==True and got2.get('post',{}).get('reposted_by_me')==True, (s,str(got2)[:250]))

# followers visibility interaction
s, fp = api('POST', '/posts', {'text':'Post followers para interação','visibility':'followers'}, token)
ok('create followers post for interaction', s==201, (s,str(fp)[:200]))
if s==201:
    fid = fp['post']['id']
    s, lkf = api('POST', f'/posts/{fid}/like', {}, token2)
    ok('follower can like followers post', s==200, s)
    s, rpf = api('POST', f'/posts/{fid}/replies', {'text':'reply de seguidor'}, token2)
    ok('follower can reply followers post', s==201, s)
    s, lkn = api('POST', f'/posts/{fid}/like', {}, token=None)
    ok('unauth cannot like followers post', s==401, s)

# logout/session invalidation
s, out = api('POST','/auth/logout', {}, token)
ok('api logout', s==200 and out.get('ok') is True, (s,out))
s, sess2 = api('GET','/session', token=token)
ok('api session invalid after logout', s==401, (s, str(sess2)[:200]))

print(f'\nResult: {passed} passed, {failed} failed')

# Run admin/setup tests
print('\n== Admin/Setup tests ==')
import subprocess as _sp
_admin = _sp.run([sys.executable, os.path.join(os.path.dirname(__file__), 'run_admin_tests.py')], cwd=ROOT)
if _admin.returncode != 0:
    failed += 1
    print('[FAIL] admin/setup tests failed')

sys.exit(1 if failed else 0)
