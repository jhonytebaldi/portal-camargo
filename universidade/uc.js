/* universidade/uc.js — utilitários comuns + player de vídeo próprio.
   Player: retoma de onde parou (entre sessões), mede o que foi REALMENTE assistido
   (trechos de 5 s — pular para o fim não conta), velocidade, legendas liga/desliga,
   capítulos e transcrição clicável. */
(function () {
  'use strict';
  const CSRF = (document.querySelector('meta[name=csrf]') || {}).content || '';
  const TRECHO = 5;

  /** POST em acao.php (ou outro endpoint). dados: objeto simples ou FormData. */
  async function ucPost(acao, dados, url) {
    const fd = dados instanceof FormData ? dados : new FormData();
    if (!(dados instanceof FormData)) for (const k in (dados || {})) {
      const v = dados[k];
      if (Array.isArray(v)) v.forEach(x => fd.append(k + '[]', x)); else if (v !== undefined && v !== null) fd.append(k, v);
    }
    if (acao) fd.set('acao', acao);
    fd.set('csrf', CSRF);
    let r, j;
    try { r = await fetch(url || '/universidade/acao.php', { method: 'POST', body: fd, credentials: 'same-origin' }); }
    catch (e) { return { ok: false, msg: 'Sem conexão. Tente de novo.' }; }
    try { j = await r.json(); } catch (e) { j = { ok: false, msg: r.status === 403 ? 'Sessão expirada. Recarregue a página.' : 'Resposta inesperada do servidor (' + r.status + ').' }; }
    return j;
  }
  function fmt(s) {
    s = Math.max(0, Math.floor(s || 0));
    const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), x = s % 60;
    return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(x).padStart(2, '0');
  }
  function guardar(k, v) { try { localStorage.setItem('uc_' + k, v); } catch (e) {} }
  function ler(k, padrao) { try { const v = localStorage.getItem('uc_' + k); return v === null ? padrao : v; } catch (e) { return padrao; } }
  window.ucPost = ucPost; window.ucFmt = fmt;

  /* ------------------------------------------------------------ abas */
  document.querySelectorAll('.uc-abas').forEach(function (abas) {
    const botoes = [...abas.querySelectorAll('button[data-aba]')];
    function abrir(nome, foco) {
      botoes.forEach(b => {
        const on = b.dataset.aba === nome;
        b.setAttribute('aria-selected', on ? 'true' : 'false'); b.tabIndex = on ? 0 : -1;
        const p = document.getElementById('aba-' + b.dataset.aba); if (p) p.hidden = !on;
        if (on && foco) b.focus();
      });
      if (history.replaceState) history.replaceState(null, '', '#' + nome);
    }
    botoes.forEach((b, i) => {
      b.addEventListener('click', () => abrir(b.dataset.aba));
      b.addEventListener('keydown', e => {
        if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') { e.preventDefault(); abrir(botoes[(i + (e.key === 'ArrowRight' ? 1 : botoes.length - 1)) % botoes.length].dataset.aba, true); }
      });
    });
    const inicial = location.hash.slice(1);
    abrir(botoes.some(b => b.dataset.aba === inicial) ? inicial : (abas.dataset.inicial || botoes[0].dataset.aba));
    window.ucAba = abrir;
    window.addEventListener('hashchange', () => { const n = location.hash.slice(1); if (botoes.some(b => b.dataset.aba === n)) abrir(n); });
  });

  /* ------------------------------------------------------------ player */
  document.querySelectorAll('.uc-player').forEach(function (box) {
    const v = box.querySelector('video');
    const item = box.dataset.item;
    const caps = JSON.parse(box.dataset.caps || '[]');
    const temLegenda = box.dataset.legenda === '1';
    let dur = parseFloat(box.dataset.dur) || 0;
    let mapa = (box.dataset.mapa || '').split('');
    const acum = {};                 // segundos tocados em cada trecho nesta sessão
    let ultimoT = null, sujo = false, ultimoEnvio = 0, pctServidor = parseInt(box.dataset.pct || '0', 10);
    const inicio = box.dataset.inicio !== '' && box.dataset.inicio !== undefined ? parseFloat(box.dataset.inicio) : null;
    const salvo = parseFloat(box.dataset.pos) || 0;

    // --- controles
    const linha = document.createElement('div'); linha.className = 'uc-linha';
    linha.setAttribute('role', 'slider'); linha.tabIndex = 0; linha.setAttribute('aria-label', 'Posição no vídeo');
    linha.innerHTML = '<div class="fundo"></div><div class="agora"></div><div class="pino"></div>';
    const ctl = document.createElement('div'); ctl.className = 'uc-ctl';
    ctl.innerHTML =
      '<button type="button" class="b-play" aria-label="Reproduzir">▶</button>' +
      '<button type="button" class="b-volta" aria-label="Voltar 10 segundos">−10s</button>' +
      '<button type="button" class="b-vai" aria-label="Avançar 10 segundos">+10s</button>' +
      '<span class="tempo">0:00 / 0:00</span><span class="esp"></span>' +
      '<label class="tempo" for="vel-' + item + '">Velocidade</label>' +
      '<select id="vel-' + item + '" class="b-vel">' + [0.75, 1, 1.25, 1.5, 1.75, 2].map(x => '<option value="' + x + '">' + String(x).replace('.', ',') + '×</option>').join('') + '</select>' +
      '<button type="button" class="b-cc" aria-pressed="false"' + (temLegenda ? '' : ' disabled title="Este vídeo ainda não tem legenda"') + '>Legendas</button>' +
      '<button type="button" class="b-som" aria-pressed="false">Som</button>' +
      '<button type="button" class="b-tela" aria-label="Tela cheia">⛶</button>';
    box.appendChild(linha); box.appendChild(ctl);
    const q = s => ctl.querySelector(s);
    const fundo = linha.querySelector('.fundo'), agora = linha.querySelector('.agora'), pino = linha.querySelector('.pino'), tempo = ctl.querySelector('.tempo');
    const assistido = document.querySelector('[data-assistido="' + item + '"]');

    function desenharVisto() {
      fundo.querySelectorAll('.visto').forEach(e => e.remove());
      const n = Math.max(1, Math.ceil(dur / TRECHO)); let i = 0;
      while (i < n) {
        if (mapa[i] !== '1') { i++; continue; }
        let j = i; while (j < n && mapa[j] === '1') j++;
        const d = document.createElement('div'); d.className = 'visto';
        d.style.left = (i / n * 100) + '%'; d.style.width = ((j - i) / n * 100) + '%'; fundo.appendChild(d); i = j;
      }
      const pct = dur ? Math.floor(mapa.filter(x => x === '1').length / n * 100) : 0;
      if (assistido) {
        const p = Math.max(pct, pctServidor);
        assistido.querySelector('i').style.width = p + '%';
        assistido.parentNode.querySelector('.txt').textContent = p + '% assistido' + (p >= 90 ? ' · concluído' : '');
        assistido.classList.toggle('ok', p >= 90);
      }
    }
    function desenharCaps() {
      linha.querySelectorAll('.cap').forEach(e => e.remove());
      if (!dur) return;
      caps.forEach(c => { if (c.t > 0 && c.t < dur) { const d = document.createElement('div'); d.className = 'cap'; d.style.left = (c.t / dur * 100) + '%'; d.title = c.titulo; linha.appendChild(d); } });
    }
    function pintar() {
      const t = v.currentTime || 0, p = dur ? Math.min(100, t / dur * 100) : 0;
      agora.style.width = p + '%'; pino.style.left = p + '%';
      tempo.textContent = fmt(t) + ' / ' + fmt(dur);
      linha.setAttribute('aria-valuemin', '0'); linha.setAttribute('aria-valuemax', String(Math.floor(dur))); linha.setAttribute('aria-valuenow', String(Math.floor(t))); linha.setAttribute('aria-valuetext', fmt(t) + ' de ' + fmt(dur));
      document.querySelectorAll('.uc-falas[data-item="' + item + '"] button').forEach(b => {
        const on = t >= parseFloat(b.dataset.t) && t < parseFloat(b.dataset.f);
        if (on !== b.classList.contains('on')) { b.classList.toggle('on', on); if (on && !v.paused) b.scrollIntoView({ block: 'nearest' }); }
      });
    }

    // --- medição do que foi assistido: só conta tempo tocado de verdade (saltos não contam)
    v.addEventListener('timeupdate', function () {
      const t = v.currentTime;
      if (ultimoT !== null && !v.paused && !v.seeking) {
        const dt = t - ultimoT;
        if (dt > 0 && dt < 1.5 * Math.max(1, v.playbackRate)) {
          const i = Math.floor(ultimoT / TRECHO);
          acum[i] = (acum[i] || 0) + dt;
          const tam = Math.min(TRECHO, Math.max(0.5, dur - i * TRECHO));
          if (mapa[i] !== '1' && acum[i] >= tam * 0.5) { while (mapa.length <= i) mapa.push('0'); mapa[i] = '1'; sujo = true; desenharVisto(); }
        }
      }
      ultimoT = t; pintar();
      if (!v.paused && Date.now() - ultimoEnvio > 10000) enviar(false);
    });
    v.addEventListener('seeking', () => { ultimoT = null; });

    function corpo() {
      const fd = new FormData();
      fd.set('acao', 'progresso'); fd.set('csrf', CSRF); fd.set('item_id', item);
      fd.set('pos', String(v.currentTime || 0)); fd.set('dur', String(dur || 0)); fd.set('mapa', mapa.map(x => x === '1' ? '1' : '0').join(''));
      return fd;
    }
    async function enviar(saindo) {
      if (!dur) return;
      ultimoEnvio = Date.now();
      if (saindo && navigator.sendBeacon) { navigator.sendBeacon('/universidade/acao.php', corpo()); return; }
      const eraSujo = sujo; sujo = false;
      const j = await ucPost(null, corpo());
      if (j && j.ok) {
        pctServidor = j.pct; desenharVisto();
        if (j.concluido && box.dataset.concluido !== '1') { box.dataset.concluido = '1'; document.dispatchEvent(new CustomEvent('uc:video-concluido', { detail: { item: item } })); }
      } else if (eraSujo) sujo = true;
    }
    v.addEventListener('pause', () => enviar(false));
    v.addEventListener('ended', () => enviar(false));
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') enviar(true); });
    window.addEventListener('pagehide', () => enviar(true));

    // --- início: duração, retomada, preferências
    function pronto() {
      if (isFinite(v.duration) && v.duration > 0) dur = v.duration;
      desenharCaps(); desenharVisto(); pintar();
      // retomada: se o trecho de 5 s em que a pessoa parou ainda não foi creditado, volta ao começo dele
      // (ela revê poucos segundos, ganha contexto e o trecho não fica perdido entre duas sessões)
      let alvo = inicio !== null ? inicio : salvo;
      if (inicio === null && mapa[Math.floor(salvo / TRECHO)] !== '1') alvo = Math.floor(salvo / TRECHO) * TRECHO;
      if (alvo > 1 && alvo < dur - 3) {
        v.currentTime = alvo;
        if (inicio === null) {
          const t = document.createElement('div'); t.className = 'uc-toast'; t.setAttribute('role', 'status');
          t.innerHTML = '<span>Retomando de ' + fmt(alvo) + '</span><button type="button">Começar do início</button>';
          t.querySelector('button').onclick = () => { v.currentTime = 0; t.remove(); };
          box.appendChild(t); setTimeout(() => t.remove(), 9000); v.addEventListener('play', () => setTimeout(() => t.remove(), 2500), { once: true });
        }
      }
    }
    if (v.readyState >= 1) pronto(); else v.addEventListener('loadedmetadata', pronto, { once: true });
    v.addEventListener('durationchange', () => { if (isFinite(v.duration) && v.duration > 0 && Math.abs(v.duration - dur) > 0.5) { dur = v.duration; desenharCaps(); desenharVisto(); pintar(); } });
    v.addEventListener('error', () => {
      const t = document.createElement('div'); t.className = 'uc-toast'; t.setAttribute('role', 'alert');
      t.textContent = 'Não foi possível carregar o vídeo. Recarregue a página; se continuar, avise quem cuida deste processo.'; box.appendChild(t);
    });

    const vel = q('.b-vel'); vel.value = ler('vel', '1'); if (!vel.value) vel.value = '1';
    v.playbackRate = parseFloat(vel.value) || 1;
    v.addEventListener('loadedmetadata', () => { v.playbackRate = parseFloat(vel.value) || 1; });
    vel.addEventListener('change', () => { v.playbackRate = parseFloat(vel.value) || 1; guardar('vel', vel.value); });

    const cc = q('.b-cc');
    function legendas(on) {
      for (const tr of v.textTracks) tr.mode = on ? 'showing' : 'hidden';
      cc.setAttribute('aria-pressed', on ? 'true' : 'false');
    }
    if (temLegenda) { legendas(ler('cc', '0') === '1'); v.textTracks.addEventListener && v.textTracks.addEventListener('addtrack', () => legendas(ler('cc', '0') === '1')); }
    cc.addEventListener('click', () => { const on = cc.getAttribute('aria-pressed') !== 'true'; legendas(on); guardar('cc', on ? '1' : '0'); });

    const play = q('.b-play');
    function alternar() { if (v.paused) v.play().catch(() => {}); else v.pause(); }
    function estado() { play.textContent = v.paused ? '▶' : '❚❚'; play.setAttribute('aria-label', v.paused ? 'Reproduzir' : 'Pausar'); }
    play.addEventListener('click', alternar); v.addEventListener('click', alternar);
    v.addEventListener('play', estado); v.addEventListener('pause', estado); estado();
    q('.b-volta').addEventListener('click', () => { v.currentTime = Math.max(0, v.currentTime - 10); });
    q('.b-vai').addEventListener('click', () => { v.currentTime = Math.min(dur, v.currentTime + 10); });
    const som = q('.b-som');
    som.addEventListener('click', () => { v.muted = !v.muted; som.setAttribute('aria-pressed', v.muted ? 'true' : 'false'); som.textContent = v.muted ? 'Sem som' : 'Som'; });
    q('.b-tela').addEventListener('click', () => {
      if (document.fullscreenElement) document.exitFullscreen();
      else if (box.requestFullscreen) box.requestFullscreen(); else if (v.webkitEnterFullscreen) v.webkitEnterFullscreen();
    });

    // --- linha do tempo: clique/arraste e teclado
    function irPara(ev) { const r = linha.getBoundingClientRect(); v.currentTime = Math.max(0, Math.min(1, (ev.clientX - r.left) / r.width)) * dur; pintar(); }
    linha.addEventListener('pointerdown', ev => { if (!dur) return; linha.setPointerCapture(ev.pointerId); irPara(ev); linha.onpointermove = irPara; });
    linha.addEventListener('pointerup', ev => { linha.onpointermove = null; try { linha.releasePointerCapture(ev.pointerId); } catch (e) {} });
    box.addEventListener('keydown', ev => {
      if (ev.target.tagName === 'SELECT' || (ev.target.tagName === 'BUTTON' && (ev.key === ' ' || ev.key === 'Enter'))) return;
      if (ev.key === ' ' || ev.key === 'k') { ev.preventDefault(); alternar(); }
      else if (ev.key === 'ArrowLeft') { ev.preventDefault(); v.currentTime = Math.max(0, v.currentTime - 5); }
      else if (ev.key === 'ArrowRight') { ev.preventDefault(); v.currentTime = Math.min(dur, v.currentTime + 5); }
    });

    // --- capítulos e transcrição (fora do player)
    document.addEventListener('click', ev => {
      const b = ev.target.closest('[data-ir="' + item + '"]');
      if (!b) return;
      v.currentTime = parseFloat(b.dataset.t) || 0; v.play().catch(() => {});
      box.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    });
  });

  /* filtro da transcrição */
  document.querySelectorAll('.uc-filtro[data-alvo]').forEach(inp => {
    const alvo = document.getElementById(inp.dataset.alvo); if (!alvo) return;
    const norm = s => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    inp.addEventListener('input', () => { const q = norm(inp.value.trim()); alvo.querySelectorAll('li').forEach(li => { li.hidden = q !== '' && !norm(li.textContent).includes(q); }); });
  });
})();
