/* aprovacoes/assets/ap.js — tela da Aprovação de Pagamentos. */
(() => {
  'use strict';
  const $ = s => document.querySelector(s), C = JSON.parse($('#cfg').textContent);
  const h = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const rs = v => Number(v).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
  const pl = (n, a, b) => n + ' ' + (n === 1 ? a : b);
  const hoje = () => { const d = new Date(); return '' + d.getFullYear() + String(d.getMonth() + 1).padStart(2, '0') + String(d.getDate()).padStart(2, '0'); };
  const K = t => t.emp + '-' + t.id;
  let T = [], sel = new Set(), lendo = false, decidindo = false, geracao = 0;

  async function api(dados, post) {
    let r, txt; const inc = m => Object.assign(new Error(m), { incerto: true });
    try {
      if (post) { const f = new FormData(); f.append('csrf', C.csrf); f.append('dados', JSON.stringify(dados)); r = await fetch('api.php', { method: 'POST', body: f }); }
      else r = await fetch('api.php?' + new URLSearchParams(dados));
      txt = await r.text();
    } catch (e) { throw inc('Sem conexão com o portal. Confira a internet e toque em Atualizar.'); }
    let j = null; try { j = JSON.parse(txt); } catch (e) { /* tratado abaixo */ }
    if (!j && (r.redirected || r.status === 403)) throw new Error('Sua sessão terminou ou seu acesso mudou. Nada foi enviado. Recarregue a página e entre de novo.');
    if (!j) throw inc('O portal demorou demais ou falhou (código ' + r.status + '). Aguarde 1 minuto e toque em Atualizar.');
    if (j.erro) throw new Error(j.erro);
    return j;
  }
  const prog = (txt, v, max) => { $('#prog').hidden = !txt; if (txt) { $('#progt').textContent = txt; $('#progb').max = max || 1; $('#progb').value = v || 0; } };

  /* ---- busca com grafia parecida (mesma regra do Busca Bancos) ---- */
  const norm = s => String(s ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim();
  const fon = w => w.replace(/ph/g, 'f').replace(/th/g, 't').replace(/c[kt]/g, m => m === 'ck' ? 'c' : 't').replace(/y/g, 'i').replace(/z/g, 's').replace(/k/g, 'c').replace(/w/g, 'v').replace(/(^|[^cln])h/g, '$1').replace(/(.)\1+/g, '$1');
  const umaLetra = (a, b) => { if (a.length < 5 || a.length !== b.length || a[0] !== b[0] || a.at(-1) !== b.at(-1)) return false; let d = 0; for (let i = 0; i < a.length; i++) if (a[i] !== b[i]) d++; return d === 1; };
  const casa = (texto, q) => { const n = norm(texto), ps = n.split(' ').map(fon); return norm(q).split(' ').every(w => { if (!w || n.includes(w)) return true; if (/\d/.test(w) || w.length < 3) return false; const f = fon(w); if (f.length < 3) return false; return ps.some(p => p.includes(f) || umaLetra(p, f)); }); };
  const texto = t => [t.fornecedor?.nome, t.fornecedor?.fantasia, t.fornecedor?.doc, t.obs, t.nf, t.doc, t.ci, t.conta, t.projeto, t.valor.toFixed(2).replace('.', ','), ...t.categorias.map(c => c.nome), ...t.departamentos.map(d => d.nome), t.det?.venda?.cliente, t.det?.venda?.construtora].join(' ');
  const visiveis = () => { const q = $('#busca').value.trim(), e = $('#emp').value; return T.filter(t => (!e || t.emp === e) && (!q || casa(texto(t), q))); };

  /* ---- leitura ---- */
  async function carregar() {
    if (lendo || decidindo) return;
    lendo = true; const g = ++geracao, ids = Object.keys(C.empresas), novos = [], av = [];
    $('#atualizar').disabled = true; $('#avisos').innerHTML = '';
    if (!ids.length) av.push('As chaves do Omie não estão configuradas no portal. Peça ao administrador para preencher OMIE_CONTAS no config.php.');
    for (let i = 0; i < ids.length; i++) {
      prog('Lendo ' + C.empresas[ids[i]] + ' no Omie', i, ids.length);
      try { const r = await api({ a: 'pendentes', emp: ids[i] }); novos.push(...r.titulos); if (r.aviso) av.push(C.empresas[ids[i]] + ': ' + r.aviso); }
      catch (e) { av.push(C.empresas[ids[i]] + ' ficou fora da lista. ' + e.message); }
    }
    const ord = t => t.prev.split('/').reverse().join('');
    novos.sort((a, b) => ord(a).localeCompare(ord(b)) || b.valor - a.valor);
    const antes = new Map(T.map(t => [K(t), t]));
    for (const t of novos) { const a = antes.get(K(t)); if (a && a.marca === t.marca && a.det && !a.det.falhas.length) { t.det = a.det; if (a.det.fornecedor) t.fornecedor = a.det.fornecedor; } }
    // título que mudou sai da seleção: precisa ser visto de novo antes de decidir
    const iguais = new Set(novos.filter(t => antes.get(K(t))?.marca === t.marca).map(K)); T = novos; sel = new Set([...sel].filter(k => iguais.has(k)));
    $('#avisos').innerHTML = av.map(m => '<p class="erro">' + h(m) + '</p>').join('');
    lendo = false; $('#atualizar').disabled = false; T.falhou = av.length > 0; desenhar(); detalhar(g);
  }
  async function detalhar(g) {
    const fila = T.filter(t => !t.det);
    for (let i = 0; i < fila.length; i++) {
      if (g !== geracao) return;
      prog('Buscando anexos e histórico: ' + (i + 1) + ' de ' + fila.length, i, fila.length);
      const t = fila[i];
      try { t.det = await api({ a: 'detalhe', titulo: t }, true); if (t.det.fornecedor) t.fornecedor = t.det.fornecedor; }
      catch (e) { t.det = { fornecedor: null, anexos: [], historico: null, venda: null, alertas: [], falhas: [e.message] }; }
      if (g !== geracao) return;
      redesenhar(t);
    }
    prog(''); barra();
  }

  /* ---- cartões ---- */
  const cp = (r, v, larga) => v ? '<div' + (larga ? ' class="larga"' : '') + '><dt>' + r + '</dt><dd>' + v + '</dd></div>' : '';
  const rateio = l => l.length === 1 ? h(l[0].nome) : l.map(x => h(x.nome) + ': ' + rs(x.valor)).join('<br>');
  function pagto(p) {
    let s = h(p.rotulo);
    if (p.chave) s += '<br>' + h(p.chave);
    if (p.tipo === 'transferencia') s += '<br>' + h([p.banco && 'banco ' + p.banco, p.agencia && 'agência ' + p.agencia, p.conta && 'conta ' + p.conta].filter(Boolean).join(', '));
    if (p.titular && p.tipo !== 'boleto') s += '<br>' + h(p.titular) + (p.titular_doc ? ' (' + h(p.titular_doc) + ')' : '');
    if (p.tipo === 'boleto' && p.barras) s += '<br>' + h(p.barras);
    if (p.juros || p.multa) s += '<br>juros ' + rs(p.juros) + ', multa ' + rs(p.multa);
    return s;
  }
  const alertas = t => [...(t.anterior ? [volta(t.anterior)] : []), ...(t.det?.alertas || [])];
  function volta(a) {
    const q = (a.acao === 'aprovar' ? 'aprovado' : 'reprovado');
    let s = a.certa ? 'Já foi ' + q + ' em ' + a.dia + ' por ' + a.por + ' e voltou para aprovação.' : 'Em ' + a.dia + ', ' + a.por + ' tentou marcar como ' + q + ', sem confirmação do Omie. O título continua em aprovação.';
    if (a.motivo) s += ' Motivo: ' + a.motivo.replace(/[.\s]+$/, '') + '.';
    if (a.certa && a.mudou) s += a.mudou.length ? ' Mudou desde então: ' + a.mudou.join('; ') + '.' : ' Nada mudou no título desde então.';
    return s;
  }
  function cartao(t) {
    const f = t.fornecedor, d = t.det, x = t.res, late = t.venc.split('/').reverse().join('') < hoje(), v = d?.venda, hi = d?.historico;
    const nome = f?.nome || (d ? 'Fornecedor ' + t.forn : 'Carregando fornecedor');
    let o = '<div class="cab">' + (C.decide && !x ? '<input type="checkbox" data-sel aria-label="Selecionar ' + h(nome) + ', ' + rs(t.valor) + '"' + (sel.has(K(t)) ? ' checked' : '') + '>' : '') +
      '<div><p class="nome">' + h(nome) + '</p><p class="sub">' + h([f?.doc, C.empresas[t.emp]].filter(Boolean).join(' · ')) + '</p></div></div>' +
      '<div class="lv"><span class="valor">' + rs(t.valor) + '</span><span class="sit' + (late ? ' late' : '') + '">' + h(late ? 'Venceu em ' + t.venc : 'Vence em ' + t.venc) + '</span></div>' +
      (t.obs ? '<p class="obs">' + h(t.obs.replace(/\|/g, '\n')) + '</p>' : '<p class="obs sub">Sem observação no Omie.</p>') +
      alertas(t).map(a => '<p class="al">' + h(a) + '</p>').join('') +
      '<dl>' + cp('Categoria', rateio(t.categorias)) + cp('Departamento', t.departamentos.length ? rateio(t.departamentos) : '') + cp('Previsão de pagamento', h(t.prev)) + cp('Sai da conta', h(t.conta)) +
      cp('Nota fiscal', h(t.nf)) + cp('Parcela', t.parcela && t.parcela !== '001/001' ? h(t.parcela) : '') + cp('Projeto', h(t.projeto)) + cp('Forma de pagamento', pagto(t.pagamento), true) +
      (t.retencoes.length ? cp('Impostos', t.retencoes.map(r => h(r.nome) + ' ' + rs(r.valor) + (r.retido ? ' retido' : '')).join('<br>')) + (t.liquido !== t.valor ? cp('Valor líquido', rs(t.liquido)) : '') : '') + '</dl>';
    if (d?.anexos.length) o += '<div class="anx" style="margin-top:12px">' + d.anexos.map(a => '<a target="_blank" rel="noopener noreferrer" href="api.php?' + h(new URLSearchParams({ a: 'anexo', emp: t.emp, id: t.id, anexo: a.id })) + '">Abrir ' + h(a.nome) + '</a>').join('') + '</div>';
    if (v) o += '<dl>' + cp('Venda', h('cód. ' + v.cod + (v.data ? ', de ' + v.data : ''))) + cp('Cliente', h(v.cliente)) + cp('Construtora', h(v.construtora)) + cp('Imóvel', h(v.imovel)) + cp('VGV', v.vgv ? rs(v.vgv) : '') + cp('Função na venda', h(v.funcao)) + '</dl>';
    if (d) {
      o += '<details' + (t.aberto ? ' open' : '') + '><summary>Histórico e cadastro</summary>';
      if (hi) o += '<h3>Últimos pagamentos a este fornecedor</h3>' + (hi.pagos.length ? '<ul class="hl">' + hi.pagos.map(p => '<li><span>' + h(p.venc) + (p.obs || p.nf ? '<br><small class="sub">' + h(p.obs || p.nf) + '</small>' : '') + '</span><b>' + rs(p.valor) + '</b></li>').join('') + '</ul>' : '<p class="sub">Nenhum encontrado.</p>') +
        (hi.abertos ? '<p class="sub">Outros em aberto: ' + pl(hi.abertos, 'título', 'títulos') + ', ' + rs(hi.valor_aberto) + '</p>' : '');
      o += '<h3>Cadastro e lançamento</h3><dl>' + cp('Nome fantasia', f?.fantasia !== f?.nome ? h(f?.fantasia) : '') + cp('Cidade', h(f?.cidade)) + cp('Telefone', h(f?.fone)) + cp('E-mail', h(f?.email)) + cp('Fornecedor cadastrado em', h(f?.desde)) +
        cp('Emissão', h(t.emis)) + cp('Registro', h(t.reg)) + cp('Lançado no Omie em', h(t.incluido)) + cp('Última alteração', h(t.alterado)) + cp('Nº do documento', h(t.doc)) + cp('Código do lançamento', h(t.ci || t.id)) + '</dl>' +
        (d.anexos.length ? '' : '<p class="sub" style="margin-top:10px">Sem anexos no Omie.</p>') + '</details>';
      if (d.falhas.length) o += '<p class="erro">Faltou carregar: ' + h(d.falhas.join('; ')) + '. Toque em Atualizar daqui a 1 minuto.</p>';
    }
    if (x) o += '<p class="res ' + x.status + '" role="status">' + h(x.msg) + '</p>';
    if (C.decide && (!x || x.status === 'erro')) o += '<div class="acoes"><button type="button" class="btn ruim" data-ac="reprovar">Reprovar</button><button type="button" class="btn ok" data-ac="aprovar">Aprovar</button></div>';
    return o;
  }
  function el(t) { const e = document.createElement('article'); e.className = 'cd' + (sel.has(K(t)) ? ' sel' : ''); e.dataset.k = K(t); e.innerHTML = cartao(t); return e; }
  function redesenhar(t) { const v = $('#lista [data-k="' + K(t) + '"]'); if (v) v.replaceWith(el(t)); }
  function desenhar() {
    const v = visiveis(), L = $('#lista'); L.replaceChildren(...v.map(el));
    if (!v.length && !lendo) L.innerHTML = '<p class="vazio">' + (T.length ? 'Nenhum título encontrado com este filtro.' : T.falhou ? 'Não deu para confirmar se há títulos em aprovação.' : 'Nada em aprovação no Omie agora.') + '</p>';
    barra();
  }
  const abertos = l => l.filter(t => !t.res);
  function barra() {
    const v = abertos(visiveis()), s = T.filter(t => sel.has(K(t)) && !t.res), soma = l => l.reduce((a, t) => a + t.valor, 0);
    $('#total').textContent = rs(soma(v)); $('#resumo').textContent = pl(v.length, 'título em aprovação', 'títulos em aprovação');
    $('#ltodos').hidden = !C.decide || v.length < 2; $('#todos').checked = v.length > 0 && v.every(t => sel.has(K(t)));
    $('#barra').hidden = !s.length || decidindo;
    const falta = s.some(t => !t.det);
    $('#bsel').textContent = pl(s.length, 'selecionado', 'selecionados') + ', ' + rs(soma(s)) + (falta ? '. Conferindo histórico' : '');
    document.querySelectorAll('[data-lote]').forEach(b => { b.disabled = falta; });
  }

  /* ---- decisão ---- */
  let aoConfirmar = null;
  function perguntar(ts, acao) {
    const ap = acao === 'aprovar', al = ts.filter(t => alertas(t).length), n = ts.length;
    $('#dt').textContent = (ap ? 'Aprovar ' : 'Reprovar ') + (n === 1 ? 'este pagamento?' : n + ' pagamentos?');
    $('#dc').innerHTML = '<p>' + (n === 1 ? h(ts[0].fornecedor?.nome || 'Fornecedor ' + ts[0].forn) + '<br>' : '') + '<b class="valor">' + rs(ts.reduce((a, t) => a + t.valor, 0)) + '</b></p>' +
      '<p class="sub">' + (ap ? 'Isto só aprova o título no Omie. Depois, alguém ainda precisa fazer o pagamento por lá. Nas contas Omie.CASH, o Omie pede o código.' : 'A reprovação é gravada no Omie. O motivo fica em Decisões, aqui no portal.') + '</p>' +
      (ap && al.length ? '<p class="al">' + (n === 1 ? h(alertas(al[0]).join(' ')) : pl(al.length, 'título selecionado tem alerta', 'títulos selecionados têm alerta') + ': ' + h(al.map(t => t.fornecedor?.nome || t.forn).join(', ')) + '.') + '</p>' : '') +
      (ap && n === 1 && !ts[0].det ? '<p class="al">O histórico deste fornecedor ainda não carregou.</p>' : '');
    $('#dml').hidden = ap; $('#dm').value = ''; $('#de').hidden = true;
    const b = $('#ds'); b.textContent = ap ? 'Aprovar' : 'Reprovar'; b.className = 'btn ' + (ap ? 'ok' : 'ruim cheio');
    aoConfirmar = () => {
      const m = $('#dm').value.trim();
      if (!ap && m.length < 3) { $('#de').textContent = 'Escreva o motivo para o financeiro saber o que corrigir.'; $('#de').hidden = false; $('#dm').focus(); return; }
      $('#dlg').close(); executar(ts, acao, m);
    };
    $('#dlg').showModal(); if (!ap) $('#dm').focus();
  }
  /* ---- janela de andamento do lote ---- */
  const L = $('#lote'); let parar = false, vigilia = null;
  const soma = l => l.reduce((a, t) => a + t.valor, 0);
  const acesa = async () => { try { if (navigator.wakeLock && document.visibilityState === 'visible') vigilia = await navigator.wakeLock.request('screen'); } catch (e) { /* aparelho sem suporte: fica só o aviso */ } };
  const tempo = s => s < 60 ? 'menos de 1 minuto' : 'cerca de ' + pl(Math.round(s / 60), 'minuto', 'minutos');
  function andamento(ts, n, ap, inicio) {
    const pc = Math.floor(n / ts.length * 100);
    $('#ln').textContent = n; $('#lde').textContent = 'de ' + ts.length + ' títulos'; $('#lb').style.width = pc + '%'; $('#lp').textContent = pc + '%';
    $('.lbar').setAttribute('aria-valuenow', n); $('.lbar').setAttribute('aria-valuemax', ts.length);
    const falta = ts.length - n; $('#ltempo').textContent = n >= 3 && falta ? 'Falta ' + tempo((Date.now() - inicio) / n / 1000 * falta) : '';
    $('#lk1').textContent = ap ? 'Aprovados' : 'Reprovados'; $('#lv1').textContent = n + ' (' + rs(soma(ts.slice(0, n))) + ')'; $('#lv2').textContent = falta + ' (' + rs(soma(ts.slice(n))) + ')';
  }
  function abrirLote(ts, ap) {
    parar = false; $('#lt').textContent = ap ? 'Aprovando pagamentos' : 'Reprovando pagamentos';
    $('#lav').hidden = false; $('#lat').className = 'lat'; $('#lat').textContent = ''; $('#lparar').hidden = false; $('#lparar').disabled = false; $('#lparar').textContent = 'Parar após este título'; $('#lfechar').hidden = true;
    andamento(ts, 0, ap, Date.now()); L.showModal(); acesa();
  }
  function fimLote(titulo, texto, ruim) {
    $('#lt').textContent = titulo; $('#lat').textContent = texto; $('#lat').className = 'lat' + (ruim ? ' ruim' : ''); $('#ltempo').textContent = '';
    $('#lav').hidden = true; $('#lparar').hidden = true; $('#lfechar').hidden = false;
    if (!L.open) L.showModal();
    $('#lfechar').focus(); if (vigilia) { vigilia.release().catch(() => {}); vigilia = null; }
  }
  // Esc não fecha durante o envio (alguns navegadores fecham no segundo Esc: reabre)
  L.addEventListener('cancel', e => { if (decidindo) e.preventDefault(); });
  L.addEventListener('close', () => { if (decidindo) L.showModal(); });
  $('#lfechar').addEventListener('click', () => L.close());
  $('#lparar').addEventListener('click', e => { parar = true; e.target.disabled = true; e.target.textContent = 'Parando após este título'; });
  addEventListener('beforeunload', e => { if (decidindo) { e.preventDefault(); e.returnValue = ''; } });
  document.addEventListener('visibilitychange', () => { if (decidindo && L.open && document.visibilityState === 'visible') acesa(); });

  async function executar(ts, acao, motivo) {
    if (decidindo) return;
    const ap = acao === 'aprovar', lote = ts.length > 1, inicio = Date.now(), quem = t => t.fornecedor?.nome || 'Fornecedor ' + t.forn;
    decidindo = true; geracao++; $('#atualizar').disabled = true; document.querySelectorAll('[data-ac]').forEach(b => { b.disabled = true; }); barra();
    prog(''); if (lote) abrirLote(ts, ap); else prog(ap ? 'Aprovando no Omie' : 'Reprovando no Omie', 0, 1);
    let feitos = 0, falhou = null;
    for (const t of ts) {
      if (lote) $('#lat').textContent = 'Enviando ao Omie: ' + quem(t) + ', ' + rs(t.valor);
      try { t.res = await api({ a: 'decidir', emp: t.emp, id: t.id, acao, motivo, marca: t.marca }, true); }
      catch (e) { t.res = e.incerto ? { status: 'sem_confirmacao', msg: 'A conexão caiu e não deu para saber se a decisão foi gravada. Aguarde 1 minuto e toque em Atualizar: se o título ainda aparecer aqui, ela não foi gravada.' } : { status: 'erro', msg: e.message }; }
      sel.delete(K(t)); redesenhar(t); document.querySelectorAll('[data-ac]').forEach(b => { b.disabled = true; });
      if (t.res.status !== 'ok') { falhou = t; break; }
      feitos++; if (lote) andamento(ts, feitos, ap, inicio);
      if (parar) break;
    }
    decidindo = false; $('#atualizar').disabled = false; document.querySelectorAll('[data-ac]').forEach(b => { b.disabled = false; });
    prog(''); $('#avisos').innerHTML = '';
    if (lote) {
      const resto = ts.length - feitos - (falhou ? 1 : 0), sobra = resto ? ' ' + (resto === 1 ? '1 título não foi enviado e continua selecionado.' : resto + ' títulos não foram enviados e continuam selecionados.') : '';
      if (falhou) {
        fimLote('Envio interrompido', 'Parei em ' + quem(falhou) + ', ' + rs(falhou.valor) + '. ' + falhou.res.msg + sobra, true);
        $('#avisos').innerHTML = '<p class="erro">' + h('Parei em ' + quem(falhou) + '. ' + pl(feitos, 'título foi concluído', 'títulos foram concluídos') + '.' + sobra) + '</p>'; scrollTo({ top: 0 });
      } else if (feitos < ts.length) fimLote('Envio parado', 'Você parou o envio.' + sobra);
      else fimLote(ap ? 'Aprovação concluída' : 'Reprovação concluída', ap ? 'Todos foram aprovados. O pagamento ainda precisa ser feito no Omie. Acompanhe na aba Falta pagar.' : 'Todos foram reprovados. O motivo está na aba Decisões.');
    }
    barra(); detalhar(geracao);
  }

  /* ---- aprovados que ainda não foram pagos ---- */
  let lendoPagar = false;
  async function faltaPagar() {
    if (lendoPagar) return;
    lendoPagar = true; $('#patual').disabled = true; $('#pavisos').innerHTML = ''; $('#plista').innerHTML = ''; $('#ptot').textContent = '';
    const P = (t, v, m) => { $('#pprog').hidden = !t; if (t) { $('#pprogt').textContent = t; $('#pprogb').max = m || 1; $('#pprogb').value = v || 0; } };
    const itens = [], av = []; let erros = 0;
    try {
      P('Buscando os aprovados'); const { aprovados: l } = await api({ a: 'acompanhar' });
      for (let i = 0; i < l.length; i++) {
        P('Conferindo no Omie: ' + (i + 1) + ' de ' + l.length, i, l.length);
        try { const { titulo } = await api({ a: 'situacao', id: l[i].id }); erros = 0; if (titulo) itens.push(titulo); }
        catch (e) { av.push((l[i].fornecedor || 'Um título') + ' não foi conferido. ' + e.message); if (++erros === 3) { if (i + 1 < l.length) av.push('Parei depois de 3 falhas seguidas. ' + pl(l.length - i - 1, 'título ficou', 'títulos ficaram') + ' sem conferir. Aguarde 1 minuto e toque em Atualizar.'); break; } }
      }
    } catch (e) { av.push(e.message); }
    P(''); const o = t => t.prev.split('/').reverse().join(''); itens.sort((a, b) => o(a).localeCompare(o(b)));
    $('#pavisos').innerHTML = av.map(m => '<p class="erro">' + h(m) + '</p>').join('');
    $('#ptot').textContent = itens.length ? pl(itens.length, 'título aprovado', 'títulos aprovados') + ', ' + rs(itens.reduce((a, t) => a + t.valor, 0)) : '';
    $('#plista').innerHTML = itens.map(t => { const late = o(t) < hoje(); return '<article class="cd"><p class="nome">' + h(t.fornecedor || 'Fornecedor ' + t.forn) + '</p><p class="sub">' + h(C.empresas[t.emp] || t.emp) + '</p><div class="lv"><span class="valor">' + rs(t.valor) + '</span><span class="sit' + (late ? ' late' : '') + '">' + h((late ? 'Era para pagar em ' : 'Pagar em ') + t.prev) + '</span></div><p class="al">' + h(t.falta) + '</p>' +
      (t.obs ? '<p class="obs">' + h(t.obs.replace(/\|/g, '\n')) + '</p>' : '') + '<dl>' + cp('Vencimento', h(t.venc)) + cp('Sai da conta', h(t.conta)) + cp('Nota fiscal', h(t.nf)) + cp('Aprovado por', h(t.por + ', ' + t.em)) + cp('Forma de pagamento', pagto(t.pagamento), true) + '</dl></article>'; }).join('') ||
      (av.length ? '' : '<p class="vazio">Nenhum título aprovado pelo portal está esperando pagamento.</p>');
    lendoPagar = false; $('#patual').disabled = false;
  }

  /* ---- decisões já tomadas ---- */
  async function historico() {
    const H = $('#hist'); H.innerHTML = '<p class="vazio">Carregando as decisões</p>';
    try {
      const { decisoes: l } = await api({ a: 'historico' });
      const s = { ok: '', sem_confirmacao: 'sem_confirmacao', erro: 'erro', enviando: 'sem_confirmacao' };
      H.innerHTML = l.length ? l.map(d => '<article class="cd"><p class="nome">' + h(d.fornecedor || 'Título ' + d.omie_id) + '</p><p class="sub">' + h((C.empresas[d.empresa] || d.empresa) + ' · vencimento ' + d.vencimento) + '</p><div class="lv"><span class="valor">' + rs(d.valor) + '</span></div>' +
        (d.motivo ? '<p class="obs">Motivo: ' + h(d.motivo) + '</p>' : '') + '<p class="res ' + s[d.status] + '">' + h(d.status === 'ok' ? (d.acao === 'aprovar' ? 'Aprovado' + ({ pago: ' e pago', cancelado: ', depois cancelado no Omie', excluido: ', depois excluído no Omie', saiu: ', depois alterado no Omie' }[d.desfecho] || '') : 'Reprovado') : d.msg || 'A decisão foi interrompida. Confira este título no Omie.') + '</p><p class="sub">' + h(d.por_nome + ', ' + d.quando) + '</p></article>').join('') : '<p class="vazio">Nenhuma decisão tomada pelo portal ainda.</p>';
    } catch (e) { H.innerHTML = '<p class="erro">' + h(e.message) + '</p>'; }
  }

  /* ---- eventos ---- */
  const achar = e => { const c = e.target.closest('.cd[data-k]'); return c && T.find(t => K(t) === c.dataset.k); };
  $('#lista').addEventListener('click', e => { const b = e.target.closest('[data-ac]'), t = b && achar(e); if (t && !decidindo) perguntar([t], b.dataset.ac); });
  $('#lista').addEventListener('change', e => { if (!e.target.matches('[data-sel]')) return; const t = achar(e); e.target.checked ? sel.add(K(t)) : sel.delete(K(t)); e.target.closest('.cd').classList.toggle('sel', e.target.checked); barra(); });
  $('#lista').addEventListener('toggle', e => { const t = achar(e); if (t) t.aberto = e.target.open; }, true);
  $('#todos').addEventListener('change', e => { for (const t of abertos(visiveis())) e.target.checked ? sel.add(K(t)) : sel.delete(K(t)); desenhar(); });
  // ao filtrar, o que saiu da vista sai da seleção: ninguém decide o que não está vendo
  const filtrar = () => { const v = new Set(visiveis().map(K)); sel = new Set([...sel].filter(k => v.has(k))); desenhar(); };
  $('#busca').addEventListener('input', filtrar); $('#emp').addEventListener('change', filtrar);
  $('#atualizar').addEventListener('click', carregar); $('#patual').addEventListener('click', faltaPagar);
  document.querySelectorAll('[data-lote]').forEach(b => b.addEventListener('click', () => { const ts = T.filter(t => sel.has(K(t)) && !t.res); if (ts.length) perguntar(ts, b.dataset.lote); }));
  $('#dn').addEventListener('click', () => $('#dlg').close()); $('#ds').addEventListener('click', () => aoConfirmar && aoConfirmar());
  document.querySelectorAll('[data-aba]').forEach(b => b.addEventListener('click', () => {
    document.querySelectorAll('[data-aba]').forEach(x => x === b ? x.setAttribute('aria-current', 'page') : x.removeAttribute('aria-current'));
    for (const n of ['pendentes', 'pagar', 'historico', 'quem']) { const s = $('#t-' + n); if (s) s.hidden = n !== b.dataset.aba; }
    if (b.dataset.aba === 'historico') historico();
    if (b.dataset.aba === 'pagar') faltaPagar();
    $('#barra').classList.toggle('fora', b.dataset.aba !== 'pendentes');
  }));
  document.querySelectorAll('[data-user]').forEach(c => c.addEventListener('change', async () => {
    const s = c.parentElement.querySelector('small'); s.textContent = 'salvando';
    try { await api({ a: 'decisor', user: +c.dataset.user, pode: c.checked }, true); s.textContent = c.checked ? 'pode decidir' : 'só visualiza'; }
    catch (e) { c.checked = !c.checked; s.textContent = e.message; }
  }));
  carregar();
})();
