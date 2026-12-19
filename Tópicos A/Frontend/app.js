// Tópicos A - cliente social (leve, independente)
(function () {
  var apiBase = localStorage.getItem('topicosa.apiBase') || 'http://localhost:8000/api/v1';
  var token = localStorage.getItem('topicosa.token') || '';
  var me = null;
  var currentFeed = 'public';
  var currentView = 'feed';
  var currentThreadId = null;
  var theme = localStorage.getItem('topicosa.theme') || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');

  function $(id) { return document.getElementById(id); }
  function all(sel, ctx) { return Array.prototype.slice.call((ctx || document).querySelectorAll(sel)); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
  function fmtDate(s) { try { return new Date(s).toLocaleString('pt-BR'); } catch (e) { return s; } }
  function initials(name) { return (name || '?').trim().charAt(0).toUpperCase() || '?'; }
  function visLabel(v) { return ({public:'Pública', unlisted:'Não listada', followers:'Seguidores', direct:'Direta'})[v] || v; }

  function applyTheme() { document.documentElement.setAttribute('data-theme', theme); localStorage.setItem('topicosa.theme', theme); }
  function setMsg(id, text, kind) { var el=$(id); if(!el) return; el.textContent=text||''; el.className='msg'+(kind?' '+kind:''); }

  function api(path, opts) {
    opts = opts || {};
    var headers = {'Content-Type': 'application/json'};
    if (token) headers['Authorization'] = 'Bearer ' + token;
    return fetch(apiBase.replace(/\/$/, '') + path, { method: opts.method || 'GET', headers: headers, body: opts.body })
      .then(function (res) { return res.json().catch(function(){return {};}).then(function(data){
        if (!res.ok) { var err=data.error||{}; var e=new Error(err.message||('Erro HTTP '+res.status)); e.status=res.status; throw e; }
        return data;
      }); });
  }

  function showView(name) {
    try { if(name==='notifications') loadNotifications(); if(name==='settings'){ loadDrafts(); loadCollections(); } } catch(e){}
    currentView = name;
    all('.view').forEach(function(v){ v.classList.add('hidden'); });
    var el = $('view-' + name); if (el) el.classList.remove('hidden');
    all('.nav-item[data-view]').forEach(function(b){ b.classList.toggle('active', b.getAttribute('data-view')===name); });
    all('.mobile-nav-item[data-view]').forEach(function(b){ b.classList.toggle('active', b.getAttribute('data-view')===name); });
    var titles = { feed:['Início','Veja o que está acontecendo no Sociverso.'], profile:['Perfil','Suas informações no Sociverso.'], people:['Pessoas','Encontre perfis pelo handle do Sociverso.'], settings:['Configurações','Instância e conta.'], thread:['Publicação','Conversa e respostas.'] };
    var t = titles[name] || titles.feed;
    $('page-title').textContent = t[0]; $('page-sub').textContent = t[1];
    if (name === 'feed') loadFeed();
    if (name === 'profile') renderProfile();
    if (name === 'settings') loadInstance();
    if (name === 'thread' && currentThreadId) loadThread(currentThreadId);
    if (name === 'admin') loadAdminAll();
  }

  function updateAuthUI() {
    var authed = !!me;
    $('composer').classList.toggle('hidden', !authed);
    $('btn-logout').classList.toggle('hidden', !authed);
    $('auth-logged-out').classList.toggle('hidden', authed);
    $('auth-logged-in').classList.toggle('hidden', !authed);
    $('profile-guest').classList.toggle('hidden', authed);
    $('profile-auth').classList.toggle('hidden', !authed);
    $('side-name').textContent = authed ? me.display_name : 'Visitante';
    $('side-handle').textContent = authed ? me.handle : 'Não autenticado';
    $('side-avatar').textContent = authed ? initials(me.display_name) : '?';
    $('composer-avatar').textContent = authed ? initials(me.display_name) : '?';
    if (authed) {
      $('auth-name').textContent = me.display_name;
      $('auth-handle').textContent = me.handle;
      $('rail-profile').innerHTML = '<div style="font-weight:700;color:var(--page-foreground)">' + esc(me.display_name) + '</div>' +
        '<div class="muted small" style="margin-top:4px;word-break:break-word">' + esc(me.handle) + '</div>' +
        '<div class="muted small" style="margin-top:10px">' + (me.followers_count||0) + ' seguidores · ' + (me.following_count||0) + ' seguindo</div>';
    } else {
      $('rail-profile').innerHTML = '<p class="muted">Entre para ver seu resumo.</p>';
    }
    var trf = $('thread-reply-form'); var trg = $('thread-reply-guest');
    if (trf) trf.classList.toggle('hidden', !authed);
    if (trg) trg.classList.toggle('hidden', authed);
  }

  function renderProfile() {
    if (!me) return;
    $('my-name').textContent = me.display_name;
    $('my-handle').textContent = me.handle;
    $('my-summary').textContent = me.summary || 'Sem bio ainda.';
    $('my-avatar').textContent = initials(me.display_name);
    $('my-followers').textContent = me.followers_count || 0;
    $('my-following').textContent = me.following_count || 0;
    $('edit-name').value = me.display_name || '';
    $('edit-summary').value = me.summary || '';
  }

  function loadInstance() {
    var info = $('instance-info'); info.textContent = 'Carregando...';
    var base = apiBase.replace(/\/api\/v1$/, '');
    fetch(base + '/.well-known/sociverso').then(function(r){return r.json();}).then(function(doc){
      var text = (doc.server && doc.server.name ? doc.server.name : 'Sociverso') + ' · ' + (doc.server && doc.server.domain ? doc.server.domain : '') + ' · ' + (doc.version || '');
      info.textContent = text; $('rail-instance').textContent = text;
    }).catch(function(){ info.textContent = 'Não foi possível carregar a descoberta da instância.'; $('rail-instance').textContent = 'Instância indisponível.'; });
  }

  function loadMyProfile() {
    if (!token) return Promise.resolve();
    return api('/profile').then(function(data){ me=data.profile; updateAuthUI(); renderProfile(); }).catch(function(){});
  }

  function restoreSession() {
    if (!token) { updateAuthUI(); loadFeed(); return; }
    api('/session').then(function(data){ me=data.actor; localStorage.setItem('topicosa.token', token); updateAuthUI(); return loadMyProfile(); })
      .then(function(){ return checkAdmin(); }).then(function(){ loadFeed(); })
      .catch(function(){ token=''; me=null; localStorage.removeItem('topicosa.token'); updateAuthUI(); loadFeed(); });
  }

  function doRegister(e){ e.preventDefault(); setMsg('auth-msg','Criando conta...','');
    var username=$('reg-username').value.trim(); var display_name=$('reg-display').value.trim()||username; var password=$('reg-password').value;
    api('/auth/register',{method:'POST',body:JSON.stringify({username:username,display_name:display_name,password:password})})
      .then(function(){ setMsg('auth-msg','Conta criada. Agora você pode entrar.','ok'); $('login-account').value=username; $('login-password').value=password; setAuthMode('login'); })
      .catch(function(err){ setMsg('auth-msg', err.message, 'error'); });
  }
  function doLogin(e){ e.preventDefault(); setMsg('auth-msg','Entrando...','');
    var account=$('login-account').value.trim(); var password=$('login-password').value;
    api('/auth/login',{method:'POST',body:JSON.stringify({account:account,password:password,client:{name:'Tópicos A',version:'0.1.0'}})})
      .then(function(data){ token=data.session.token; me=data.actor; localStorage.setItem('topicosa.token',token); setMsg('auth-msg','Login realizado.','ok'); updateAuthUI(); return loadMyProfile(); })
      .then(function(){ return checkAdmin(); }).then(function(){ showView('feed'); })
      .catch(function(err){ setMsg('auth-msg', err.message, 'error'); });
  }
  function doLogout(){ api('/auth/logout',{method:'POST',body:'{}'}).catch(function(){}).then(function(){ token=''; me=null; localStorage.removeItem('topicosa.token'); updateAuthUI(); loadFeed(); showView('settings'); }); }
  function saveProfile(){ setMsg('profile-msg','Salvando...',''); api('/profile',{method:'PATCH',body:JSON.stringify({display_name:$('edit-name').value.trim(),summary:$('edit-summary').value.trim()})})
    .then(function(data){ me=data.profile; setMsg('profile-msg','Perfil salvo.','ok'); updateAuthUI(); renderProfile(); }).catch(function(err){ setMsg('profile-msg',err.message,'error'); }); }
  function createPost(){ setMsg('composer-msg','Publicando...',''); var text=$('post-text').value.trim(); var visibility=$('post-visibility').value;
    api('/posts',{method:'POST',body:JSON.stringify({text:text,visibility:visibility})})
      .then(function(){ $('post-text').value=''; updateCharCount(); setMsg('composer-msg','Publicação criada.','ok'); loadFeed(); loadMyProfile(); })
      .catch(function(err){ setMsg('composer-msg',err.message,'error'); }); }
  function updateCharCount(){ $('char-count').textContent = ($('post-text').value||'').length + '/5000'; }

  function postActionBar(p) {
    var c = p.counts || {likes:0,reposts:0,replies:0};
    var liked = !!p.liked_by_me; var reposted = !!p.reposted_by_me; var faved = !!p.favorited_by_me;
    var canOwner = me && me.handle === p.actor;
    return '<div class="post-actions">' +
      '<button class="action-btn" data-open="'+esc(p.id)+'" type="button" title="Responder">?? <span>'+c.replies+'</span></button>' +
      '<button class="action-btn'+(reposted?' active':'')+'" data-repost="'+esc(p.id)+'" data-state="'+(reposted?'1':'0')+'" type="button" title="Repostar">?? <span>'+c.reposts+'</span></button>' +
      '<button class="action-btn'+(liked?' active':'')+'" data-like="'+esc(p.id)+'" data-state="'+(liked?'1':'0')+'" type="button" title="Curtir">? <span>'+c.likes+'</span></button>' +
      '<button class="action-btn'+(faved?' active':'')+'" data-fav="'+esc(p.id)+'" data-state="'+(faved?'1':'0')+'" type="button" title="Favoritar">?</button>' +
      '<button class="action-btn" data-bookmark="'+esc(p.id)+'" type="button" title="Salvar em cole??o">??</button>' +
      '<button class="action-btn" data-quote="'+esc(p.id)+'" type="button" title="Citar">?</button>' +
      (canOwner ? '<button class="action-btn" data-edit="'+esc(p.id)+'" type="button" title="Editar">?</button>' : '') +
      (canOwner ? '<button class="action-btn" data-pin="'+esc(p.id)+'" type="button" title="Fixar">??</button>' : '') +
      (canOwner ? '<button class="action-btn danger" data-del="'+esc(p.id)+'" type="button" title="Excluir">??</button>' : '') +
    '</div>';
  }

  function postHtml(p, opts) {
    opts = opts || {};
    var name = (p.actor_profile && p.actor_profile.display_name) || p.actor;
    var reply = p.in_reply_to ? '<div class="post-replying">Em resposta a uma publicação</div>' : '';
    var clickable = opts.clickable !== false;
    var html = '<article class="post'+(clickable?' clickable':'')+'" data-post-id="'+esc(p.id)+'">';
    html += '<div class="post-head">';
    html += '<div class="post-avatar-col"><div class="avatar">'+esc(initials(name))+'</div></div>';
    html += '<div class="post-content">';
    html += '<div class="post-top"><div class="post-meta"><span class="post-author">'+esc(name)+'</span><span class="post-handle">'+esc(p.actor)+'</span><span class="post-dot">·</span><span class="post-time">'+esc(fmtDate(p.created_at))+'</span></div></div>';
    html += reply;
    html += '<p class="post-text">'+esc((p.content && p.content.text) || '')+'</p>';
    html += '<div class="post-footer"><span class="badge">'+esc(visLabel(p.visibility))+'</span></div>';
    html += postActionBar(p);
    html += '</div></div></article>';
    return html;
  }

  function bindPostActions(container, refresh) {
    all('[data-like]', container).forEach(function(btn){ btn.addEventListener('click', function(e){ e.stopPropagation(); if(!token){ alert('Entre para curtir.'); return; }
      var id=btn.getAttribute('data-like'); var on=btn.getAttribute('data-state')==='1';
      api('/posts/'+encodeURIComponent(id)+'/like', {method: on?'DELETE':'POST', body:'{}'}).then(function(){ refresh(); }).catch(function(err){ alert(err.message); });
    }); });
    all('[data-repost]', container).forEach(function(btn){ btn.addEventListener('click', function(e){ e.stopPropagation(); if(!token){ alert('Entre para repostar.'); return; }
      var id=btn.getAttribute('data-repost'); var on=btn.getAttribute('data-state')==='1';
      api('/posts/'+encodeURIComponent(id)+'/repost', {method: on?'DELETE':'POST', body:'{}'}).then(function(){ refresh(); }).catch(function(err){ alert(err.message); });
    }); });
    all('[data-edit]', container).forEach(function(btn){ btn.addEventListener('click', function(e){ e.stopPropagation(); if(!token) return;
      var id=btn.getAttribute('data-edit'); var t=prompt('Editar publica??o (novo texto):'); if(t==null) return;
      api('/posts/'+encodeURIComponent(id), {method:'PATCH', body:JSON.stringify({text:t})}).then(function(){ refresh(); }).catch(function(err){ alert(err.message); });
    }); });
    all('[data-bookmark]', container).forEach(function(btn){ btn.addEventListener('click', function(e){ e.stopPropagation(); if(!token){ alert('Entre para salvar.'); return; }
      var id=btn.getAttribute('data-bookmark'); var cid=prompt('ID da cole??o (veja em Configura??es > Cole??es):'); if(!cid) return;
      api('/collections/'+encodeURIComponent(cid.trim())+'/items', {method:'POST', body:JSON.stringify({post_id:id})}).then(function(){ alert('Salvo na cole??o.'); }).catch(function(err){ alert(err.message); });
    }); });
    all('[data-quote]', container).forEach(function(btn){ btn.addEventListener('click', function(e){ e.stopPropagation(); if(!token){ alert('Entre para citar.'); return; }
      var id=btn.getAttribute('data-quote'); var t=prompt('Coment?rio da cita??o:'); if(t==null) return;
      api('/posts', {method:'POST', body:JSON.stringify({text:t, visibility:'public', quote_of:id})}).then(function(){ refresh(); }).catch(function(err){ alert(err.message); });
    }); });
    all('[data-pin]', container).forEach(function(btn){ btn.addEventListener('click', function(e){ e.stopPropagation(); if(!token) return;
      var id=btn.getAttribute('data-pin');
      api('/posts/'+encodeURIComponent(id)+'/pin', {method:'POST', body:'{}'}).then(function(){ alert('Publica??o fixada.'); refresh(); }).catch(function(err){
        api('/posts/'+encodeURIComponent(id)+'/pin', {method:'DELETE'}).then(function(){ alert('Publica??o desafixada.'); refresh(); }).catch(function(err2){ alert(err.message); });
      });
    }); });
    all('[data-vote-post]', container).forEach(function(btn){ btn.addEventListener('click', function(e){ e.stopPropagation(); if(!token){ alert('Entre para votar.'); return; }
      var id=btn.getAttribute('data-vote-post'); var idx=parseInt(btn.getAttribute('data-vote-idx'),10);
      api('/posts/'+encodeURIComponent(id)+'/vote', {method:'POST', body:JSON.stringify({option_index:idx})}).then(function(){ refresh(); }).catch(function(err){ alert(err.message); });
    }); });
    all('[data-close-poll]', container).forEach(function(btn){ btn.addEventListener('click', function(e){ e.stopPropagation(); if(!token) return;
      var id=btn.getAttribute('data-close-poll'); if(!confirm('Encerrar enquete?')) return;
      api('/posts/'+encodeURIComponent(id)+'/poll/close', {method:'POST', body:'{}'}).then(function(){ refresh(); }).catch(function(err){ alert(err.message); });
    }); });
    all('[data-fav]', container).forEach(function(btn){ btn.addEventListener('click', function(e){ e.stopPropagation(); if(!token){ alert('Entre para favoritar.'); return; }
      var id=btn.getAttribute('data-fav'); var on=btn.getAttribute('data-state')==='1';
      api('/posts/'+encodeURIComponent(id)+'/favorite', {method: on?'DELETE':'POST', body:'{}'}).then(function(){ refresh(); }).catch(function(err){ alert(err.message); });
    }); });
    all('[data-del]', container).forEach(function(btn){ btn.addEventListener('click', function(e){ e.stopPropagation(); var id=btn.getAttribute('data-del'); if(!confirm('Excluir esta publicação?')) return;
      api('/posts/'+encodeURIComponent(id), {method:'DELETE'}).then(function(){ refresh(); loadMyProfile(); }).catch(function(err){ alert(err.message); });
    }); });
    all('[data-open]', container).forEach(function(btn){ btn.addEventListener('click', function(e){ e.stopPropagation(); openThread(btn.getAttribute('data-open')); }); });
    all('.post.clickable[data-post-id]', container).forEach(function(el){ el.addEventListener('click', function(e){ if (e.target.closest('button')) return; openThread(el.getAttribute('data-post-id')); }); });
  }

  function loadFeed() {
    var list = $('feed-list'); list.innerHTML = '<div class="loading">Carregando...</div>';
    var promise;
    if (currentFeed === 'home') { if (!token) { list.innerHTML = '<div class="empty">Entre para ver sua timeline.</div>'; return; } promise = api('/timeline'); }
    else if (currentFeed === 'me') { if (!me) { list.innerHTML = '<div class="empty">Entre para ver suas publicações.</div>'; return; } promise = api('/posts?handle=' + encodeURIComponent(me.handle)); }
    else { promise = api('/timeline/public'); }
    promise.then(function(data){ var items=data.items||[]; if(!items.length){ list.innerHTML='<div class="empty">Nenhuma publicação ainda.</div>'; return; }
      list.innerHTML = items.map(function(p){ return postHtml(p,{clickable:true}); }).join('');
      bindPostActions(list, function(){ loadFeed(); });
    }).catch(function(err){ list.innerHTML = '<div class="empty">Não foi possível carregar. '+esc(err.message)+'</div>'; });
  }

  function openThread(postId){ currentThreadId = postId; showView('thread'); }
  function loadThread(postId){
    var root=$('thread-root'); var repliesEl=$('thread-replies');
    root.innerHTML='<div class="loading">Carregando...</div>'; repliesEl.innerHTML='<div class="muted small">Carregando...</div>';
    api('/posts/'+encodeURIComponent(postId)+'/thread').then(function(data){
      var ancestors = data.ancestors||[]; var post = data.post; var replies = data.replies||[];
      var html = '';
      ancestors.forEach(function(p){ html += '<div class="thread-ancestor">'+postHtml(p,{clickable:true})+'</div>'; });
      html += '<div class="thread-main">'+postHtml(post,{clickable:false})+'</div>';
      root.innerHTML = html;
      bindPostActions(root, function(){ loadThread(postId); loadFeed(); });
      if (!replies.length) { repliesEl.innerHTML = '<div class="muted small">Sem respostas ainda.</div>'; }
      else { repliesEl.innerHTML = replies.map(function(p){ return postHtml(p,{clickable:true}); }).join(''); bindPostActions(repliesEl, function(){ loadThread(postId); loadFeed(); }); }
      // setup reply form
      $('thread-reply-text').value=''; $('thread-reply-count').textContent='0/5000'; setMsg('thread-reply-msg','','');
      $('btn-thread-reply').onclick = function(){
        if(!token){ setMsg('thread-reply-msg','Entre para responder.','error'); return; }
        var text=$('thread-reply-text').value.trim(); if(!text){ setMsg('thread-reply-msg','Escreva uma resposta.','error'); return; }
        setMsg('thread-reply-msg','Enviando...','');
        api('/posts/'+encodeURIComponent(postId)+'/replies',{method:'POST',body:JSON.stringify({text:text})}).then(function(){
          $('thread-reply-text').value=''; $('thread-reply-count').textContent='0/5000'; setMsg('thread-reply-msg','Resposta publicada.','ok'); loadThread(postId); loadFeed();
        }).catch(function(err){ setMsg('thread-reply-msg', err.message, 'error'); });
      };
    }).catch(function(err){ root.innerHTML='<div class="empty">Não foi possível carregar. '+esc(err.message)+'</div>'; repliesEl.innerHTML=''; });
  }

  function lookupProfile() {
    var handle = $('lookup-handle').value.trim(); var box = $('lookup-result');
    if (!handle) { box.innerHTML = '<p class="msg error">Informe um handle para buscar.</p>'; return; }
    box.innerHTML = '<p class="muted" style="margin-top:12px">Buscando...</p>';
    api('/profiles/' + encodeURIComponent(handle)).then(function(data){
      var p=data.profile; var isMe = me && me.handle === p.handle;
      var html = '<div class="result-box">';
      html += '<div style="display:flex;gap:14px;align-items:center"><div class="avatar avatar-lg">'+esc(initials(p.display_name))+'</div><div>';
      html += '<div class="profile-name">'+esc(p.display_name)+'</div><div class="profile-handle">'+esc(p.handle)+'</div></div></div>';
      html += '<p class="profile-bio">'+esc(p.summary||'Sem bio.')+'</p>';
      html += '<div class="profile-stats"><span><strong>'+(p.followers_count||0)+'</strong> seguidores</span><span><strong>'+(p.following_count||0)+'</strong> seguindo</span></div>';
      if (!isMe && me) html += '<div class="result-actions"><button class="button small" id="btn-follow" type="button">Seguir</button><button class="button secondary small" id="btn-unfollow" type="button">Deixar de seguir</button></div>';
      else if (!me) html += '<p class="muted small" style="margin-top:14px">Entre para seguir este perfil.</p>';
      html += '</div>'; box.innerHTML = html;
      if (!isMe && me) {
        $('btn-follow').onclick = function(){ api('/follow',{method:'POST',body:JSON.stringify({target:p.handle})}).then(function(){ lookupProfile(); loadMyProfile(); }).catch(function(e){ alert(e.message); }); };
        $('btn-unfollow').onclick = function(){ api('/unfollow',{method:'POST',body:JSON.stringify({target:p.handle})}).then(function(){ lookupProfile(); loadMyProfile(); }).catch(function(e){ alert(e.message); }); };
      }
    }).catch(function(err){ box.innerHTML = '<p class="msg error">'+esc(err.message)+'</p>'; });
  }

  function setAuthMode(mode){ var login = mode === 'login'; $('form-login').classList.toggle('hidden', !login); $('form-register').classList.toggle('hidden', login); $('tab-login').classList.toggle('active', login); $('tab-register').classList.toggle('active', !login); }
  function saveApiBase(){ apiBase = $('api-base').value.trim().replace(/\/$/, ''); localStorage.setItem('topicosa.apiBase', apiBase); $('api-base').value = apiBase; loadInstance(); loadFeed(); setMsg('auth-msg','Servidor atualizado.','ok'); }

  function loadInstanceStatus(){
    return fetch(apiBase.replace(/\/$/,'') + '/api/v1/instance/status').then(r=>r.json()).then(function(d){
      window.__instanceStatus = d;
      if (!d.configured) {
        // prefill
        if ($('su_base')) $('su_base').value = apiBase.replace(/\/api\/v1$/,'');
        if ($('su_domain')) { try { $('su_domain').value = new URL($('su_base').value).host; } catch(e){} }
        showView('setup');
        var nav = $('nav-admin'); if(nav) nav.classList.add('hidden');
        return d;
      }
      return d;
    }).catch(function(){ return null; });
  }

  async function runSetup(){
    setMsg('setup-msg','Enviando setup...','');
    var payload = {
      instance:{name:$('su_inst_name').value.trim(), description:$('su_desc').value.trim(), domain:$('su_domain').value.trim(), base_url:$('su_base').value.trim(), default_language:$('su_lang').value.trim(), timezone:$('su_tz').value.trim()},
      admin:{username:$('su_admin_user').value.trim(), display_name:$('su_admin_name').value.trim()||$('su_admin_user').value.trim(), password:$('su_admin_pass').value, password_confirm:$('su_admin_pass2').value},
      settings:{public_registration:$('su_reg').checked, federation_enabled:$('su_fed').checked, public_instance:$('su_pub').checked, show_public_stats:$('su_stats').checked, max_post_chars:Number($('su_max').value||5000)}
    };
    try{
      const data = await api('/setup/complete',{method:'POST', body: JSON.stringify(payload)});
      token = data.session.token; me = data.actor; localStorage.setItem('topicosa.token', token);
      setMsg('setup-msg','Inst?ncia configurada. Setup bloqueado.','ok');
      updateAuthUI(); await checkAdmin(); showView('admin'); loadAdminAll();
    }catch(e){ setMsg('setup-msg', e.message, 'error'); }
  }

  async function checkAdmin(){
    var nav = $('nav-admin'); if(!nav) return false;
    if(!token){ nav.classList.add('hidden'); return false; }
    try{ await api('/admin/dashboard'); nav.classList.remove('hidden'); return true; }catch(e){ nav.classList.add('hidden'); return false; }
  }

  async function loadAdminDashboard(){
    try{ const d = await api('/admin/dashboard'); $('admin-dashboard').innerHTML = '<div class="grid2">' +
      Object.entries(d.dashboard).map(([k,v])=>'<div class="admin-row"><strong>'+esc(k)+'</strong><div>'+esc(String(v))+'</div></div>').join('') + '</div>'; }catch(e){ $('admin-dashboard').textContent = e.message; }
  }
  async function loadAdminUsers(){
    try{ const q=$('admin-user-q').value.trim(); const d = await api('/admin/users'+(q?'?q='+encodeURIComponent(q):'')); $('admin-users').innerHTML = (d.items||[]).map(u=>'<div class="admin-row"><div><strong>'+esc(u.display_name)+'</strong> <span class="muted">'+esc(u.handle)+'</span></div><div class="muted small">status: '+esc(u.status)+' | roles: '+esc((u.roles||[]).join(','))+' | '+esc(u.created_at)+'</div><div style="margin-top:6px;display:flex;gap:8px;flex-wrap:wrap">'+
        (u.status!=='suspended'?'<button class="button secondary small" data-suspend="'+esc(u.id)+'">Suspender</button>':'<button class="button secondary small" data-reactivate="'+esc(u.id)+'">Reativar</button>')+
        '<button class="button secondary small" data-mkadmin="'+esc(u.id)+'">Dar admin</button><button class="button secondary small" data-mkmod="'+esc(u.id)+'">Dar moderador</button></div></div>').join('') || '<div class="muted small">Nenhum usu?rio.</div>';
      $('admin-users').querySelectorAll('[data-suspend]').forEach(b=>b.onclick=async()=>{ if(!confirm('Suspender usu?rio?'))return; try{ await api('/admin/users/'+b.dataset.suspend+'/suspend',{method:'POST',body:JSON.stringify({reason:'suspenso pelo admin'})}); loadAdminUsers(); loadAdminAudit(); }catch(e){ alert(e.message);} });
      $('admin-users').querySelectorAll('[data-reactivate]').forEach(b=>b.onclick=async()=>{ try{ await api('/admin/users/'+b.dataset.reactivate+'/reactivate',{method:'POST',body:'{}'}); loadAdminUsers(); loadAdminAudit(); }catch(e){ alert(e.message);} });
      $('admin-users').querySelectorAll('[data-mkadmin]').forEach(b=>b.onclick=async()=>{ try{ await api('/admin/users/'+b.dataset.mkadmin+'/role',{method:'POST',body:JSON.stringify({role:'admin',action:'grant'})}); loadAdminUsers(); loadAdminAudit(); }catch(e){ alert(e.message);} });
      $('admin-users').querySelectorAll('[data-mkmod]').forEach(b=>b.onclick=async()=>{ try{ await api('/admin/users/'+b.dataset.mkmod+'/role',{method:'POST',body:JSON.stringify({role:'moderator',action:'grant'})}); loadAdminUsers(); loadAdminAudit(); }catch(e){ alert(e.message);} });
    }catch(e){ $('admin-users').textContent = e.message; }
  }
  async function loadAdminReports(){
    try{ const st=$('admin-report-status').value; const d=await api('/admin/reports'+(st?'?status='+encodeURIComponent(st):'')); $('admin-reports').innerHTML=(d.items||[]).map(r=>'<div class="admin-row"><div><strong>'+esc(r.target_type)+'</strong> '+esc(r.target_id)+'</div><div class="muted small">'+esc(r.status)+' ? '+esc(r.reason||'')+'</div><div class="muted small">'+esc(r.created_at)+'</div>'+(r.status==='pending'?'<div style="margin-top:6px;display:flex;gap:8px"><button class="button secondary small" data-resolve="'+esc(r.id)+'">Resolver</button><button class="button secondary small" data-reject="'+esc(r.id)+'">Rejeitar</button></div>':'')+'</div>').join('') || '<div class="muted small">Nenhuma den?ncia.</div>';
      $('admin-reports').querySelectorAll('[data-resolve]').forEach(b=>b.onclick=async()=>{ try{ await api('/admin/reports/'+b.dataset.resolve+'/resolve',{method:'POST',body:JSON.stringify({note:'Resolvida pelo admin'})}); loadAdminReports(); }catch(e){ alert(e.message);} });
      $('admin-reports').querySelectorAll('[data-reject]').forEach(b=>b.onclick=async()=>{ try{ await api('/admin/reports/'+b.dataset.reject+'/reject',{method:'POST',body:JSON.stringify({note:'Rejeitada pelo admin'})}); loadAdminReports(); }catch(e){ alert(e.message);} });
    }catch(e){ $('admin-reports').textContent = e.message; }
  }
  async function loadAdminSettings(){
    try{ const d=await api('/admin/settings'); const s=d.settings||{}; $('ad_name').value=s.instance_name||''; $('ad_desc').value=s.instance_description||''; $('ad_lang').value=s.default_language||'pt-BR'; $('ad_tz').value=s.timezone||'UTC'; $('ad_max').value=s.max_post_chars||5000; $('ad_reg').checked=!!Number(s.public_registration); $('ad_fed').checked=!!Number(s.federation_enabled); $('ad_pub').checked=!!Number(s.public_instance); $('ad_stats').checked=!!Number(s.show_public_stats); }catch(e){ setMsg('admin-settings-msg', e.message, 'error'); }
  }
  async function saveAdminSettings(){
    setMsg('admin-settings-msg','Salvando...','');
    try{ await api('/admin/settings',{method:'PATCH',body:JSON.stringify({instance_name:$('ad_name').value.trim(), instance_description:$('ad_desc').value.trim(), default_language:$('ad_lang').value.trim(), timezone:$('ad_tz').value.trim(), max_post_chars:Number($('ad_max').value||5000), public_registration:$('ad_reg').checked, federation_enabled:$('ad_fed').checked, public_instance:$('ad_pub').checked, show_public_stats:$('ad_stats').checked})}); setMsg('admin-settings-msg','Configura??es salvas.','ok'); loadAdminAudit(); }catch(e){ setMsg('admin-settings-msg', e.message, 'error'); }
  }
  async function loadAdminFederation(){ try{ const d=await api('/admin/federation'); $('admin-federation').textContent = JSON.stringify(d.federation,null,2); }catch(e){ $('admin-federation').textContent = e.message; } }
  async function loadAdminAudit(){ try{ const d=await api('/admin/audit'); $('admin-audit').innerHTML=(d.items||[]).map(a=>'<div class="admin-row"><div><strong>'+esc(a.action)+'</strong> <span class="muted small">'+esc(a.created_at)+'</span></div><div class="muted small">'+esc(a.actor_handle||'')+' ? '+esc((a.target_type||'')+' '+(a.target_handle||a.target_id||''))+'</div></div>').join('') || '<div class="muted small">Sem registros.</div>'; }catch(e){ $('admin-audit').textContent=e.message; } }
  async function loadAdminAll(){ loadAdminDashboard(); loadAdminUsers(); loadAdminReports(); loadAdminSettings(); loadAdminFederation(); loadAdminAudit(); }



  function loadNotifications(){
    if(!token) { var el=$('notifications-list'); if(el) el.innerHTML='<div class="empty-state">Entre para ver notifica??es.</div>'; return; }
    api('/notifications').then(function(data){
      var items=data.items||[]; var el=$('notifications-list'); if(!el) return;
      if(!items.length){ el.innerHTML='<div class="empty-state">Nenhuma notifica??o.</div>'; return; }
      el.innerHTML = items.map(function(n){
        var label = n.type==='mention'?'mencionou voc?':(n.type==='like'?'curtiu sua publica??o':(n.type==='repost'?'repostou sua publica??o':n.type));
        return '<div class="post" style="cursor:default"><div class="post-content"><div class="post-meta"><span class="post-author">'+esc(n.actor_handle||'')+'</span> <span>'+esc(label)+'</span> <span class="post-time">'+esc(fmtDate(n.created_at))+'</span> '+(n.read?'<span class="badge">lida</span>':'<span class="badge">nova</span>')+'</div>'+(n.object_id?'<div class="post-replying">Objeto: '+esc(n.object_id)+'</div>':'')+'<div class="post-actions"><button class="action-btn" data-notif-read="'+esc(n.id)+'" type="button">Marcar lida</button><button class="action-btn danger" data-notif-del="'+esc(n.id)+'" type="button">Excluir</button></div></div></div>';
      }).join('');
      all('[data-notif-read]', el).forEach(function(btn){ btn.addEventListener('click', function(){ api('/notifications/'+encodeURIComponent(btn.getAttribute('data-notif-read'))+'/read',{method:'POST',body:'{}'}).then(loadNotifications); }); });
      all('[data-notif-del]', el).forEach(function(btn){ btn.addEventListener('click', function(){ api('/notifications/'+encodeURIComponent(btn.getAttribute('data-notif-del')),{method:'DELETE'}).then(loadNotifications); }); });
    }).catch(function(e){ var el=$('notifications-list'); if(el) el.innerHTML='<div class="empty-state">Erro: '+esc(e.message)+'</div>'; });
  }

  function searchHashtag(){
    var q = ($('hashtag-input').value||'').trim().replace(/^#/, '');
    if(!q) return;
    api('/search/hashtag?tag='+encodeURIComponent(q)).then(function(data){
      var items=data.items||[]; var el=$('hashtag-results'); if(!el) return;
      if(!items.length){ el.innerHTML='<div class="empty-state">Nenhuma publica??o para #'+esc(q)+'</div>'; return; }
      el.innerHTML = items.map(function(p){ return postHtml(p,{clickable:true}); }).join('');
      bindPostActions(el, function(){ searchHashtag(); });
    }).catch(function(e){ var el=$('hashtag-results'); if(el) el.innerHTML='<div class="empty-state">Erro: '+esc(e.message)+'</div>'; });
  }

  function saveDraftFromComposer(){
    if(!token){ alert('Entre para salvar rascunho.'); return; }
    var text=$('post-text').value||''; var visibility=$('post-visibility').value||'public';
    api('/drafts',{method:'POST',body:JSON.stringify({text:text,visibility:visibility})}).then(function(){ setMsg('composer-msg','Rascunho salvo.','ok'); loadDrafts(); }).catch(function(e){ setMsg('composer-msg',e.message,'error'); });
  }
  function loadDrafts(){
    if(!token) return;
    api('/drafts').then(function(data){
      var items=data.items||[]; var el=$('drafts-list'); if(!el) return;
      if(!items.length){ el.innerHTML='<div class="empty-state">Nenhum rascunho.</div>'; return; }
      el.innerHTML = items.map(function(d){ return '<div class="post" style="cursor:default"><div class="post-content"><div class="post-meta"><span class="post-time">'+esc(fmtDate(d.updated_at))+'</span> <span class="badge">'+esc(d.visibility||'')+'</span></div><p class="post-text">'+esc(d.text||'')+'</p><div class="post-actions"><button class="action-btn" data-draft-load="'+esc(d.id)+'" data-draft-text="'+esc(d.text||'')+'" data-draft-vis="'+esc(d.visibility||'public')+'" type="button">Carregar</button><button class="action-btn danger" data-draft-del="'+esc(d.id)+'" type="button">Excluir</button></div></div></div>'; }).join('');
      all('[data-draft-load]', el).forEach(function(btn){ btn.addEventListener('click', function(){ $('post-text').value = btn.getAttribute('data-draft-text')||''; $('post-visibility').value = btn.getAttribute('data-draft-vis')||'public'; updateCharCount(); showView('feed'); setMsg('composer-msg','Rascunho carregado.','ok'); }); });
      all('[data-draft-del]', el).forEach(function(btn){ btn.addEventListener('click', function(){ api('/drafts/'+encodeURIComponent(btn.getAttribute('data-draft-del')),{method:'DELETE'}).then(loadDrafts); }); });
    }).catch(function(e){ var el=$('drafts-list'); if(el) el.innerHTML='<div class="empty-state">Erro: '+esc(e.message)+'</div>'; });
  }

  function loadCollections(){
    if(!token) return;
    api('/collections').then(function(data){
      var items=data.items||[]; var el=$('collections-list'); if(!el) return;
      if(!items.length){ el.innerHTML='<div class="empty-state">Nenhuma cole??o.</div>'; return; }
      el.innerHTML = items.map(function(c){ return '<div class="post" style="cursor:default"><div class="post-content"><div class="post-meta"><span class="post-author">'+esc(c.name)+'</span> <span class="post-time">'+esc(fmtDate(c.updated_at||c.created_at))+'</span></div><div class="post-actions"><button class="action-btn" data-col-open="'+esc(c.id)+'" type="button">Abrir</button><button class="action-btn" data-col-rename="'+esc(c.id)+'" type="button">Renomear</button><button class="action-btn danger" data-col-del="'+esc(c.id)+'" type="button">Excluir</button></div><div id="col-items-'+esc(c.id)+'"></div></div></div>'; }).join('');
      all('[data-col-open]', el).forEach(function(btn){ btn.addEventListener('click', function(){ openCollection(btn.getAttribute('data-col-open')); }); });
      all('[data-col-rename]', el).forEach(function(btn){ btn.addEventListener('click', function(){ var name=prompt('Novo nome:'); if(!name) return; api('/collections/'+encodeURIComponent(btn.getAttribute('data-col-rename')),{method:'PATCH',body:JSON.stringify({name:name})}).then(loadCollections); }); });
      all('[data-col-del]', el).forEach(function(btn){ btn.addEventListener('click', function(){ if(!confirm('Excluir cole??o?')) return; api('/collections/'+encodeURIComponent(btn.getAttribute('data-col-del')),{method:'DELETE'}).then(loadCollections); }); });
    }).catch(function(e){ var el=$('collections-list'); if(el) el.innerHTML='<div class="empty-state">Erro: '+esc(e.message)+'</div>'; });
  }
  function createCollection(){
    if(!token){ alert('Entre para criar cole??o.'); return; }
    var name = ($('collection-name').value||'').trim(); if(!name){ alert('Nome obrigat?rio.'); return; }
    api('/collections',{method:'POST',body:JSON.stringify({name:name})}).then(function(){ $('collection-name').value=''; loadCollections(); }).catch(function(e){ alert(e.message); });
  }
  function openCollection(id){
    api('/collections/'+encodeURIComponent(id)+'/items').then(function(data){
      var items=data.items||[]; var el=$('col-items-'+id); if(!el) return;
      if(!items.length){ el.innerHTML='<div class="empty-state">Cole??o vazia.</div>'; return; }
      el.innerHTML = items.map(function(p){ return postHtml(p,{clickable:true}); }).join('') + '<div class="muted" style="padding:8px 0">Use o bot?o de contexto do post para remover (via API: DELETE /collections/:id/items/:postId).</div>';
      bindPostActions(el, function(){ openCollection(id); });
    }).catch(function(e){ alert(e.message); });
  }
  function bind() {
    $('btn-theme').addEventListener('click', function(){ theme = theme === 'dark' ? 'light' : 'dark'; applyTheme(); });
    $('btn-open-compose').addEventListener('click', function(){ showView('feed'); var t=$('post-text'); if(t) t.focus(); });
    all('[data-view]').forEach(function(btn){ btn.addEventListener('click', function(){ showView(btn.getAttribute('data-view')); }); });
    all('[data-go]').forEach(function(btn){ btn.addEventListener('click', function(){ showView(btn.getAttribute('data-go')); }); });
    all('.tab[data-feed]').forEach(function(tab){ tab.addEventListener('click', function(){ all('.tab[data-feed]').forEach(function(t){ t.classList.remove('active'); }); tab.classList.add('active'); currentFeed = tab.getAttribute('data-feed'); loadFeed(); }); });
    $('form-login').addEventListener('submit', doLogin);
    $('form-register').addEventListener('submit', doRegister);
    $('btn-logout').addEventListener('click', doLogout);
    $('tab-login').addEventListener('click', function(){ setAuthMode('login'); });
    $('tab-register').addEventListener('click', function(){ setAuthMode('register'); });
    $('btn-save-api').addEventListener('click', saveApiBase);
    $('btn-save-profile').addEventListener('click', saveProfile);
    $('btn-post').addEventListener('click', createPost);
    $('post-text').addEventListener('input', updateCharCount);
    $('btn-lookup').addEventListener('click', lookupProfile);
    $('lookup-handle').addEventListener('keydown', function(e){ if(e.key==='Enter'){ e.preventDefault(); lookupProfile(); } });
    document.addEventListener('click', function(e){ var go=e.target.closest('[data-go]'); if(go) showView(go.getAttribute('data-go')); });
    $('btn-thread-back').addEventListener('click', function(){ showView('feed'); });
    var bn=$('btn-notif-readall'); if(bn) bn.addEventListener('click', function(){ if(!token) return; api('/notifications/read-all',{method:'POST',body:'{}'}).then(loadNotifications).catch(function(e){alert(e.message);}); });
    var bh=$('btn-search-hashtag'); if(bh) bh.addEventListener('click', searchHashtag);
    var hi=$('hashtag-input'); if(hi) hi.addEventListener('keydown', function(e){ if(e.key==='Enter'){ e.preventDefault(); searchHashtag(); }});
    var bds=$('btn-draft-save'); if(bds) bds.addEventListener('click', saveDraftFromComposer);
    var bdl=$('btn-draft-load'); if(bdl) bdl.addEventListener('click', loadDrafts);
    var bcc=$('btn-collection-create'); if(bcc) bcc.addEventListener('click', createCollection);
    var bcr=$('btn-collection-refresh'); if(bcr) bcr.addEventListener('click', loadCollections);
    const setupBtn = $('btn-run-setup'); if (setupBtn) setupBtn.addEventListener('click', runSetup);
    const bu = $('btn-admin-users'); if (bu) bu.addEventListener('click', loadAdminUsers);
    const br = $('btn-admin-reports'); if (br) br.addEventListener('click', loadAdminReports);
    const bs = $('btn-admin-save-settings'); if (bs) bs.addEventListener('click', saveAdminSettings);
    const ba = $('btn-admin-audit'); if (ba) ba.addEventListener('click', loadAdminAudit);
    $('thread-reply-text').addEventListener('input', function(){ $('thread-reply-count').textContent = ($('thread-reply-text').value||'').length + '/5000'; });
    $('api-base').value = apiBase;
  }

  applyTheme(); bind(); loadInstance(); updateAuthUI(); loadInstanceStatus().then(function(st){ if(!st || st.configured){ restoreSession(); } });
})();
