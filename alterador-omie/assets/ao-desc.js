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

  const D = {forn: '', fornNome: '', data: proximaQuinta(), op: null, sel: {}, rid: '', acs: {}, acR: {}, acObs: {}, valor: '', obsDesc: 'Referente a renegociação de dívida.', obsRec: 'Descontado no relatório {doc}.', carregado: false};
  const emp = () => $('#ao-emp').value;

  function tela() {
    el.innerHTML = `
      ${abre('')}
        <h2 style="margin-top:0">Novo desconto</h2>
        <p class="cf-dica" style="margin-top:0">Desconta o valor do relatório do corretor e lança o recebimento na dívida dele, conferidos na hora.</p>
        <div class="ao-op"><div class="lin">
          <label>Previsão de pagamento<input type="date" id="dd-data" value="${esc(D.data)}"></label>
          <label>Corretor / fornecedor (nome ou CPF/CNPJ)<input id="dd-busca" placeholder="digite 2+ letras" style="min-width:260px"></label>
          <label>Escolhido<select id="dd-forn" style="min-width:320px">${D.forn ? `<option value="${esc(D.forn)}" selected>${esc(D.fornNome)}</option>` : '<option value="">nenhum</option>'}</select></label>
          <button type="button" class="btn" id="dd-buscar">Buscar contas</button>
        </div></div>
        ${PAGINA ? '<div id="dd-agenda"></div>' : ''}
        <div id="dd-op"></div>
      ${fecha()}
      ${PAGINA ? abre('dd-acordos') + fecha() : ''}
      ${abre('dd-fila', true)}${fecha()}
      ${abre('dd-lista')}${fecha()}
      ${PAGINA ? abre('dd-hist', true) + fecha() : ''}`;
    let tmo;
    $('#dd-busca').addEventListener('input', e => {
      clearTimeout(tmo); const q = e.target.value.trim(); if (q.length < 2) return;
      tmo = setTimeout(async () => {
        try {
          const j = await get({a: 'forn', emp: emp(), q});
          if ($('#dd-busca').value.trim() !== q) return;
          const s = $('#dd-forn'), atual = D.forn ? `<option value="${esc(D.forn)}" selected>${esc(D.fornNome)}</option>` : '';
          s.innerHTML = (atual || `<option value="">${j.itens.length ? j.itens.length + ' encontrado(s) — escolha…' : 'nada encontrado'}</option>`) + j.itens.filter(x => x.id !== D.forn).map(x => `<option value="${esc(x.id)}">${esc(dec(x.nome) + (x.doc ? ' — ' + x.doc : ''))}</option>`).join('');
        } catch (err) { msg(err.message, 'erro'); }
      }, 300);
    });
    $('#dd-forn').addEventListener('change', e => { D.forn = e.target.value; D.fornNome = e.target.value ? e.target.selectedOptions[0].textContent.replace(/ — [\d./-]+$/, '') : ''; if (D.forn) buscar(); });
    $('#dd-data').addEventListener('change', e => { D.data = e.target.value; agenda(); if (D.forn) buscar(); });
    $('#dd-buscar').onclick = buscar;
    if (D.op) renderOp();
    lista();
    if (PAGINA) { hist(true); agenda(); acordos(); }
  }
  function msg(t, tipo) { const o = $('#dd-op'); if (o) o.insertAdjacentHTML('afterbegin', `<div class="${tipo === 'erro' ? 'erro' : tipo === 'nota' ? 'ao-nota' : 'ok-box'}" data-msg>${esc(t)}</div>`); }

  async function buscar() {
    if (!D.forn) { msg('Escolha o corretor/fornecedor.', 'erro'); return; }
    const o = $('#dd-op'); o.innerHTML = '<p><span class="ao-spin"></span>buscando as contas direto no Omie…</p>';
    try {
      D.op = await get({a: 'desc_opcoes', emp: emp(), forn: D.forn, data: br(D.data)});
      D.sel = {}; D.rid = ''; D.acs = {}; D.acR = {}; D.acObs = {};
      const s = D.op.sugestao, acs = (D.op.acordos || []).filter(a => a.sugestao > 0);
      if (s && D.op.R.some(r => r.id === s.r_id)) D.rid = s.r_id; else if (D.op.R.length === 1) D.rid = D.op.R[0].id;
      // o combinado no acordo vem primeiro — um acordo por lançamento (cada um recebe na sua conta a receber)
      // todos os acordos com desconto sugerido já vêm marcados (vários = lançamentos separados, cada um na sua conta a receber)
      if (acs.length) { acs.forEach(a => marcaAcordo(a)); if (acs.length === 1 && acs[0].r_sug && D.op.R.some(r => r.id === acs[0].r_sug)) D.rid = acs[0].r_sug; somaAcordos(); }
      else if (s) { D.valor = fmt(s.valor); if (s.obs_desc) D.obsDesc = s.obs_desc; }
      if (D.valor) distribuir();
      renderOp();
    } catch (err) { o.innerHTML = `<div class="erro">${esc(err.message)}</div>`; }
  }

  // valor e observação do desconto a partir dos acordos marcados
  function somaAcordos() {
    const ids = Object.keys(D.acs);
    if (!ids.length) return;
    D.valor = fmt(ids.reduce((t, id) => t + num(D.acs[id]), 0));
    if (ids.length === 1) D.obsDesc = D.acObs[ids[0]] || D.obsDesc;
  }
  function marcaAcordo(a) {
    D.acs[a.id] = fmt(a.sugestao || 0);
    if (a.r_sug && D.op.R.some(r => r.id === a.r_sug)) D.acR[a.id] = a.r_sug;
    D.acObs[a.id] = a.obs_sug || `Desconto referente ao acordo (${a.titulo}).`;
  }
  // vários acordos: um lançamento por acordo. Cada um pega, se der, uma conta a pagar só dele (a menor que cubra); senão completa
  // com o que sobrou das maiores — sem passar do valor de cada conta.
  function planoMulti() {
    const op = D.op, cap = {}; op.P.forEach(p => { cap[p.id] = p.valor; });
    const ids = Object.keys(D.acs).sort((x, y) => num(D.acs[y]) - num(D.acs[x]));
    return ids.map(id => {
      const a = op.acordos.find(x => String(x.id) === id), v = Math.round(num(D.acs[id]) * 100) / 100, itens = [];
      let falta = v;
      const cobre = op.P.filter(p => cap[p.id] === p.valor && p.valor + 0.004 >= v).sort((x, y) => x.valor - y.valor)[0];
      if (cobre && v > 0) { itens.push([cobre.id, v]); cap[cobre.id] = Math.round((cap[cobre.id] - v) * 100) / 100; falta = 0; }
      for (const p of [...op.P].sort((x, y) => cap[y.id] - cap[x.id])) { if (falta <= 0.004) break; const x = Math.min(cap[p.id], falta); if (x <= 0) continue; itens.push([p.id, Math.round(x * 100) / 100]); cap[p.id] = Math.round((cap[p.id] - x) * 100) / 100; falta = Math.round((falta - x) * 100) / 100; }
      return {id, a, valor: v, itens, falta, rid: D.acR[id] || '', obs: D.acObs[id] || ''};
    });
  }
  const regraTxt = a => (a.regra === 'pct' ? `${String(a.pct).replace('.', ',')}% do relatório${a.teto ? ', até ' + brl(a.teto) : ''}` : `${brl(a.valor)}${a.parcelas ? ' × ' + a.parcelas : ''}${a.valor_ultima ? ' (última ' + brl(a.valor_ultima) + ')' : ''}`) + (a.freq === 'mes' ? ', 1 por mês' : ', 1 por semana');

  // Sugere de onde descontar: um título que cubra o valor inteiro (o menor que cubra); se nenhum cobrir, enche do maior para o menor.
  function distribuir() {
    const v = num(D.valor); D.sel = {}; if (!v || !D.op) return;
    const ps = D.op.P;
    const cobre = ps.filter(p => p.valor + 0.004 >= v).sort((a, b) => a.valor - b.valor)[0];
    if (cobre) { D.sel[cobre.id] = fmt(v); return; }
    let falta = v;
    for (const p of [...ps].sort((a, b) => b.valor - a.valor)) { if (falta <= 0) break; const x = Math.min(p.valor, falta); D.sel[p.id] = fmt(x); falta = Math.round((falta - x) * 100) / 100; }
  }

  function renderOp() {
    const o = $('#dd-op'), op = D.op;
    const tot = Object.values(D.sel).reduce((s, x) => s + num(x), 0), v = num(D.valor);
    const r = op.R.find(x => x.id === D.rid);
    let h = '';
    if (op.erro_ad) h += `<div class="erro">${esc(op.erro_ad)}</div>`;
    if ((op.acordos || []).length) {
      h += `<div class="dc-acbox"><h3 style="margin:0 0 6px">O que foi combinado com ${esc(dec(D.fornNome))}</h3><table class="ao-ptbl"><thead><tr><th></th><th>Acordo</th><th>Regra</th><th>Pago</th><th>Falta</th><th>Neste relatório</th></tr></thead><tbody>${op.acordos.map(a => `
        <tr><td><input type="checkbox" data-ac="${a.id}"${D.acs[a.id] !== undefined ? ' checked' : ''}></td><td><b>${esc(a.titulo)}</b>${a.termo ? ` <a href="${API}?a=acordo_termo_ver&id=${a.id}" target="_blank" rel="noopener" class="cf-dica">termo</a>` : ''}</td>
        <td>${esc(regraTxt(a))}${a.prox ? `<div class="cf-dica" style="margin:2px 0 0">parcela no contas a receber: venc. <b>${esc(a.prox.venc)}</b>${a.prox.vencidas > 1 ? ` · ${a.prox.vencidas} vencidas` : ''}</div>` : ''}</td><td class="n">${brl(a.pago)}${a.regra === 'fixo' && a.parcelas ? `<div class="cf-dica" style="margin:0">${a.parcelas_feitas} de ${a.parcelas} parcelas</div>` : ''}</td><td class="n">${brl(a.saldo)}</td>
        <td>${a.sugestao > 0 || D.acs[a.id] !== undefined ? `<input data-acv="${a.id}" value="${esc(D.acs[a.id] ?? fmt(a.sugestao))}" style="width:100px"${D.acs[a.id] === undefined ? ' disabled' : ''}>` : ''}${a.motivo ? `<div class="cf-dica" style="margin:2px 0 0">${esc(a.motivo)}</div>` : ''}${a.ultimo ? `<div class="cf-dica" style="margin:2px 0 0">último: ${brl(a.ultimo.valor)} em ${esc(br(a.ultimo.data))}</div>` : ''}</td></tr>`).join('')}</tbody></table>
        ${Object.keys(D.acs).length > 1 ? '<p class="cf-dica" style="margin:6px 0 0">Mais de um acordo marcado: cada um vira um lançamento separado, recebendo na sua conta a receber.</p>' : ''}</div>`;
    }
    const multi = Object.keys(D.acs).length > 1;
    if (multi) {
      const pl = planoMulti(), docP = id => { const p = op.P.find(x => x.id === id); return p ? (p.doc || 'título de ' + brl(p.valor)) : id; };
      const ok = pl.every(x => x.valor > 0 && x.falta <= 0.004 && x.rid);
      h += `<h3 style="margin:14px 0 4px">Lançamentos separados (${pl.length})</h3><div class="ao-scroll"><table class="ao-ptbl"><thead><tr><th>Acordo</th><th>Valor</th><th>Desconta de (contas a pagar de ${esc(br(D.data))})</th><th>Recebe em (conta a receber)</th><th>Observação do desconto</th></tr></thead><tbody>${pl.map(x => `
        <tr><td><b>${esc(x.a.titulo)}</b></td><td class="n"><b>${brl(x.valor)}</b></td>
        <td>${x.itens.map(([pid, v]) => `<div>${esc(docP(pid))}: ${brl(v)}</div>`).join('')}${x.falta > 0.004 ? `<div class="is erro">faltam ${brl(x.falta)} — o relatório não cobre</div>` : ''}</td>
        <td><select data-mr="${x.id}" style="max-width:260px"><option value="">escolha…</option>${op.R.map(r => `<option value="${r.id}"${x.rid === r.id ? ' selected' : ''}>${esc((r.doc ? r.doc + ' · ' : '') + brl(r.valor) + ' · venc. ' + r.venc)}</option>`).join('')}</select></td>
        <td><input data-mo="${x.id}" value="${esc(x.obs)}" style="width:100%;min-width:260px"></td></tr>`).join('')}</tbody></table></div>
        <div class="ao-op"><div class="lin"><label style="flex:1"><span>Observação do recebimento (contas a receber) — <code>{doc}</code> vira o Nº do documento</span><input id="dd-obsr" value="${esc(D.obsRec)}" style="width:100%"></label></div></div>`;
      h += ok ? `<div class="ao-conf"><span>${esc(dec(D.fornNome))}: ${pl.length} lançamentos separados, total ${brl(pl.reduce((t, x) => t + x.valor, 0))}.</span><button type="button" class="btn" id="dd-exec-m">Executar ${pl.length} lançamentos no Omie</button></div>`
        : '<div class="ao-res"><span class="bl">confira os valores e escolha a conta a receber de cada lançamento</span></div>';
      o.innerHTML = h;
      $$('[data-mr]', o).forEach(i => i.onchange = () => { D.acR[i.dataset.mr] = i.value; renderOp(); });
      $$('[data-mo]', o).forEach(i => i.oninput = () => { D.acObs[i.dataset.mo] = i.value; });
      $('#dd-obsr').oninput = e => { D.obsRec = e.target.value; };
      ligaAcordos(o);
      const xm = $('#dd-exec-m'); if (xm) xm.onclick = () => executarMulti(pl);
      return;
    }
    h += `<div class="ao-op"><div class="lin">
        <label>Valor do desconto<input id="dd-valor" value="${esc(D.valor)}" placeholder="0,00" style="width:130px"></label>
        <button type="button" class="ao-link" id="dd-dist">sugerir de onde descontar</button>
        ${op.sugestao ? `<span class="cf-dica">último desconto deste cadastro: <b>${brl(op.sugestao.valor)}</b></span>` : ''}
      </div></div>`;
    h += `<h3 style="margin:14px 0 4px">Contas a pagar — previsão ${esc(br(D.data))} <span class="cf-dica">(de onde descontar)</span></h3>`;
    h += op.P.length ? `<div class="ao-scroll"><table class="ao-ptbl"><thead><tr><th></th><th>Nº documento</th><th>Parcela</th><th>Vencimento</th><th>Valor</th><th>Situação</th><th>Observação</th><th>Descontar</th></tr></thead><tbody>${op.P.map(p => `
        <tr><td><input type="checkbox" data-p="${p.id}"${D.sel[p.id] !== undefined ? ' checked' : ''}></td><td>${esc(p.doc) || '<span class="cf-dica">(sem nº — será gerado)</span>'}</td><td>${esc(p.parc)}</td><td>${esc(p.venc)}</td>
        <td class="n">${brl(p.valor)}${p.original && Math.abs(p.original - p.valor) > 0.004 ? `<div class="cf-dica" style="margin:0">saldo · original ${brl(p.original)}</div>` : ''}</td><td><span class="st ${esc(p.status.replace(/\s+/g, '-'))}">${esc(p.status)}</span></td><td style="max-width:300px">${esc(dec(p.obs).replace(/\|/g, ' ⏎ ')).slice(0, 160)}</td>
        <td><input data-pv="${p.id}" value="${esc(D.sel[p.id] || '')}" style="width:100px"${D.sel[p.id] === undefined ? ' disabled' : ''}></td></tr>`).join('')}</tbody></table></div>`
      : `<p class="cf-dica">Nenhuma conta a pagar em aberto deste cadastro com previsão ${esc(br(D.data))}. <button type="button" class="ao-link" id="dd-todas">ver todas as datas</button></p>`;
    h += '<h3 style="margin:14px 0 4px">Contas a receber em aberto <span class="cf-dica">(a dívida que recebe o valor)</span></h3>';
    h += op.R.length ? `<div class="ao-scroll"><table class="ao-ptbl"><thead><tr><th></th><th>Nº documento</th><th>Vencimento</th><th>Valor</th><th>Situação</th><th>Conta corrente</th><th>Observação</th></tr></thead><tbody>${op.R.map(x => `
        <tr><td><input type="radio" name="dd-r" value="${x.id}"${D.rid === x.id ? ' checked' : ''}></td><td>${esc(x.doc)}</td><td>${esc(x.venc)}</td><td class="n">${brl(x.valor)}${x.original && Math.abs(x.original - x.valor) > 0.004 ? `<div class="cf-dica" style="margin:0">saldo · original ${brl(x.original)}</div>` : ''}</td>
        <td><span class="st ${esc(x.status.replace(/\s+/g, '-'))}">${esc(x.status)}</span></td><td>${esc(x.cc)}</td><td style="max-width:340px">${esc(dec(x.obs).replace(/\|/g, ' ⏎ ')).slice(0, 180)}</td></tr>`).join('')}</tbody></table></div>`
      : '<p class="cf-dica">Nenhuma conta a receber em aberto deste cadastro.</p>';
    h += `<div class="ao-op"><div class="lin">
        <label style="flex:1">Observação do desconto (contas a pagar)<input id="dd-obsd" value="${esc(D.obsDesc)}" style="width:100%"></label>
        <label style="flex:1"><span>Observação do recebimento (contas a receber) — <code>{doc}</code> vira o Nº do documento</span><input id="dd-obsr" value="${esc(D.obsRec)}" style="width:100%"></label>
      </div></div>`;
    const okSoma = v > 0 && Math.abs(tot - v) < 0.005;
    h += `<div class="ao-res"><span class="${okSoma ? 'ok' : 'bl'}">Descontando ${brl(tot)}${v ? ' de ' + brl(v) : ''}</span>${r ? `<span>recebe em: ${esc(r.doc || ('título de ' + brl(r.valor) + ', venc. ' + r.venc))} (${esc(r.cc)})</span>` : '<span class="bl">escolha a conta a receber</span>'}</div>`;
    if (okSoma && r) h += `<div class="ao-conf"><span>${esc(dec(D.fornNome))}: desconto de ${brl(v)} em ${Object.keys(D.sel).length} conta(s) a pagar + recebimento de ${brl(v)} na conta a receber.</span><button type="button" class="btn" id="dd-exec">Executar desconto no Omie</button></div>`;
    o.innerHTML = h;
    $('#dd-valor').addEventListener('change', e => { D.valor = e.target.value; distribuir(); renderOp(); });
    $('#dd-dist').onclick = () => { D.valor = $('#dd-valor').value; distribuir(); renderOp(); };
    $$('[data-p]', o).forEach(c => c.onchange = () => { const id = c.dataset.p; if (c.checked) { const falta = Math.max(0, num(D.valor) - Object.values(D.sel).reduce((s, x) => s + num(x), 0)); const p = op.P.find(x => x.id === id); D.sel[id] = fmt(Math.min(p.valor, falta)); } else delete D.sel[id]; renderOp(); });
    $$('[data-pv]', o).forEach(i => i.onchange = () => { D.sel[i.dataset.pv] = i.value; renderOp(); });
    $$('input[name=dd-r]', o).forEach(i => i.onchange = () => { D.rid = i.value; renderOp(); });
    $('#dd-obsd').oninput = e => { D.obsDesc = e.target.value; };
    $('#dd-obsr').oninput = e => { D.obsRec = e.target.value; };
    const t = $('#dd-todas'); if (t) t.onclick = () => { D.data = ''; $('#dd-data').value = ''; buscar(); };
    ligaAcordos(o);
    const x = $('#dd-exec'); if (x) x.onclick = executar;
  }

  function ligaAcordos(o) {
    const op = D.op;
    $$('[data-ac]', o).forEach(c => c.onchange = () => {
      const a = op.acordos.find(x => String(x.id) === c.dataset.ac);
      if (c.checked) marcaAcordo(a); else { delete D.acs[a.id]; delete D.acR[a.id]; delete D.acObs[a.id]; }
      const ids = Object.keys(D.acs);
      if (ids.length === 1 && D.acR[ids[0]]) D.rid = D.acR[ids[0]];
      somaAcordos(); if (!ids.length) D.valor = ''; distribuir(); renderOp();
    });
    $$('[data-acv]', o).forEach(i => i.onchange = () => {
      D.acs[i.dataset.acv] = i.value;
      const a = op.acordos.find(x => String(x.id) === i.dataset.acv);   // valor mudado à mão: a observação perde o "completando"
      if (a && num(i.value) !== a.sugestao) D.acObs[a.id] = `Desconto referente ao acordo (${a.titulo}) - R$ ${i.value}.`;
      somaAcordos(); distribuir(); renderOp();
    });
  }

  // vários acordos: executa um desconto por acordo, em sequência (para no primeiro erro)
  async function executarMulti(pl) {
    if (!confirm(`Lançar no Omie ${pl.length} descontos separados para ${dec(D.fornNome)}:\n\n` + pl.map(x => `• ${x.a.titulo}: ${brl(x.valor)}`).join('\n') + '\n\nCada um com o recebimento na sua conta a receber.')) return;
    const b = $('#dd-exec-m'); b.disabled = true;
    const res = [];
    for (const [i, x] of pl.entries()) {
      b.textContent = `executando ${i + 1} de ${pl.length}… (até ~20 s cada)`;
      try {
        const r = await post({a: 'desc_executar', emp: emp(), forn: D.forn, forn_nome: dec(D.fornNome), data: br(D.data), itens: x.itens, r_id: x.rid, obs_desc: x.obs, obs_rec: D.obsRec, acordos: [[x.id, x.valor]]});
        res.push(`${x.a.titulo}: ${r.ok ? 'lançado' : 'não concluiu — ' + r.msg}`);
        if (!r.ok) break;
      } catch (err) { res.push(`${x.a.titulo}: erro — ${err.message}`); break; }
      if (i < pl.length - 1) await new Promise(r => setTimeout(r, 3000));   // o Omie não gosta de mexer no mesmo título em sequência
    }
    D.op = null; D.sel = {}; D.valor = ''; D.acs = {}; D.acR = {}; D.acObs = {};
    if (PAGINA) { hist(false); agenda(); acordos(); }
    const tudo = res.length === pl.length && res.every(t => / lançado$/.test(t));
    $('#dd-op').innerHTML = `<div class="${tudo ? 'ok-box' : 'erro'}">${res.map(esc).join('<br>')}${tudo ? '' : '<br>Veja abaixo o que foi feito.'}</div>`;
    lista();
  }

  async function executar() {
    const b = $('#dd-exec');
    if (!confirm(`Lançar no Omie: desconto de ${brl(num(D.valor))} para ${dec(D.fornNome)} e o recebimento do mesmo valor na conta a receber?`)) return;
    b.disabled = true; b.textContent = 'executando… (até ~20 s)';
    try {
      const r = await post({a: 'desc_executar', emp: emp(), forn: D.forn, forn_nome: dec(D.fornNome), data: br(D.data), itens: Object.entries(D.sel).map(([id, v]) => [id, num(v)]), r_id: D.rid, obs_desc: D.obsDesc, obs_rec: D.obsRec, acordos: Object.entries(D.acs).map(([id, v]) => [id, num(v)])});
      D.op = null; D.sel = {}; D.valor = ''; D.acs = {}; D.acR = {}; D.acObs = {};
      if (PAGINA) { hist(false); agenda(); acordos(); }
      $('#dd-op').innerHTML = r.ok ? '<div class="ok-box">Desconto lançado. Veja o resultado e a fila do Pix abaixo.</div>' : `<div class="erro">Não concluiu: ${esc(r.msg)} — veja abaixo o que foi feito.</div>`;
      lista();
    } catch (err) { b.disabled = false; b.textContent = 'Executar desconto no Omie'; alert(err.message); }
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
      $('#dd-lista').innerHTML = `<h2 style="margin-top:0">Descontos lançados</h2>${j.descontos.length ? `<table class="ao-ptbl"><thead><tr><th>Quando</th><th>Quem</th><th>Empresa</th><th>Corretor/fornecedor</th><th>Valor</th><th>Contas a pagar</th><th>Situação</th><th></th></tr></thead><tbody>${j.descontos.map(d => `
          <tr><td>${esc(d.em)}</td><td>${esc(d.por || '')}</td><td>${esc(d.empresa)}</td><td>${esc(dec(d.forn))}</td><td class="n">${brl(d.valor)}</td>
          <td>${d.itens.map(i => `${esc(i.doc)}${i.doc_gerado ? ' <span class="st">nº gerado</span>' : ''}: ${brl(i.valor)}`).join('<br>')}</td>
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
      $$('[data-ag]', el).forEach(b => b.onclick = () => {
        D.forn = b.dataset.ag; D.fornNome = b.dataset.agn;
        $('#dd-forn').innerHTML = `<option value="${esc(D.forn)}" selected>${esc(D.fornNome)}</option>`;
        buscar(); document.getElementById('dd-op').scrollIntoView({behavior: 'smooth', block: 'start'});
      });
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
  document.querySelectorAll('[data-aba="descontos"]').forEach(b => b.addEventListener('click', () => { if (!D.carregado) { D.carregado = true; tela(); } else lista(); }));
  document.getElementById('ao-emp').addEventListener('change', () => { D.forn = ''; D.fornNome = ''; D.op = null; if (D.carregado) tela(); });
})();
