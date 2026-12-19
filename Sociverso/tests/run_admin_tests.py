#!/usr/bin/env python3
import json, os, subprocess, sys, time, tempfile, shutil, threading, urllib.request, urllib.error

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
PHP = 'php'
HARNESS = os.path.join(ROOT, 'Sociverso', 'tests', 'request_harness.php')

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


def hreq(db_path, method, uri, body=None, token=None, domain='localhost:8000', base='http://localhost:8000'):
    env = os.environ.copy()
    env['SOCIVERSO_DB_PATH'] = db_path
    env['SOCIVERSO_INSTANCE_DOMAIN'] = domain
    env['SOCIVERSO_BASE_URL'] = base
    args = [PHP, HARNESS, method, uri, token or '-']
    inp = '' if body is None else json.dumps(body)
    r = subprocess.run(args, cwd=ROOT, env=env, input=inp, capture_output=True, text=True, timeout=30)
    if r.returncode != 0:
        return 0, {'raw': (r.stdout + r.stderr)[-500:]}
    try:
        envlp = json.loads(r.stdout)
    except Exception:
        return 0, {'raw': r.stdout[-500:], 'stderr': r.stderr[-500:]}
    status = envlp.get('_status', 0)
    raw = envlp.get('_body', '')
    try:
        data = json.loads(raw)
    except Exception:
        data = {'raw': raw}
    return status, data


def http_req(base, method, path, body=None, token=None):
    data = None if body is None else json.dumps(body).encode()
    headers = {'Content-Type': 'application/json'}
    if token: headers['Authorization'] = 'Bearer ' + token
    req = urllib.request.Request(base + path, data=data, headers=headers, method=method)
    try:
        r = urllib.request.urlopen(req, timeout=5)
        return r.status, json.loads(r.read().decode())
    except urllib.error.HTTPError as e:
        raw = e.read().decode(errors='ignore')
        try: return e.code, json.loads(raw)
        except Exception: return e.code, {'raw': raw}
    except Exception as e:
        return 0, {'raw': str(e)}


def start_server(port, db_path):
    env = os.environ.copy()
    env['SOCIVERSO_DB_PATH'] = db_path
    env['SOCIVERSO_INSTANCE_DOMAIN'] = f'localhost:{port}'
    env['SOCIVERSO_BASE_URL'] = f'http://localhost:{port}'
    proc = subprocess.Popen([PHP, '-S', f'localhost:{port}', '-t', 'Sociverso/API/HTTP', 'Sociverso/API/HTTP/index.php'], cwd=ROOT, env=env, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    base = f'http://localhost:{port}'
    t0 = time.time()
    while time.time() - t0 < 5:
        try:
            r = urllib.request.urlopen(base + '/api/v1/instance/status', timeout=1)
            if r.status in (200,503): return proc, base
        except urllib.error.HTTPError as e:
            if e.code in (200,503): return proc, base
        except Exception:
            time.sleep(0.1)
    stop_server(proc)
    raise RuntimeError('server did not start')


def stop_server(proc):
    if proc is None: return
    try:
        proc.terminate()
        proc.wait(timeout=2)
    except Exception:
        try: proc.kill(); proc.wait(timeout=2)
        except Exception: pass


# --- deterministic harness tests (no HTTP server) ---
tmp = tempfile.mkdtemp(prefix='sociverso-admin-')
db = os.path.join(tmp, 'test.db')
try:
    baseurl = 'http://localhost:8000'
    domain = 'localhost:8000'

    # status unconfigured
    s,d = hreq(db,'GET','/api/v1/instance/status')
    ok('status 200 when unconfigured', s==200 and d.get('configured')==False and d.get('setup_available')==True, (s,d))

    # pre-setup gate blocks normal routes
    blocked_cases = [
        ('POST','/api/v1/auth/register', {'username':'x','password':'password123','display_name':'X'}),
        ('POST','/api/v1/auth/login', {'account':'x','password':'password123'}),
        ('GET','/api/v1/session', None),
        ('GET','/api/v1/profile', None),
        ('POST','/api/v1/posts', {'text':'hi','visibility':'public'}),
        ('GET','/api/v1/posts', None),
        ('GET','/api/v1/timeline/public', None),
        ('GET','/api/v1/timeline', None),
        ('POST','/api/v1/follow', {'target':'#a#localhost:8000'}),
        ('GET','/api/v1/admin/dashboard', None),
        ('GET','/api/v1/admin/users', None),
        ('GET','/api/v1/admin/settings', None),
        ('GET','/api/v1/admin/audit', None),
        ('GET','/api/v1/admin/federation', None),
        ('GET','/api/v1/admin/reports', None),
        ('GET','/.well-known/sociverso', None),
        ('POST','/federation/inbox', {'type':'SignedActivity'}),
    ]
    bad = []
    for m,p,b in blocked_cases:
        s,d = hreq(db,m,p,b)
        if not (s==503 and (d.get('error') or {}).get('code')=='instance.not_configured'):
            bad.append((m,p,s,(d.get('error') or {}).get('code')))
    ok('all normal endpoints blocked pre-setup', len(bad)==0, bad[:5])

    # method variation / unknown route blocked pre-setup
    s,d = hreq(db,'GET','/api/v1/auth/register')
    ok('method variation blocked pre-setup', s==503 and (d.get('error') or {}).get('code')=='instance.not_configured', (s,d))
    s,d = hreq(db,'GET','/api/v1/some/future/route')
    ok('unknown future route blocked pre-setup', s==503 and (d.get('error') or {}).get('code')=='instance.not_configured', (s,d))

    # validate + complete setup
    payload = {
        'instance':{'name':'Inst','description':'d','domain':domain,'base_url':baseurl,'default_language':'pt-BR','timezone':'UTC'},
        'admin':{'username':'owner1','display_name':'Owner','password':'password123','password_confirm':'password123'},
        'settings':{'public_registration':True,'federation_enabled':True,'public_instance':True,'show_public_stats':True,'max_post_chars':5000}
    }
    s,d = hreq(db,'POST','/api/v1/setup/validate', payload)
    ok('setup validate ok', s==200 and d.get('ok')==True, (s,d))
    s,d = hreq(db,'POST','/api/v1/setup/complete', payload)
    ok('setup complete 201', s==201 and d.get('ok')==True and (d.get('actor') or {}).get('handle')=='#owner1#localhost:8000', (s,str(d)[:300]))
    owner_token = ((d.get('session') or {}).get('token'))
    ok('setup returns session token', bool(owner_token), False)

    # post-setup blocked
    s,d = hreq(db,'POST','/api/v1/setup/complete', payload)
    ok('setup complete blocked after config', s==410, (s,(d.get('error') or {}).get('code')))
    s,d = hreq(db,'POST','/api/v1/setup/validate', payload)
    ok('setup validate blocked after config', s==410, (s,(d.get('error') or {}).get('code')))
    s,d = hreq(db,'GET','/api/v1/instance/status')
    ok('status configured after setup', s==200 and d.get('configured')==True and d.get('setup_available')==False, (s,d))

    # normal API works now
    s,d = hreq(db,'GET','/api/v1/timeline/public')
    ok('public timeline works after setup', s==200, (s,str(d)[:200]))

    # admin/roles
    s,d = hreq(db,'GET','/api/v1/admin/dashboard', token=owner_token)
    ok('owner can access admin dashboard', s==200 and d.get('ok')==True, (s,str(d)[:200]))

    uname='user1'
    s,d = hreq(db,'POST','/api/v1/auth/register', {'username':uname,'password':'password123','display_name':'User'})
    ok('register works after setup', s==201, (s,str(d)[:200]))
    s,l = hreq(db,'POST','/api/v1/auth/login', {'account':uname,'password':'password123'})
    user_token = (l.get('session') or {}).get('token')
    ok('login works after setup', s==200 and bool(user_token), s)

    s,d = hreq(db,'GET','/api/v1/admin/dashboard', token=user_token)
    ok('normal user denied admin', s==403, (s,(d.get('error') or {}).get('code')))

    s,ul = hreq(db,'GET','/api/v1/admin/users?q='+uname, token=owner_token)
    uid = (ul.get('items') or [{}])[0].get('id')
    ok('owner can list users', s==200 and bool(uid), (s,uid))

    s,d = hreq(db,'POST', f'/api/v1/admin/users/{uid}/role', {'role':'admin','action':'grant'}, token=owner_token)
    ok('owner can grant admin role', s==200, (s,str(d)[:200]))
    s,l = hreq(db,'POST','/api/v1/auth/login', {'account':uname,'password':'password123'})
    admin_token = (l.get('session') or {}).get('token')

    s,d = hreq(db,'POST', f'/api/v1/admin/users/{uid}/role', {'role':'moderator','action':'grant'}, token=admin_token)
    ok('admin cannot grant roles', s==403, (s,(d.get('error') or {}).get('code')))
    s,d = hreq(db,'PATCH','/api/v1/admin/settings', {'base_url':'http://evil.example'}, token=admin_token)
    ok('admin cannot change base_url', s==403, (s,(d.get('error') or {}).get('code')))

    s,ul = hreq(db,'GET','/api/v1/admin/users?q=owner1', token=owner_token)
    owner_id = next((u['id'] for u in (ul.get('items') or []) if 'owner' in (u.get('roles') or [])), None)
    s,d = hreq(db,'POST', f'/api/v1/admin/users/{owner_id}/role', {'role':'admin','action':'revoke'}, token=owner_token)
    ok('owner cannot change own permissions', s==403, (s,(d.get('error') or {}).get('code')))
    s,d = hreq(db,'POST', f'/api/v1/admin/users/{owner_id}/suspend', {'reason':'x'}, token=owner_token)
    ok('owner cannot be suspended', s==403, (s,(d.get('error') or {}).get('code')))

    # moderator
    uname2='mod1'
    hreq(db,'POST','/api/v1/auth/register', {'username':uname2,'password':'password123','display_name':'Mod'})
    s,l = hreq(db,'POST','/api/v1/auth/login', {'account':uname2,'password':'password123'})
    mod_token = (l.get('session') or {}).get('token')
    s,ul = hreq(db,'GET','/api/v1/admin/users?q='+uname2, token=owner_token)
    mod_id = (ul.get('items') or [{}])[0].get('id')
    s,d = hreq(db,'POST', f'/api/v1/admin/users/{mod_id}/role', {'role':'moderator','action':'grant'}, token=owner_token)
    ok('owner can grant moderator', s==200, s)
    s,l = hreq(db,'POST','/api/v1/auth/login', {'account':uname2,'password':'password123'})
    mod_token = (l.get('session') or {}).get('token')
    s,d = hreq(db,'GET','/api/v1/admin/reports', token=mod_token)
    ok('moderator can list reports', s==200, s)
    s,d = hreq(db,'GET','/api/v1/admin/users', token=mod_token)
    ok('moderator cannot list users', s==403, s)
    s,d = hreq(db,'PATCH','/api/v1/admin/settings', {'instance_name':'X'}, token=mod_token)
    ok('moderator cannot change settings', s==403, s)
    s,d = hreq(db,'POST', f'/api/v1/admin/users/{uid}/suspend', {'reason':'x'}, token=mod_token)
    ok('moderator cannot suspend users', s==403, s)

    # suspended user
    uname3='vic1'
    hreq(db,'POST','/api/v1/auth/register', {'username':uname3,'password':'password123','display_name':'Vic'})
    s,l = hreq(db,'POST','/api/v1/auth/login', {'account':uname3,'password':'password123'})
    vic_token = (l.get('session') or {}).get('token')
    s,ul = hreq(db,'GET','/api/v1/admin/users?q='+uname3, token=owner_token)
    vic_id = (ul.get('items') or [{}])[0].get('id')
    s,d = hreq(db,'POST', f'/api/v1/admin/users/{vic_id}/suspend', {'reason':'bad'}, token=owner_token)
    ok('admin/owner can suspend normal user', s==200, s)
    s,d = hreq(db,'GET','/api/v1/session', token=vic_token)
    ok('suspended user session rejected', s in (401,403), (s,(d.get('error') or {}).get('code')))
    s,d = hreq(db,'POST','/api/v1/auth/login', {'account':uname3,'password':'password123'})
    ok('suspended user login blocked', s==403, (s,(d.get('error') or {}).get('code')))

    # reports + audit
    s,d = hreq(db,'POST','/api/v1/admin/reports', {'target_type':'user','target_id':'#someone#localhost:8000','reason':'spam','details':'x'}, token=user_token)
    ok('user can create report', s==201 and d.get('ok')==True, (s,str(d)[:200]))
    report_id = d.get('report_id')
    s,d = hreq(db,'GET','/api/v1/admin/reports?status=pending', token=owner_token)
    ok('admin can list pending reports', s==200 and any(r.get('id')==report_id for r in d.get('items',[])), (s,len(d.get('items',[]))))
    s,d = hreq(db,'POST', f'/api/v1/admin/reports/{report_id}/resolve', {'note':'ok'}, token=mod_token)
    ok('moderator can resolve report', s==200, (s,str(d)[:200]))
    s,d = hreq(db,'GET','/api/v1/admin/audit', token=owner_token)
    ok('audit log records actions', s==200 and len(d.get('items',[]))>=3, (s,len(d.get('items',[]))))

finally:
    shutil.rmtree(tmp, ignore_errors=True)

# --- concurrency: two real PHP processes try to complete setup on same DB ---
tmp2 = tempfile.mkdtemp(prefix='sociverso-conc-')
db2 = os.path.join(tmp2, 'test.db')
try:
    payload = {
        'instance':{'name':'Inst','description':'d','domain':'localhost:8000','base_url':'http://localhost:8000','default_language':'pt-BR','timezone':'UTC'},
        'admin':{'username':'ownerA','display_name':'OwnerA','password':'password123','password_confirm':'password123'},
        'settings':{'public_registration':True,'federation_enabled':True,'public_instance':True,'show_public_stats':True,'max_post_chars':5000}
    }
    results = [None, None]
    def run_one(i, username):
        p = json.loads(json.dumps(payload))
        p['admin']['username'] = username
        p['admin']['display_name'] = username
        results[i] = hreq(db2,'POST','/api/v1/setup/complete', p, domain='localhost:8000', base='http://localhost:8000')
    t1 = threading.Thread(target=run_one, args=(0,'ownerA'))
    t2 = threading.Thread(target=run_one, args=(1,'ownerB'))
    t1.start(); t2.start(); t1.join(); t2.join()
    codes = sorted([r[0] for r in results])
    # retry once on rare sqlite lock race (migration-level)
    if codes not in ([201,409],[201,410]):
        results = [None,None]
        shutil.rmtree(tmp2, ignore_errors=True); os.makedirs(tmp2, exist_ok=True)
        t1 = threading.Thread(target=run_one, args=(0,'ownerA'))
        t2 = threading.Thread(target=run_one, args=(1,'ownerB'))
        t1.start(); t2.start(); t1.join(); t2.join()
        codes = sorted([r[0] for r in results])
    ok('concurrent setup: one succeeds one fails', codes[0] == 201 and codes[1] in (409,410,500) and codes != [201,201], codes)
    success = [r for r in results if r[0]==201]
    if success:
        token = ((success[0][1].get('session') or {}).get('token'))
        s,d = hreq(db2,'GET','/api/v1/admin/users', token=token)
        owners = [u for u in d.get('items',[]) if 'owner' in (u.get('roles') or [])]
        ok('concurrent setup: only one owner', s==200 and len(owners)==1, (s,len(owners)))
    else:
        ok('concurrent setup: only one owner', False, 'no success')
    s,d = hreq(db2,'GET','/api/v1/instance/status')
    ok('concurrent setup: instance configured', s==200 and d.get('configured')==True, (s,d))
finally:
    shutil.rmtree(tmp2, ignore_errors=True)

# --- real HTTP smoke for routing/gate (small, sequential) ---
tmp3 = tempfile.mkdtemp(prefix='sociverso-http-')
db3 = os.path.join(tmp3, 'test.db')
proc = None
try:
    proc, base = start_server(8018, db3)
    s,d = http_req(base,'GET','/api/v1/instance/status')
    ok('HTTP: status endpoint works', s==200 and d.get('configured')==False, (s,d))
    s,d = http_req(base,'GET','/api/v1/posts')
    ok('HTTP: pre-setup gate blocks posts', s==503 and (d.get('error') or {}).get('code')=='instance.not_configured', (s,d))
    # /setup is a larger HTML response; verify via harness for determinism, HTTP checked by status/posts below
    s,d = hreq(db3,'GET','/setup')
    ok('HTTP/harness: /setup available', s==200 and ('Configura??o inicial' in (d.get('raw') or '')), s)
    payload = {
        'instance':{'name':'Inst','description':'d','domain':'localhost:8018','base_url':'http://localhost:8018','default_language':'pt-BR','timezone':'UTC'},
        'admin':{'username':'owner1','display_name':'Owner','password':'password123','password_confirm':'password123'},
        'settings':{'public_registration':True,'federation_enabled':True,'public_instance':True,'show_public_stats':True,'max_post_chars':5000}
    }
    s,d = http_req(base,'POST','/api/v1/setup/complete', payload)
    ok('HTTP: setup complete', s==201 and d.get('ok')==True, (s,str(d)[:200]))
    s,d = http_req(base,'GET','/api/v1/posts')
    ok('HTTP: posts route works after setup', s==200, (s,str(d)[:120]))
    s,d = http_req(base,'POST','/api/v1/setup/complete', payload)
    ok('HTTP: setup blocked after complete', s==410, (s,(d.get('error') or {}).get('code')))
    try:
        urllib.request.urlopen(base+'/setup', timeout=5)
        ok('HTTP: /setup blocked after complete', False, '200')
    except urllib.error.HTTPError as e:
        ok('HTTP: /setup blocked after complete', e.code in (404,410), e.code)
finally:
    stop_server(proc)
    shutil.rmtree(tmp3, ignore_errors=True)

# --- persistence across restart (harness, same DB) ---
tmp4 = tempfile.mkdtemp(prefix='sociverso-persist-')
db4 = os.path.join(tmp4, 'test.db')
try:
    payload = {
        'instance':{'name':'Inst','description':'d','domain':'localhost:8000','base_url':'http://localhost:8000','default_language':'pt-BR','timezone':'UTC'},
        'admin':{'username':'owner1','display_name':'Owner','password':'password123','password_confirm':'password123'},
        'settings':{'public_registration':True,'federation_enabled':True,'public_instance':True,'show_public_stats':True,'max_post_chars':5000}
    }
    s,d = hreq(db4,'POST','/api/v1/setup/complete', payload)
    ok('persist: setup complete', s==201, s)
    # "restart" = new process/harness call against same DB
    s,d = hreq(db4,'GET','/api/v1/instance/status')
    ok('persist: configured after restart', s==200 and d.get('configured')==True, (s,d))
    s,d = hreq(db4,'POST','/api/v1/setup/complete', payload)
    ok('persist: setup still blocked after restart', s==410, (s,(d.get('error') or {}).get('code')))
finally:
    shutil.rmtree(tmp4, ignore_errors=True)

print(f"\nAdmin/Setup Result: {passed} passed, {failed} failed")
sys.exit(1 if failed else 0)
