#!/usr/bin/env python3
"""Remove apenas posts de demonstra??o conhecidos (texto exato "Hello MVP").
Uso: python Sociverso/tools/cleanup_demo_posts.py [caminho/para/sociverso.db]
"""
import sqlite3, os, sys, json
dbp = sys.argv[1] if len(sys.argv) > 1 else os.path.join(os.path.dirname(__file__), '..', 'Database', 'sociverso.db')
dbp = os.path.abspath(dbp)
if not os.path.exists(dbp):
    print('DB n?o encontrado:', dbp); sys.exit(1)
con = sqlite3.connect(dbp)
con.execute('PRAGMA foreign_keys=OFF')
cur = con.cursor()
cur.execute("SELECT id, content_json FROM objects WHERE type='Note'")
ids=[]
for oid, cj in cur.fetchall():
    try: c=json.loads(cj or '{}')
    except Exception: c={}
    if (c.get('text') or '').strip() == 'Hello MVP':
        ids.append(oid)
for oid in ids:
    for tbl in ('likes','reposts'):
        try: cur.execute(f'DELETE FROM {tbl} WHERE object_id=?',(oid,))
        except Exception: pass
    try: cur.execute('DELETE FROM activities WHERE object_id=?',(oid,))
    except Exception: pass
    cur.execute('DELETE FROM objects WHERE id=?',(oid,))
con.commit(); con.close()
print(f'Removidos {len(ids)} posts demo "Hello MVP" de {dbp}')
