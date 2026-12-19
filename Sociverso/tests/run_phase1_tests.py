import json, os, shutil, subprocess, sys, tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PHP = shutil.which('php') or 'php'

def run_harness(db_path, method, uri, body=None, token=None):
    env = os.environ.copy()
    env['SOCIVERSO_DB_PATH'] = str(db_path)
    env['SOCIVERSO_BASE_URL'] = 'http://localhost:8000'
    env['SOCIVERSO_INSTANCE_DOMAIN'] = 'localhost:8000'
    args = [PHP, str(Path(__file__).parent / 'request_harness.php'), method, uri, token or '-']
    inp = json.dumps(body).encode('utf-8') if body is not None else b''
    proc = subprocess.run(args, input=inp, capture_output=True, env=env, cwd=str(ROOT))
    if proc.returncode != 0:
        print(proc.stdout.decode('utf-8', errors='ignore'))
        print(proc.stderr.decode('utf-8', errors='ignore'))
        raise RuntimeError('harness failed')
    out = json.loads(proc.stdout.decode('utf-8'))
    status = out.get('_status')
    raw = out.get('_body','')
    try:
        j = json.loads(raw) if raw else None
    except Exception:
        j = raw
    return status, j

passed = failed = 0
def ok(name, cond, detail=''):
    global passed, failed
    if cond:
        passed += 1
        print(f'[PASS] {name}')
    else:
        failed += 1
        print(f'[FAIL] {name} {detail}')

work = Path(tempfile.mkdtemp(prefix='sociverso-phase1-'))
try:
    db = work / 't.db'
    # setup
    payload = {
        'instance':{'name':'Test','description':'','domain':'localhost:8000','base_url':'http://localhost:8000','default_language':'pt-BR','timezone':'UTC'},
        'admin':{'username':'alice','display_name':'Alice','password':'alice12345','password_confirm':'alice12345'},
        'settings':{'public_registration':True,'federation_enabled':True,'public_instance':True,'show_public_stats':True,'max_post_chars':5000}
    }
    st, j = run_harness(db,'POST','/api/v1/setup/validate', payload)
    ok('setup validate', st==200, (st,j))
    st, j = run_harness(db,'POST','/api/v1/setup/complete', payload)
    ok('setup complete', st==201, (st,j))
    tok = ((j or {}).get('session') or {}).get('token')
    # login (also works)
    st, j = run_harness(db,'POST','/api/v1/auth/login', {'handle':'#alice#localhost:8000','password':'alice12345'})
    ok('login', st==200 and ((j.get('session') or {}).get('token') or j.get('token')), (st,j))
    tok = ((j.get('session') or {}).get('token') or j.get('token') or tok)
    # create post
    st, j = run_harness(db,'POST','/api/v1/posts', {'text':'Hello #world @x'}, tok)
    ok('create post', st==201, (st,j))
    post_id = j['post']['id']
    # edit post (PATCH) + revision
    st, j = run_harness(db,'PATCH',f'/api/v1/posts/{post_id}', {'text':'Hello #world edited'}, tok)
    ok('edit post', st==200 and j['post']['content']['text']=='Hello #world edited', (st,j))
    ok('edited_at set', j['post'].get('edited_at') is not None, j['post'])
    st, j = run_harness(db,'GET',f'/api/v1/posts/{post_id}/revisions')
    ok('revisions listed', st==200 and len(j['items'])>=1, (st,j))
    # quote
    st, j = run_harness(db,'POST','/api/v1/posts', {'text':'Quoting','quote_of':post_id}, tok)
    ok('create quote', st==201 and j['post']['content'].get('quote_of')==post_id, (st,j))
    ok('quote embedded', j['post'].get('quote') and j['post']['quote']['id']==post_id, (st,j))
    # favorite
    st, j = run_harness(db,'POST',f'/api/v1/posts/{post_id}/favorite', None, tok)
    ok('favorite', st==200, (st,j))
    st, j = run_harness(db,'GET','/api/v1/favorites', None, tok)
    ok('list favorites', st==200 and any(i['id']==post_id for i in j['items']), (st,j))
    st, j = run_harness(db,'DELETE',f'/api/v1/posts/{post_id}/favorite', None, tok)
    ok('unfavorite', st==200, (st,j))
    # drafts
    st, j = run_harness(db,'POST','/api/v1/drafts', {'text':'draft1','visibility':'public'}, tok)
    ok('create draft', st==201, (st,j))
    draft_id = j['draft']['id']
    st, j = run_harness(db,'GET','/api/v1/drafts', None, tok)
    ok('list drafts', st==200 and len(j['items'])==1, (st,j))
    st, j = run_harness(db,'PATCH',f'/api/v1/drafts/{draft_id}', {'text':'draft2'}, tok)
    ok('update draft', st==200, (st,j))
    st, j = run_harness(db,'DELETE',f'/api/v1/drafts/{draft_id}', None, tok)
    ok('delete draft', st==200, (st,j))
    st, j = run_harness(db,'GET','/api/v1/drafts', None, tok)
    ok('drafts empty', st==200 and len(j['items'])==0, (st,j))
    # collections/bookmarks
    st, j = run_harness(db,'POST','/api/v1/collections', {'name':'Ler depois'}, tok)
    ok('create collection', st==201, (st,j))
    col = j['collection']['id']
    st, j = run_harness(db,'POST',f'/api/v1/collections/{col}/items', {'post_id':post_id}, tok)
    ok('add bookmark', st==200, (st,j))
    st, j = run_harness(db,'GET',f'/api/v1/collections/{col}/items', None, tok)
    ok('list bookmarks', st==200 and any(i['id']==post_id for i in j['items']), (st,j))
    # pin
    st, j = run_harness(db,'POST',f'/api/v1/posts/{post_id}/pin', None, tok)
    ok('pin post', st==200, (st,j))
    st, j = run_harness(db,'GET','/api/v1/profiles/%23alice%23localhost%3A8000/pins')
    ok('list pins', st==200 and any(i['id']==post_id for i in j['items']), (st,j))
    st, j = run_harness(db,'DELETE',f'/api/v1/posts/{post_id}/pin', None, tok)
    ok('unpin post', st==200, (st,j))
    # hashtag search
    st, j = run_harness(db,'GET','/api/v1/search/hashtag?tag=world')
    ok('hashtag search', st==200 and any(i['id']==post_id for i in j['items']), (st,j))

    # poll create/vote/close
    st, j = run_harness(db,'POST','/api/v1/posts', {'text':'Enquete','visibility':'public','poll':{'options':['A','B'],'results_public':True}}, tok)
    ok('create poll', st==201 and j['post'].get('poll') and len(j['post']['poll']['options'])==2, (st,j))
    poll_post = j['post']['id']
    # second user
    st, j = run_harness(db,'POST','/api/v1/auth/register', {'username':'bob','password':'bob12345','display_name':'Bob'})
    ok('register bob', st in (200,201), (st,j))
    st, j = run_harness(db,'POST','/api/v1/auth/login', {'handle':'#bob#localhost:8000','password':'bob12345'})
    tok2 = ((j or {}).get('session') or {}).get('token') or (j or {}).get('token')
    ok('login bob', st==200 and bool(tok2), (st,j))
    st, j = run_harness(db,'POST',f'/api/v1/posts/{poll_post}/vote', {'option_index':1}, tok2)
    ok('vote poll', st==200, (st,j))
    st, j = run_harness(db,'POST',f'/api/v1/posts/{poll_post}/vote', {'option_index':0}, tok2)
    ok('duplicate vote blocked', st==409, (st,j))
    st, j = run_harness(db,'GET',f'/api/v1/posts/{poll_post}/poll', None, tok2)
    ok('poll results visible', st==200 and j['poll']['total_votes']==1 and j['poll']['my_vote']==1, (st,j))
    st, j = run_harness(db,'POST',f'/api/v1/posts/{poll_post}/poll/close', None, tok)
    ok('close poll by owner', st==200, (st,j))
    st, j = run_harness(db,'POST',f'/api/v1/posts/{poll_post}/vote', {'option_index':0}, tok2)
    ok('vote after close blocked', st==409, (st,j))

    # collection rename/remove item
    st, j = run_harness(db,'POST','/api/v1/collections', {'name':'C1'}, tok)
    cid = j['collection']['id']
    st, j = run_harness(db,'PATCH',f'/api/v1/collections/{cid}', {'name':'C2'}, tok)
    ok('rename collection', st==200, (st,j))
    st, j = run_harness(db,'POST',f'/api/v1/collections/{cid}/items', {'post_id':post_id}, tok)
    ok('add bookmark item', st==200, (st,j))
    st, j = run_harness(db,'DELETE',f'/api/v1/collections/{cid}/items/{post_id}', None, tok)
    ok('remove bookmark item', st==200, (st,j))
    st, j = run_harness(db,'GET',f'/api/v1/collections/{cid}/items', None, tok)
    ok('bookmark removed', st==200 and len(j['items'])==0, (st,j))

    # notifications (like creates notification for owner)
    st, j = run_harness(db,'POST',f'/api/v1/posts/{post_id}/like', None, tok2)
    ok('bob likes alice post', st==200, (st,j))
    st, j = run_harness(db,'GET','/api/v1/notifications', None, tok)
    ok('alice sees notification', st==200 and any(n['type']=='like' for n in j['items']), (st,j))
    notif_id = next((n['id'] for n in j['items'] if n['type']=='like'), None)
    st, j = run_harness(db,'POST',f'/api/v1/notifications/{notif_id}/read', None, tok)
    ok('mark notification read', st==200, (st,j))
    st, j = run_harness(db,'POST','/api/v1/notifications/read-all', None, tok)
    ok('mark all read', st==200, (st,j))

    # privacy/authz
    st, j = run_harness(db,'GET','/api/v1/drafts', None, tok2)
    ok('bob drafts isolated', st==200 and len(j['items'])==0, (st,j))
    st, j = run_harness(db,'GET','/api/v1/favorites', None, tok2)
    ok('bob favorites isolated', st==200 and len(j['items'])==0, (st,j))
    st, j = run_harness(db,'GET','/api/v1/collections', None, tok2)
    ok('bob collections isolated', st==200 and len(j['items'])==0, (st,j))
    st, j = run_harness(db,'GET','/api/v1/notifications', None, tok2)
    # bob may have his own but not alice's; ensure no alice-owned notification objects leaked except maybe none
    ok('bob notifications endpoint ok', st==200, (st,j))
    # bob cannot close alice poll
    st, j = run_harness(db,'POST',f'/api/v1/posts/{poll_post}/poll/close', None, tok2)
    ok('non-owner cannot close poll', st==403, (st,j))

    # notification prefs
    st,j = run_harness(db,'GET','/api/v1/notifications/prefs', None, tok)
    ok('get notif prefs', st==200 and j['prefs']['mention']==True, (st,j))
    st,j = run_harness(db,'PATCH','/api/v1/notifications/prefs', {'prefs':{'like':False}}, tok)
    ok('update notif prefs', st==200 and j['prefs']['like']==False, (st,j))
    # like should not notify now
    st,j = run_harness(db,'POST',f'/api/v1/posts/{post_id}/like', None, tok) # alice likes own? no; use bob
    # bob unlikes then likes again; but prefs for alice disables like
    st,j = run_harness(db,'DELETE',f'/api/v1/posts/{post_id}/like', None, tok2)
    st,j = run_harness(db,'POST',f'/api/v1/posts/{post_id}/like', None, tok2)
    st,j = run_harness(db,'GET','/api/v1/notifications', None, tok)
    like_notifs = [n for n in (j.get('items') or []) if n['type']=='like']
    ok('like notif suppressed by pref', len(like_notifs) <= 1, (st,len(like_notifs)))

    # follow notification
    st,j = run_harness(db,'POST','/api/v1/follow', {'target':'#alice#localhost:8000'}, tok2)
    ok('follow ok', st==200, (st,j))
    st,j = run_harness(db,'GET','/api/v1/notifications', None, tok)
    ok('follow notif created', st==200 and any(n['type']=='follow' for n in j['items']), (st,j))

    # reply notification
    st,j = run_harness(db,'POST',f'/api/v1/posts/{post_id}/replies', {'text':'reply from bob'}, tok2)
    ok('reply created', st==201, (st,j))
    st,j = run_harness(db,'GET','/api/v1/notifications', None, tok)
    ok('reply notif created', st==200 and any(n['type']=='reply' for n in j['items']), (st,j))

    # migration 004/005 on preexisting DB (001-003 applied)
    import sqlite3, shutil as _shutil
    pre = work / 'pre.db'
    # build a DB by applying only 001-003 manually
    conn = sqlite3.connect(str(pre))
    conn.executescript("CREATE TABLE IF NOT EXISTS _migrations (id TEXT PRIMARY KEY, applied_at TEXT NOT NULL);")
    # apply 001-003
    for mf in ['001_init.sql','002_social.sql','003_admin_setup.sql']:
        sql = (ROOT/'Sociverso'/'Database'/'migrations'/mf).read_text(encoding='utf-8')
        conn.executescript(sql)
        conn.execute("INSERT INTO _migrations(id,applied_at) VALUES(?,?)", (mf, '2026-01-01T00:00:00Z'))
    conn.commit(); conn.close()
    st, j = run_harness(pre,'GET','/api/v1/instance/status')
    ok('pre-003 db migrates to latest', st in (200,503), (st,j))
    # verify new tables exist
    conn = sqlite3.connect(str(pre))
    tables = {r[0] for r in conn.execute("SELECT name FROM sqlite_master WHERE type='table'").fetchall()}
    conn.close()
    ok('004 tables exist', 'polls' in tables and 'drafts' in tables and 'favorites' in tables and 'post_hashtags' in tables, tables)
    ok('005 table exists', 'notifications' in tables, tables)
    ok('006 table exists', 'notification_prefs' in tables, tables)

    print(f"\nPhase1 Result: {passed} passed, {failed} failed")
    sys.exit(1 if failed else 0)
finally:
    shutil.rmtree(work, ignore_errors=True)
