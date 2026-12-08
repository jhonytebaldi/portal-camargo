/* alterador-omie/assets/ao-desc.js — aba "Descontos": desconto semanal de dívida de corretor/fornecedor
   (baixa de desconto no contas a pagar + recebimento no contas a receber) e a fila do "Valor do Pagamento" do Pix. */
(function () {
  'use strict';
  const raiz = document.getElementById('ao'), el = document.getElementById('ao-desc');
  if (!raiz || !el) return;
  const CSRF = raiz.dataset.csrf;
  const $ = (s, e) => (e || document).querySelector(s), $$ = (s, e) => [...(e || document).querySelectorAll(s)];
  const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
  const dec = s => String(s == null ? '' : s).replace(/&(amp|lt|gt|quot|#39);/g, (x, k) => ({amp: '&', lt: '<', gt: '>', quot: '"', '#39': "'"}[k]));
  const brl = v => 'R$ ' + (+v || 0).toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
  const num = s => { s = String(s || '').trim().replace(/r\$|\s/gi, ''); if (s.includes(',')) s = s.replace(/\./g, '').replace(',', '.'); const n = parseFloat(s); return isNaN(n) ? 0 : Math.round(n * 100) / 100; };
  const fmt = n => (+n || 0).toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
  async function get(p) { const r = await fetch('api.php?' + new URLSearchParams(p), {credentials: 'same-origin'}); const j = await r.json().catch(() => ({erro: 'resposta inválida (HTTP ' + r.status + ')'})); if (j.erro) throw new Error(j.erro); return j; }
  async function post(d) { const fd = new FormData(); fd.append('csrf', CSRF); fd.append('dados', JSON.stringify(d)); const r = await fetch('api.php', {method: 'POST', body: fd, credentials: 'same-origin'}); let j; try { j = JSON.parse(await r.text()); } catch (e) { throw new Error(r.status === 403 ? 'sessão expirada — recarregue a página' : 'resposta inválida (HTTP ' + r.status + ')'); } if (j.erro) throw new Error(j.erro); return j; }

  // próxima quinta-feira (dia de pagamento); hoje, se for quinta
  function proximaQuinta() { const d = new Date(); d.setDate(d.getDate() + ((4 - d.getDay() + 7) % 7)); return d.toISOString().slice(0, 10); }
  const br = iso => iso ? iso.split('-').reverse().join('/') : '';

  const D = {forn: '', fornNome: '', data: proximaQuinta(), op: null, sel: {}, rid: '', valor: '', obsDesc: 'Referente a renegociação de dívida.', obsRec: 'Descontado no relatório {doc}.', carregado: false};
  const emp = () => $('#ao-emp').value;

  function tela() {
    el.innerHTML = `
      <div class="card">
        <h2 style="margin-top:0">Novo desconto</h2>
        <p class="cf-dica" style="margin-top:0">Lança o desconto no contas a pagar do corretor (baixa de desconto na conta <b>Adiantamento ao Fornecedor</b>, sem mexer no Pix) e o recebimento do mesmo valor no contas a receber da dívida. Tudo pela API, na hora, conferido.</p>
        <div class="ao-op"><div class="lin">
          <label>Previsão de pagamento<input type="date" id="dd-data" value="${esc(D.data)}"></label>
          <label>Corretor / fornecedor (nome ou CPF/CNPJ)<input id="dd-busca" placeholder="digite 2+ letras" style="min-width:260px"></label>
          <label>Escolhido<select id="dd-forn" style="min-width:320px">${D.forn ? `<option value="${esc(D.forn)}" selected>${esc(D.fornNome)}</option>` : '<option value="">nenhum</option>'}</select></label>
          <button type="button" class="btn" id="dd-buscar">Buscar contas</button>
        </div></div>
        <div id="dd-op"></div>
      </div>
      <div class="card" id="dd-fila"></div>
      <div class="card" id="dd-lista"></div>`;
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
    $('#dd-data').addEventListener('change', e => { D.data = e.target.value; if (D.forn) buscar(); });
    $('#dd-buscar').onclick = buscar;
    if (D.op) renderOp();
    lista();
  }
  function msg(t, tipo) { const o = $('#dd-op'); if (o) o.insertAdjacentHTML('afterbegin', `<div class="${tipo === 'erro' ? 'erro' : tipo === 'nota' ? 'ao-nota' : 'ok-box'}" data-msg>${esc(t)}</div>`); }

  async function buscar() {
    if (!D.forn) { msg('Escolha o corretor/fornecedor.', 'erro'); return; }
    const o = $('#dd-op'); o.innerHTML = '<p><span class="ao-spin"></span>buscando contas…</p>';
    try {
      D.op = await get({a: 'desc_opcoes', emp: emp(), forn: D.forn, data: br(D.data)});
      D.sel = {}; D.rid = '';
      const s = D.op.sugestao;
      if (s) { D.valor = fmt(s.valor); if (D.op.R.some(r => r.id === s.r_id)) D.rid = s.r_id; if (s.obs_desc) D.obsDesc = s.obs_desc; }
      else if (D.op.R.length === 1) D.rid = D.op.R[0].id;
      if (D.valor) distribuir();
      renderOp();
    } catch (err) { o.innerHTML = `<div class="erro">${esc(err.message)}</div>`; }
  }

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
    if (op.cache && (!op.cache.P.tem || !op.cache.R.tem)) h += '<div class="ao-nota">A lista de títulos desta empresa ainda não foi lida — abra a aba Títulos uma vez (ela carrega sozinha).</div>';
    h += `<div class="ao-op"><div class="lin">
        <label>Valor do desconto<input id="dd-valor" value="${esc(D.valor)}" placeholder="0,00" style="width:130px"></label>
        <button type="button" class="ao-link" id="dd-dist">sugerir de onde descontar</button>
        ${op.sugestao ? `<span class="cf-dica">último desconto deste cadastro: <b>${brl(op.sugestao.valor)}</b></span>` : ''}
      </div></div>`;
    h += `<h3 style="margin:14px 0 4px">Contas a pagar — previsão ${esc(br(D.data))} <span class="cf-dica">(de onde descontar)</span></h3>`;
    h += op.P.length ? `<div class="ao-scroll"><table class="ao-ptbl"><thead><tr><th></th><th>Nº documento</th><th>Parcela</th><th>Vencimento</th><th>Valor</th><th>Situação</th><th>Observação</th><th>Descontar</th></tr></thead><tbody>${op.P.map(p => `
        <tr><td><input type="checkbox" data-p="${p.id}"${D.sel[p.id] !== undefined ? ' checked' : ''}></td><td>${esc(p.doc) || '<span class="cf-dica">(sem nº — será gerado)</span>'}</td><td>${esc(p.parc)}</td><td>${esc(p.venc)}</td>
        <td class="n">${brl(p.valor)}${/PARC/i.test(p.status) ? '<div class="cf-dica" style="margin:0">já tem baixa — o saldo é conferido na hora</div>' : ''}</td><td><span class="st ${esc(p.status.replace(/\s+/g, '-'))}">${esc(p.status)}</span></td><td style="max-width:300px">${esc(dec(p.obs).replace(/\|/g, ' ⏎ ')).slice(0, 160)}</td>
        <td><input data-pv="${p.id}" value="${esc(D.sel[p.id] || '')}" style="width:100px"${D.sel[p.id] === undefined ? ' disabled' : ''}></td></tr>`).join('')}</tbody></table></div>`
      : `<p class="cf-dica">Nenhuma conta a pagar em aberto deste cadastro com previsão ${esc(br(D.data))}. <button type="button" class="ao-link" id="dd-todas">ver todas as datas</button></p>`;
    h += '<h3 style="margin:14px 0 4px">Contas a receber em aberto <span class="cf-dica">(a dívida que recebe o valor)</span></h3>';
    h += op.R.length ? `<div class="ao-scroll"><table class="ao-ptbl"><thead><tr><th></th><th>Nº documento</th><th>Vencimento</th><th>Valor</th><th>Situação</th><th>Conta corrente</th><th>Observação</th></tr></thead><tbody>${op.R.map(x => `
        <tr><td><input type="radio" name="dd-r" value="${x.id}"${D.rid === x.id ? ' checked' : ''}></td><td>${esc(x.doc)}</td><td>${esc(x.venc)}</td><td class="n">${brl(x.valor)}</td>
        <td><span class="st ${esc(x.status.replace(/\s+/g, '-'))}">${esc(x.status)}</span></td><td>${esc(x.cc)}</td><td style="max-width:340px">${esc(dec(x.obs).replace(/\|/g, ' ⏎ ')).slice(0, 180)}</td></tr>`).join('')}</tbody></table></div>`
      : '<p class="cf-dica">Nenhuma conta a receber em aberto deste cadastro.</p>';
    h += `<div class="ao-op"><div class="lin">
        <label style="flex:1">Observação do desconto (contas a pagar)<input id="dd-obsd" value="${esc(D.obsDesc)}" style="width:100%"></label>
        <label style="flex:1">Observação do recebimento (contas a receber) — <code>{doc}</code> vira o Nº do documento<input id="dd-obsr" value="${esc(D.obsRec)}" style="width:100%"></label>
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
    const x = $('#dd-exec'); if (x) x.onclick = executar;
  }

  async function executar() {
    const b = $('#dd-exec');
    if (!confirm(`Lançar no Omie: desconto de ${brl(num(D.valor))} para ${dec(D.fornNome)} e o recebimento do mesmo valor na conta a receber?`)) return;
    b.disabled = true; b.textContent = 'executando… (até ~20 s)';
    try {
      const r = await post({a: 'desc_executar', emp: emp(), forn: D.forn, forn_nome: dec(D.fornNome), data: br(D.data), itens: Object.entries(D.sel).map(([id, v]) => [id, num(v)]), r_id: D.rid, obs_desc: D.obsDesc, obs_rec: D.obsRec});
      D.op = null; D.sel = {}; D.valor = '';
      $('#dd-op').innerHTML = r.ok ? '<div class="ok-box">Desconto lançado. Veja o resultado e a fila do Pix abaixo.</div>' : `<div class="erro">Não concluiu: ${esc(r.msg)} — veja abaixo o que foi feito.</div>`;
      lista();
    } catch (err) { b.disabled = false; b.textContent = 'Executar desconto no Omie'; alert(err.message); }
  }

  const ST = {executando: 'executando', ok: 'lançado e conferido', aviso: 'lançado (com aviso)', parcial: 'parou no meio', erro: 'erro', desfeito: 'desfeito'};
  const STC = {ok: 'conferido', aviso: 'aviso', parcial: 'erro', erro: 'erro', desfeito: 'pulado', executando: 'enviado'};
  const FS = {pendente: 'na fila', ok: 'zerado ✓', erro: 'erro na rotina', cancelado: 'não precisa', substituido: 'substituído'};
  const FSC = {pendente: 'enviado', ok: 'conferido', erro: 'erro', cancelado: 'pulado', substituido: 'pulado'};
  async function lista() {
    try {
      const j = await get({a: 'desc_lista'});
      const pend = j.fila.filter(f => f.status === 'pendente').length, ro = j.rotina || {};
      $('#dd-fila').innerHTML = `<div class="ao-alt-top"><h2 style="margin:0">Fila do Pix — zerar o "Valor do Pagamento" (${pend} pendente${pend === 1 ? '' : 's'})</h2>
          <div><button type="button" class="ao-link" id="dd-conf">conferir todos agora</button> ${ro.configurada ? '<button type="button" class="ao-link" id="dd-disp">disparar a rotina agora</button>' : ''}</div></div>
        <p class="cf-dica">A API do Omie não altera esse campo; com ele zerado o Omie paga o saldo. A rotina do Claude zera no Chrome do Jhony e o portal confere sozinho pela API.
          ${ro.configurada ? (ro.quando ? ` Último disparo: ${new Date(ro.quando * 1000).toLocaleString('pt-BR')} — ${ro.ok ? 'ok' : 'falhou: ' + esc(ro.erro || ('HTTP ' + ro.http))}${ro.sessao ? ` (<a href="${esc(ro.sessao)}" target="_blank" rel="noopener">sessão</a>)` : ''}.` : ' A rotina ainda não foi disparada.') : ' <b>Rotina ainda não configurada no servidor</b> — os itens ficam aqui até alguém rodar a fila manualmente.'}</p>
        ${j.admin ? `<details class="ao-op" ${ro.configurada ? '' : 'open'}><summary style="cursor:pointer;font-weight:600">Configurar a rotina do Claude (só admin)${ro.configurada ? ` — configurada (token …${esc(ro.token_fim)}, ${esc(ro.origem)})` : ''}</summary>
          <div class="lin"><label style="flex:1">URL da rotina (API trigger)<input id="dd-rurl" value="${esc(ro.url || '')}" placeholder="https://api.anthropic.com/v1/claude_code/routines/trig_.../fire" style="width:100%"></label></div>
          <div class="lin"><label style="flex:1">Token (sk-ant-oat01-…) ${ro.configurada ? '— deixe vazio para manter o atual' : ''}<input id="dd-rtok" type="password" autocomplete="new-password" name="ao-rotina-token" data-lpignore="true" style="width:100%"></label>
          <button type="button" class="btn" id="dd-rsalvar">Salvar</button></div>
          <div class="cf-dica">Gerado em claude.ai/code/routines (tarefa "Fila do Pix — Alterador Omie (API)"). Fica guardado no servidor, fora da pasta pública; a tela só mostra os 4 últimos caracteres.</div></details>` : ''}
        ${j.fila.length ? `<table class="ao-ptbl"><thead><tr><th>Quando</th><th>Empresa</th><th>Fornecedor</th><th>Nº documento</th><th>Valor do Pagamento</th><th>Saldo</th><th>Situação</th></tr></thead><tbody>${j.fila.map(f => `
          <tr><td>${esc(f.em)}</td><td>${esc(f.empresa)}</td><td>${esc(dec(f.forn))}</td><td><b>${esc(f.doc)}</b></td><td class="n">${brl(f.valor_pag)} → 0,00</td><td class="n">${brl(f.saldo)}</td>
          <td><span class="is ${FSC[f.status] || ''}">${esc(FS[f.status] || f.status)}</span>${f.msg ? `<div class="cf-dica" style="margin:2px 0 0">${esc(f.msg)}</div>` : ''}</td></tr>`).join('')}</tbody></table>` : '<p class="cf-dica">Nada na fila.</p>'}`;
      $('#dd-conf').onclick = async e => { e.target.disabled = true; try { await get({a: 'fila_conferir', id: 'todos'}); } catch (err) { alert(err.message); } lista(); };
      const rs = $('#dd-rsalvar'); if (rs) rs.onclick = async () => { rs.disabled = true; try { await post({a: 'rotina_config', url: $('#dd-rurl').value, token: $('#dd-rtok').value}); alert('Rotina configurada.'); } catch (err) { alert(err.message); } lista(); };
      const dp = $('#dd-disp'); if (dp) dp.onclick = async () => { try { const r = await post({a: 'fila_disparar'}); alert(r.msg); } catch (err) { alert(err.message); } lista(); };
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

  document.querySelectorAll('[data-aba="descontos"]').forEach(b => b.addEventListener('click', () => { if (!D.carregado) { D.carregado = true; tela(); } else lista(); }));
  document.getElementById('ao-emp').addEventListener('change', () => { D.forn = ''; D.fornNome = ''; D.op = null; if (D.carregado) tela(); });
})();
