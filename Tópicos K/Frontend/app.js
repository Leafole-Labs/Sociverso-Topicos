(() => {
  'use strict';

  const CONFIG = {
    keys: { apiBase:'topicosk.apiBase', token:'topicosk.token', theme:'topicosk.theme', prefs:'topicosk.prefs' },
    defaultApiBase: 'http://localhost:8000/api/v1',
    client: { name: 'Tópicos K', version: '0.1.0' },
  };

  const $ = (id) => document.getElementById(id);
  const $$ = (sel, ctx=document) => Array.from(ctx.querySelectorAll(sel));
  const esc = (s) => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const fmtDate = (s) => { try { return new Date(s).toLocaleString('pt-BR'); } catch { return s; } };
  const visLabel = (v) => ({public:'Pública',unlisted:'Não listada',followers:'Seguidores',direct:'Direta'}[v] || v);

  class Store {
    constructor() {
      const prefs = this.loadPrefs();
      this.state = {
        apiBase: localStorage.getItem(CONFIG.keys.apiBase) || CONFIG.defaultApiBase,
        token: localStorage.getItem(CONFIG.keys.token) || '',
        me: null,
        feed: 'public',
        view: 'feed',
        theme: localStorage.getItem(CONFIG.keys.theme) || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'),
        prefs,
        posts: [],
        selectedPost: null,
        discovery: null,
      };
    }
    loadPrefs() {
      try { return Object.assign({ compact:false, inspector:true }, JSON.parse(localStorage.getItem(CONFIG.keys.prefs) || '{}')); }
      catch { return { compact:false, inspector:true }; }
    }
    get(k) { return this.state[k]; }
    set(patch) { Object.assign(this.state, patch); }
    persist() {
      localStorage.setItem(CONFIG.keys.apiBase, this.state.apiBase);
      localStorage.setItem(CONFIG.keys.theme, this.state.theme);
      localStorage.setItem(CONFIG.keys.prefs, JSON.stringify(this.state.prefs));
      if (this.state.token) localStorage.setItem(CONFIG.keys.token, this.state.token);
      else localStorage.removeItem(CONFIG.keys.token);
    }
  }

  class Api {
    constructor(store) { this.store = store; }
    base() { return this.store.get('apiBase').replace(/\/$/, ''); }
    async req(path, opts={}) {
      const headers = {'Content-Type':'application/json', ...(opts.headers||{})};
      const token = this.store.get('token');
      if (token) headers.Authorization = 'Bearer ' + token;
      const res = await fetch(this.base() + path, {...opts, headers});
      const data = await res.json().catch(() => ({}));
      if (!res.ok) { const err = data.error || {}; const e = new Error(err.message || ('Erro HTTP '+res.status)); e.status = res.status; throw e; }
      return data;
    }
    get(p) { return this.req(p); }
    post(p,b) { return this.req(p,{method:'POST',body:JSON.stringify(b||{})}); }
    patch(p,b) { return this.req(p,{method:'PATCH',body:JSON.stringify(b||{})}); }
    del(p) { return this.req(p,{method:'DELETE'}); }
    discovery() { return fetch(this.base().replace(/\/api\/v1$/,'') + '/.well-known/sociverso').then(r=>r.json()); }
  }

  class App {
    constructor() {
      this.store = new Store();
      this.api = new Api(this.store);
      this.gPending = false;
      this.gTimer = null;
      this.paletteOpen = false;
      this.paletteIndex = 0;
      this.commands = [];
    }

    init() {
      this.applyTheme();
      this.applyPrefs();
      this.bind();
      $('api-base').value = this.store.get('apiBase');
      this.updateAuthUI();
      this.loadInstance();
      this.restoreSession();
      this.routerGo('feed');
    }

    /* Theme / prefs */
    applyTheme() {
      document.documentElement.setAttribute('data-theme', this.store.get('theme'));
      localStorage.setItem(CONFIG.keys.theme, this.store.get('theme'));
    }
    toggleTheme() { this.store.set({theme: this.store.get('theme') === 'dark' ? 'light' : 'dark'}); this.store.persist(); this.applyTheme(); this.toast('composer-msg',''); }
    applyPrefs() {
      const p = this.store.get('prefs');
      document.documentElement.setAttribute('data-density', p.compact ? 'compact' : 'comfortable');
      $('pref-compact').checked = !!p.compact;
      $('pref-inspector').checked = !!p.inspector;
      const insp = $('inspector');
      insp.style.display = p.inspector ? '' : 'none';
    }
    savePrefs() {
      const prefs = { compact: $('pref-compact').checked, inspector: $('pref-inspector').checked };
      this.store.set({ prefs }); this.store.persist(); this.applyPrefs();
    }

    /* Routing */
    routerGo(name) {
      this.store.set({view:name});
      $$('.view').forEach(v => v.classList.add('hidden'));
      const el = $('view-' + name); if (el) el.classList.remove('hidden');
      $$('.nav-item[data-view]').forEach(b => b.classList.toggle('active', b.getAttribute('data-view') === name));
      const titles = { feed:['Feed','Timeline e composi??o.'], profile:['Perfil','Seu perfil no Sociverso.'], people:['Pessoas','Busca de perfis.'], server:['Servidor','Inst?ncia e conta.'], settings:['Configura??es','Prefer?ncias do cliente.'], thread:['Publica??o','Conversa e respostas.'], setup:['Setup','Configura??o inicial da inst?ncia.'], admin:['Admin','Administra??o da inst?ncia.'] };
      const t = titles[name] || titles.feed;
      const pt=$('page-title'); const ps=$('page-sub'); if(pt) pt.textContent=t[0]; if(ps) ps.textContent=t[1];
      if (name === 'feed') this.loadFeed();
      if (name === 'profile') this.renderProfile();
      if (name === 'settings' || name === 'server') this.loadInstance();
      if (name === 'thread' && this.store.get('selectedPostId')) this.loadThreadPage(this.store.get('selectedPostId'));
      if (name === 'admin') this.loadAdminAll();
    }

    /* UI helpers */
    msg(id, text, kind) { const el=$(id); if(!el) return; el.textContent=text||''; el.className='msg'+(kind?' '+kind:''); }
    updateAuthUI() {
      const me = this.store.get('me'); const authed = !!me;
      $('composer').classList.toggle('hidden', !authed);
      $('auth-logged-out').classList.toggle('hidden', authed);
      $('auth-logged-in').classList.toggle('hidden', !authed);
      $('profile-guest').classList.toggle('hidden', authed);
      $('profile-auth').classList.toggle('hidden', !authed);
      $('btn-logout').style.display = authed ? '' : 'none';
      $('session-status').textContent = authed ? me.display_name : 'offline';
      $('session-status').classList.toggle('on', authed);
      $('side-name').textContent = authed ? me.display_name : 'Visitante';
      $('side-handle').textContent = authed ? me.handle : 'não autenticado';
      if (authed) { $('auth-name').textContent = me.display_name; $('auth-handle').textContent = me.handle; }
      this.updateInspector();
    }
    renderProfile() {
      const me = this.store.get('me'); if (!me) return;
      $('my-name').textContent = me.display_name;
      $('my-handle').textContent = me.handle;
      $('my-summary').textContent = me.summary || 'Sem bio ainda.';
      $('my-followers').textContent = me.followers_count || 0;
      $('my-following').textContent = me.following_count || 0;
      $('edit-name').value = me.display_name || '';
      $('edit-summary').value = me.summary || '';
    }
    updateInspector() {
      const me = this.store.get('me');
      $('inspect-session').textContent = me ? JSON.stringify({handle:me.handle, display_name:me.display_name, id:me.id, followers:me.followers_count, following:me.following_count}, null, 2) : 'não autenticado';
      $('inspect-discovery').textContent = this.store.get('discovery') ? JSON.stringify(this.store.get('discovery'), null, 2) : 'carregando...';
      $('inspect-object').textContent = this.store.get('selectedPost') ? JSON.stringify(this.store.get('selectedPost'), null, 2) : 'Clique em um post para inspecionar.';
    }

    /* Data */
    async loadInstance() {
      $('instance-info').textContent = 'Carregando...';
      try {
        const doc = await this.api.discovery();
        this.store.set({discovery: doc});
        const text = `${(doc.server&&doc.server.name)||'Sociverso'} · ${(doc.server&&doc.server.domain)||''} · ${doc.version||''}`;
        $('instance-info').textContent = text + `\nAPI: ${(doc.server&&doc.server.api_base)||''}\nInbox: ${(doc.server&&doc.server.inbox)||''}`;
        this.updateInspector();
      } catch (e) {
        $('instance-info').textContent = 'Não foi possível carregar a descoberta da instância.';
        $('inspect-discovery').textContent = 'erro ao carregar discovery';
      }
    }
    async loadMyProfile() {
      if (!this.store.get('token')) return;
      try { const data = await this.api.get('/profile'); this.store.set({me:data.profile}); this.updateAuthUI(); this.renderProfile(); } catch {}
    }
    async restoreSession() {
      if (!this.store.get('token')) { this.updateAuthUI(); this.loadFeed(); return; }
      try {
        const data = await this.api.get('/session');
        this.store.set({me:data.actor}); this.store.persist();
        this.updateAuthUI(); await this.loadMyProfile(); this.loadFeed();
      } catch {
        this.store.set({token:'', me:null}); this.store.persist(); this.updateAuthUI(); this.loadFeed();
      }
    }

    async register(e) {
      e.preventDefault(); this.msg('auth-msg','Criando conta...','');
      const username=$('reg-username').value.trim(), display_name=$('reg-display').value.trim()||username, password=$('reg-password').value;
      try {
        await this.api.post('/auth/register',{username,display_name,password});
        this.msg('auth-msg','Conta criada. Agora você pode entrar.','ok');
        $('login-account').value=username; $('login-password').value=password; this.setAuthMode('login');
      } catch(err) { this.msg('auth-msg', err.message, 'error'); }
    }
    async login(e) {
      e.preventDefault(); this.msg('auth-msg','Entrando...','');
      try {
        const account=$('login-account').value.trim(), password=$('login-password').value;
        const data = await this.api.post('/auth/login',{account,password,client:CONFIG.client});
        this.store.set({token:data.session.token, me:data.actor}); this.store.persist();
        this.msg('auth-msg','Login realizado.','ok'); this.updateAuthUI(); await this.loadMyProfile(); this.routerGo('feed');
      } catch(err) { this.msg('auth-msg', err.message, 'error'); }
    }
    async logout() {
      try { await this.api.post('/auth/logout',{}); } catch {}
      this.store.set({token:'',me:null}); this.store.persist(); this.updateAuthUI(); this.loadFeed(); this.routerGo('settings');
    }

    saveApiBase() {
      this.store.set({apiBase:$('api-base').value.trim().replace(/\/$/,'')}); this.store.persist();
      $('api-base').value=this.store.get('apiBase'); this.loadInstance(); this.loadFeed(); this.msg('auth-msg','Servidor atualizado.','ok');
    }
    async saveProfile() {
      this.msg('profile-msg','Salvando...','');
      try {
        const data = await this.api.patch('/profile',{display_name:$('edit-name').value.trim(), summary:$('edit-summary').value.trim()});
        this.store.set({me:data.profile}); this.msg('profile-msg','Perfil salvo.','ok'); this.updateAuthUI(); this.renderProfile();
      } catch(err) { this.msg('profile-msg',err.message,'error'); }
    }
    async createPost() {
      this.msg('composer-msg','Publicando...','');
      try {
        await this.api.post('/posts',{text:$('post-text').value.trim(), visibility:$('post-visibility').value});
        $('post-text').value=''; this.updateCharCount(); this.msg('composer-msg','Publicação criada.','ok');
        await this.loadFeed(); await this.loadMyProfile();
      } catch(err) { this.msg('composer-msg',err.message,'error'); }
    }

    updateCharCount() { $('char-count').textContent = ($('post-text').value||'').length + '/5000'; }

    /* Feed */
        postHtml(p) {
      const name = (p.actor_profile && p.actor_profile.display_name) || p.actor;
      const me = this.store.get('me');
      const canDelete = me && me.handle === p.actor;
      const selected = this.store.get('selectedPost') && this.store.get('selectedPost').id === p.id;
      const c = p.counts || {likes:0,reposts:0,replies:0};
      const liked = !!p.liked_by_me;
      const reposted = !!p.reposted_by_me;
      const faved = !!p.favorited_by_me;
      const replyTo = p.in_reply_to ? `<span class="badge">resposta</span>` : '';
      const edited = p.edited_at ? `<span class="badge">editado</span>` : '';
      const quote = p.quote ? `<div class="quote-block"><div class="muted">${esc(p.quote.actor||'')}</div><div>${esc((p.quote.content&&p.quote.content.text)||'')}</div></div>` : (p.content&&p.content.quote_of ? `<div class="quote-block"><div class="muted">Cita??o</div><div>${esc(String(p.content.quote_of))}</div></div>` : '');
      let pollHtml = '';
      if (p.poll && Array.isArray(p.poll.options)) {
        const total = p.poll.total_votes||0;
        pollHtml = '<div class="poll-block">' + p.poll.options.map((opt,i)=>{
          const cnt = (p.poll.counts && p.poll.counts[i]!=null) ? p.poll.counts[i] : null;
          const pct = (cnt!=null && total>0) ? Math.round((cnt*100)/total) : 0;
          const mine = p.poll.my_vote===i;
          if (p.poll.closed || (p.poll.my_vote!==null && p.poll.my_vote!==undefined)) return `<div class="poll-option ${mine?'mine':''}">${esc(opt)} ${cnt!=null?`(${cnt} ? ${pct}%)`:''}</div>`;
          return `<button class="link-btn" data-vote-post="${esc(p.id)}" data-vote-idx="${i}" type="button">${esc(opt)}</button>`;
        }).join('') + `<div class="muted">${total} voto(s) ${p.poll.closed?'? encerrada':''} ${(me && me.handle===p.actor && !p.poll.closed)?`<button class="link-btn" data-close-poll="${esc(p.id)}" type="button">encerrar</button>`:''}</div></div>`;
      }
      const canOwner = me && me.handle === p.actor;
      return `<article class="post ${selected?'selected':''}" data-post-id="${esc(p.id)}">
        <div class="post-top">
          <div class="post-meta"><span class="post-author">${esc(name)}</span><span>${esc(p.actor)}</span><span>?</span><span>${esc(fmtDate(p.created_at))}</span><span class="badge">${esc(visLabel(p.visibility))}</span>${replyTo}${edited}</div>
          ${canOwner ? `<button class="link-btn" data-del="${esc(p.id)}" type="button">excluir</button>` : ''}
        </div>
        <p class="post-text">${esc((p.content&&p.content.text)||'')}</p>
        ${quote}
        ${pollHtml}
        <div class="post-actions">
          <button class="link-btn" data-thread="${esc(p.id)}" type="button">conversa (${c.replies})</button>
          <button class="link-btn ${reposted?'active':''}" data-repost="${esc(p.id)}" data-state="${reposted?'1':'0'}" type="button">repost (${c.reposts})</button>
          <button class="link-btn ${liked?'active':''}" data-like="${esc(p.id)}" data-state="${liked?'1':'0'}" type="button">curtir (${c.likes})</button>
          <button class="link-btn ${faved?'active':''}" data-fav="${esc(p.id)}" data-state="${faved?'1':'0'}" type="button">favoritar</button>
          <button class="link-btn" data-quote="${esc(p.id)}" type="button">citar</button>
          ${canOwner ? `<button class="link-btn" data-edit="${esc(p.id)}" type="button">editar</button>` : ''}
          ${canOwner ? `<button class="link-btn" data-pin="${esc(p.id)}" type="button">fixar</button>` : ''}
        </div>
      </article>`;
    }

    applyLocalFilters(items) {
      const q = ($('filter-text').value || '').trim().toLowerCase();
      const vis = $('filter-visibility').value;
      return items.filter(p => {
        if (vis && p.visibility !== vis) return false;
        if (q) {
          const hay = ((p.content&&p.content.text)||'') + ' ' + (p.actor||'') + ' ' + ((p.actor_profile&&p.actor_profile.display_name)||'');
          if (!hay.toLowerCase().includes(q)) return false;
        }
        return true;
      });
    }

    async loadFeed() {
      const list = $('feed-list');
      list.innerHTML = '<div class="loading">Carregando...</div>';
      const feed = this.store.get('feed');
      const me = this.store.get('me');
      try {
        let data;
        if (feed === 'home') {
          if (!this.store.get('token')) { list.innerHTML = '<div class="empty">Entre para ver sua timeline.</div>'; return; }
          data = await this.api.get('/timeline');
        } else if (feed === 'me') {
          if (!me) { list.innerHTML = '<div class="empty">Entre para ver suas publicações.</div>'; return; }
          data = await this.api.get('/posts?handle=' + encodeURIComponent(me.handle));
        } else {
          data = await this.api.get('/timeline/public');
        }
        const items = data.items || [];
        this.store.set({posts: items});
        this.renderFeed();
      } catch (err) {
        list.innerHTML = `<div class="empty">Não foi possível carregar. ${esc(err.message)}</div>`;
      }
    }

    renderFeed() {
      const list = $('feed-list');
      const items = this.applyLocalFilters(this.store.get('posts') || []);
      if (!items.length) { list.innerHTML = '<div class="empty">Nenhuma publicação encontrada (ajuste filtros ou publique algo).</div>'; return; }
      list.innerHTML = items.map(p => this.postHtml(p)).join('');
      $$('#feed-list [data-del]').forEach(btn => btn.addEventListener('click', async (e) => {
        e.stopPropagation();
        if (!confirm('Excluir esta publicação?')) return;
        try { await this.api.del('/posts/' + encodeURIComponent(btn.getAttribute('data-del'))); this.loadFeed(); this.loadMyProfile(); }
        catch (err) { alert(err.message); }
      }));
      $$('#feed-list [data-like]').forEach(btn => btn.addEventListener('click', async (e) => {
        e.stopPropagation();
        if (!this.store.get('token')) { alert('Entre para curtir.'); return; }
        const id = btn.getAttribute('data-like'); const on = btn.getAttribute('data-state')==='1';
        try { await (on ? this.api.del('/posts/'+encodeURIComponent(id)+'/like') : this.api.post('/posts/'+encodeURIComponent(id)+'/like',{})); await this.loadFeed(); await this.refreshSelected(id); }
        catch(err){ alert(err.message); }
      }));
      $$('#feed-list [data-repost]').forEach(btn => btn.addEventListener('click', async (e) => {
        e.stopPropagation();
        if (!this.store.get('token')) { alert('Entre para repostar.'); return; }
        const id = btn.getAttribute('data-repost'); const on = btn.getAttribute('data-state')==='1';
        try { await (on ? this.api.del('/posts/'+encodeURIComponent(id)+'/repost') : this.api.post('/posts/'+encodeURIComponent(id)+'/repost',{})); await this.loadFeed(); await this.refreshSelected(id); }
        catch(err){ alert(err.message); }
      }));
      $$('#feed-list [data-fav]').forEach(btn => btn.addEventListener('click', async (e) => {
        e.stopPropagation();
        if (!this.store.get('token')) { alert('Entre para favoritar.'); return; }
        const id = btn.getAttribute('data-fav'); const on = btn.getAttribute('data-state')==='1';
        try { await (on ? this.api.del('/posts/'+encodeURIComponent(id)+'/favorite') : this.api.post('/posts/'+encodeURIComponent(id)+'/favorite',{})); await this.loadFeed(); }
        catch(err){ alert(err.message); }
      }));
      $$('#feed-list [data-edit]').forEach(btn => btn.addEventListener('click', async (e) => {
        e.stopPropagation(); if (!this.store.get('token')) return;
        const id = btn.getAttribute('data-edit'); const t = prompt('Editar publica??o:'); if (t==null) return;
        try { await this.api.patch('/posts/'+encodeURIComponent(id), {text:t}); await this.loadFeed(); } catch(err){ alert(err.message); }
      }));
      $$('#feed-list [data-quote]').forEach(btn => btn.addEventListener('click', async (e) => {
        e.stopPropagation(); if (!this.store.get('token')) { alert('Entre para citar.'); return; }
        const id = btn.getAttribute('data-quote'); const t = prompt('Coment?rio da cita??o:'); if (t==null) return;
        try { await this.api.post('/posts', {text:t, visibility:'public', quote_of:id}); await this.loadFeed(); } catch(err){ alert(err.message); }
      }));
      $$('#feed-list [data-pin]').forEach(btn => btn.addEventListener('click', async (e) => {
        e.stopPropagation(); if (!this.store.get('token')) return;
        const id = btn.getAttribute('data-pin');
        try { await this.api.post('/posts/'+encodeURIComponent(id)+'/pin',{}); alert('Fixado.'); await this.loadFeed(); }
        catch(err){ try { await this.api.del('/posts/'+encodeURIComponent(id)+'/pin'); alert('Desafixado.'); await this.loadFeed(); } catch(e2){ alert(err.message); } }
      }));
      $$('#feed-list [data-vote-post]').forEach(btn => btn.addEventListener('click', async (e) => {
        e.stopPropagation(); if (!this.store.get('token')) { alert('Entre para votar.'); return; }
        const id = btn.getAttribute('data-vote-post'); const idx = parseInt(btn.getAttribute('data-vote-idx'),10);
        try { await this.api.post('/posts/'+encodeURIComponent(id)+'/vote',{option_index:idx}); await this.loadFeed(); } catch(err){ alert(err.message); }
      }));
      $$('#feed-list [data-close-poll]').forEach(btn => btn.addEventListener('click', async (e) => {
        e.stopPropagation(); if (!this.store.get('token')) return;
        const id = btn.getAttribute('data-close-poll'); if(!confirm('Encerrar enquete?')) return;
        try { await this.api.post('/posts/'+encodeURIComponent(id)+'/poll/close',{}); await this.loadFeed(); } catch(err){ alert(err.message); }
      }));
      $$('#feed-list [data-thread]').forEach(btn => btn.addEventListener('click', async (e) => {
        e.stopPropagation();
        this.openThreadPage(btn.getAttribute('data-thread'));
      }));
      $$('#feed-list [data-post-id]').forEach(el => el.addEventListener('click', async (e) => {
        if (e.target.closest('button')) return;
        this.openThreadPage(el.getAttribute('data-post-id'));
      }));
    }


    openThreadPage(postId){
      const post = (this.store.get('posts')||[]).find(p => p.id === postId) || this.store.get('selectedPost') || null;
      this.store.set({selectedPostId: postId, selectedPost: post});
      this.routerGo('thread');
    }

    async loadThreadPage(postId){
      const main = $('thread-main');
      const repliesEl = $('thread-replies');
      if (main) main.innerHTML = '<div class="loading">Carregando...</div>';
      if (repliesEl) repliesEl.innerHTML = '<div class="muted small">Carregando...</div>';
      try {
        const data = await this.api.get('/posts/'+encodeURIComponent(postId)+'/thread');
        this.store.set({selectedPost: data.post, selectedThread: data, selectedPostId: postId});
        this.updateInspector(data.post);
        const ancestors = data.ancestors || [];
        let html = '';
        ancestors.forEach(p => { html += `<div class="thread-ancestor">${this.postHtml(p)}</div>`; });
        html += `<div class="thread-main-post">${this.postHtml(data.post)}</div>`;
        if (main) main.innerHTML = html;
        const replies = data.replies || [];
        if (repliesEl) repliesEl.innerHTML = replies.length ? replies.map(p => this.postHtml(p)).join('') : '<div class="muted small">Sem respostas ainda.</div>';
        const bindLocal = (container) => {
          if (!container) return;
          container.querySelectorAll('[data-like]').forEach(btn => btn.addEventListener('click', async (e) => {
            e.stopPropagation(); if (!this.store.get('token')) { alert('Entre para curtir.'); return; }
            const id = btn.getAttribute('data-like'); const on = btn.getAttribute('data-state')==='1';
            try { await (on ? this.api.del('/posts/'+encodeURIComponent(id)+'/like') : this.api.post('/posts/'+encodeURIComponent(id)+'/like',{})); await this.loadThreadPage(postId); this.loadFeed(); } catch(err){ alert(err.message); }
          }));
          container.querySelectorAll('[data-repost]').forEach(btn => btn.addEventListener('click', async (e) => {
            e.stopPropagation(); if (!this.store.get('token')) { alert('Entre para repostar.'); return; }
            const id = btn.getAttribute('data-repost'); const on = btn.getAttribute('data-state')==='1';
            try { await (on ? this.api.del('/posts/'+encodeURIComponent(id)+'/repost') : this.api.post('/posts/'+encodeURIComponent(id)+'/repost',{})); await this.loadThreadPage(postId); this.loadFeed(); } catch(err){ alert(err.message); }
          }));
          container.querySelectorAll('[data-del]').forEach(btn => btn.addEventListener('click', async (e) => {
            e.stopPropagation(); if(!confirm('Excluir esta publica??o?')) return;
            try { await this.api.del('/posts/'+encodeURIComponent(btn.getAttribute('data-del'))); this.routerGo('feed'); this.loadFeed(); } catch(err){ alert(err.message); }
          }));
          container.querySelectorAll('[data-thread]').forEach(btn => btn.addEventListener('click', (e) => { e.stopPropagation(); this.openThreadPage(btn.getAttribute('data-thread')); }));
          container.querySelectorAll('[data-post-id]').forEach(el => el.addEventListener('click', (e) => { if (e.target.closest('button')) return; this.openThreadPage(el.getAttribute('data-post-id')); }));
        };
        bindLocal(main); bindLocal(repliesEl);
        const auth = !!this.store.get('token');
        const ra = $('thread-reply-auth'); const rg = $('thread-reply-guest');
        if (ra) ra.classList.toggle('hidden', !auth);
        if (rg) rg.classList.toggle('hidden', auth);
      } catch(e) {
        if (main) main.innerHTML = `<div class="empty">N?o foi poss?vel carregar. ${esc(e.message)}</div>`;
        if (repliesEl) repliesEl.innerHTML = '';
      }
    }

    async refreshSelected(id){
      const p = (this.store.get('posts')||[]).find(x=>x.id===id);
      if (p) { this.store.set({selectedPost:p}); this.updateInspector(); }
    }

    async loadThread(postId){
      const box = $('inspect-thread');
      if (!box) return;
      box.textContent = 'Carregando thread...';
      try {
        const data = await this.api.get('/posts/'+encodeURIComponent(postId)+'/thread');
        const lines = [];
        (data.ancestors||[]).forEach(p => lines.push(`↑ ${p.actor}: ${(p.content&&p.content.text)||''}`));
        lines.push(`• ${(data.post.actor)}: ${(data.post.content&&data.post.content.text)||''}`);
        (data.replies||[]).forEach(p => lines.push(`↳ ${p.actor}: ${(p.content&&p.content.text)||''}`));
        box.textContent = lines.join('\n') || 'Sem conversa.';
        this.store.set({selectedThread:data});
        this.updateInspector(data.post);
      } catch(e) { box.textContent = 'Erro ao carregar thread: ' + e.message; }
    }

    async replySelected(){
      const sel = this.store.get('selectedPost');
      if (!sel) { this.msg('inspect-reply-msg','Selecione um post primeiro.','error'); return; }
      if (!this.store.get('token')) { this.msg('inspect-reply-msg','Entre para responder.','error'); return; }
      const text = $('inspect-reply-text').value.trim();
      if (!text) { this.msg('inspect-reply-msg','Escreva uma resposta.','error'); return; }
      this.msg('inspect-reply-msg','Enviando...','');
      try {
        await this.api.post('/posts/'+encodeURIComponent(sel.id)+'/replies', {text});
        $('inspect-reply-text').value='';
        this.msg('inspect-reply-msg','Resposta publicada.','ok');
        await this.loadFeed();
        await this.loadThread(sel.id);
      } catch(e) { this.msg('inspect-reply-msg', e.message, 'error'); }
    }

    async loadInstanceStatus(){
      try {
        const base = this.store.get('apiBase').replace(/\/$/,'');
        const r = await fetch(base + '/api/v1/instance/status');
        const d = await r.json();
        this.store.set({instanceStatus:d});
        if (!d.configured) {
          const b = $('su_base'); if (b) b.value = base.replace(/\/api\/v1$/,'');
          const dom = $('su_domain'); if (dom) { try { dom.value = new URL(b.value).host; } catch(e){} }
          this.routerGo('setup');
        }
        return d;
      } catch(e) { return null; }
    }

    async runSetup(){
      this.msg('setup-msg','Enviando setup...','');
      const payload = {
        instance:{name:$('su_inst_name').value.trim(), description:$('su_desc').value.trim(), domain:$('su_domain').value.trim(), base_url:$('su_base').value.trim(), default_language:$('su_lang').value.trim(), timezone:$('su_tz').value.trim()},
        admin:{username:$('su_admin_user').value.trim(), display_name:$('su_admin_name').value.trim()||$('su_admin_user').value.trim(), password:$('su_admin_pass').value, password_confirm:$('su_admin_pass2').value},
        settings:{public_registration:$('su_reg').checked, federation_enabled:$('su_fed').checked, public_instance:$('su_pub').checked, show_public_stats:$('su_stats').checked, max_post_chars:Number($('su_max').value||5000)}
      };
      try {
        const data = await this.api.post('/setup/complete', payload);
        localStorage.setItem('topicok.token', data.session.token);
        this.store.set({token:data.session.token, me:data.actor});
        this.msg('setup-msg','Inst?ncia configurada. Setup bloqueado.','ok');
        this.updateAuthUI();
        await this.checkAdmin();
        this.routerGo('admin');
        await this.loadAdminAll();
      } catch(e) { this.msg('setup-msg', e.message, 'error'); }
    }

    async checkAdmin(){
      const nav = $('nav-admin'); if(!nav) return false;
      if (!this.store.get('token')) { nav.classList.add('hidden'); return false; }
      try { await this.api.get('/admin/dashboard'); nav.classList.remove('hidden'); return true; } catch(e) { nav.classList.add('hidden'); return false; }
    }

    async loadAdminDashboard(){ try{ const d=await this.api.get('/admin/dashboard'); $('admin-dashboard').textContent = JSON.stringify(d.dashboard,null,2);}catch(e){ $('admin-dashboard').textContent=e.message; } }
    async loadAdminUsers(){ try{ const q=$('admin-user-q').value.trim(); const d=await this.api.get('/admin/users'+(q?'?q='+encodeURIComponent(q):'')); $('admin-users').innerHTML=(d.items||[]).map(u=>`<div class="admin-row"><strong>${esc(u.display_name)}</strong> <span class="muted">${esc(u.handle)}</span><div class="muted small">status:${esc(u.status)} roles:${esc((u.roles||[]).join(','))}</div><div style="margin-top:6px;display:flex;gap:8px;flex-wrap:wrap">${u.status!=='suspended'?`<button class="button secondary small" data-suspend="${esc(u.id)}">Suspender</button>`:`<button class="button secondary small" data-reactivate="${esc(u.id)}">Reativar</button>`}<button class="button secondary small" data-mkadmin="${esc(u.id)}">+admin</button><button class="button secondary small" data-mkmod="${esc(u.id)}">+moderador</button></div></div>`).join('')||'<div class="muted small">Nenhum.</div>';
      $('admin-users').querySelectorAll('[data-suspend]').forEach(b=>b.onclick=async()=>{ if(!confirm('Suspender?'))return; try{ await this.api.post('/admin/users/'+b.dataset.suspend+'/suspend',{reason:'suspenso'}); this.loadAdminUsers(); this.loadAdminAudit(); }catch(e){ alert(e.message);} });
      $('admin-users').querySelectorAll('[data-reactivate]').forEach(b=>b.onclick=async()=>{ try{ await this.api.post('/admin/users/'+b.dataset.reactivate+'/reactivate',{}); this.loadAdminUsers(); this.loadAdminAudit(); }catch(e){ alert(e.message);} });
      $('admin-users').querySelectorAll('[data-mkadmin]').forEach(b=>b.onclick=async()=>{ try{ await this.api.post('/admin/users/'+b.dataset.mkadmin+'/role',{role:'admin',action:'grant'}); this.loadAdminUsers(); this.loadAdminAudit(); }catch(e){ alert(e.message);} });
      $('admin-users').querySelectorAll('[data-mkmod]').forEach(b=>b.onclick=async()=>{ try{ await this.api.post('/admin/users/'+b.dataset.mkmod+'/role',{role:'moderator',action:'grant'}); this.loadAdminUsers(); this.loadAdminAudit(); }catch(e){ alert(e.message);} });
    }catch(e){ $('admin-users').textContent=e.message; } }
    async loadAdminReports(){ try{ const st=$('admin-report-status').value; const d=await this.api.get('/admin/reports'+(st?'?status='+encodeURIComponent(st):'')); $('admin-reports').innerHTML=(d.items||[]).map(r=>`<div class="admin-row"><strong>${esc(r.status)}</strong> ${esc(r.target_type)} ${esc(r.target_id)}<div class="muted small">${esc(r.reason||'')}</div>${r.status==='pending'?`<div style="margin-top:6px;display:flex;gap:8px"><button class="button secondary small" data-resolve="${esc(r.id)}">Resolver</button><button class="button secondary small" data-reject="${esc(r.id)}">Rejeitar</button></div>`:''}</div>`).join('')||'<div class="muted small">Nenhuma.</div>';
      $('admin-reports').querySelectorAll('[data-resolve]').forEach(b=>b.onclick=async()=>{ try{ await this.api.post('/admin/reports/'+b.dataset.resolve+'/resolve',{note:'Resolvida'}); this.loadAdminReports(); this.loadAdminAudit(); }catch(e){ alert(e.message);} });
      $('admin-reports').querySelectorAll('[data-reject]').forEach(b=>b.onclick=async()=>{ try{ await this.api.post('/admin/reports/'+b.dataset.reject+'/reject',{note:'Rejeitada'}); this.loadAdminReports(); this.loadAdminAudit(); }catch(e){ alert(e.message);} });
    }catch(e){ $('admin-reports').textContent=e.message; } }
    async loadAdminSettings(){ try{ const d=await this.api.get('/admin/settings'); const s=d.settings||{}; $('ad_name').value=s.instance_name||''; $('ad_desc').value=s.instance_description||''; $('ad_lang').value=s.default_language||'pt-BR'; $('ad_tz').value=s.timezone||'UTC'; $('ad_max').value=s.max_post_chars||5000; $('ad_reg').checked=!!Number(s.public_registration); $('ad_fed').checked=!!Number(s.federation_enabled); $('ad_pub').checked=!!Number(s.public_instance); $('ad_stats').checked=!!Number(s.show_public_stats); }catch(e){ this.msg('admin-settings-msg',e.message,'error'); } }
    async saveAdminSettings(){ this.msg('admin-settings-msg','Salvando...',''); try{ await this.api.patch('/admin/settings',{instance_name:$('ad_name').value.trim(), instance_description:$('ad_desc').value.trim(), default_language:$('ad_lang').value.trim(), timezone:$('ad_tz').value.trim(), max_post_chars:Number($('ad_max').value||5000), public_registration:$('ad_reg').checked, federation_enabled:$('ad_fed').checked, public_instance:$('ad_pub').checked, show_public_stats:$('ad_stats').checked}); this.msg('admin-settings-msg','Salvo.','ok'); this.loadAdminAudit(); }catch(e){ this.msg('admin-settings-msg',e.message,'error'); } }
    async loadAdminFederation(){ try{ const d=await this.api.get('/admin/federation'); $('admin-federation').textContent=JSON.stringify(d.federation,null,2);}catch(e){ $('admin-federation').textContent=e.message; } }
    async loadAdminAudit(){ try{ const d=await this.api.get('/admin/audit'); $('admin-audit').innerHTML=(d.items||[]).map(a=>`<div class="admin-row"><strong>${esc(a.action)}</strong> <span class="muted small">${esc(a.created_at)}</span><div class="muted small">${esc(a.actor_handle||'')} ? ${esc((a.target_type||'')+' '+(a.target_handle||a.target_id||''))}</div></div>`).join('')||'<div class="muted small">Sem registros.</div>'; }catch(e){ $('admin-audit').textContent=e.message; } }
    async loadAdminAll(){ await Promise.all([this.loadAdminDashboard(), this.loadAdminUsers(), this.loadAdminReports(), this.loadAdminSettings(), this.loadAdminFederation(), this.loadAdminAudit()]); }
    /* People */
    async lookupProfile() {
      const handle = $('lookup-handle').value.trim();
      const box = $('lookup-result');
      if (!handle) { box.innerHTML = '<p class="msg error">Informe um handle para buscar.</p>'; return; }
      box.innerHTML = '<p class="muted">Buscando...</p>';
      try {
        const p = (await this.api.get('/profiles/' + encodeURIComponent(handle))).profile;
        const me = this.store.get('me');
        const isMe = me && me.handle === p.handle;
        box.innerHTML = `<div class="result-box">
          <div class="profile-grid">
            <div><div class="label">Nome</div><div class="value">${esc(p.display_name)}</div></div>
            <div><div class="label">Handle</div><div class="value mono">${esc(p.handle)}</div></div>
            <div><div class="label">Seguidores</div><div class="value">${p.followers_count||0}</div></div>
            <div><div class="label">Seguindo</div><div class="value">${p.following_count||0}</div></div>
          </div>
          <div style="margin-top:10px"><div class="label">Bio</div><div class="value">${esc(p.summary||'Sem bio.')}</div></div>
          ${(!isMe && me) ? '<div class="result-actions"><button class="button small" id="btn-follow" type="button">Seguir</button><button class="button secondary small" id="btn-unfollow" type="button">Deixar de seguir</button></div>' : ''}
          ${(!me) ? '<p class="muted small" style="margin-top:10px">Entre para seguir este perfil.</p>' : ''}
        </div>`;
        if (!isMe && me) {
          $('btn-follow').onclick = async () => { try { await this.api.post('/follow',{target:p.handle}); this.lookupProfile(); this.loadMyProfile(); } catch(e){ alert(e.message);} };
          $('btn-unfollow').onclick = async () => { try { await this.api.post('/unfollow',{target:p.handle}); this.lookupProfile(); this.loadMyProfile(); } catch(e){ alert(e.message);} };
        }
      } catch(err) { box.innerHTML = `<p class="msg error">${esc(err.message)}</p>`; }
    }

    /* Command palette */
    buildCommands() {
      this.commands = [
        {name:'Ir para Início', hint:'G I', run:()=>this.routerGo('feed')},
        {name:'Ir para Perfil', hint:'G P', run:()=>this.routerGo('profile')},
        {name:'Ir para Pessoas', hint:'G E', run:()=>this.routerGo('people')},
        {name:'Ir para Servidor/Configurações', hint:'G S', run:()=>this.routerGo('settings')},
        {name:'Nova publicação (focar)', hint:'N', run:()=>{ this.routerGo('feed'); setTimeout(()=>$('post-text').focus(),50); }},
        {name:'Atualizar feed', hint:'R', run:()=>this.loadFeed()},
        {name:'Buscar pessoa', hint:'/', run:()=>{ this.routerGo('people'); setTimeout(()=>$('lookup-handle').focus(),50); }},
        {name:'Alternar tema claro/escuro', hint:'T', run:()=>this.toggleTheme()},
        {name:'Alternar densidade compacta', hint:'', run:()=>{ $('pref-compact').checked=!$('pref-compact').checked; this.savePrefs(); }},
        {name:'Mostrar/ocultar inspector', hint:'', run:()=>{ $('pref-inspector').checked=!$('pref-inspector').checked; this.savePrefs(); }},
        {name:'Salvar servidor (API base)', hint:'', run:()=>this.saveApiBase()},
        {name:'Sair da sessão', hint:'', run:()=>this.logout()},
      ];
    }
    openPalette() {
      this.buildCommands();
      this.paletteOpen = true;
      this.paletteIndex = 0;
      $('palette-overlay').classList.remove('hidden');
      $('palette-overlay').setAttribute('aria-hidden','false');
      $('palette-input').value = '';
      this.renderPalette('');
      setTimeout(()=>$('palette-input').focus(), 20);
    }
    closePalette() {
      this.paletteOpen = false;
      $('palette-overlay').classList.add('hidden');
      $('palette-overlay').setAttribute('aria-hidden','true');
    }
    filteredCommands(q) {
      q = (q||'').trim().toLowerCase();
      if (!q) return this.commands;
      return this.commands.filter(c => c.name.toLowerCase().includes(q) || (c.hint||'').toLowerCase().includes(q));
    }
    renderPalette(q) {
      const items = this.filteredCommands(q);
      this.paletteItems = items;
      if (this.paletteIndex >= items.length) this.paletteIndex = 0;
      $('palette-list').innerHTML = items.length ? items.map((c,i)=>`<div class="palette-item ${i===this.paletteIndex?'active':''}" data-pi="${i}"><span>${esc(c.name)}</span><span class="muted">${esc(c.hint||'')}</span></div>`).join('') : '<div class="palette-item"><span class="muted">Nenhum comando.</span></div>';
      $$('#palette-list [data-pi]').forEach(el => {
        el.addEventListener('mouseenter', ()=>{ this.paletteIndex = Number(el.getAttribute('data-pi')); this.renderPalette($('palette-input').value); });
        el.addEventListener('click', ()=>{ this.runPalette(this.paletteIndex); });
      });
    }
    runPalette(index) {
      const items = this.paletteItems || [];
      const cmd = items[index];
      if (!cmd) return;
      this.closePalette();
      cmd.run();
    }

    /* Bindings */
    bind() {
      $('btn-theme').addEventListener('click', ()=>this.toggleTheme());
      $('btn-refresh').addEventListener('click', ()=>this.loadFeed());
      $('btn-open-inspector')?.addEventListener('click', ()=>{ $('pref-inspector').checked=true; this.savePrefs(); });
      $('btn-close-inspector').addEventListener('click', ()=>{ $('pref-inspector').checked=false; this.savePrefs(); });
      $('pref-compact').addEventListener('change', ()=>this.savePrefs());
      $('pref-inspector').addEventListener('change', ()=>this.savePrefs());

      $$('.nav-item[data-view]').forEach(btn => btn.addEventListener('click', ()=>this.routerGo(btn.getAttribute('data-view'))));
      document.addEventListener('click', e => { const go=e.target.closest('[data-go]'); if(go) this.routerGo(go.getAttribute('data-go')); });

      $('form-login').addEventListener('submit', e=>this.login(e));
      $('form-register').addEventListener('submit', e=>this.register(e));
      $('btn-logout').addEventListener('click', ()=>this.logout());
      $('tab-login').addEventListener('click', ()=>this.setAuthMode('login'));
      $('tab-register').addEventListener('click', ()=>this.setAuthMode('register'));
      $('btn-save-api').addEventListener('click', ()=>this.saveApiBase());
      $('btn-save-profile').addEventListener('click', ()=>this.saveProfile());
      $('btn-post').addEventListener('click', ()=>this.createPost());
      $('post-text').addEventListener('input', ()=>this.updateCharCount());
      $('btn-lookup').addEventListener('click', ()=>this.lookupProfile());
      $('lookup-handle').addEventListener('keydown', e=>{ if(e.key==='Enter'){ e.preventDefault(); this.lookupProfile(); } });

      $$('.tab[data-feed]').forEach(tab => tab.addEventListener('click', () => {
        $$('.tab[data-feed]').forEach(t=>t.classList.remove('active'));
        tab.classList.add('active');
        this.store.set({feed:tab.getAttribute('data-feed')});
        this.loadFeed();
      }));
      $('filter-text').addEventListener('input', ()=>this.renderFeed());
      $('filter-visibility').addEventListener('change', ()=>this.renderFeed());

      // Palette
      $('btn-palette').addEventListener('click', ()=>this.openPalette());
      $('palette-overlay').addEventListener('click', (e)=>{ if(e.target === $('palette-overlay')) this.closePalette(); });
      $('palette-input').addEventListener('input', ()=>{ this.paletteIndex=0; this.renderPalette($('palette-input').value); });
      $('palette-input').addEventListener('keydown', (e)=>{
        const items = this.paletteItems || [];
        if (e.key === 'Escape') { e.preventDefault(); this.closePalette(); }
        if (e.key === 'ArrowDown') { e.preventDefault(); this.paletteIndex = Math.min(this.paletteIndex+1, Math.max(0,items.length-1)); this.renderPalette($('palette-input').value); }
        if (e.key === 'ArrowUp') { e.preventDefault(); this.paletteIndex = Math.max(this.paletteIndex-1, 0); this.renderPalette($('palette-input').value); }
        if (e.key === 'Enter') { e.preventDefault(); this.runPalette(this.paletteIndex); }
      });

      // Keyboard shortcuts
      document.addEventListener('keydown', (e) => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); this.paletteOpen ? this.closePalette() : this.openPalette(); return; }
        if (this.paletteOpen) return;
        const tag = (document.activeElement && document.activeElement.tagName) || '';
        const typing = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || document.activeElement?.isContentEditable;
        if (typing) { if (e.key === 'Escape') document.activeElement.blur(); return; }
        if (e.key === 'n') { e.preventDefault(); this.routerGo('feed'); setTimeout(()=>$('post-text').focus(),50); return; }
        if (e.key === '/') { e.preventDefault(); this.routerGo('people'); setTimeout(()=>$('lookup-handle').focus(),50); return; }
        if (e.key === '?') { e.preventDefault(); this.routerGo('settings'); return; }
        if (e.key.toLowerCase() === 'g') { this.gPending = true; clearTimeout(this.gTimer); this.gTimer = setTimeout(()=>{ this.gPending=false; }, 800); return; }
        if (this.gPending) {
          const k = e.key.toLowerCase();
          if (k === 'i') { this.routerGo('feed'); }
          if (k === 'p') { this.routerGo('profile'); }
          if (k === 'e') { this.routerGo('people'); }
          if (k === 's') { this.routerGo('settings'); }
          this.gPending = false; clearTimeout(this.gTimer);
        }
      });
    }

    setAuthMode(mode) {
      const login = mode === 'login';
      $('form-login').classList.toggle('hidden', !login);
      $('form-register').classList.toggle('hidden', login);
      $('tab-login').classList.toggle('active', login);
      $('tab-register').classList.toggle('active', !login);
    }
  }

  new App().init();
})();
