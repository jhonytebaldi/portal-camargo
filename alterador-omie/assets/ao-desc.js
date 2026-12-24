/* alterador-omie/assets/ao-desc.js — aba "Descontos": desconto semanal de dívida de corretor/fornecedor
   (baixa de desconto no contas a pagar + recebimento no contas a receber) e a fila do "Valor do Pagamento" do Pix. */
(function () {
  'use strict';
  const raiz = document.getElementById('ao'), el = document.getElementById('ao-desc');
  if (!raiz || !el) return;
  const CSRF = raiz.dataset.csrf;
  // PAGINA: ferramenta própria /descontos/ (visual Camargo, seções em faixas); senão, aba do Alterador (cards)
  const PAGINA = raiz.dataset.pagina === 'descontos', API = raiz.dataset.api || 'api.php';
  const abre = (id, soft) => PAGINA ? `<section class="band${soft ? ' soft' : ''}"><div class="wrap"${id ? ` id="${id}"` : ''}>` : `<div class="card"${id ? ` id="${id}"` : ''}>`;
  const fecha = () => PAGINA ? '</div></section>' : '</div>';
  const $ = (s, e) => (e || document).querySelector(s), $$ = (s, e) => [...(e || document).querySelectorAll(s)];
  const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
  const dec = s => String(s == null ? '' : s).replace(/&(amp|lt|gt|quot|#39);/g, (x, k) => ({amp: '&', lt: '<', gt: '>', quot: '"', '#39': "'"}[k]));
  const brl = v => 'R$ ' + (+v || 0).toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
  const num = s => { s = String(s || '').trim().replace(/r\$|\s/gi, ''); if (s.includes(',')) s = s.replace(/\./g, '').replace(',', '.'); const n = parseFloat(s); return isNaN(n) ? 0 : Math.round(n * 100) / 100; };
  const fmt = n => (+n || 0).toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
  async function get(p) { const r = await fetch(API + '?' + new URLSearchParams(p), {credentials: 'same-origin'}); const j = await r.json().catch(() => ({erro: 'resposta inválida (HTTP ' + r.status + ')'})); if (j.erro) throw new Error(j.erro); return j; }
  async function post(d) { const fd = new FormData(); fd.append('csrf', CSRF); fd.append('dados', JSON.stringify(d)); const r = await fetch(API, {method: 'POST', body: fd, credentials: 'same-origin'}); let j; try { j = JSON.parse(await r.text()); } catch (e) { throw new Error(r.status === 403 ? 'sessão expirada — recarregue a página' : 'resposta inválida (HTTP ' + r.status + ')'); } if (j.erro) throw new Error(j.erro); return j; }

  // próxima quinta-feira (dia de pagamento); hoje, se for quinta
  function proximaQuinta() { const d = new Date(); d.setDate(d.getDate() + ((4 - d.getDay() + 7) % 7)); return d.toISOString().slice(0, 10); }
  const br = iso => iso ? iso.split('-').reverse().join('/') : '';

  const D = {data: proximaQuinta(), carregado: false};
  const emp = () => $('#ao-emp').value;
  const OBS_REC = 'Descontado no relatório {doc}.';
  const regraTxt = a => (a.regra === 'pct' ? `${String(a.pct).replace('.', ',')}% do relatório${a.teto ? ', até ' + brl(a.teto) : ''}` : `${brl(a.valor)}${a.parcelas ? ' × ' + a.parcelas : ''}${a.valor_ultima ? ' (última ' + brl(a.valor_ultima) + ')' : ''}`) + (a.freq === 'mes' ? ', 1 por mês' : ', 1 por semana');

  function tela() {
    el.innerHTML = `
      ${abre('')}
        <div class="ao-alt-top"><div><h2 style="margin:0">Descontos do relatório</h2>
          <p class="kick" style="margin:4px 0 0">Escolha a data do relatório para ver o que cada corretor tem a descontar, ou lance um desconto avulso.</p></div>
          <div style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap">
            <label class="dc-lbl">Relatório de<input type="date" id="dd-data" value="${esc(D.data)}"></label>
            <button type="button" class="btn" id="dd-novo">Novo desconto</button></div></div>
        <div id="dd-res"></div>
        <div id="dd-agenda"></div>
      ${fecha()}
      ${abre('dd-acordos')}${fecha()}
      ${abre('dd-fila', true)}${fecha()}
      ${abre('dd-lista')}${fecha()}
      ${abre('dd-hist', true)}${fecha()}`;
    $('#dd-data').addEventListener('change', e => { D.data = e.target.value; agenda(); });
    $('#dd-novo').onclick = () => abrirWizard({});
    lista(); hist(true); agenda(); acordos();
  }

  /* ---------------- assistente "Novo desconto" (janela em 5 passos) ---------------- */
  const PASSOS = ['Corretor', 'Valor', 'Sai de', 'Recebe em', 'Revisar'];
  const W = {};
  const r2 = n => Math.round((+n || 0) * 100) / 100;
  const soma = o => r2(Object.values(o).reduce((t, v) => t + num(v), 0));

  function abrirWizard(o) {
    Object.assign(W, {passo: 1, forn: o.forn || '', fornNome: o.fornNome || '', data: D.data, op: null, sel: {}, livre: null, lan: [], obsRec: OBS_REC,
      carregando: false, erro: '', exec: false, res: null, busca: [], bi: -1, q: '', sig: ''});
    let m = document.getElementById('dc-modal');
    if (!m) { m = document.createElement('div'); m.id = 'dc-modal'; document.body.appendChild(m); document.addEventListener('keydown', e => { if (e.key === 'Escape' && !document.getElementById('dc-modal').hidden) fecharWizard(); }); }
    m.hidden = false; document.body.style.overflow = 'hidden';
    if (W.forn) carregar(); else wRender();
  }
  function fecharWizard() {
    if (W.exec) return;
    const m = document.getElementById('dc-modal'); m.hidden = true; m.innerHTML = ''; document.body.style.overflow = '';
    if (W.res) { lista(); hist(false); agenda(); acordos(); }
  }

  async function carregar() {
    W.carregando = true; W.erro = ''; wRender();
    try {
      W.op = await get({a: 'desc_opcoes', emp: emp(), forn: W.forn, data: W.data ? br(W.data) : ''});
      W.sel = {}; W.livre = null;
      const acs = (W.op.acordos || []).filter(a => a.sugestao > 0);
      acs.forEach(a => { W.sel[a.id] = fmt(a.sugestao); });
      if (!acs.length) W.livre = {valor: W.op.sugestao ? fmt(W.op.sugestao.valor) : '', obs: (W.op.sugestao && W.op.sugestao.obs_desc) || 'Referente a renegociação de dívida.'};
      W.passo = 2;
    } catch (err) { W.erro = err.message; W.passo = 1; }
    W.carregando = false; wRender();
  }

  // lançamentos: um por acordo marcado + o desconto sem acordo (se houver)
  function montarLancamentos() {
    const acs = W.op.acordos || [], L = [];
    for (const [id, v] of Object.entries(W.sel)) {
      const a = acs.find(x => String(x.id) === id); if (!a) continue;
      L.push({key: 'a' + id, acordo: a, titulo: a.titulo, valor: r2(num(v)), obs: num(v) === a.sugestao && a.obs_sug ? a.obs_sug : `Desconto referente ao acordo (${a.titulo}) - R$ ${fmt(num(v))}.`, P: {}, R: {}});
    }
    if (W.livre) L.push({key: 'livre', acordo: null, titulo: acs.length ? 'Desconto fora dos acordos' : 'Desconto', valor: r2(num(W.livre.valor)), obs: W.livre.obs || 'Referente a renegociação de dívida.', P: {}, R: {}});
    W.lan = L; planoP(); planoR();
  }
  // contas a pagar: cada lançamento pega, se der, uma conta só dele (a menor que cubra); senão completa pelas maiores
  function planoP() {
    const cap = {}; W.op.P.forEach(p => { cap[p.id] = p.valor; });
    for (const l of [...W.lan].sort((x, y) => y.valor - x.valor)) {
      l.P = {}; let falta = l.valor;
      const cobre = W.op.P.filter(p => cap[p.id] === p.valor && p.valor + 0.004 >= falta).sort((x, y) => x.valor - y.valor)[0];
      if (cobre && falta > 0) { l.P[cobre.id] = fmt(falta); cap[cobre.id] = r2(cap[cobre.id] - falta); falta = 0; }
      for (const p of [...W.op.P].sort((x, y) => cap[y.id] - cap[x.id])) { if (falta <= 0.004) break; const x = Math.min(cap[p.id], falta); if (x <= 0) continue; l.P[p.id] = fmt(x); cap[p.id] = r2(cap[p.id] - x); falta = r2(falta - x); }
    }
  }
  // contas a receber: primeiro a do acordo (parcela que vence primeiro), depois as mais antigas
  const vencIso = v => (v || '').split('/').reverse().join('');
  function planoR() {
    const cap = {}; W.op.R.forEach(r => { cap[r.id] = r.valor; });
    for (const l of W.lan) {
      l.R = {}; let falta = l.valor;
      const ordem = [...W.op.R].sort((x, y) => vencIso(x.venc).localeCompare(vencIso(y.venc)));
      if (l.acordo && l.acordo.r_sug) { const i = ordem.findIndex(r => r.id === l.acordo.r_sug); if (i > 0) ordem.unshift(...ordem.splice(i, 1)); }
      for (const r of ordem) { if (falta <= 0.004) break; const x = Math.min(cap[r.id], falta); if (x <= 0) continue; l.R[r.id] = fmt(x); cap[r.id] = r2(cap[r.id] - x); falta = r2(falta - x); }
    }
  }
  // observação padrão do desconto: a descrição das contas a receber escolhidas (várias = todas, separadas por " | ");
  // no acordo, o texto do acordo (com quanto já foi pago) vai junto
  function obsPadrao(l) {
    const descs = [...new Set(Object.keys(l.R).map(id => { const r = W.op.R.find(x => x.id === id); return r ? dec(r.obs || '').replace(/\s+/g, ' ').trim() : ''; }).filter(Boolean))];
    const base = descs.join(' | ');
    if (l.acordo) return (base ? base + ' - ' : '') + (l.acordo.obs_sug && num(fmt(l.valor)) === l.acordo.sugestao ? l.acordo.obs_sug : `Acordo (${l.acordo.titulo}) - R$ ${fmt(l.valor)}.`);
    return base || l.obs;
  }
  // quanto de uma conta já está tomado pelos outros lançamentos
  const usadoFora = (lado, id, l) => r2(W.lan.filter(x => x !== l).reduce((t, x) => t + num(x[lado][id] || 0), 0));

  function validar(passo) {
    if (passo === 1) return W.forn && W.op ? '' : 'Escolha o corretor.';
    if (passo === 2) {
      const n = Object.keys(W.sel).length + (W.livre ? 1 : 0);
      if (!n) return 'Marque pelo menos um acordo ou informe um valor.';
      if (Object.values(W.sel).some(v => num(v) <= 0) || (W.livre && num(W.livre.valor) <= 0)) return 'Informe o valor de cada desconto.';
      return '';
    }
    if (passo === 3 || passo === 4) {
      const lado = passo === 3 ? 'P' : 'R', lista = passo === 3 ? W.op.P : W.op.R;
      for (const l of W.lan) {
        const t = soma(l[lado]);
        if (Math.abs(t - l.valor) > 0.009) return `${l.titulo}: ${t < l.valor ? 'faltam ' + brl(l.valor - t) + (passo === 3 ? ' — marque outra conta a pagar' : ' — marque outra conta a receber') : 'sobram ' + brl(t - l.valor) + ' — diminua o valor de alguma conta'}.`;
        for (const [id, v] of Object.entries(l[lado])) { const c = lista.find(x => x.id === id); if (c && num(v) + usadoFora(lado, id, l) > c.valor + 0.009) return `${l.titulo}: a conta ${c.doc || 'venc. ' + c.venc} só tem ${brl(c.valor)} em aberto.`; }
      }
      return '';
    }
    if (passo === 5) return W.lan.every(l => l.obs.trim()) ? '' : 'Preencha a observação de cada desconto.';
    return '';
  }

  function wRender() {
    const m = document.getElementById('dc-modal'); if (!m || m.hidden) return;
    const st = PASSOS.map((n, i) => `<span class="${i + 1 === W.passo ? 'on' : i + 1 < W.passo ? 'ok' : ''}">${i + 1}. ${n}</span>`).join('');
    const v = W.res ? '' : validar(W.passo);
    m.innerHTML = `<div class="dc-ov"><div class="dc-mod" role="dialog" aria-modal="true" aria-labelledby="wz-t">
      <div class="dc-mod-h"><h2 id="wz-t">Novo desconto${W.fornNome ? ' · <span>' + esc(dec(W.fornNome)) + '</span>' : ''}</h2><button type="button" class="dc-x" id="wz-x" aria-label="Fechar">×</button></div>
      <div class="dc-steps">${st}</div>
      <div class="dc-mod-b" id="wz-b">${W.carregando ? '<p class="cf-dica"><span class="ao-spin"></span>lendo as contas do corretor no Omie…</p>' : passoHtml()}</div>
      <div class="dc-mod-f">${W.res ? '<span></span><button type="button" class="btn" id="wz-fim">Fechar</button>'
        : `<button type="button" class="ao-link" id="wz-v"${W.passo === 1 || W.exec ? ' hidden' : ''}>Voltar</button>
           <span class="dc-val">${W.passo > 1 && v && !W.carregando ? esc(v) : ''}</span>
           ${W.passo === 1 ? '' : `<button type="button" class="btn${W.passo === 5 ? ' dc-go' : ''}" id="wz-a"${v || W.exec ? ' disabled' : ''}>${W.passo === 5 ? (W.exec ? 'lançando…' : `Lançar ${W.lan.length > 1 ? W.lan.length + ' descontos' : 'no Omie'}`) : 'Avançar'}</button>`}`}</div>
    </div></div>`;
    $('#wz-x').onclick = fecharWizard;
    const fim = $('#wz-fim'); if (fim) fim.onclick = fecharWizard;
    const bv = $('#wz-v'); if (bv) bv.onclick = () => { W.passo--; wRender(); };
    const ba = $('#wz-a'); if (ba) ba.onclick = avancar;
    ligarPasso();
  }
  function avancar() {
    if (validar(W.passo)) return;
    if (W.passo === 2) { const sig = JSON.stringify([W.sel, W.livre && W.livre.valor]); if (sig !== W.sig || !W.lan.length) { W.sig = sig; montarLancamentos(); } else W.lan.forEach(l => { if (W.livre && l.key === 'livre') l.obs = W.livre.obs; }); }
    if (W.passo === 5) return executarTudo();
    if (W.passo === 4) W.lan.forEach(l => { if (!l.obsEditada) l.obs = obsPadrao(l); });
    W.passo++; wRender();
    const b = document.getElementById('wz-b'); if (b) b.scrollTop = 0;
  }
  // revalida e atualiza só o rodapé (sem redesenhar o passo, para não perder o foco do campo)
  function rodape() {
    const v = validar(W.passo), a = $('#wz-a'), t = $('.dc-val');
    if (a) a.disabled = !!v || W.exec; if (t) t.textContent = v;
  }

  function passoHtml() {
    const op = W.op;
    if (W.passo === 1) return `<p class="dc-exp">Comece pelo corretor: digite o nome ou o CPF/CNPJ e escolha na lista. A data é a do relatório (a quinta-feira de pagamento).</p>
      ${W.erro ? `<div class="erro">${esc(W.erro)}</div>` : ''}
      <div class="ao-op"><div class="lin"><label class="dc-lbl">Relatório de<input type="date" id="wz-d" value="${esc(W.data)}"></label></div></div>
      <div class="ao-op"><div class="lin" style="display:block"><label class="dc-lbl" >Corretor
          <div class="dc-ac-w"><input id="wz-q" autocomplete="off" placeholder="Nome ou CPF/CNPJ" value="${esc(W.q)}" style="width:100%">
          <div class="dc-sug" id="wz-l" role="listbox"${W.busca.length ? '' : ' hidden'}>${W.busca.map((x, i) => `<div role="option" class="${i === W.bi ? 'on' : ''}" data-i="${i}"><b>${esc(dec(x.nome))}</b>${x.doc ? `<span>${esc(x.doc)}</span>` : ''}</div>`).join('')}</div></div></label></div></div>`;
    if (W.passo === 2) {
      const acs = op.acordos || [];
      return `<p class="dc-exp">Quanto descontar do relatório de ${esc(br(W.data) || 'qualquer data')}. ${acs.length ? 'O que foi combinado já vem preenchido — mude o valor para descontar menos (ou mais). Cada acordo marcado vira um lançamento separado.' : 'Este corretor não tem acordo cadastrado: informe o valor do desconto.'}</p>
        <div class="dc-rel">Relatório: <b>${brl(op.P.reduce((t, p) => t + p.valor, 0))}</b> a receber em ${op.P.length} conta${op.P.length === 1 ? '' : 's'} · dívidas em aberto: <b>${brl(op.R.reduce((t, r) => t + r.valor, 0))}</b></div>
        ${acs.length ? `<table class="ao-ptbl"><thead><tr><th></th><th>Acordo</th><th>Regra</th><th>Falta</th><th>Descontar agora</th></tr></thead><tbody>${acs.map(a => `
          <tr><td><input type="checkbox" data-wa="${a.id}"${W.sel[a.id] !== undefined ? ' checked' : ''}></td><td><b>${esc(a.titulo)}</b>${a.termo ? ` <a href="${API}?a=acordo_termo_ver&id=${a.id}" target="_blank" rel="noopener" class="cf-dica">termo</a>` : ''}</td>
          <td>${esc(regraTxt(a))}${a.prox ? `<div class="cf-dica" style="margin:2px 0 0">próxima parcela: venc. ${esc(a.prox.venc)}${a.prox.vencidas > 1 ? ' · ' + a.prox.vencidas + ' vencidas' : ''}</div>` : ''}</td>
          <td class="n">${brl(a.saldo)}</td>
          <td><input data-wv="${a.id}" value="${esc(W.sel[a.id] ?? fmt(a.sugestao))}" style="width:110px"${W.sel[a.id] === undefined ? ' disabled' : ''}>${a.motivo ? `<div class="cf-dica" style="margin:2px 0 0">${esc(a.motivo)}</div>` : ''}</td></tr>`).join('')}</tbody></table>` : ''}
        <div class="dc-livre">${acs.length ? `<label class="dc-chk"><input type="checkbox" id="wz-lon"${W.livre ? ' checked' : ''}> Desconto fora dos acordos (outra dívida)</label>` : ''}
          ${W.livre ? `<div class="ao-op"><div class="lin"><label class="dc-lbl">Valor do desconto<input id="wz-lv" value="${esc(W.livre.valor)}" placeholder="0,00" style="width:140px"></label>
            ${op.sugestao ? `<span class="cf-dica">último desconto deste corretor: ${brl(op.sugestao.valor)}</span>` : ''}</div></div>` : ''}</div>`;
    }
    if (W.passo === 3 || W.passo === 4) {
      const lado = W.passo === 3 ? 'P' : 'R', lista = lado === 'P' ? op.P : [...op.R].sort((x, y) => vencIso(x.venc).localeCompare(vencIso(y.venc)));
      const exp = lado === 'P' ? `De quais comissões a pagar do relatório de ${esc(br(W.data) || 'qualquer data')} sai o desconto. Já vem sugerido — marque ou desmarque e ajuste os valores.`
        : 'Em quais dívidas (contas a receber) o valor entra. Marque quantas precisar: dá para quitar uma conta pequena de propósito e mandar o resto para outra.';
      if (!lista.length) return `<p class="dc-exp">${exp}</p><div class="erro">${lado === 'P' ? `Nenhuma conta a pagar em aberto com previsão em ${esc(br(W.data))}. Volte ao passo 1 e escolha outra data (ou deixe a data em branco para ver todas).` : 'Este corretor não tem conta a receber em aberto.'}</div>`;
      return `<p class="dc-exp">${exp}</p>` + W.lan.map((l, li) => {
        const t = soma(l[lado]), ok = Math.abs(t - l.valor) <= 0.009;
        return `<div class="dc-lan"><div class="dc-lan-h"><b>${esc(l.titulo)}</b><span>${brl(l.valor)}</span></div>
          <table class="ao-ptbl"><thead><tr><th></th><th>${lado === 'P' ? 'Nº documento' : 'Vencimento'}</th><th>${lado === 'P' ? 'Previsão' : 'Nº documento'}</th>${lado === 'R' ? '<th>Descrição</th>' : ''}<th>Em aberto</th><th>Valor</th><th></th></tr></thead><tbody>${lista.map(c => {
            const livre = r2(c.valor - usadoFora(lado, c.id, l)), on = l[lado][c.id] !== undefined;
            return `<tr class="${livre <= 0.004 && !on ? 'ign' : ''}"><td><input type="checkbox" data-wc="${li}|${c.id}"${on ? ' checked' : ''}${livre <= 0.004 && !on ? ' disabled' : ''}></td>
              <td>${lado === 'P' ? (esc(c.doc) || '<span class="cf-dica">(sem nº — será gerado)</span>') : `<b>${esc(c.venc)}</b>`}</td><td>${lado === 'P' ? esc(c.prev) : esc(c.doc)}</td>${lado === 'R' ? `<td class="dc-desc" title="${esc(dec(c.obs || ''))}">${c.obs ? `<span class="d">${esc(dec(c.obs))}</span>` : '<span class="cf-dica">—</span>'}</td>` : ''}
              <td class="n">${brl(c.valor)}${c.original && Math.abs(c.original - c.valor) > 0.004 ? `<div class="cf-dica" style="margin:0">original ${brl(c.original)}</div>` : ''}${livre < c.valor - 0.004 ? `<div class="cf-dica" style="margin:0">livre ${brl(Math.max(0, livre))}</div>` : ''}</td>
              <td>${on ? `<input data-wcv="${li}|${c.id}" value="${esc(l[lado][c.id])}" style="width:110px">` : ''}</td>
              <td>${lado === 'R' && livre > 0.004 ? `<button type="button" class="ao-link" data-wq="${li}|${c.id}">quitar</button>` : ''}</td></tr>`; }).join('')}</tbody></table>
          <div class="dc-lan-t ${ok ? 'ok' : 'bl'}" data-lt="${li}">${ok ? 'tudo distribuído' : (t < l.valor ? 'faltam ' + brl(l.valor - t) : 'sobram ' + brl(t - l.valor))} · ${brl(t)} de ${brl(l.valor)}</div></div>`;
      }).join('');
    }
    if (W.passo === 5) {
      const nomeP = id => { const p = op.P.find(x => x.id === id); return p ? (p.doc || 'conta de ' + brl(p.original || p.valor)) : id; };
      const nomeR = id => { const r = op.R.find(x => x.id === id); return r ? 'venc. ' + r.venc + (r.doc ? ' (' + r.doc + ')' : '') : id; };
      const quita = id => { const r = op.R.find(x => x.id === id); return r && Math.abs(usadoFora('R', id, null) - r.valor) <= 0.009 ? ' — quita a conta' : ''; };
      if (W.res) return `<p class="dc-exp">Resultado no Omie:</p>${W.res.map(x => `<div class="${x.ok ? 'ok-box' : x.pulado ? 'ao-nota' : 'erro'}"><b>${esc(x.titulo)}</b>: ${esc(x.msg)}</div>`).join('')}<p class="cf-dica">Os detalhes ficam em "Descontos lançados", onde dá para desfazer.</p>`;
      if (W.exec) return `<div id="wz-prog" class="dc-prog"><div class="dc-prog-t"><i style="width:${W.prog || 0}%"></i></div><p class="dc-exp">${esc(W.progTxt || 'Lançando no Omie…')}</p></div>`;
      return `<p class="dc-exp">Confira antes de lançar. Cada bloco vira um desconto no contas a pagar e o recebimento do mesmo valor nas contas a receber.</p>
        ${W.lan.map((l, li) => `<div class="dc-lan"><div class="dc-lan-h"><b>${esc(l.titulo)}</b><span>${brl(l.valor)}</span></div>
          <div class="dc-rev"><div><span>Sai de</span>${Object.entries(l.P).map(([id, v]) => `${esc(nomeP(id))}: ${brl(num(v))}`).join(' · ')}</div>
          <div><span>Recebe em</span>${Object.entries(l.R).map(([id, v]) => `${esc(nomeR(id))}: ${brl(num(v))}${quita(id)}`).join(' · ')}</div></div>
          <label class="dc-lbl" style="margin-top:8px"><span>Observação do desconto (vai para o contas a pagar) — sugerida pela descrição das contas a receber${l.obsEditada ? ` · <button type="button" class="ao-link" data-wor="${li}">voltar à sugestão</button>` : ''}</span><textarea data-wo="${li}" rows="3">${esc(l.obs)}</textarea></label></div>`).join('')}
        <label class="dc-lbl"><span>Observação do recebimento (vai para as contas a receber) — <code>{doc}</code> vira o Nº do documento</span><input id="wz-or" value="${esc(W.obsRec)}" style="width:100%"></label>`;
    }
    return '';
  }

  function ligarPasso() {
    const b = document.getElementById('wz-b'); if (!b) return;
    if (W.passo === 1 && !W.carregando) {
      const q = $('#wz-q', b); let tmo;
      const escolher = x => { W.forn = x.id; W.fornNome = x.nome; W.q = dec(x.nome); W.busca = []; carregar(); };
      q.oninput = () => { W.q = q.value; clearTimeout(tmo); const t = q.value.trim(); if (t.length < 2) { W.busca = []; $('#wz-l', b).hidden = true; return; }
        tmo = setTimeout(async () => { try { const j = await get({a: 'forn', emp: emp(), q: t}); if (q.value.trim() !== t) return; W.busca = j.itens; W.bi = j.itens.length ? 0 : -1;
          const l = $('#wz-l', b); l.innerHTML = j.itens.length ? j.itens.map((x, i) => `<div role="option" class="${i === W.bi ? 'on' : ''}" data-i="${i}"><b>${esc(dec(x.nome))}</b>${x.doc ? `<span>${esc(x.doc)}</span>` : ''}</div>`).join('') : '<div class="vazio">Nenhum cadastro encontrado</div>'; l.hidden = false; l.scrollIntoView({block: 'nearest'});
          $$('[data-i]', l).forEach(o => o.onmousedown = e => { e.preventDefault(); escolher(W.busca[+o.dataset.i]); }); } catch (err) { W.erro = err.message; } }, 250); };
      q.onkeydown = e => { const l = $('#wz-l', b); if (!W.busca.length) return;
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); W.bi = (W.bi + (e.key === 'ArrowDown' ? 1 : W.busca.length - 1)) % W.busca.length; $$('[data-i]', l).forEach((o, i) => o.classList.toggle('on', i === W.bi)); }
        if (e.key === 'Enter' && W.bi >= 0) { e.preventDefault(); escolher(W.busca[W.bi]); } };
      q.onblur = () => setTimeout(() => { const l = $('#wz-l', b); if (l) l.hidden = true; }, 150);
      $$('[data-i]', b).forEach(o => o.onmousedown = e => { e.preventDefault(); escolher(W.busca[+o.dataset.i]); });
      $('#wz-d', b).onchange = e => { W.data = e.target.value; };
      setTimeout(() => q.focus(), 30);
    }
    if (W.passo === 2) {
      $$('[data-wa]', b).forEach(c => c.onchange = () => { const a = W.op.acordos.find(x => String(x.id) === c.dataset.wa); if (c.checked) W.sel[a.id] = fmt(a.sugestao || 0); else delete W.sel[a.id]; wRender(); });
      $$('[data-wv]', b).forEach(i => i.oninput = () => { W.sel[i.dataset.wv] = i.value; rodape(); });
      const lon = $('#wz-lon', b); if (lon) lon.onchange = () => { W.livre = lon.checked ? {valor: '', obs: 'Referente a renegociação de dívida.'} : null; wRender(); };
      const lv = $('#wz-lv', b); if (lv) lv.oninput = () => { W.livre.valor = lv.value; rodape(); };
    }
    if (W.passo === 3 || W.passo === 4) {
      const lado = W.passo === 3 ? 'P' : 'R', lista = lado === 'P' ? W.op.P : W.op.R;
      const total = li => { const l = W.lan[li], t = soma(l[lado]), ok = Math.abs(t - l.valor) <= 0.009, e = $(`[data-lt="${li}"]`, b);
        if (e) { e.className = 'dc-lan-t ' + (ok ? 'ok' : 'bl'); e.textContent = (ok ? 'tudo distribuído' : (t < l.valor ? 'faltam ' + brl(l.valor - t) : 'sobram ' + brl(t - l.valor))) + ' · ' + brl(t) + ' de ' + brl(l.valor); } rodape(); };
      $$('[data-wc]', b).forEach(c => c.onchange = () => { const [li, id] = c.dataset.wc.split('|'), l = W.lan[li], cc = lista.find(x => x.id === id);
        if (c.checked) { const livre = r2(cc.valor - usadoFora(lado, id, l)), falta = r2(l.valor - soma(l[lado])); l[lado][id] = fmt(Math.max(0, Math.min(livre, falta > 0 ? falta : livre))); } else delete l[lado][id]; wRender(); });
      $$('[data-wcv]', b).forEach(i => i.oninput = () => { const [li, id] = i.dataset.wcv.split('|'); W.lan[li][lado][id] = i.value; total(+li); });
      $$('[data-wq]', b).forEach(x => x.onclick = () => { const [li, id] = x.dataset.wq.split('|'), l = W.lan[li], cc = lista.find(y => y.id === id); l.R[id] = fmt(r2(cc.valor - usadoFora('R', id, l))); wRender(); });
    }
    if (W.passo === 5 && !W.res) {
      $$('[data-wo]', b).forEach(i => i.oninput = () => { W.lan[i.dataset.wo].obs = i.value; W.lan[i.dataset.wo].obsEditada = true; rodape(); });
      $$('[data-wor]', b).forEach(x => x.onclick = () => { const l = W.lan[x.dataset.wor]; l.obsEditada = false; l.obs = obsPadrao(l); wRender(); });
      const or = $('#wz-or', b); if (or) or.oninput = () => { W.obsRec = or.value; };
    }
  }

  // executa um desconto por lançamento, em sequência (para no primeiro erro)
  async function executarTudo() {
    if (W.exec) return;
    W.exec = true; W.prog = 0; W.progTxt = ''; wRender();
    const res = [], N = W.lan.length;
    const barra = (p, t) => { W.prog = p; if (t) W.progTxt = t; const e = $('#wz-prog'); if (e) { e.firstElementChild.firstElementChild.style.width = p + '%'; e.lastElementChild.textContent = W.progTxt; } };
    for (const [i, l] of W.lan.entries()) {
      // o andamento dentro de cada desconto é estimado pelo tempo (chega a 95% da fatia dele e espera a resposta)
      const t0 = Date.now(), nome = N > 1 ? `Lançando ${i + 1} de ${N}: ${l.titulo}…` : 'Lançando no Omie…';
      barra(100 * i / N, nome);
      const tk = setInterval(() => { const s = (Date.now() - t0) / 1000; barra(100 * (i + 0.95 * (1 - Math.exp(-s / 9))) / N, s > 25 ? nome + ' O Omie está demorando a responder; conferindo antes de continuar. Não feche esta janela.' : nome); }, 400);
      try {
        const r = await post({a: 'desc_executar', emp: emp(), forn: W.forn, forn_nome: dec(W.fornNome), data: W.data ? br(W.data) : '', itens: Object.entries(l.P).map(([id, v]) => [id, num(v)]),
          rs: Object.entries(l.R).map(([id, v]) => [id, num(v)]), obs_desc: l.obs, obs_rec: W.obsRec, acordos: l.acordo ? [[l.acordo.id, l.valor]] : []});
        res.push({titulo: l.titulo, ok: r.ok, msg: r.ok ? 'lançado ' + brl(l.valor) + (r.aviso ? ' — ' + r.aviso : '') : r.msg});
        if (!r.ok) break;
      } catch (err) {
        const semResp = /^resposta inválida|failed to fetch|networkerror|load failed/i.test(err.message);
        res.push({titulo: l.titulo, ok: false, msg: semResp ? 'a conexão caiu antes da resposta. O lançamento pode ter continuado: espere 1 minuto, recarregue a página e veja em "Descontos lançados" antes de lançar de novo' : err.message}); break;
      } finally { clearInterval(tk); }
      if (i < W.lan.length - 1) await new Promise(r => setTimeout(r, 3000));   // o Omie recusa mexer no mesmo título em sequência rápida
    }
    W.lan.slice(res.length).forEach(l => res.push({titulo: l.titulo, ok: false, pulado: true, msg: 'não foi iniciado (' + brl(l.valor) + ')'}));
    W.exec = false; W.res = res; wRender();
  }

  const ST = {executando: 'executando', ok: 'lançado e conferido', aviso: 'lançado (com aviso)', parcial: 'parou no meio', erro: 'erro', desfeito: 'desfeito'};
  const STC = {ok: 'conferido', aviso: 'aviso', parcial: 'erro', erro: 'erro', desfeito: 'pulado', executando: 'enviado'};
  const FS = {pendente: 'na fila', ok: 'zerado ✓', erro: 'erro na tarefa', cancelado: 'não precisa', substituido: 'substituído'};
  const FSC = {pendente: 'enviado', ok: 'conferido', erro: 'erro', cancelado: 'pulado', substituido: 'pulado'};
  async function lista() {
    try {
      const j = await get({a: 'desc_lista'});
      const pend = j.fila.filter(f => f.status === 'pendente').length;
      H.pend = pend; kpis();
      $('#dd-fila').innerHTML = `<div class="ao-alt-top"><h2 style="margin:0">Fila do Pix — zerar o "Valor do Pagamento" (${pend} pendente${pend === 1 ? '' : 's'})</h2>
          <div><button type="button" class="ao-link" id="dd-conf">conferir todos agora</button></div></div>
        <p class="cf-dica">Depois do desconto, o Pix precisa pagar só o saldo. Os títulos da fila são ajustados automaticamente <b>de segunda a sexta, de hora em hora, das 8h às 19h</b>.</p>
        ${j.fila.length ? `<table class="ao-ptbl"><thead><tr><th>Quando</th><th>Empresa</th><th>Fornecedor</th><th>Nº documento</th><th>Valor do Pagamento</th><th>Saldo</th><th>Situação</th></tr></thead><tbody>${j.fila.map(f => `
          <tr><td>${esc(f.em)}</td><td>${esc(f.empresa)}</td><td>${esc(dec(f.forn))}</td><td><b>${esc(f.doc)}</b></td><td class="n">${brl(f.valor_pag)} → 0,00</td><td class="n">${brl(f.saldo)}</td>
          <td><span class="is ${FSC[f.status] || ''}">${esc(FS[f.status] || f.status)}</span>${f.msg ? `<div class="cf-dica" style="margin:2px 0 0">${esc(f.msg)}</div>` : ''}</td></tr>`).join('')}</tbody></table>` : '<p class="cf-dica">Nada na fila.</p>'}`;
      $('#dd-conf').onclick = async e => { e.target.disabled = true; try { await get({a: 'fila_conferir', id: 'todos'}); } catch (err) { alert(err.message); } lista(); };
      $('#dd-lista').innerHTML = `<h2 style="margin-top:0">Descontos lançados</h2>${j.descontos.length ? `<table class="ao-ptbl"><thead><tr><th>Quando</th><th>Quem</th><th>Empresa</th><th>Corretor/fornecedor</th><th>Valor</th><th>Saiu de</th><th>Recebeu em</th><th>Situação</th><th></th></tr></thead><tbody>${j.descontos.map(d => `
          <tr><td>${esc(d.em)}</td><td>${esc(d.por || '')}</td><td>${esc(d.empresa)}</td><td>${esc(dec(d.forn))}</td><td class="n">${brl(d.valor)}</td>
          <td>${d.itens.map(i => `${esc(i.doc)}${i.doc_gerado ? ' <span class="st">nº gerado</span>' : ''}: ${brl(i.valor)}`).join('<br>')}</td>
          <td>${(d.recs || []).map(r => `${esc(r.doc || 'venc. ' + r.venc)}: ${brl(r.valor)}${r.quitou ? ' <span class="st">quitou</span>' : ''}`).join('<br>')}</td>
          <td><span class="is ${STC[d.status] || ''}">${esc(ST[d.status] || d.status)}</span>${d.msg ? `<div class="cf-dica" style="margin:2px 0 0;max-width:380px">${esc(d.msg)}</div>` : ''}</td>
          <td>${['ok', 'aviso', 'parcial'].includes(d.status) ? `<button type="button" class="ao-link" data-desf="${d.id}">desfazer</button>` : ''}</td></tr>`).join('')}</tbody></table>` : '<p class="cf-dica">Nenhum desconto lançado ainda.</p>'}`;
      $$('[data-desf]').forEach(b => b.onclick = async () => {
        if (!confirm('Estornar no Omie as baixas deste desconto (o desconto no contas a pagar e o recebimento no contas a receber)?')) return;
        b.disabled = true; try { const r = await post({a: 'desc_desfazer', id: b.dataset.desf}); alert(r.msg); } catch (err) { alert(err.message); } lista();
      });
    } catch (err) { $('#dd-lista').innerHTML = `<div class="erro">${esc(err.message)}</div>`; }
  }

  /* ---------------- acordos (termos de autorização de descontos) — só na página própria ---------------- */
  const AC = {lista: [], edit: null, aberto: {}};
  // agenda: quem tem acordo e relatório na data escolhida, e quanto o acordo pede
  async function agenda() {
    const el = document.getElementById('dd-agenda'); if (!el) return;
    if (!D.data) { el.innerHTML = ''; return; }
    el.innerHTML = `<p class="cf-dica"><span class="ao-spin"></span>conferindo os acordos com relatório em ${esc(br(D.data))}…</p>`;
    try {
      const j = await get({a: 'acordos_agenda', emp: emp(), data: D.data});
      if (!j.itens.length) { el.innerHTML = ''; return; }
      const pend = j.itens.filter(x => x.total > 0), sem = j.itens.filter(x => !(x.total > 0));
      el.innerHTML = `<div class="dc-agenda"><h3 style="margin:0 0 6px">Acordos a descontar no relatório de ${esc(br(D.data))}</h3>
        ${pend.length ? `<table class="ao-ptbl"><thead><tr><th>Corretor</th><th>Relatório</th><th>Combinado</th><th>Sugestão</th><th></th></tr></thead><tbody>${pend.map(x => `
          <tr><td><b>${esc(dec(x.corretor))}</b></td><td class="n">${brl(x.base)}</td>
          <td>${x.acordos.map(a => `<div>${esc(a.titulo)}: ${a.sugestao > 0 ? '<b>' + brl(a.sugestao) + '</b>' : `<span class="cf-dica">${esc(a.motivo || '—')}</span>`}${a.prox && a.sugestao > 0 ? ` <span class="cf-dica">(parcela venc. ${esc(a.prox.venc)}${a.prox.vencidas > 1 ? ', ' + a.prox.vencidas + ' vencidas' : ''})</span>` : ''}</div>`).join('')}</td>
          <td class="n"><b>${brl(x.total)}</b></td><td>${x.forn ? `<button type="button" class="btn" data-ag="${esc(x.forn)}" data-agn="${esc(x.forn_nome)}">Lançar</button>` : ''}</td></tr>`).join('')}</tbody></table>`
          : '<p class="cf-dica" style="margin:0">Nenhum acordo pendente para este relatório.</p>'}
        ${sem.length ? `<p class="cf-dica" style="margin:8px 0 0">Sem desconto a fazer: ${sem.map(x => esc(dec(x.corretor)) + ' (' + esc(x.base > 0 ? x.acordos.map(a => a.motivo).filter(Boolean)[0] || 'nada pendente' : 'sem relatório nesta data') + ')').join(' · ')}</p>` : ''}</div>`;
      $$('[data-ag]', el).forEach(b => b.onclick = () => abrirWizard({forn: b.dataset.ag, fornNome: b.dataset.agn}));
    } catch (err) { el.innerHTML = `<div class="erro">${esc(err.message)}</div>`; }
  }

  async function acordos() {
    const el = document.getElementById('dd-acordos'); if (!el) return;
    try { AC.lista = (await get({a: 'acordos_lista'})).acordos; } catch (err) { el.innerHTML = `<div class="erro">${esc(err.message)}</div>`; return; }
    renderAcordos();
  }
  function renderAcordos() {
    const el = document.getElementById('dd-acordos'); if (!el) return;
    const grupos = {}; AC.lista.forEach(a => { (grupos[a.chave] = grupos[a.chave] || []).push(a); });
    const ks = Object.keys(grupos).sort((x, y) => grupos[x][0].corretor.localeCompare(grupos[y][0].corretor));
    const barra = a => { const p = a.saldo_total ? Math.min(100, a.pago / a.saldo_total * 100) : 0; return `<div class="dc-bar"><span style="width:${p.toFixed(1)}%"></span></div>`; };
    el.innerHTML = `<div class="ao-alt-top"><div><h2>Acordos</h2><p class="kick" style="margin:0">O que foi combinado com cada corretor. O desconto do relatório já vem sugerido no "Novo desconto".</p></div>
        <div><button type="button" class="btn" id="ac-novo">Novo acordo</button></div></div>
      <div id="ac-form"></div>
      ${ks.length ? ks.map(k => { const g = grupos[k]; return `<div class="dc-acord">
        <div class="dc-acord-h"><b>${esc(dec(g[0].corretor))}</b><span class="cf-dica">${g.length} acordo${g.length === 1 ? '' : 's'} · falta ${brl(g.reduce((t, a) => t + (a.ativo ? a.saldo : 0), 0))}</span></div>
        ${g.map(a => `<div class="dc-ac${a.ativo ? '' : ' ign'}">
          <div class="dc-ac-t"><b>${esc(a.titulo)}</b>${a.ativo ? '' : ' <span class="st">encerrado</span>'}<div class="cf-dica" style="margin:0">${esc(regraTxt(a))} · desde ${esc(br(a.inicio))}${a.exclusivo_com ? ' · não no mesmo relatório que "' + esc((AC.lista.find(x => x.id === a.exclusivo_com) || {}).titulo || '') + '"' : ''}</div></div>
          <div class="dc-ac-n">${barra(a)}<div class="cf-dica" style="margin:2px 0 0">pago ${brl(a.pago)} de ${brl(a.saldo_total)} · <b>falta ${brl(a.saldo)}</b>${a.regra === 'fixo' && a.parcelas ? ' · ' + a.parcelas_feitas + '/' + a.parcelas + ' parcelas' : ''}${a.ultimo ? ' · último ' + brl(a.ultimo.valor) + ' em ' + esc(br(a.ultimo.data)) : ''}</div>${a.prox ? `<div class="cf-dica" style="margin:2px 0 0">no contas a receber: ${a.prox.abertas} parcela${a.prox.abertas === 1 ? '' : 's'} em aberto (${brl(a.prox.abertas * a.valor)}) · próxima venc. ${esc(a.prox.venc)}${Math.abs(a.prox.abertas * a.valor - a.saldo) > 0.05 ? ' · <b>difere do que falta no acordo</b>' : ''}</div>` : ''}</div>
          <div class="dc-ac-b">${a.termo ? `<a href="${API}?a=acordo_termo_ver&id=${a.id}" target="_blank" rel="noopener" class="ao-link">termo</a>` : '<span class="cf-dica">sem termo</span>'}
            <button type="button" class="ao-link" data-acver="${a.id}">${AC.aberto[a.id] ? 'ocultar' : 'descontos'}</button><button type="button" class="ao-link" data-aced="${a.id}">editar</button></div>
          ${AC.aberto[a.id] ? `<div class="dc-ac-l">${a.pago_inicial ? `<div class="cf-dica">até ${esc(br(a.data_base))}: ${brl(a.pago_inicial)} (já descontado antes do cadastro)</div>` : ''}${a.lanc.length ? a.lanc.map(l => `<div class="cf-dica">${esc(br(l.data))} · <b>${brl(l.valor)}</b>${l.doc ? ' · ' + esc(l.doc) : ''}${l.obs ? ' · ' + esc(dec(l.obs)).slice(0, 120) : ''}</div>`).join('') : (a.pago_inicial ? '' : '<div class="cf-dica">nenhum desconto ainda</div>')}${a.notas ? `<div class="cf-dica" style="margin-top:6px"><b>Notas:</b> ${esc(a.notas)}</div>` : ''}</div>` : ''}
        </div>`).join('')}</div>`; }).join('') : '<p class="cf-dica">Nenhum acordo cadastrado.</p>'}`;
    $('#ac-novo').onclick = () => formAcordo(null);
    $$('[data-aced]', el).forEach(b => b.onclick = () => formAcordo(AC.lista.find(a => a.id === +b.dataset.aced)));
    $$('[data-acver]', el).forEach(b => b.onclick = () => { AC.aberto[b.dataset.acver] = !AC.aberto[b.dataset.acver]; renderAcordos(); });
  }
  function formAcordo(a) {
    const f = document.getElementById('ac-form'), hoje = hojeIso();
    a = a || {regra: 'fixo', freq: 'semana', inicio: hoje, data_base: hoje, pago_inicial: 0, ativo: true};
    const irmaos = a.chave ? AC.lista.filter(x => x.chave === a.chave && x.id !== a.id) : [];
    const v = x => x === null || x === undefined ? '' : (typeof x === 'number' ? fmt(x) : x);
    f.innerHTML = `<div class="dc-acform"><h3 style="margin-top:0">${a.id ? 'Editar acordo' : 'Novo acordo'}</h3>
      <div class="ao-op"><div class="lin">
        ${a.id ? `<label>Corretor<input value="${esc(dec(a.corretor))}" disabled style="min-width:280px"></label>` : `<label>Corretor (nome ou CPF/CNPJ)<input id="af-busca" placeholder="digite 2+ letras" style="min-width:220px"></label><label>Escolhido<select id="af-forn" style="min-width:300px"><option value="">nenhum</option></select></label>`}
        <label style="flex:1;min-width:220px">O que está sendo pago<input id="af-titulo" value="${esc(a.titulo || '')}" placeholder="ex.: Adiantamentos de campanha"></label>
      </div><div class="lin">
        <label>Regra<select id="af-regra"><option value="fixo"${a.regra === 'fixo' ? ' selected' : ''}>Valor fixo</option><option value="pct"${a.regra === 'pct' ? ' selected' : ''}>% do relatório</option></select></label>
        <label class="af-fixo">Valor de cada desconto<input id="af-valor" value="${esc(v(a.valor))}" style="width:120px"></label>
        <label class="af-fixo">Nº de parcelas<input id="af-parc" type="number" min="1" value="${esc(a.parcelas ?? '')}" style="width:90px"></label>
        <label class="af-fixo">Última parcela (se diferente)<input id="af-ult" value="${esc(v(a.valor_ultima))}" style="width:120px"></label>
        <label class="af-pct">%<input id="af-pct" value="${esc(v(a.pct))}" style="width:70px"></label>
        <label class="af-pct">Teto por relatório<input id="af-teto" value="${esc(v(a.teto))}" style="width:120px"></label>
        <label>Frequência<select id="af-freq"><option value="semana"${a.freq === 'semana' ? ' selected' : ''}>1 por semana</option><option value="mes"${a.freq === 'mes' ? ' selected' : ''}>1 por mês</option></select></label>
      </div><div class="lin">
        <label>Valor total do acordo<input id="af-total" value="${esc(v(a.saldo_total))}" style="width:130px"></label>
        <label>Início<input id="af-inicio" type="date" value="${esc(a.inicio || hoje)}"></label>
        <label>Já descontado antes do cadastro<input id="af-pago" value="${esc(v(a.pago_inicial))}" style="width:120px"></label>
        <label>…até a data<input id="af-base" type="date" value="${esc(a.data_base || hoje)}"></label>
        ${irmaos.length ? `<label>Não no mesmo relatório que<select id="af-excl"><option value="">—</option>${irmaos.map(x => `<option value="${x.id}"${a.exclusivo_com === x.id ? ' selected' : ''}>${esc(x.titulo)}</option>`).join('')}</select></label>` : ''}
        <label><span>Situação</span><select id="af-ativo"><option value="1"${a.ativo ? ' selected' : ''}>Ativo</option><option value="0"${a.ativo ? '' : ' selected'}>Encerrado</option></select></label>
      </div><div class="lin">
        <label style="flex:1"><span>Observação da baixa — <code>{pago}</code> <code>{total}</code> <code>{parcela}</code> <code>{saldo}</code> <code>{valor}</code> viram os valores</span><input id="af-obs" value="${esc(a.obs_modelo || '')}" placeholder="Desconto referente ao acordo ({titulo}) - completando {pago} de {total}." style="width:100%"></label>
      </div><div class="lin">
        <label style="flex:1">Notas<input id="af-notas" value="${esc(a.notas || '')}" style="width:100%"></label>
        <label>Termo assinado (PDF/Word/imagem)<input id="af-termo" type="file" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png"></label>
      </div></div>
      <div style="display:flex;gap:12px;align-items:center;margin-top:8px"><button type="button" class="btn" id="af-salvar">Salvar acordo</button><button type="button" class="ao-link" id="af-cancelar">cancelar</button>
        ${a.id ? '<span style="flex:1"></span><button type="button" class="ao-link" id="af-excluir" style="color:#a1262a">excluir acordo</button>' : ''}</div></div>`;
    const regra = () => { const p = $('#af-regra').value === 'pct'; $$('.af-fixo', f).forEach(x => x.style.display = p ? 'none' : ''); $$('.af-pct', f).forEach(x => x.style.display = p ? '' : 'none'); };
    $('#af-regra').onchange = regra; regra();
    let forn = '', fornNome = '';
    if (!a.id) {
      let t; $('#af-busca').oninput = e => { clearTimeout(t); const q = e.target.value.trim(); if (q.length < 2) return; t = setTimeout(async () => {
        try { const j = await get({a: 'forn', emp: emp(), q}); $('#af-forn').innerHTML = `<option value="">${j.itens.length ? 'escolha…' : 'nada encontrado'}</option>` + j.itens.map(x => `<option value="${esc(x.id)}">${esc(dec(x.nome) + (x.doc ? ' — ' + x.doc : ''))}</option>`).join(''); } catch (err) { alert(err.message); }
      }, 300); };
      $('#af-forn').onchange = e => { forn = e.target.value; fornNome = forn ? e.target.selectedOptions[0].textContent.replace(/ — [\d./-]+$/, '') : ''; };
    }
    $('#af-cancelar').onclick = () => { f.innerHTML = ''; };
    const ex = $('#af-excluir'); if (ex) ex.onclick = async () => { if (!confirm(`Excluir o acordo "${a.titulo}" de ${dec(a.corretor)}? Os descontos no Omie não mudam.`)) return; try { await post({a: 'acordo_excluir', id: a.id}); f.innerHTML = ''; acordos(); agenda(); } catch (err) { alert(err.message); } };
    $('#af-salvar').onclick = async () => {
      const g = id => { const x = document.getElementById(id); return x ? x.value : ''; };
      const dados = {id: a.id || 0, empresa: a.empresa || emp(), chave: a.chave || '', forn, corretor: a.corretor || dec(fornNome), titulo: g('af-titulo'), regra: g('af-regra'), valor: g('af-valor'), parcelas: g('af-parc'), valor_ultima: g('af-ult'),
        pct: g('af-pct'), teto: g('af-teto'), freq: g('af-freq'), saldo_total: g('af-total'), inicio: g('af-inicio'), pago_inicial: g('af-pago'), data_base: g('af-base'), exclusivo_com: g('af-excl'),
        ativo: g('af-ativo') === '1', obs_modelo: g('af-obs'), notas: g('af-notas')};
      const fd = new FormData(); fd.append('csrf', CSRF); fd.append('dados', JSON.stringify({a: 'acordo_salvar', acordo: dados}));
      const arq = $('#af-termo').files[0]; if (arq) fd.append('termo', arq);
      const b = $('#af-salvar'); b.disabled = true;
      try {
        const r = await fetch(API, {method: 'POST', body: fd, credentials: 'same-origin'}); const j = await r.json().catch(() => ({erro: 'resposta inválida (HTTP ' + r.status + ')'}));
        if (j.erro) throw new Error(j.erro);
        f.innerHTML = ''; acordos(); agenda();
      } catch (err) { b.disabled = false; alert(err.message); }
    };
    f.scrollIntoView({behavior: 'smooth', block: 'start'});
  }

  /* ---------------- histórico de descontos lido do Omie (só na página própria) ---------------- */
  const H = {itens: [], sync: {}, emps: [], f: {mes: '', tipo: '', q: ''}, pend: 0, rodando: false};
  const TIPOS = {divida: 'Dívida', juros: 'Juros de adiantamento', misto: 'Juros + dívida', ignorar: 'Desconsiderar'};
  const iso = d => { const m = /^(\d{2})\/(\d{2})\/(\d{4})/.exec(d || ''); return m ? `${m[3]}-${m[2]}-${m[1]}` : ''; };
  const hojeIso = () => new Date(Date.now() - new Date().getTimezoneOffset() * 6e4).toISOString().slice(0, 10);
  async function hist(auto) {
    const el = document.getElementById('dd-hist'); if (!el) return;
    try {
      const j = await get({a: 'hist_lista'}); H.itens = j.itens; H.adi = j.adiantados || []; H.sync = j.sync || {}; H.emps = j.empresas || [];
      renderHist(); kpis();
      if (auto) {   // atualiza sozinho se a última leitura de alguma empresa tem mais de 6 h
        const velhas = H.emps.filter(e => !H.sync[e] || (Date.now() - new Date(H.sync[e].em.replace(' ', 'T')).getTime()) > 6 * 3600e3);
        if (velhas.length) sincronizar(velhas);
      }
    } catch (err) { el.innerHTML = `<div class="erro">${esc(err.message)}</div>`; }
  }
  async function sincronizar(emps) {
    if (H.rodando) return; H.rodando = true; renderHist();
    const erros = [];
    for (const e of emps) { try { await post({a: 'hist_sync', emp: e}); } catch (err) { erros.push(e + ': ' + err.message); } }
    H.rodando = false; await hist(false);
    if (erros.length) document.getElementById('dd-hist').insertAdjacentHTML('afterbegin', `<div class="erro">${esc(erros.join(' · '))}</div>`);
  }
  function filtrados() {
    const q = H.f.q.trim().toLowerCase();
    return H.itens.filter(x => (!H.f.mes || x.iso.slice(0, 7) === H.f.mes)
      && (!H.f.tipo || (H.f.tipo === 'revisar' ? (x.classe === 'misto' && !(x.juros > 0)) : H.f.tipo === 'juros' ? x.juros > 0 : H.f.tipo === 'divida' ? x.divida > 0 : H.f.tipo === 'ignorar' ? x.classe === 'ignorar' : true))
      && (!q || (dec(x.forn) + ' ' + x.doc + ' ' + x.nf + ' ' + x.obs).toLowerCase().includes(q)));
  }
  function renderHist() {
    const el = document.getElementById('dd-hist'); if (!el) return;
    const meses = [...new Set(H.itens.map(x => x.iso.slice(0, 7)))].sort().reverse();
    const nomeMes = m => new Date(+m.slice(0, 4), +m.slice(5) - 1, 1).toLocaleDateString('pt-BR', {month: 'long', year: 'numeric'});
    const ult = Object.values(H.sync).map(x => x.em).sort().pop();
    const L = filtrados(), nIgn = L.filter(x => x.classe === 'ignorar').length, tj = L.reduce((t, x) => t + x.juros, 0), td = L.reduce((t, x) => t + x.divida, 0);
    const revisar = H.itens.filter(x => x.classe === 'misto' && !(x.juros > 0)).length;
    el.innerHTML = `<div class="ao-alt-top"><div><h2>Histórico de descontos</h2>
        <p class="kick" style="margin:0">Todos os descontos dos relatórios, lançados por aqui ou direto no Omie. Se algum estiver no tipo errado, corrija na própria linha; <b>Desconsiderar</b> tira o desconto dos totais.</p></div>
        <div style="text-align:right">${H.rodando ? '<span class="ao-spin"></span>lendo o Omie…' : `<button type="button" class="btn" id="dh-sync">Buscar no Omie</button>`}
        <div class="cf-dica">${ult ? 'atualizado em ' + esc(ult.slice(8, 10) + '/' + ult.slice(5, 7) + ' ' + ult.slice(11, 16)) : 'ainda não lido'}</div></div></div>
      ${revisar ? `<div class="ao-nota">${revisar} desconto${revisar === 1 ? '' : 's'} com juros e dívida juntos sem valor separado — escolha "Juros + dívida" e informe quanto é juros (filtro "a revisar").</div>` : ''}
      <div class="ao-op"><div class="lin">
        <label>Mês<select id="dh-mes"><option value="">Todos</option>${meses.map(m => `<option value="${m}"${H.f.mes === m ? ' selected' : ''}>${esc(nomeMes(m))}</option>`).join('')}</select></label>
        <label>Tipo<select id="dh-tipo">${[['', 'Todos'], ['divida', 'Dívida'], ['juros', 'Juros de adiantamento'], ['revisar', 'A revisar'], ['ignorar', 'Desconsiderados']].map(([v, t]) => `<option value="${v}"${H.f.tipo === v ? ' selected' : ''}>${t}</option>`).join('')}</select></label>
        <label style="flex:1;min-width:220px">Corretor, documento ou observação<input id="dh-q" value="${esc(H.f.q)}" placeholder="buscar…"></label>
      </div></div>
      <div class="ao-res"><span>${L.length - nIgn} desconto${L.length - nIgn === 1 ? '' : 's'}${nIgn ? ` <span class="cf-dica">(+${nIgn} desconsiderado${nIgn === 1 ? '' : 's'})</span>` : ''}</span><span>Dívida: <b>${brl(td)}</b></span><span>Juros de adiantamento: <b>${brl(tj)}</b></span><span>Total: <b>${brl(td + tj)}</b></span></div>
      ${L.length ? `<div class="ao-scroll dh-caixa"><table class="ao-ptbl"><thead><tr><th>Data</th><th>Corretor/fornecedor</th><th>Nº documento</th><th>Nota fiscal</th><th>Valor do título</th><th>Desconto</th><th>Tipo</th><th>Juros</th><th>Dívida</th><th>Acordo</th><th>Observação da baixa</th></tr></thead><tbody>${L.slice(0, H.limite || 200).map(x => `
        <tr${x.classe === 'ignorar' ? ' class="ign"' : ''}><td>${esc(x.data)}${H.emps.length > 1 ? `<div class="cf-dica">${esc(x.empresa)}</div>` : ''}</td><td>${esc(dec(x.forn))}${x.ferramenta ? ' <span class="st">pela ferramenta</span>' : ''}</td><td>${esc(x.doc)}</td><td>${esc(x.nf)}</td>
        <td class="n">${x.valor_titulo ? brl(x.valor_titulo) : ''}</td><td class="n"><b>${brl(x.desconto)}</b></td>
        <td><select data-hc="${x.id}" title="${x.manual ? 'corrigido à mão (automático: ' + esc(TIPOS[x.auto]) + ')' : 'automático'}">${Object.entries(TIPOS).map(([v, t]) => `<option value="${v}"${x.classe === v ? ' selected' : ''}>${t}${x.manual && x.classe === v ? ' ✎' : ''}</option>`).join('')}${x.manual ? '<option value="">↺ voltar ao automático</option>' : ''}</select></td>
        <td class="n">${x.juros ? brl(x.juros) : ''}${x.classe === 'misto' && !(x.juros > 0) ? '<span class="is aviso">a revisar</span>' : ''}</td><td class="n">${x.divida ? brl(x.divida) : ''}</td>
        <td>${x.ferramenta && x.acordo ? `<span class="cf-dica">${esc((x.acordos.find(a => a.id === x.acordo.id) || {}).titulo || '')}</span>` : x.acordos && x.acordos.length && (x.divida > 0 || x.acordo) ? `<select data-hv="${x.id}" title="${x.acordo ? (x.acordo.origem === 'auto' ? 'vinculado automaticamente' : x.acordo.origem === 'ferramenta' ? 'lançado pela ferramenta' : 'vinculado à mão') + ' · ' + brl(x.acordo.valor) : 'não conta em nenhum acordo'}"><option value="0">—</option>${x.acordos.map(a => `<option value="${a.id}"${x.acordo && x.acordo.id === a.id ? ' selected' : ''}>${esc(a.titulo)}</option>`).join('')}</select>` : ''}</td>
        <td style="max-width:340px;font-size:13px">${esc(dec(x.obs).replace(/\|/g, ' ⏎ ')).slice(0, 220)}</td></tr>`).join('')}</tbody></table></div>
        ${L.length > (H.limite || 200) ? `<p><button type="button" class="ao-link" id="dh-mais">mostrar todos (${L.length})</button></p>` : ''}` : '<p class="cf-dica">Nenhum desconto com esses filtros.</p>'}`;
    const b = document.getElementById('dh-sync'); if (b) b.onclick = () => sincronizar(H.emps);
    document.getElementById('dh-mes').onchange = e => { H.f.mes = e.target.value; renderHist(); };
    document.getElementById('dh-tipo').onchange = e => { H.f.tipo = e.target.value; renderHist(); };
    const q = document.getElementById('dh-q'); q.oninput = e => { H.f.q = e.target.value; clearTimeout(H.t); H.t = setTimeout(() => { renderHist(); const n = document.getElementById('dh-q'); n.focus(); n.setSelectionRange(n.value.length, n.value.length); }, 250); };
    const m = document.getElementById('dh-mais'); if (m) m.onclick = () => { H.limite = 100000; renderHist(); };
    $$('[data-hv]', el).forEach(s => s.onchange = async () => {
      const x = H.itens.find(i => i.id === +s.dataset.hv); let valor = '';
      if (+s.value && x.divida < x.desconto) valor = fmt(x.divida);
      try { await post({a: 'hist_vincular', id: x.id, acordo: +s.value, valor}); await hist(false); acordos(); } catch (err) { alert(err.message); renderHist(); }
    });
    $$('[data-hc]', el).forEach(s => s.onchange = async () => {
      const x = H.itens.find(i => i.id === +s.dataset.hc); let juros = '';
      if (s.value === 'misto') { juros = prompt(`Quanto dos ${brl(x.desconto)} é juros de adiantamento? (o resto conta como dívida)`, x.juros ? fmt(x.juros) : ''); if (juros === null) { renderHist(); return; } }
      try { await post({a: 'hist_corrigir', id: x.id, classe: s.value, juros}); await hist(false); } catch (err) { alert(err.message); renderHist(); }
    });
  }

  // números do topo (só na página própria), a partir do histórico do Omie, no período escolhido (padrão: tudo)
  const PER = [['tudo', 'Tudo'], ['ano', 'Este ano'], ['mes', 'Este mês'], ['mesant', 'Mês passado'], ['semana', 'Esta semana']];
  function periodo(c) {
    const h = hojeIso(), d = new Date(h + 'T12:00:00'), f = x => new Date(x - x.getTimezoneOffset() * 6e4).toISOString().slice(0, 10);
    if (c === 'ano') return [h.slice(0, 4) + '-01-01', h];
    if (c === 'mes') return [h.slice(0, 7) + '-01', h];
    if (c === 'mesant') { const i = new Date(d.getFullYear(), d.getMonth() - 1, 1), fim = new Date(d.getFullYear(), d.getMonth(), 0); return [f(i), f(fim)]; }
    if (c === 'semana') { const i = new Date(d); i.setDate(i.getDate() - ((i.getDay() + 6) % 7)); return [f(i), h]; }
    return ['0000', '9999'];
  }
  function kpis() {
    const k = document.getElementById('dc-kpis'); if (!k) return;
    H.per = H.per || 'tudo';
    const [de, ate] = periodo(H.per), L = H.itens.filter(x => x.iso >= de && x.iso <= ate && x.classe !== 'ignorar');
    const dv = L.reduce((t, x) => t + x.divida, 0), jr = L.reduce((t, x) => t + x.juros, 0);
    const A = (H.adi || []).filter(x => x.iso >= de && x.iso <= ate), ta = A.reduce((t, x) => t + x.valor, 0);
    const desde = H.itens.filter(x => x.classe !== 'ignorar').map(x => x.iso).sort()[0];
    const quando = H.per === 'tudo' ? (desde ? 'desde ' + desde.slice(8, 10) + '/' + desde.slice(5, 7) + '/' + desde.slice(0, 4) : '') : (de.split('-').reverse().join('/') + ' a ' + ate.split('-').reverse().join('/'));
    const pct = ta ? ' · os juros equivalem a ' + (jr / ta * 100).toLocaleString('pt-BR', {maximumFractionDigits: 2}) + '% do adiantado' : '';
    k.innerHTML = `<div class="per">${PER.map(([c, t]) => `<button type="button" data-per="${c}"${H.per === c ? ' class="on"' : ''}>${t}</button>`).join('')}
        ${quando ? `<span class="per-q">${esc(quando)}</span>` : ''}</div>
      <div class="grupo g1">
        <div class="tit">Descontos dos relatórios no período</div>
        <div class="big">${brl(dv + jr)}</div>
        <div class="det">dos quais <b>${brl(dv)}</b> referente a dívidas<br>e <b>${brl(jr)}</b> referente a juros de adiantamento</div>
        <small>${L.length} desconto${L.length === 1 ? '' : 's'}</small>
      </div>
      <div class="grupo">
        <div class="tit">Adiantamentos concedidos a corretores no período</div>
        <div class="big">${brl(ta)}</div>
        <div class="det">valor bruto de ${A.length} título${A.length === 1 ? '' : 's'} adiantado${A.length === 1 ? '' : 's'}</div>
        <small>${pct.replace(' · ', '')}</small>
      </div>
      <div class="fila-q">${H.pend ? `<b>${H.pend}</b> título${H.pend === 1 ? '' : 's'} na fila do Pix` : 'Fila do Pix vazia'}</div>`;
    $$('[data-per]', k).forEach(b => b.onclick = () => { H.per = b.dataset.per; kpis(); });
  }

  if (PAGINA) { D.carregado = true; tela(); }
  document.getElementById('ao-emp').addEventListener('change', () => { if (D.carregado) tela(); });
})();
