/* processo-venda/pv.js — painel do processo (corretor).
   Estado (E) vem da api.php. Cada campo grava ao sair dele (evento change);
   o servidor devolve o estado com conferências e checklist refeitos. */
(function () {
  'use strict';
  const app = document.getElementById('pv'), C = window.PVC, L = C.listas;
  let E = C.estado, aba = (location.hash || '#compradores').slice(1), fila = Promise.resolve();
  const ABAS = {compradores: 'Compradores', proposta: 'Proposta', documentos: 'Documentos', aceite: 'Aceite e protocolo', historico: 'Histórico'};
  if (!ABAS[aba]) aba = 'compradores';

  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
  const dig = s => String(s ?? '').replace(/\D+/g, '');
  const brl = v => (v === '' || v === null || v === undefined) ? '' : Number(v).toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
  const rs = v => 'R$ ' + brl(v || 0);
  const fmtDoc = d => { d = dig(d); return d.length === 11 ? d.replace(/(\d{3})(\d{3})(\d{3})(\d{2})/, '$1.$2.$3-$4') : d.length === 14 ? d.replace(/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/, '$1.$2.$3/$4-$5') : d; };
  const fmtFone = d => { d = dig(d); return d.length === 11 ? d.replace(/(\d{2})(\d{5})(\d{4})/, '($1) $2-$3') : d.length === 10 ? d.replace(/(\d{2})(\d{4})(\d{4})/, '($1) $2-$3') : d; };
  const dataBr = iso => /^\d{4}-\d{2}-\d{2}/.test(iso || '') ? iso.slice(8, 10) + '/' + iso.slice(5, 7) + '/' + iso.slice(0, 4) : '';
  const D = () => E.dados || {};
  const pega = caminho => caminho.split('.').reduce((o, k) => (o && o[k] !== undefined) ? o[k] : '', D());
  const encerrado = () => ['cancelado', 'recusado'].includes(E.status);

  function aviso(msg, ruim) {
    let t = document.getElementById('pv-toast');
    if (!t) { t = document.createElement('div'); t.id = 'pv-toast'; t.setAttribute('role', 'status'); document.body.appendChild(t); }
    t.textContent = msg; t.className = ruim ? 'ruim on' : 'on';
    clearTimeout(aviso.t); aviso.t = setTimeout(() => t.classList.remove('on'), ruim ? 6000 : 2200);
  }

  function sessaoExpirou() {
    if (document.getElementById('pv-sessao')) return;
    const d = document.createElement('div'); d.id = 'pv-sessao'; d.className = 'pv-soma passa'; d.setAttribute('role', 'alert');
    d.innerHTML = '<b>Sua sessão expirou.</b> O que está na tela não foi perdido. <a href="/login.php" target="_blank" rel="noopener">Entre de novo nesta outra aba</a>, volte aqui e repita a última alteração. <button class="pv-link" type="button">já entrei</button>';
    d.querySelector('button').onclick = () => d.remove();
    app.before(d);
  }
  /** chama a api em fila (uma gravação por vez, sempre com a rev mais nova) */
  function api(corpo, form) {
    const p = fila.then(async () => {
      let op;
      if (form) { form.append('id', E.id); op = {method: 'POST', headers: {'X-CSRF': C.csrf}, body: form}; }
      else op = {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF': C.csrf}, body: JSON.stringify(Object.assign({id: E.id, rev: E.rev}, corpo))};
      let r, j;
      try { r = await fetch('api.php', op); j = await r.json(); } catch (e) { throw new Error('Sem resposta do servidor. Confira a internet e tente de novo.'); }
      if (!j.ok) { const e = new Error(j.erro || 'Algo deu errado.'); e.recarregar = j.recarregar; e.confirmar = j.confirmar; e.codEmUso = j.cod_em_uso; if (j.login) sessaoExpirou(); throw e; }
      E = j; if (j.aviso) setTimeout(() => aviso(j.aviso, true), 50); return j;
    });
    fila = p.catch(() => {});
    return p;
  }
  async function acao(corpo, form, msgOk) {
    try { await api(corpo, form); if (msgOk) aviso(msgOk); desenhar(); return true; }
    catch (e) { aviso(e.message, true); if (e.recarregar) setTimeout(() => location.reload(), 1800); return false; }
  }
  async function salvar(patch, codToken) {
    try { await api({acao: 'salvar', patch, cod_token: codToken || null}); aviso('Salvo'); atualizarCalculados(); }
    catch (e) {
      // COD definitivo já usado: modal grave; admin libera e grava de novo com a liberação; senão volta o valor anterior
      if (e.codEmUso && window.CFCod) {
        const m = await CFCod.modal(e.codEmUso);
        if (m.ok && m.token) return salvar(patch, m.token);
        const el = app.querySelector('[data-k="R.cod"]'); if (el) { el.value = pega('R.cod'); el.focus(); el.select(); }
        aviso('COD não gravado: já está em uso em outra venda.', true); return;
      }
      aviso(e.message, true); if (e.recarregar) setTimeout(() => location.reload(), 1800);
    }
  }

  /* ---------------- campos ---------------- */
  function campo(rot, k, t, o) {
    o = o || {}; const v = pega(k); let h = '<label class="' + (o.cls || '') + '">' + esc(rot);
    const at = ' data-k="' + k + '" data-t="' + (t || 'texto') + '"' + (encerrado() ? ' disabled' : '');
    const dica = o.ex ? '<small class="pv-ex">ex.: ' + esc(o.ex) + '</small>' : o.dica ? '<small class="pv-ex">' + esc(o.dica) + '</small>' : '';
    if (t === 'sel') {
      h += '<select' + at + '><option value=""></option>';
      for (const [val, r] of Object.entries(o.ops)) h += '<option value="' + esc(val) + '"' + (String(v) === val ? ' selected' : '') + '>' + esc(r) + '</option>';
      h += '</select>';
    } else {
      const tipo = {data: 'date', mes: 'month', dh: 'datetime-local'}[t] || 'text';
      const modo = {din: 'numeric', dec: 'decimal', num: 'numeric', doc: 'numeric', fone: 'tel', cep: 'numeric'}[t];
      const val = t === 'din' || t === 'dec' ? brl(v) : t === 'cep' ? fmtCep(v) : t === 'doc' ? fmtDoc(v) : t === 'fone' ? fmtFone(v) : v;
      h += '<input type="' + tipo + '"' + at + (modo ? ' inputmode="' + modo + '"' : '') + (o.lista ? ' list="' + o.lista + '"' : '') + ' value="' + esc(val) + '">';
    }
    return h + dica + '</label>';
  }
  function radios(rot, k, ops) {
    const v = pega(k); let h = '<div class="pv-grupo" role="radiogroup" aria-label="' + esc(rot) + '"><span>' + esc(rot) + '</span>';
    for (const [val, r] of Object.entries(ops)) h += '<label class="pv-radio"><input type="radio" name="' + k + '" data-k="' + k + '" data-t="radio" value="' + esc(val) + '"' + (String(v) === val ? ' checked' : '') + (encerrado() ? ' disabled' : '') + '><span>' + esc(r) + '</span></label>';
    return h + '</div>';
  }
  function patchDe(caminho, valor) {
    const partes = caminho.split('.'), raiz = {}; let o = raiz;
    partes.forEach((p, i) => { if (i === partes.length - 1) o[p] = valor; else o = o[p] = {}; });
    return raiz;
  }


  /* ---------------- guia: o próximo passo, da abertura até a proposta assinada ---------------- */
  const PASSOS = ['Dados do cliente', 'Documentos', 'Ficha de visita', 'Proposta', 'Assinatura'];
  const CAMPO = {total: '[data-k="V4"]', soma: '#pv-parc .pv-acoes', vendedor: '[data-k="V1.nome"]', imovel: '[data-k^="V2."]', arras: '[data-k="V7"]', correcao: '[data-k="correcao"]', cartao: '[data-k="V7_cartao_x"]', sinal_maior: '[data-k="V7"]',
    doc_valor: '[data-k="V5_valor"]', doc_maior: '[data-k="V5_valor"]', sem_venc: '#pv-parc', linha_zero: '#pv-parc', venc: '#pv-parc', vendedor_doc: '[data-k="V1.cnpj"]'};
  const linkEnviado = id => { try { return localStorage.getItem('pv-link-' + id) === '1'; } catch (x) { return false; } };
  const listaPacote = () => { const pk = E.pacote || {pre: [], ficha: false}; return 'proposta' + (pk.pre.length ? ', pré-análise de ' + pk.pre.join(' e ') : '') + (pk.ficha ? ' e ficha de visita' : ''); };
  /** tudo que falta até a proposta poder ir para assinatura, na ordem em que o corretor resolve. espera = depende do cliente */
  function pendencias() {
    const out = [], abertas = E.conferencias.filter(c => c.nivel === 'bloqueia' || !c.justificativa);
    const tem = ch => abertas.find(x => x.chave === ch);
    const add = (p, tit, txt, rot, alvo, espera) => out.push({p, tit, txt, rot, alvo, espera: !!espera});
    for (const c of E.compradores) {
      const cartao = {aba: 'compradores', sel: '.pv-comp[data-c="' + c.id + '"]'};
      if (tem('incompleto_' + c.id) && !c.comecou && !linkEnviado(c.id)) add(0, 'Envie o link para ' + c.nome, 'O cliente preenche os dados e manda os documentos pelo celular. Mostre o QR code ou envie o link pelo WhatsApp.', 'Ver o QR code e o link', cartao);
      else if (tem('incompleto_' + c.id)) add(0, c.nome + (c.comecou ? ' está respondendo' : ' ainda não abriu o link'), c.comecou ? c.ok + ' de ' + c.total + ' respostas até agora. Esta tela atualiza sozinha.' : 'O link já foi enviado. Se demorar, reenvie pelo WhatsApp ou preencha com o cliente.', c.comecou ? 'Acompanhar as respostas' : 'Ver o QR code e o link', cartao, true);
      else if (tem('sem_pre_' + c.id)) add(0, c.nome + ' não terminou a pré-análise', 'Peça para concluir pelo link. Se o cliente se negou a passar esses dados, escreva a justificativa: a proposta segue sem a pré-análise dele.', 'Justificar a falta da pré-análise', {aba: 'proposta', sel: '[data-just="sem_pre_' + c.id + '"]', foco: true}, true);
      if (tem('concluir_' + c.id)) add(0, 'Falta ' + c.nome + ' concluir o roteiro', 'Respondeu tudo, mas não confirmou as declarações da última tela. Peça para abrir o link de novo, ou conclua com ele em "preencher pelo cliente".', 'Abrir o comprador', cartao, true);
      if (tem('conjuge_' + c.id)) add(0, 'Inclua o cônjuge de ' + c.nome, 'Quem é casado ou tem união estável compra junto com o cônjuge: ele responde o próprio roteiro e assina. Se não for o caso, justifique o aviso na aba Proposta.', 'Adicionar o cônjuge', {aba: 'compradores', sel: '#nc-nome', foco: true});
      if (tem('conferir_' + c.id)) add(0, 'Confira as respostas de ' + c.nome, 'Leia com o cliente e marque "Está certo". Se houver erro, use "Corrigir".', 'Conferir as respostas', Object.assign({abrir: true}, cartao));
    }
    for (const c of E.compradores) if (tem('doc_id_' + c.id)) add(1, 'Falta o documento com foto de ' + c.nome, 'RG e CPF, ou CNH. O cliente envia pelo link; se o documento estiver com você, suba aqui.', 'Enviar o documento', {aba: 'documentos', sel: '[data-docs="' + c.id + '"]'}, !c.concluido);
    const pend = pendentes().length;
    if (pend) add(1, 'Confira ' + (pend > 1 ? pend + ' arquivos enviados' : 'o arquivo enviado'), 'Veja cada um grande na tela e confirme se está legível e no item certo.', 'Conferir agora', {visor: true});
    if (tem('ficha_visita')) add(2, 'Ficha de visita', (D().visitas || []).length ? 'Complete a descrição e a data de cada imóvel apresentado.' : 'Informe o imóvel apresentado ao cliente e a data. A ficha vai para assinatura junto com a proposta.', 'Preencher a ficha de visita', {aba: 'proposta', sel: '#pv-visitas', foco: true});
    const conhecidas = /^(conjuge_|incompleto_|sem_pre_|concluir_|conferir_|doc_id_|docs_conferir$|ficha_visita$)/;
    const resto = abertas.filter(c => !conhecidas.test(c.chave)), blq = resto.filter(c => c.nivel === 'bloqueia'), av = resto.filter(c => c.nivel !== 'bloqueia');
    const ORDEM = ['vendedor', 'vendedor_doc', 'imovel', 'total', 'doc_valor', 'doc_maior', 'arras', 'sinal_maior', 'cartao', 'correcao', 'linha_zero', 'sem_venc', 'venc', 'soma'], pos = c => { const i = ORDEM.indexOf(c.chave); return i < 0 ? 50 : i; };
    blq.sort((a, b) => pos(a) - pos(b));
    if (blq.length) add(3, 'Complete a proposta', blq[0].msg + (blq.length > 1 ? ' Depois, mais ' + (blq.length - 1) + (blq.length > 2 ? ' itens.' : ' item.') : ''), 'Preencher a proposta', {aba: 'proposta', sel: CAMPO[blq[0].chave] || '#pv-conf', foco: true});
    const sim = av.find(c => c.chave === 'sim_falta');
    if (sim) add(3, 'Preencha a simulação da Caixa', 'Copie os quatro números da simulação com a renda atual. Se ainda não há simulação, escreva a justificativa no aviso, no fim da aba.', 'Preencher a simulação', {aba: 'proposta', sel: '[data-k^="V9."]', foco: true});
    else if (av.length) add(3, av.length > 1 ? 'Justifique os ' + av.length + ' avisos da conferência' : 'Justifique o aviso da conferência', av[0].msg, 'Ver ' + (av.length > 1 ? 'os avisos' : 'o aviso'), {aba: 'proposta', sel: '[data-just="' + av[0].chave + '"]', foco: true});
    return out;
  }
  function guiaEstado() {
    if (E.status !== 'aberto') return null;
    const pend = pendencias(), acao = pend.find(x => !x.espera), esperas = pend.filter(x => x.espera), z = (E.zapsign || {})['proposta_v' + E.versao];
    const naMao = (E.docs.find(d => d.tipo === 'proposta') || {enviados: []}).enviados.some(e => e.conf !== 'recusado');
    let atual;
    if (z && z.status === 'signed' && z.guardado || (!z && naMao && !pend.length)) atual = {p: 5, tit: 'Proposta assinada', txt: 'Leve a proposta ao construtor e registre aqui a resposta dele.', rot: 'Registrar a resposta do construtor', alvo: {aba: 'aceite'}};
    else if (z) { const t = (z.signers || []).length, n = (z.signers || []).filter(s => s.status === 'signed').length; atual = {p: 4, espera: true, tit: 'Aguardando as assinaturas', txt: (t ? n + ' de ' + t + ' já assinaram. ' : '') + 'Cada comprador recebeu o link por e-mail. Os links também ficam no fim da aba Proposta, para você reenviar.', rot: 'Atualizar as assinaturas', alvo: {zapat: true}}; }
    else if (acao) atual = acao;
    else if (esperas.length) atual = esperas[0];
    else if (E.zapsign_ok) atual = {p: 4, tit: 'Envie para assinatura', txt: 'Vai tudo num envio só: ' + listaPacote() + '. Cada comprador recebe o link no e-mail que informou.', rot: 'Enviar para assinatura', alvo: {zap: true}};
    else atual = {p: 4, tit: 'Colha as assinaturas', txt: 'A assinatura digital está desligada (falta a chave da ZapSign). Abra o PDF, colha as assinaturas e suba o arquivo assinado na aba Documentos.', rot: 'Abrir o PDF para assinatura', alvo: {aba: 'proposta', sel: '#pv-pdfs'}};
    const nota = atual === acao && esperas.length ? 'Enquanto isso, do lado do cliente: ' + esperas.map(e => e.tit).join('; ') + '.' : '';
    return {atual, nota, pend};
  }
  function guiaHtml() {
    const g = guiaEstado(); if (!g) return '';
    let h = '<ol class="pv-passos">';
    PASSOS.forEach((r, i) => { const falta = g.pend.some(x => x.p === i) || (i === 4 && g.atual.p < 5), cls = i === g.atual.p ? 'atual' : !falta && i < g.atual.p || g.atual.p === 5 ? 'feito' : !falta && i < 4 ? 'feito' : ''; h += '<li class="' + cls + '"><span aria-hidden="true">' + (cls === 'feito' ? '✓' : i + 1) + '</span>' + r + '</li>'; });
    h += '</ol><div class="pv-guia-corpo"><div><p class="pv-guia-rot">' + (g.atual.espera ? 'Aguardando' : 'Próximo passo') + '</p><h2>' + esc(g.atual.tit) + '</h2><p>' + esc(g.atual.txt) + '</p>' + (g.nota ? '<p class="pv-mini">' + esc(g.nota) + '</p>' : '') + '</div>'
      + '<button class="btn" id="guia-ir" type="button">' + esc(g.atual.rot) + ' →</button></div>';
    return h;
  }
  function guiaIr() {
    const g = guiaEstado(); if (!g) return; const a = g.atual.alvo;
    if (a.visor) return abrirVisor(pendentes(), 0);
    if (a.zapat) return acao({acao: 'zapsign_atualizar', doc: 'proposta', comprador: 0}, null, 'Situação atualizada');
    aba = a.zap ? 'proposta' : a.aba; history.replaceState(null, '', '#' + aba); desenhar();
    if (a.zap) { const b = app.querySelector('#pv-pdfs [data-zap="proposta"]'); if (b) { b.scrollIntoView({block: 'center'}); b.click(); } return; }
    const cand = a.sel ? [...app.querySelectorAll(a.sel)] : [], el = cand.find(x => x.matches('input, select') && !x.value && !x.disabled) || cand[0]; if (!el) return;   // vários campos possíveis: vai no primeiro vazio
    if (a.abrir) { const d = el.querySelector('details'); if (d) d.open = true; }
    el.scrollIntoView({behavior: 'smooth', block: 'center'});
    const alvo = el.closest('label, li, tr') || el; alvo.classList.add('pv-pisca'); setTimeout(() => alvo.classList.remove('pv-pisca'), 2400);
    if (a.foco) { const f = el.matches('input, select') ? el : el.querySelector('input:not([disabled]), select:not([disabled]), button:not([disabled])'); if (f) f.focus({preventScroll: true}); }
  }

  /* ---------------- ficha de visita: imóveis visitados ---------------- */
  const robust = cod => fetch('api.php', {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF': C.csrf}, body: JSON.stringify({acao: 'robust', codigo: cod})}).then(r => r.json());
  const descImovel = i => i.obra || [i.titulo, [i.rua, i.numero].filter(Boolean).join(' '), i.bairro].filter(Boolean).join(' — ');
  function visitasHtml() {
    const vs = D().visitas || [], dis = encerrado() ? ' disabled' : '';
    let h = '<table class="grid pv-parc pv-vis"><thead><tr><th>Código no Robust</th><th>Imóvel</th><th>Como foi apresentado</th><th>Data</th><th></th></tr></thead><tbody>';
    vs.forEach((v, i) => { h += '<tr data-vi="' + i + '"><td><input data-vis="cod" class="n" inputmode="numeric" aria-label="Código no Robust" value="' + esc(v.cod || '') + '"' + dis + '></td><td><input data-vis="desc" aria-label="Imóvel" value="' + esc(v.desc || '') + '"' + dis + '></td><td><select data-vis="tipo" aria-label="Como foi apresentado"' + dis + '>' + Object.entries(L.atendimentos).map(([k, r]) => '<option value="' + k + '"' + ((v.tipo || 'imovel') === k ? ' selected' : '') + '>' + esc(r) + '</option>').join('') + '</select></td>'
      + '<td><input data-vis="data" type="date" aria-label="Data do atendimento" value="' + esc(v.data || '') + '"' + dis + '></td><td>' + (encerrado() ? '' : '<button type="button" class="pv-link" data-delvis="' + i + '">remover</button>') + '</td></tr>'; });
    if (!vs.length) h += '<tr><td colspan="5"><span class="pv-mini">Nenhum imóvel informado ainda.</span></td></tr>';
    h += '</tbody></table>';
    if (!encerrado()) h += '<div class="pv-acoes esq">' + (D().A1 && !vs.some(v => String(v.cod) === String(D().A1)) ? '<button type="button" class="btn" data-addvis="prop">+ O imóvel desta proposta (cód. ' + esc(D().A1) + ')</button>' : '') + '<button type="button" class="btn sec" data-addvis="1">+ Outro imóvel apresentado</button></div>';
    return h;
  }
  const lerVisitas = () => [...app.querySelectorAll('.pv-vis tr[data-vi]')].map(tr => { const o = {}; tr.querySelectorAll('[data-vis]').forEach(i => { o[i.dataset.vis] = i.value; }); return o; });
  let visSeq = 0;      // muda a cada inclusão/remoção de linha: uma busca no Robust que voltar depois disso não regrava a lista antiga
  async function gravarVisitas(v) { visSeq++; try { await api({acao: 'salvar', patch: {visitas: v}}); } catch (x) { aviso(x.message, true); } const el = document.getElementById('pv-vis'); if (el) el.innerHTML = visitasHtml(); atualizarCalculados(); }

  /* ---------------- cabeçalho e abas ---------------- */
  function cabecalho() {
    const nomes = E.compradores.map(c => c.nome).join(' e ') || 'Sem comprador';
    let h = '<div class="pv-top"><div><nav class="pv-trilha"><a href="/">Portal</a> › <a href="/processo-venda/">Processo de Venda</a> › <b>#' + E.id + '</b></nav>'
      + '<h1 class="home-titulo">' + esc(nomes) + '</h1><p class="home-sub">' + esc(E.obra) + (E.unidade ? ' · unidade ' + esc(E.unidade) : '') + ' · ' + esc(L.pagamentos[E.pagamento] || '')
      + ' · aberto por ' + esc(E.criado_por) + ' em ' + esc(E.criado_em)
      + (E.origem ? ' · troca de imóvel: veio do <a href="processo.php?id=' + E.origem + '">processo #' + E.origem + '</a>' : '') + (E.trocado_por ? ' · o cliente seguiu no <a href="processo.php?id=' + E.trocado_por + '">processo #' + E.trocado_por + '</a>' : '') + '</p></div>'
      + '<div class="pv-status"><span class="pv-tag s-' + esc(E.status) + '" id="pv-st">' + esc(E.status_rotulo) + '</span>' + (E.versao > 1 ? '<span class="pv-mini">proposta v' + E.versao + '</span>' : '') + '</div></div>';
    const gh = guiaHtml(); if (gh) h += '<section class="pv-guia" id="pv-guia" aria-label="Próximo passo">' + gh + '</section>';
    h += '<div class="pv-abas" role="tablist">';
    for (const [k, r] of Object.entries(ABAS)) h += '<button role="tab" aria-selected="' + (k === aba) + '" class="' + (k === aba ? 'on' : '') + '" data-aba="' + k + '">' + r + contador(k) + '</button>';
    return h + '</div>';
  }
  function contador(k) {
    let n = 0;
    if (k === 'compradores') n = E.compradores.filter(c => !c.concluido || !c.conferido).length;
    if (k === 'proposta') n = E.conferencias.filter(c => c.nivel === 'bloqueia' || !c.justificativa).length;
    // antes do aceite só conta o que trava a proposta (documento com foto de cada comprador) e o que espera conferência; o resto é cobrado depois
    if (k === 'documentos') n = (E.status === 'aberto' ? E.conferencias.filter(c => c.chave.startsWith('doc_id_')).length : E.compradores.reduce((s, c) => s + c.faltam, 0) + E.docs.filter(d => d.obrig && !d.depois && !validos(d).length).length) + pendentes().length;
    return n ? ' <span class="pv-cont">' + n + '</span>' : '';
  }

  /* ---------------- aba: compradores ---------------- */
  function qrSvg(texto) {
    try { const q = qrcode(0, 'M'); q.addData(texto); q.make(); return q.createSvgTag({cellSize: 4, margin: 2, scalable: true}); }
    catch (e) { return ''; }
  }
  /** QR code em tela cheia, para câmeras que não leem o pequeno. Fecha com clique, toque ou Esc. */
  function ampliarQr(c) {
    if (!c || document.getElementById('pv-qrzoom')) return;
    const d = document.createElement('div'); d.id = 'pv-qrzoom'; d.setAttribute('role', 'dialog'); d.setAttribute('aria-modal', 'true'); d.setAttribute('aria-label', 'QR code de ' + c.nome);
    d.innerHTML = '<div class="pv-qrzoom-qr">' + qrSvg(c.link) + '</div><p><b>' + esc(c.nome) + '</b><br>Aponte a câmera do celular para o QR code.</p><button type="button" class="btn sec">Fechar</button>';
    const fechar = () => { d.remove(); document.removeEventListener('keydown', tecla); const b = app.querySelector('[data-qr="' + c.id + '"]'); if (b) b.focus(); };
    const tecla = e => { if (e.key === 'Escape') fechar(); };
    d.addEventListener('click', fechar); document.addEventListener('keydown', tecla);
    document.body.appendChild(d); d.querySelector('button').focus();
  }
  function abaCompradores() {
    let h = '<div class="pv-comps">';
    for (const c of E.compradores) {
      const pct = c.total ? Math.round(100 * c.ok / c.total) : 0;
      const sit = c.concluido ? '<span class="pv-tag s-ok">Concluído</span>' : c.comecou ? '<span class="pv-tag s-meio">Respondendo</span>' : '<span class="pv-tag">Não começou</span>';
      const msg = 'Olá, ' + c.nome.split(' ')[0] + '! Aqui é da Imobiliária Camargo. Este é o link para você preencher seus dados para a proposta: ' + c.link;
      h += '<section class="pv-card pv-comp" data-c="' + c.id + '"><div class="pv-comp-top"><div><h2>' + esc(c.nome) + '</h2><p class="pv-mini">' + esc(c.celular) + (c.digitado ? ' · digitado pelo corretor' : '') + '</p></div>' + sit + '</div>'
        + '<div class="pv-prog" role="progressbar" aria-valuemin="0" aria-valuemax="' + c.total + '" aria-valuenow="' + c.ok + '" aria-label="Respostas"><i style="width:' + pct + '%"></i></div>'
        + '<p class="pv-mini">' + c.ok + ' de ' + c.total + ' respostas · ' + (c.faltam ? c.faltam + ' documento' + (c.faltam > 1 ? 's' : '') + ' faltando' : 'documentos em dia') + '</p>';
      if (!c.concluido && !encerrado()) {
        h += '<div class="pv-qr"><button type="button" class="pv-qr-img" data-qr="' + c.id + '" aria-label="Ampliar o QR code de ' + esc(c.nome) + '">' + qrSvg(c.link) + '</button><div class="pv-qr-lado">'
          + '<p>Peça para o cliente apontar a câmera do celular para o QR code. Clique nele para abrir grande na tela.</p>'
          + '<a class="btn" target="_blank" rel="noopener" href="https://wa.me/55' + esc(c.celular_dig) + '?text=' + encodeURIComponent(msg) + '">Enviar pelo WhatsApp</a>'
          + '<button class="btn sec" data-copiar="' + esc(c.link) + '">Copiar link</button>'
          + '<p class="pv-mini">Link válido até ' + esc(c.expira) + '.</p></div></div>';
      }
      if (c.ok > 1 || c.concluido) {
        h += '<details class="pv-resp"' + (c.concluido && !c.conferido ? ' open' : '') + '><summary>' + (c.conferido ? 'Respostas (conferidas)' : 'Conferir as respostas') + '</summary><dl>';
        for (const r of c.respostas) h += '<div><dt>' + esc(r.p) + '</dt><dd>' + (r.r ? esc(r.r) : '<span class="pv-falta">sem resposta</span>') + '</dd></div>';
        h += '</dl>';
        if (c.concluido) h += '<p class="pv-mini">Uso de imagem: ' + (c.imagem === 'sim' ? 'autorizou' : c.imagem === 'nao' ? '<b>não autorizou</b>' : '—') + '</p>';
        if (c.concluido && !encerrado()) h += c.conferido
          ? '<p class="ok-box">Dados conferidos. <button class="pv-link" data-conferir="' + c.id + '" data-ok="0">desfazer</button></p>'
          : '<div class="pv-acoes esq"><button class="btn" data-conferir="' + c.id + '" data-ok="1">Está certo</button><a class="btn sec" href="' + esc(c.link_corretor) + '">Corrigir</a></div>';
        h += '</details>';
      }
      if (c.omie && c.omie.codigo) h += '<p class="pv-omie ok">Omie: ' + esc(c.omie.msg || 'cadastrado') + ' (cód. ' + c.omie.codigo + ')</p>';
      else if (c.omie && c.omie.erro) h += '<p class="pv-omie ruim">Não foi possível cadastrar no Omie: ' + esc(c.omie.erro) + ' <button class="pv-link" data-omie="1">tentar de novo</button></p>';
      if (!encerrado()) h += '<p class="pv-discreto"><a href="' + esc(c.link_corretor) + '">preencher pelo cliente</a> · <button class="pv-link" data-novolink="' + c.id + '">gerar novo link</button>'
        + (E.compradores.length > 1 ? ' · <button class="pv-link" data-remover="' + c.id + '">remover</button>' : '') + '</p>';
      h += '</section>';
    }
    h += '</div>';
    if (!encerrado()) h += '<form class="pv-card pv-form" id="novo-comp"><h2>Adicionar comprador</h2><p class="pv-mini">Cônjuge ou outra pessoa que compra junto. Cada um responde o próprio roteiro.</p>'
      + '<div class="pv-linha"><label>Nome completo<input id="nc-nome" required><small class="pv-ex">quem já é cliente aparece ao digitar</small></label><label class="curto">Celular<input id="nc-cel" type="tel" inputmode="tel" required><small class="pv-ex">ex.: (47) 99999-0000</small></label><button class="btn">Adicionar</button></div></form>';
    return h;
  }

  /* ---------------- aba: proposta ---------------- */
  function linhaParcela(l, i) {
    const dis = encerrado() ? ' disabled' : '';
    let ops = ''; for (const [k, r] of Object.entries(L.parcelas)) if (k !== 'sinal') ops += '<option value="' + k + '"' + (l.tipo === k ? ' selected' : '') + '>' + esc(r) + '</option>';
    const parc = l.tipo === 'parcelamento', desc = l.tipo === 'bem' || l.tipo === 'outro', semData = l.tipo === 'fgts' || l.tipo === 'financiamento';
    return '<tr data-i="' + i + '"><td><select data-p="tipo" aria-label="Tipo da linha"' + dis + '>' + ops + '</select>' + (desc ? '<input data-p="desc" aria-label="Descrição" value="' + esc(l.desc || '') + '"' + dis + '><small class="pv-ex">descrição</small>' : '') + '</td>'
      + '<td>' + (parc ? '<input data-p="qtd" class="n" inputmode="numeric" aria-label="Quantidade de parcelas" value="' + esc(l.qtd || 1) + '"' + dis + '>' : '1') + '</td>'
      + '<td><input data-p="valor" class="d" inputmode="numeric" aria-label="Valor" value="' + esc(brl(Number(l.valor) ? l.valor : '')) + '"' + dis + '></td>'
      + '<td>' + (semData ? '<span class="pv-mini">—</span>' : '<input data-p="venc" type="date" aria-label="' + (parc ? 'Primeiro vencimento' : 'Vencimento') + '" value="' + esc(l.venc || '') + '"' + dis + '>') + '</td>'
      + '<td class="tot">' + rs((parc ? (Number(l.qtd) || 1) : 1) * (Number(l.valor) || 0)) + '</td>'
      + '<td>' + (encerrado() ? '' : '<button type="button" class="pv-link" data-delp="' + i + '" aria-label="Remover linha">remover</button>') + '</td></tr>';
  }
  function tabelaParcelas() {
    const extra = D().parcelas_extra || [];
    let h = '<table class="grid pv-parc"><thead><tr><th>Tipo</th><th>Qtd.</th><th>Valor (R$)</th><th>Vencimento</th><th>Total</th><th></th></tr></thead><tbody>'
      + '<tr class="fixa"><td>Sinal / assinatura do contrato</td><td>1</td><td id="sinal-v">' + rs(D().V7) + '</td><td><input type="date" data-k="sinal_venc" data-t="data" aria-label="Vencimento do sinal" value="' + esc(D().sinal_venc || '') + '"' + (encerrado() ? ' disabled' : '') + '></td><td class="tot" id="sinal-t">' + rs(D().V7) + '</td><td></td></tr>';
    extra.forEach((l, i) => { h += linhaParcela(l, i); });
    h += '</tbody></table>';
    if (!encerrado()) { h += '<div class="pv-acoes esq">'; for (const [k, r] of Object.entries(L.parcelas)) if (k !== 'sinal' && (k !== 'bem' || D().A8 === 'sim')) h += '<button type="button" class="btn sec" data-addp="' + k + '">+ ' + esc(r) + '</button>'; h += '</div>'; }
    return h;
  }
  function bannerSoma() {
    const total = Number(D().V4) || 0, dif = Math.round((total - E.soma) * 100) / 100;
    if (!total) return '<div class="pv-soma falta">Informe o valor total da proposta.</div>';
    if (Math.round(dif * 100) === 0) return '<div class="pv-soma ok">As parcelas fecham o total de ' + rs(total) + '.</div>';
    const bt = Math.abs(dif) < 5 && !encerrado() && !E.travada ? ' <button type="button" class="btn sec" data-ajuste="1">Ajustar a diferença na última parcela</button>' : '';
    return dif > 0 ? '<div class="pv-soma falta">Faltam <b>' + rs(dif) + '</b> para fechar o total de ' + rs(total) + '.' + bt + '</div>' : '<div class="pv-soma passa">As parcelas passam <b>' + rs(-dif) + '</b> do total de ' + rs(total) + '.' + bt + '</div>';
  }
  function listaConf() {
    if (!E.conferencias.length) return '<p class="ok-box">Tudo conferido: a proposta pode ir para assinatura.</p>';
    let h = '<ul class="pv-conf">';
    for (const c of E.conferencias) {
      h += '<li class="' + c.nivel + (c.justificativa ? ' just' : '') + '"><b>' + (c.nivel === 'bloqueia' ? 'Bloqueia' : 'Aviso') + '</b> ' + esc(c.msg);
      if (c.nivel === 'avisa') h += '<label>Justificativa para seguir assim<input data-just="' + esc(c.chave) + '" value="' + esc(c.justificativa) + '"' + (encerrado() ? ' disabled' : '') + '><small class="pv-ex">explique em uma frase</small></label>';
      h += '</li>';
    }
    return h + '</ul>';
  }
  function abaProposta() {
    const d = D(), fin = E.pagamento === 'financiamento';
    let h = '<datalist id="dl-constr">' + C.construtoras.map(c => '<option value="' + esc(c) + '">').join('') + '</datalist><datalist id="dl-obras">' + (C.obras || []).map(c => '<option value="' + esc(c) + '">').join('') + '</datalist><datalist id="dl-pessoas">' + C.pessoas.map(c => '<option value="' + esc(c) + '">').join('') + '</datalist>';
    if (E.travada) h += '<div class="pv-soma falta pv-conferir"><span><b>Proposta enviada para assinatura.</b> Vendedor, imóvel, valores e compradores ficam travados para o documento assinado não ficar diferente do portal.</span><button class="btn sec" id="zap-cancelar" type="button">Cancelar o envio para alterar</button></div>';
    if (E.anterior) {
      const a = E.anterior, it = (r, v) => v ? '<div><span>' + r + '</span><b>' + rs(v) + '</b></div>' : '';
      let aberto = false; try { aberto = localStorage.getItem('pv-anterior') === '1'; } catch (x) { /* sem armazenamento: começa fechado */ }
      h += '<details class="pv-card pv-anterior" id="pv-anterior"' + (aberto ? ' open' : '') + '><summary><b>Proposta anterior</b> · processo #' + a.id + ' · ' + esc(a.obra) + (a.unidade ? ', unidade ' + esc(a.unidade) : '') + (a.total ? ' · ' + rs(a.total) : '') + ' · <span class="pv-tag">' + esc(a.resposta || a.situacao) + '</span></summary>'
        + '<p class="pv-mini">Só para referência ao montar a nova proposta. Nada daqui é copiado.' + (a.vendedor ? ' Vendedor: ' + esc(a.vendedor) + '.' : '') + (a.obs ? ' Observação do construtor: “' + esc(a.obs) + '”.' : '') + '</p>'
        + '<div class="pv-ant-nums">' + it('Valor total', a.total) + it('Sinal', a.sinal) + it('FGTS', a.fgts) + it('Parcelado e reforços', a.parcelado) + it('Financiamento', a.financiamento) + it('Documentação', a.documentacao) + '</div>'
        + '<a class="pv-link" href="processo.php?id=' + a.id + '#proposta">abrir o processo #' + a.id + '</a></details>';
    }
    h += '<section class="pv-card pv-form"><h2>Vendedor</h2><div class="pv-linha">' + campo('Construtora / vendedor', 'V1.nome', 'texto', {dica: 'digite o nome: quem já tem cadastro no Omie aparece para escolher'}) + campo('CNPJ ou CPF', 'V1.cnpj', 'doc', {cls: 'curto'}) + '</div>'
      + '<div class="pv-linha">' + campo('CEP', 'V1.cep', 'cep', {cls: 'curto', ex: '89201-000'}) + campo('Rua', 'V1.endereco') + campo('Número', 'V1.numero', 'texto', {cls: 'mini'}) + '</div>'
      + '<div class="pv-linha">' + campo('Bairro', 'V1.bairro') + campo('Cidade', 'V1.cidade') + campo('UF', 'V1.uf', 'texto', {cls: 'mini'}) + '</div>'
      + '<div class="pv-linha">' + campo('E-mail', 'V1.email') + campo('Celular', 'V1.celular', 'fone', {cls: 'curto'}) + '</div></section>';
    h += '<section class="pv-card pv-form"><h2>Imóvel</h2><div class="pv-linha">' + campo('Código no Robust', 'A1', 'num', {cls: 'curto', ex: '1138'}) + (encerrado() ? '' : '<button type="button" class="btn sec" id="robust-puxar">Puxar do Robust</button>') + '<span class="pv-mini">Comece pelo código: ele traz endereço, tipo e construtora. Não vira o COD da venda.</span></div>'
      + '<div class="pv-linha"><label>Nome do empreendimento<input data-col="obra" list="dl-obras" autocomplete="off" value="' + esc(E.obra) + '"' + (encerrado() ? ' disabled' : '') + '><small class="pv-ex">ex.: ROCHA Rua Xaxim - Iririú</small></label><label class="curto">Unidade<input data-col="unidade" value="' + esc(E.unidade) + '"' + (encerrado() ? ' disabled' : '') + '></label>'
      + campo('Tipo', 'A3', 'sel', {ops: L.tipos, cls: 'curto'}) + campo('Situação', 'A4', 'sel', {ops: L.situacoes, cls: 'curto'}) + '</div>'
      + '<div class="pv-linha">' + campo('CEP', 'V2.cep', 'cep', {cls: 'curto', ex: '89201-000'}) + campo('Rua', 'V2.rua') + campo('Número', 'V2.numero', 'texto', {cls: 'mini'}) + campo('Bairro', 'V2.bairro') + campo('Cidade', 'V2.cidade', 'sel', {ops: Object.fromEntries(L.cidades.map(c => [c, c])), cls: 'curto'}) + '</div>'
      + '</div></section>';
    h += '<section class="pv-card pv-form" id="pv-visitas"><h2>Ficha de visita</h2><p class="pv-mini">Informe pelo código os imóveis apresentados ao cliente e como foi: visita ao imóvel, visita ao terreno ou à obra, ou apresentação do projeto (o caso da planta). O portal monta a ficha e ela vai para assinatura junto com a proposta; o cliente também confirma no roteiro dele.</p><div id="pv-vis">' + visitasHtml() + '</div>'
      + '<div class="pv-acoes esq"><a class="btn sec" target="_blank" href="pdf.php?id=' + E.id + '&doc=ficha_visita">Ficha de visita (PDF)</a><span class="pv-mini">Prefere no papel? Imprima, colha a assinatura e suba em Documentos.</span></div></section>';
    h += '<section class="pv-card pv-form"><h2>Valores</h2><div class="pv-linha">' + campo('Valor total da proposta (R$)', 'V4', 'din') + campo('Sinal — arras (R$)', 'V7', 'din') + campo('Forma do sinal', 'V7_forma', 'sel', {ops: L.formas, cls: 'curto'}) + '</div>'
      + '<div class="pv-linha" id="cartx"' + (d.V7_forma === 'cartao' ? '' : ' hidden') + '>' + campo('Cartão: em quantas vezes', 'V7_cartao_x', 'num', {cls: 'curto'}) + campo('Valor original (R$)', 'V7_cartao_original', 'din') + campo('Valor com juros (R$)', 'V7_cartao_juros', 'din') + '</div>'
      + '<div class="pv-linha">' + radios('O total inclui documentação?', 'V5', {nao: 'Não', sim: 'Sim'}) + '<span id="v5x"' + (d.V5 === 'sim' ? '' : ' hidden') + '>' + campo('Quanto de documentação (R$)', 'V5_valor', 'din') + '</span>' + (fin ? radios('Quem paga a documentação?', 'V6', {construtor: 'Construtor', cliente: 'Cliente'}) : '') + '</div>'
      + '<div class="pv-linha">' + campo('Correção', 'correcao', 'sel', {ops: L.correcao, dica: 'havendo correção, explique ao cliente: ele confirma no roteiro e na proposta que entendeu'})
      + (['cub', 'cub_seguro'].includes(d.correcao) ? campo('Onde o CUB incide', 'cub_base', 'sel', {ops: L.cub_base}) + campo('Quanto do CUB', 'cub_op', 'sel', {ops: L.cub, cls: 'curto'}) + (d.cub_op === 'outro' ? campo('Percentual do CUB (%)', 'cub_outro', 'dec', {cls: 'curto', ex: '60'}) : '') : '') + '</div>'
      + '<h3>Parcelas</h3><div id="pv-parc">' + tabelaParcelas() + '</div><div id="pv-soma">' + bannerSoma() + '</div></section>';
    if (fin) h += '<section class="pv-card pv-form"><h2>Simulação</h2><p class="pv-mini">Copie os números da simulação da Caixa. Eles servem para a conferência com a proposta; o arquivo assinado sobe na aba Documentos.</p>'
      + '<h3>Com a renda atual</h3><div class="pv-linha">' + campo('Valor do imóvel (R$)', 'V9.imovel', 'din') + campo('Renda usada (R$)', 'V9.renda', 'din') + campo('Valor financiado (R$)', 'V9.financiado', 'din') + campo('1ª prestação (R$)', 'V9.prestacao', 'din') + '</div>'
      + '<div class="pv-linha">' + radios('Tem simulação com renda futura?', 'V10', {nao: 'Não tem', sim: 'Tem'}) + '</div><div id="v10x"' + (d.V10 === 'sim' ? '' : ' hidden') + '><h3>Com a renda futura</h3><div class="pv-linha">'
      + campo('Valor do imóvel (R$)', 'V10d.imovel', 'din') + campo('Renda usada (R$)', 'V10d.renda', 'din') + campo('Valor financiado (R$)', 'V10d.financiado', 'din') + campo('1ª prestação (R$)', 'V10d.prestacao', 'din') + '</div></div></section>';
    h += '<section class="pv-card pv-form"><h2>Equipe</h2><div class="pv-linha">';
    for (const [k, r] of Object.entries(L.equipe)) h += '<label>' + esc(r) + '<input data-eq="' + k + '" list="dl-pessoas" value="' + esc((d.A7 && d.A7[k] && d.A7[k].nome) || '') + '"' + (encerrado() ? ' disabled' : '') + '></label>';
    h += '</div><div class="pv-linha">' + radios('Tem carro na negociação?', 'A8', {nao: 'Não', sim: 'Sim'}) + '<span id="a8x"' + (d.A8 === 'sim' ? '' : ' hidden') + '>' + campo('Qual revenda?', 'A8_revenda') + '</span></div>'
      + '<div class="pv-linha">' + campo('Observações da proposta', 'obs') + '</div></section>';
    h += '<section class="pv-card"><h2>Conferências automáticas</h2><p class="pv-mini">“Bloqueia” impede o envio para assinatura. “Aviso” deixa seguir com uma justificativa, que fica no histórico.</p><div id="pv-conf">' + listaConf() + '</div>'
      + '<div class="pv-acoes esq" id="pv-pdfs">' + botoesPdf() + '</div></section>';
    return h;
  }
  function botoesPdf() {
    const ok = E.liberado, pk = E.pacote || {pre: [], ficha: false}, junto = pk.pre.length || pk.ficha;
    let h = '<a class="btn' + (ok ? '' : ' sec') + '" target="_blank" href="pdf.php?id=' + E.id + '&doc=' + (junto ? 'pacote' : 'proposta') + '">' + (ok ? (junto ? 'Tudo o que vai para assinatura (PDF)' : 'Proposta para assinatura (PDF)') : (junto ? 'Ver rascunho do que vai para assinatura (PDF)' : 'Ver rascunho da proposta (PDF)')) + '</a>';
    if (junto) h += '<a class="btn sec" target="_blank" href="pdf.php?id=' + E.id + '&doc=proposta">Só a proposta (PDF)</a>';
    if (ok) h += zapHtml({gerado: 'proposta'}, 0);
    h += '<p class="pv-mini" style="flex:1 1 100%">' + (E.travada ? '' : 'Vai para assinatura num envio só: ' + esc(listaPacote()) + '. ') + (ok ? '' : 'Enquanto houver pendências, o PDF sai marcado como rascunho.') + '</p>';
    return h;
  }

  /* ---------------- aba: documentos ---------------- */
  const validos = d => d.enviados.filter(e => e.conf !== 'recusado');
  /** todos os arquivos do processo, com o nome do item e de quem é */
  function todosArquivos() {
    const out = [];
    for (const c of E.compradores) for (const d of c.docs) for (const e of d.enviados) out.push(Object.assign({item: d.nome, dono: c.nome}, e));
    for (const d of E.docs) for (const e of d.enviados) out.push(Object.assign({item: d.nome, dono: 'Processo'}, e));
    return out;
  }
  const pendentes = () => todosArquivos().filter(a => a.conf === null);
  function zapHtml(d, compId) {
    if (!d.gerado || encerrado()) return '';
    const chave = ['proposta', 'contrato'].includes(d.gerado) ? d.gerado + '_v' + E.versao : d.gerado + '_' + compId, z = (E.zapsign || {})[chave];
    if (d.gerado === 'protocolo') return '';
    if (!z) return E.zapsign_ok ? '<button class="btn" data-zap="' + esc(d.gerado) + '" data-comp="' + (compId || 0) + '">Enviar para assinatura</button>' : '';
    const st = {pending: 'aguardando assinatura', signed: 'assinado', refused: 'recusado pelo signatário'}[z.status] || z.status;
    let h = '<span class="pv-tag ' + (z.status === 'signed' ? 's-ok' : 's-meio') + '">ZapSign: ' + esc(st) + '</span>';
    if (z.status !== 'signed' || !z.guardado) h += '<button class="btn sec" data-zapat="' + esc(d.gerado) + '" data-comp="' + (compId || 0) + '">Atualizar</button>';
    for (const s of (z.signers || [])) if (s.link && s.status !== 'signed') h += '<button class="btn sec" data-copiar="' + esc(s.link) + '">Copiar link de ' + esc(s.nome.split(' ')[0]) + '</button>';
    return h;
  }

  /* contrato: pedido ao jurídico por e-mail, conferência do que voltou e assinatura (compradores, vendedor e imobiliária) */
  function contratoHtml() {
    const k = E.contrato || {}, ct = E.contatos || {}, nomes = E.compradores.map(c => c.nome).join(' e ');
    let h = '<h3>1. Pedido ao jurídico</h3>';
    const pe = k.pedido_email;
    if (pe) h += '<p class="ok-box">E-mail enviado por ' + esc(pe.por) + ' em ' + esc(dataBr(pe.em)) + ' para ' + esc(pe.para) + ', com ' + pe.anexos.length + ' anexos.' + (pe.fora && pe.fora.length ? ' <b>Não couberam e precisam ir à parte:</b> ' + esc(pe.fora.join('; ')) + '.' : '') + '</p>'
      + '<details class="pv-resp"><summary>Ver o que foi anexado</summary><ul class="pv-arqs">' + pe.anexos.map(a => '<li>' + esc(a) + '</li>').join('') + '</ul></details>';
    const txt = 'Pedido de contrato — ' + nomes + ' — ' + E.obra + (E.unidade ? ', unidade ' + E.unidade : '') + '. Seguem em anexo o protocolo, a proposta assinada e os documentos dos compradores.';
    h += '<div class="pv-acoes esq">';
    if (ct.juridico_email && k.remetente_ok) h += '<button class="btn' + (pe ? ' sec' : '') + '" id="jur-enviar" type="button">' + (pe ? 'Enviar de novo' : 'Enviar o pedido ao jurídico por e-mail') + '</button>';
    if (ct.juridico_email) h += '<a class="btn sec" href="mailto:' + encodeURIComponent(ct.juridico_email) + '?' + (ct.interno_email ? 'cc=' + encodeURIComponent(ct.interno_email) + '&' : '') + 'subject=' + encodeURIComponent('Pedido de contrato — ' + nomes) + '&body=' + encodeURIComponent(txt) + '">Abrir no meu e-mail (sem anexos)</a>';
    if (ct.juridico_whatsapp) h += '<a class="btn sec" target="_blank" rel="noopener" href="https://wa.me/55' + esc(ct.juridico_whatsapp) + '?text=' + encodeURIComponent(txt) + '">WhatsApp do jurídico</a>';
    if (ct.interno_whatsapp) h += '<a class="btn sec" target="_blank" rel="noopener" href="https://wa.me/55' + esc(ct.interno_whatsapp) + '?text=' + encodeURIComponent(txt) + '">WhatsApp interno</a>';
    h += '</div>';
    if (!ct.juridico_email) h += '<p class="pv-mini">O e-mail do jurídico ainda não foi cadastrado' + (C.admin ? ': <a href="configuracoes.php">Configurações</a>.' : ' (peça a um admin).') + '</p>';
    else if (!k.remetente_ok) h += '<p class="pv-mini">Para o portal enviar o e-mail já com os anexos, falta cadastrar o e-mail remetente' + (C.admin ? ' em <a href="configuracoes.php">Configurações</a>.' : ' (peça a um admin).') + '</p>';
    else if (!pe) h += '<p class="pv-mini">O portal envia com o protocolo, a proposta assinada e os documentos conferidos dos compradores já anexados, com cópia para o setor interno. A resposta do jurídico volta para o seu e-mail.</p>';

    h += '<h3>2. Contrato que voltou do jurídico</h3>';
    const mn = (k.minuta || [])[k.minuta ? k.minuta.length - 1 : 0];
    if (!mn) h += '<p class="pv-mini">Quando o jurídico devolver o contrato, suba o PDF aqui. O portal confere se os dados da proposta aparecem nele.</p>';
    else h += '<p><button class="pv-link" data-ver="' + mn.id + '">' + esc(mn.nome) + '</button> ' + (mn.conf === 'ok' ? '<span class="pv-tag s-ok">conferido</span>' : '<span class="pv-tag s-meio">abra e confira antes de enviar para assinatura</span>') + '</p>';
    if (!encerrado()) h += '<div class="pv-acoes esq"><label class="btn' + (mn ? ' sec' : '') + ' pv-up">' + (mn ? 'Subir outra versão' : 'Subir o contrato (PDF)') + '<input type="file" accept="application/pdf" data-tipo="contrato_minuta"></label>' + (mn ? '<button class="btn sec" id="ct-conferir" type="button">Conferir de novo</button>' : '') + '</div>';
    const cf = k.conf;
    if (mn && cf && cf.doc === mn.id) {
      if (cf.sem_texto) h += '<div class="pv-soma passa">O portal não conseguiu ler o texto deste PDF (parece escaneado ou é imagem). Peça ao jurídico o PDF gerado direto do editor de texto, ou confira o contrato lendo.</div>';
      else {
        const faltam = cf.itens.filter(i => !i.ok);
        h += '<div class="pv-soma ' + (faltam.length ? 'passa' : 'ok') + '">' + (faltam.length ? '<b>' + faltam.length + ' dado(s) da proposta não aparecem no contrato.</b> Pode ser erro do contrato, da proposta, ou só uma forma diferente de escrever: confira cada um.' : 'Todos os ' + cf.itens.length + ' dados conferidos aparecem no contrato.') + '</div>'
          + '<table class="grid pv-ctconf"><thead><tr><th>O que</th><th>Na proposta</th><th>No contrato</th></tr></thead><tbody>'
          + cf.itens.map(i => '<tr class="' + (i.ok ? '' : 'falta') + '"><td>' + esc(i.grupo) + ' · ' + esc(i.rot) + '</td><td>' + esc(i.valor) + '</td><td>' + (i.ok ? '<span class="pv-tag s-ok">aparece</span>' : '<span class="pv-tag s-recusado">não encontrado</span>') + '</td></tr>').join('') + '</tbody></table>'
          + '<p class="pv-mini">A conferência só procura se cada dado aparece no texto. Ela não lê as cláusulas: a leitura do contrato continua necessária.</p>';
      }
    }

    h += '<h3>3. Assinatura</h3>';
    if (!encerrado() && !(E.zapsign || {})['contrato_v' + E.versao]) h += '<div class="pv-linha">' + campo('Quem assina pelo vendedor', 'R.vend_assina', 'texto', {dica: 'em branco, vale o nome do vendedor: ' + ((D().V1 || {}).nome || 'não informado')}) + campo('E-mail de quem assina pelo vendedor', 'R.vend_email', 'texto', {dica: 'em branco, vale o e-mail do vendedor: ' + ((D().V1 || {}).email || 'não informado')}) + '</div>';
    h += '<p class="pv-mini" id="ct-sig">Assinam: ' + (k.signatarios || []).map(s => esc(s.papel) + ' — ' + (s.nome ? esc(s.nome) : '<span class="pv-falta">sem nome</span>') + ' (' + (s.email ? esc(s.email) : '<span class="pv-falta">sem e-mail</span>') + ')').join('; ') + '.</p>';
    if (k.faltas && k.faltas.length) h += '<div class="pv-soma falta">Falta para enviar: ' + esc(k.faltas.join('; ')) + '.</div>';
    const z = (E.zapsign || {})['contrato_v' + E.versao];
    if (z || (mn && !(k.faltas && k.faltas.length))) h += '<div class="pv-acoes esq">' + (E.zapsign_ok || z ? zapHtml({gerado: 'contrato'}, 0) : '<span class="pv-mini">A chave da ZapSign ainda não foi cadastrada.</span>') + '</div>';
    if (z && z.status === 'signed') h += '<p class="ok-box">Contrato assinado por todos. O arquivo assinado já está em "Contrato assinado", na aba Documentos.</p>';
    return h;
  }

  /* visualizador: o corretor olha cada arquivo grande na tela e diz se está legível */
  let visor = null;
  function abrirVisor(lista, i) {
    fecharVisor();
    if (!lista.length) return;
    i = Math.max(0, Math.min(i, lista.length - 1));
    const a = lista[i], url = 'arquivo.php?id=' + E.id + '&doc=' + a.id;
    visor = document.createElement('div'); visor.className = 'pv-visor'; visor.setAttribute('role', 'dialog'); visor.setAttribute('aria-modal', 'true'); visor.setAttribute('aria-label', 'Conferir documento');
    const motivos = ['Foto borrada', 'Foto cortada', 'Muito escura ou com reflexo', 'Documento errado', 'Documento vencido', 'Falta o verso'];
    const zap = a.por === 'ZapSign';
    visor.innerHTML = '<div class="pv-visor-top"><span class="pv-mini">Arquivo ' + (i + 1) + ' de ' + lista.length + '</span><button class="btn sec" data-v="fechar">Fechar</button></div>'
      + '<div class="pv-visor-corpo">' + (a.mime === 'application/pdf' ? '<iframe src="' + url + '" title="' + esc(a.nome) + '"></iframe>' : '<img src="' + url + '" alt="' + esc(a.item) + ' de ' + esc(a.dono) + '">') + '</div>'
      + '<div class="pv-visor-tit"><span>Este arquivo deve ser</span><b>' + esc(a.item) + '</b><span>' + (a.dono === 'Processo' ? 'do processo' : 'de ' + esc(a.dono)) + '</span>'
      + '<small>' + esc(a.nome) + ' · enviado por ' + esc(a.por) + (a.mime === 'application/pdf' ? ' · <a href="' + url + '" target="_blank" rel="noopener">abrir o PDF em outra aba</a>' : '') + '</small></div>'
      + '<div class="pv-visor-pe"><button class="btn sec" data-v="ant"' + (i === 0 ? ' disabled' : '') + '>Anterior</button>'
      + (encerrado() ? '' : '<select id="pv-motivo" aria-label="Motivo para pedir de novo"><option value="">Pedir de novo porque…</option>' + motivos.map(m => '<option>' + m + '</option>').join('') + '</select><button class="btn sec perigo" data-v="nao"' + (zap ? ' disabled' : '') + '>Pedir de novo</button><button class="btn" data-v="ok">' + (a.conf === 'ok' ? 'Continua legível' : 'Está legível') + '</button>')
      + '<button class="btn sec" data-v="prox"' + (i >= lista.length - 1 ? ' disabled' : '') + '>Próximo</button></div>';
    document.body.appendChild(visor);
    const img = visor.querySelector('img'); if (img) img.onclick = () => img.classList.toggle('zoom');
    visor.onclick = async e => {
      const b = e.target.closest('[data-v]'); if (!b) return;
      const v = b.dataset.v;
      if (v === 'fechar') return fecharVisor();
      if (v === 'ant') return abrirVisor(lista, i - 1);
      if (v === 'prox') return abrirVisor(lista, i + 1);
      const motivo = (document.getElementById('pv-motivo') || {}).value || '';
      if (v === 'nao' && !motivo) return aviso('Escolha o motivo: o cliente vai ler.', true);
      try { await api({acao: 'revisar_doc', doc: a.id, ok: v === 'ok', motivo}); } catch (x) { return aviso(x.message, true); }
      desenhar();
      const atual = todosArquivos(), nova = lista.map(x => atual.find(y => y.id === x.id)).filter(Boolean);   // situação nova de cada arquivo (o "anterior" não mostra dado velho)
      if (i < lista.length - 1) abrirVisor(nova, nova.findIndex(x => x.id === lista[i + 1].id)); else { fecharVisor(); aviso('Conferência concluída'); }
    };
    visor.querySelector('[data-v=ok], [data-v=fechar]').focus();
  }
  function fecharVisor() { if (visor) { visor.remove(); visor = null; } }
  document.addEventListener('keydown', e => { if (e.key === 'Escape') fecharVisor(); });
  function itemDoc(d, compId) {
    const n = validos(d).length, alvo = ' data-tipo="' + esc(d.tipo) + '"' + (compId ? ' data-comp="' + compId + '"' : '');
    let h = '<li class="' + (n ? 'tem' : d.obrig ? 'falta' : 'opc') + (d.depois && !n ? ' depois' : '') + '"><div class="pv-doc-nome"><span class="pv-marca" aria-hidden="true">' + (n ? '✓' : '') + '</span><div><b>' + esc(d.nome) + '</b>'
      + (n ? '' : '<span class="pv-mini"> ' + (d.depois ? 'depois do aceite' : d.obrig ? 'falta' : 'opcional') + '</span>');
    if (d.enviados.length) { h += '<ul class="pv-arqs">'; for (const e of d.enviados) h += '<li><button class="pv-link" data-ver="' + e.id + '">' + esc(e.nome) + '</button> <span class="pv-mini">' + esc(e.por) + ', ' + esc(dataBr(e.em)) + '</span> '
      + (e.conf === 'ok' ? '<span class="pv-tag s-ok">conferido</span>' : e.conf === 'recusado' ? '<span class="pv-tag s-recusado">pedido de novo: ' + esc(e.motivo) + '</span>' : '<span class="pv-tag s-meio">aguardando conferência</span>')
      + (encerrado() || E.status === 'concluido' || e.por === 'ZapSign' ? '' : ' <button class="pv-link" data-deldoc="' + e.id + '">apagar</button>') + '</li>'; h += '</ul>'; }
    h += '</div></div><div class="pv-doc-acoes">';
    if (d.gerado) h += '<a class="btn sec" target="_blank" href="pdf.php?id=' + E.id + '&doc=' + esc(d.gerado) + (compId ? '&c=' + compId : '') + '">Ver PDF</a>' + zapHtml(d, compId);
    if (!encerrado()) h += '<label class="btn sec pv-up">' + (d.gerado ? 'Subir assinado' : n ? 'Enviar outro' : 'Enviar') + '<input type="file" accept="image/*,application/pdf"' + alvo + '></label>';
    return h + '</div></li>';
  }
  function driveHtml() {
    const v = E.drive || {};
    if (!v.ligado) return '<p class="pv-mini">Cópia no Drive desligada: falta cadastrar a pasta' + (E.admin ? ' em <a href="configuracoes.php">Configurações</a>.' : ' (peça a um admin).') + '</p>';
    if (!v.ativo) return '<p class="pv-mini">Cópia no Drive: começa sozinha quando o contrato assinado for conferido.</p>';
    const link = v.pasta ? ' <a class="pv-link" target="_blank" rel="noopener" href="https://drive.google.com/drive/folders/' + esc(v.pasta) + '">abrir a pasta</a>' : '';
    if (v.erro === 'SEM_ESPACO') return '<p class="pv-mini">Drive: a pasta do processo já foi criada no lugar certo.' + link + ' O envio automático dos arquivos ainda depende de uma autorização da conta dona do Drive; por enquanto, suba os arquivos na pasta à mão.</p>';
    if (v.erro) return '<div class="pv-soma passa pv-conferir"><span><b>A cópia no Drive falhou:</b> ' + esc(v.erro) + link + '</span><button class="btn sec" id="drive-copiar">Tentar de novo</button></div>';
    if (v.pendente) return '<p class="pv-mini">Cópia no Drive: enviando os arquivos novos…' + link + '</p>';
    return '<p class="pv-mini">Cópia no Drive em dia: ' + v.arquivos + ' arquivos, última atualização em ' + esc(dataBr(v.copiado_em)) + '.' + link + '</p>';
  }
  function abaDocumentos() {
    let h = '<p class="pv-mini">Esta é a capa do processo (CPV): cada item fica marcado quando o arquivo chega. O cliente envia os dele pelo link; aqui você completa o que faltar.</p>';
    const pend = pendentes();
    if (pend.length) h += '<div class="pv-soma falta pv-conferir"><span><b>' + pend.length + (pend.length > 1 ? ' arquivos aguardam' : ' arquivo aguarda') + ' a sua conferência.</b> Veja cada um grande na tela e confirme se está legível antes de liberar a proposta.</span><button class="btn" id="conferir-docs">Conferir agora</button></div>';
    if (!E.zapsign_ok) h += '<p class="pv-mini">Assinatura pela ZapSign desligada: falta cadastrar a chave' + (E.admin ? ' em <a href="configuracoes.php">Configurações</a>.' : ' (peça a um admin).') + '</p>';
    for (const c of E.compradores) {
      h += '<section class="pv-card" data-docs="' + c.id + '"><h2>' + esc(c.nome) + '</h2>';
      if (c.p12 === 'futuro') h += '<div class="pv-linha pv-form"><label class="curto">Termo de IR: mês em que vai declarar<input type="month" data-termoir="' + c.id + '" value="' + esc((D().termo_ir || {})[c.id] || '') + '"></label><span class="pv-mini">Entra no termo de ciência da declaração de Imposto de Renda.</span></div>';
      h += '<ul class="pv-docs">' + c.docs.map(d => itemDoc(d, c.id)).join('') + '</ul></section>';
    }
    h += '<section class="pv-card"><h2>Documentos do processo</h2><ul class="pv-docs">' + E.docs.map(d => itemDoc(d, 0)).join('') + '</ul>'
      + '<div class="pv-acoes esq"><a class="btn sec" target="_blank" href="pdf.php?id=' + E.id + '&doc=capa">Capa CPV (PDF)</a></div>' + driveHtml() + '</section>';
    return h;
  }

  /* ---------------- aba: aceite e protocolo ---------------- */
  function abaAceite() {
    const d = D(), ac = d.aceites || [];
    let h = '<section class="pv-card pv-form"><h2>Resposta do construtor</h2>';
    if (ac.length) { h += '<ul class="pv-hist">'; for (const a of ac) h += '<li><b>' + esc(L.aceite[a.resposta] || a.resposta) + '</b> (proposta v' + a.versao + ') — ' + esc(a.por) + ', ' + esc(dataBr(a.em)) + (a.obs ? '<br><span class="pv-mini">' + esc(a.obs) + '</span>' : '') + '</li>'; h += '</ul>'; }
    if (E.status === 'aberto') {
      h += (E.liberado ? '' : '<p class="aviso">A proposta ainda tem pendências na aba Proposta. Dá para registrar a resposta mesmo assim, mas confira antes.</p>')
        + '<div class="pv-linha"><div class="pv-grupo" role="radiogroup" aria-label="Resposta do construtor"><span>O construtor…</span>';
      for (const [k, r] of Object.entries({aceita: 'Aceitou', recusada: 'Recusou', contraproposta: 'Fez contraproposta'})) h += '<label class="pv-radio"><input type="radio" name="ac-resp" value="' + k + '"><span>' + r + '</span></label>';
      h += '</div></div><div class="pv-linha"><label>Observação (obrigatória na recusa; na contraproposta, o que ele pediu)<input id="ac-obs"></label><button class="btn" id="ac-ok" type="button">Registrar</button></div>'
        + '<p class="pv-mini">Contraproposta abre a versão seguinte da proposta com os valores copiados; ajuste na aba Proposta e confira de novo com o cliente.</p>';
    }
    h += '</section>';
    if (['aceito', 'juridico', 'concluido'].includes(E.status)) {
      const sal = E.obra_salva;
      h += '<section class="pv-card pv-form"><h2>Protocolo de pedido de contrato</h2>'
        + (sal && !d.R ? '<p class="pv-mini">Esta obra já tem características salvas de outra venda.</p>' : '')
        + '<div class="pv-linha">' + campo('COD definitivo da unidade no Robust', 'R.cod', 'num', {cls: 'curto'}) + campo('Tipo de contrato', 'R.contrato', 'sel', {ops: L.contratos}) + campo('Minuta do construtor (qual)', 'R.minuta') + '</div>'
        + '<p class="pv-mini">Ao criar o código da unidade no Robust, suba lá a autorização de vendas assinada.</p>'
        + '<h3>Imóvel</h3><div class="pv-linha">' + campo('Metragem (m²)', 'R.m2', 'dec', {cls: 'curto'}) + campo('Vagas', 'R.vagas', 'num', {cls: 'mini'}) + campo('Prazo de entrega', 'R.entrega', 'mes', {cls: 'curto'}) + '</div>'
        + '<div class="pv-linha">' + ['cozinha:Cozinha', 'lavabo:Lavabo', 'sala:Sala', 'quartos:Quartos', 'banheiro:Banheiro social'].map(x => { const [k, r] = x.split(':'); return campo(r, 'R.' + k, 'num', {cls: 'mini'}); }).join('')
        + radios('Algum dos quartos é suíte?', 'R.suite', {nao: 'Não', sim: 'Sim'}) + campo('Outros ambientes', 'R.outros') + '</div>'
        + '<p class="pv-mini">Quando não tiver o cômodo, preencha zero.</p>'
        + '<h3>Acabamento</h3><div class="pv-linha">' + campo('Paredes', 'R.paredes', 'sel', {ops: L.paredes}) + campo('Piso do 1º pavimento', 'R.piso1', 'sel', {ops: L.pisos}) + campo('Piso do 2º pavimento', 'R.piso2', 'sel', {ops: Object.assign({nao: 'Não tem 2º pavimento'}, L.pisos)}) + campo('Rebaixo em gesso', 'R.rebaixo', 'sel', {ops: L.rebaixo}) + '</div>'
        + '<h3>Comissão</h3><div class="pv-linha">' + campo('Percentual (%)', 'R.comissao_pct', 'dec', {cls: 'curto'}) + campo('Valor-base (R$)', 'R.comissao_base', 'din') + campo('Forma de recebimento', 'R.recebimento', 'sel', {ops: L.recebimento}) + campo('Se outro, qual', 'R.recebimento_outro') + '</div>'
        + '<h3>Correção</h3><p>' + (E.correcao_texto ? '<b>' + esc(E.correcao_texto) + '</b> <span class="pv-mini">definida na proposta, com a ciência do cliente</span>' : '<span class="pv-falta">não definida: escolha na aba Proposta, em Valores</span>') + '</p>'
        + '<h3>Entrega do contrato</h3><div class="pv-linha">' + campo('Data e hora combinadas', 'R.entrega_contrato', 'dh', {cls: 'curto'}) + campo('Observações para o jurídico', 'R.obs') + '</div>'
        + '<p class="pv-mini">É o horário em que o contrato será enviado por e-mail. Programe uns 30 minutos antes da assinatura.</p>'
        + '<div id="pv-pend">' + pendProtocolo() + '</div></section>';
    }
    if (E.status !== 'concluido' && !E.trocado_por) h += '<section class="pv-card pv-form"><h2>Trocar o imóvel</h2><p class="pv-mini">Quando a proposta não foi aceita ou o cliente vai para outro imóvel. Abre um processo novo com os mesmos compradores, respostas e documentos pessoais; só o imóvel, o vendedor e os valores são preenchidos de novo. Este processo fica guardado no histórico.</p>'
      + '<a class="btn" href="/processo-venda/?novo=1&de=' + E.id + '">Trocar o imóvel</a></section>';
    if (!['concluido'].includes(E.status)) h += '<section class="pv-card pv-form"><h2>' + (encerrado() ? 'Reabrir' : 'Cancelar o processo') + '</h2>' + (encerrado()
        ? '<p class="pv-mini">' + esc((d.cancelado && d.cancelado.motivo) || '') + '</p><button class="btn sec" id="reabrir" type="button">Reabrir processo</button>'
        : '<p class="pv-mini">Para processo aberto por engano ou venda que não vai seguir. Ele sai da lista principal, fica guardado e pode ser reaberto.</p><div class="pv-linha"><label>Motivo<input id="canc-motivo"></label><button class="btn sec perigo" id="cancelar" type="button">Cancelar processo</button></div>') + '</section>';
    if (C.admin) h += '<section class="pv-card pv-form"><h2>Excluir de vez (só admin)</h2><p class="pv-mini">Para processo de teste ou aberto por engano. Apaga respostas, arquivos e histórico, e <b>não tem volta</b>. Processo concluído ou com documento assinado pela ZapSign não pode ser excluído: cancele.</p>'
      + '<div class="pv-linha"><label>Motivo<input id="exc-motivo"><small class="pv-ex">opcional · ex.: teste</small></label><label class="curto">Confirmação<input id="exc-conf" autocomplete="off"><small class="pv-ex">digite EXCLUIR</small></label><button class="btn sec perigo" id="excluir" type="button">Excluir processo</button></div></section>';
    return h;
  }
  function pendProtocolo() {
    const p = E.pend_protocolo || [];
    let h = p.length ? '<div class="pv-soma falta">Falta para emitir o protocolo: ' + esc(p.join(', ')) + '.</div>' : '<div class="pv-soma ok">Protocolo completo.</div>';
    h += '<div class="pv-acoes esq"><a class="btn sec" target="_blank" href="pdf.php?id=' + E.id + '&doc=protocolo">' + (p.length ? 'Ver rascunho do protocolo (PDF)' : 'Protocolo (PDF)') + '</a>';
    if (E.status === 'aceito' && !p.length) h += '<button class="btn" id="pedir" type="button">Marcar contrato como pedido ao jurídico</button>';
    h += '</div>';
    if (E.status === 'juridico') {
      h += '<div class="pv-acoes esq"><button class="btn" id="concluir" type="button">Concluir o processo</button><span class="pv-mini">Depois que o contrato assinado estiver na aba Documentos.</span></div>';
      const pc = D().pedido_contrato || {};
      h += '<p class="ok-box">Contrato pedido por ' + esc(pc.por || '') + ' em ' + esc(dataBr(pc.em || '')) + '. Quando o jurídico devolver, suba o contrato e os termos na aba Documentos.</p>';
      h += contratoHtml();
    }
    return h;
  }

  function abaHistorico() {
    let h = '<section class="pv-card"><ul class="pv-hist">';
    for (const x of E.historico) h += '<li><span class="pv-mini">' + esc(x.quando) + ' · ' + esc(x.quem) + '</span><br><b>' + esc(x.acao) + '</b>' + (x.detalhe ? ' — ' + esc(x.detalhe) : '') + '</li>';
    return h + '</ul></section>';
  }

  /* ---------------- desenho ---------------- */
  function desenhar() {
    const corpo = {compradores: abaCompradores, proposta: abaProposta, documentos: abaDocumentos, aceite: abaAceite, historico: abaHistorico}[aba]();
    app.innerHTML = cabecalho() + '<div role="tabpanel">' + corpo + '</div>';
    if (E.travada && aba === 'proposta') app.querySelectorAll('[role=tabpanel] section').forEach(sec => {
      const t = (sec.querySelector('h2') || {}).textContent || '';
      const livre = sel => /^(V9|V10|A7)/.test(sel.dataset.k || '') || sel.dataset.eq || sel.dataset.just || sel.closest('#pv-pdfs');
      if (/Simulação|Conferências/.test(t)) return;
      sec.querySelectorAll('input, select, button').forEach(el => { if (!livre(el)) el.disabled = true; });
    });
    ligarBuscas();
    const ant = document.getElementById('pv-anterior');      // lembra se o corretor deixou a proposta anterior aberta ou fechada
    if (ant) ant.addEventListener('toggle', () => { try { localStorage.setItem('pv-anterior', ant.open ? '1' : '0'); } catch (x) { /* sem armazenamento */ } });
    if (E.travada && aba === 'compradores') { const f = document.getElementById('novo-comp'); if (f) f.hidden = true; app.querySelectorAll('[data-remover]').forEach(b => b.hidden = true); }
  }
  /* ---------------- preenchimento automático: Omie, Pessoas e CEP ---------------- */
  let ncOmie = null;
  const fmtCep = v => { const d = dig(v).slice(0, 8); return d.length > 5 ? d.slice(0, 5) + '-' + d.slice(5) : d; };
  const por = k => app.querySelector('[data-k="' + k + '"]');
  /** põe valores nos campos da tela e grava tudo de uma vez */
  function preencher(prefixo, valores) {
    const fmt = {cnpj: fmtDoc, celular: fmtFone, cep: fmtCep}, patch = {};
    for (const [k, v] of Object.entries(valores)) { if (v === undefined || v === null) continue; patch[k] = v; const el = por(prefixo + '.' + k); if (el) el.value = (fmt[k] || (x => x))(v); }
    return salvar({[prefixo]: patch});
  }
  async function enderecoPeloCep(el) {
    const pre = el.dataset.k.split('.')[0]; if (dig(el.value).length !== 8) return;
    const e = await PVU.cep(el.value);
    if (e === null) return aviso('CEP não encontrado. Confira ou preencha o endereço à mão.', true);
    if (!e) return aviso('Não foi possível buscar o CEP agora. Preencha o endereço à mão.', true);
    if (pre === 'V2') {
      if (!L.cidades.includes(e.cidade)) return aviso('Este CEP é de ' + e.cidade + '/' + e.uf + '. A Camargo atende só ' + L.cidades.join(' e ') + ': confira o CEP.', true);
      await preencher('V2', {rua: e.rua, bairro: e.bairro, cidade: e.cidade}); (por('V2.numero') || el).focus();
    } else { await preencher('V1', {endereco: e.rua, bairro: e.bairro, cidade: e.cidade, uf: e.uf}); (por('V1.numero') || el).focus(); }
  }
  /** traz do Robust, pelo código, o endereço e o tipo do imóvel e a construtora (que depois é procurada no Omie) */
  async function puxarRobust(bt) {
    const cod = dig((por('A1') || {}).value); if (!cod) return aviso('Digite o código do imóvel no Robust.', true);
    bt.disabled = true; let j;
    try { j = await robust(cod); }
    catch (e) { bt.disabled = false; return aviso('Não foi possível consultar o Robust agora.', true); }
    bt.disabled = false; if (!j.ok) return aviso(j.erro, true);
    const i = j.imovel, v2 = {};
    for (const k of ['cep', 'rua', 'numero', 'bairro']) if (i[k]) v2[k] = i[k];
    if (L.cidades.includes(i.cidade)) v2.cidade = i.cidade;
    const patch = {A1: cod}; if (Object.keys(v2).length) patch.V2 = v2; if (i.tipo) patch.A3 = i.tipo;
    if (!E.obra && (i.obra || i.titulo)) patch.obra = i.obra || i.titulo;
    let omie = null; const semVend = !(D().V1 && D().V1.nome);
    if (i.vendedor && semVend) {
      patch.V1 = {nome: i.vendedor};
      try {       // se o Omie tem um cadastro só com esse nome, já traz CNPJ e endereço
        const post = c => fetch('omie.php', {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF': C.csrf}, body: JSON.stringify(c)}).then(r => r.json());
        const b = await post({acao: 'buscar', termo: i.vendedor, fonte: 'construtora'}), achados = ((b.ok && b.lista) || []).filter(c => c.codigo);
        if (achados.length === 1) { const d = await post({acao: 'detalhe', codigo: achados[0].codigo}); if (d.ok) omie = d.cadastro; }
      } catch (e) { /* fica só com o nome */ }
      if (omie) { patch.V1 = {nome: omie.nome, omie: omie.codigo}; if (omie.doc) patch.V1.cnpj = omie.doc; if (omie.rua) Object.assign(patch.V1, {cep: omie.cep, endereco: omie.rua, numero: omie.numero, bairro: omie.bairro, cidade: omie.cidade, uf: omie.uf}); if (omie.email) patch.V1.email = omie.email; if (omie.celular) patch.V1.celular = omie.celular; }
    }
    await salvar(patch); desenhar();
    aviso('Dados do imóvel ' + cod + ' copiados do Robust' + (patch.V1 ? (omie ? ', vendedor preenchido pelo Omie' : ', vendedor: ' + i.vendedor + ' (complete pelo nome)') : '') + '. Confira.');
  }
  function ligarBuscas() {
    if (encerrado() || !window.PVU) return;
    const v1 = por('V1.nome');
    if (v1 && !v1.disabled) PVU.omie(v1, {fonte: 'construtora', csrf: C.csrf, aoEscolher: c => {
      const v = {nome: c.nome, omie: c.codigo || ''};
      if (c.doc) v.cnpj = c.doc;
      if (c.rua) Object.assign(v, {cep: c.cep, endereco: c.rua, numero: c.numero, bairro: c.bairro, cidade: c.cidade, uf: c.uf});
      if (c.email) v.email = c.email; if (c.celular) v.celular = c.celular;
      preencher('V1', v).then(() => aviso(c.rua ? 'Dados do vendedor preenchidos pelo Omie. Confira.' : 'Vendedor preenchido' + (c.doc ? '' : ': complete CNPJ e endereço') + '.'));
    }});
    const nc = document.getElementById('nc-nome');
    if (nc) { nc.addEventListener('input', () => { ncOmie = null; }); PVU.omie(nc, {csrf: C.csrf, aoEscolher: c => { ncOmie = c; const cel = document.getElementById('nc-cel'); if (!cel.value && c.celular) cel.value = fmtFone(c.celular); aviso('Cadastro do Omie: ' + PVU.fmtDoc(c.doc) + '. CPF e endereço entram preenchidos no roteiro.'); }}); }
  }
  PVU.ligarDinheiro(app, '[data-t=din], [data-p=valor]');

  /** depois de gravar um campo: refaz só o que é calculado (não mexe nos campos que a pessoa está usando) */
  function atualizarCalculados() {
    const st = document.getElementById('pv-st'); if (st) { st.textContent = E.status_rotulo; st.className = 'pv-tag s-' + E.status; }
    app.querySelectorAll('.pv-abas [data-aba]').forEach(b => { b.innerHTML = ABAS[b.dataset.aba] + contador(b.dataset.aba); });
    const gu = document.getElementById('pv-guia'); if (gu && !gu.contains(document.activeElement)) { const gh = guiaHtml(); gu.innerHTML = gh; gu.hidden = !gh; }
    const so = document.getElementById('pv-soma'); if (so) so.innerHTML = bannerSoma();
    const sv = document.getElementById('sinal-v'); if (sv) { sv.textContent = rs(D().V7); document.getElementById('sinal-t').textContent = rs(D().V7); }
    const cf = document.getElementById('pv-conf'); if (cf && !cf.contains(document.activeElement)) cf.innerHTML = listaConf();
    const pd = document.getElementById('pv-pdfs'); if (pd) pd.innerHTML = botoesPdf();
    const pp = document.getElementById('pv-pend'); if (pp) pp.innerHTML = pendProtocolo();
    (E.linhas || []).filter(l => l.tipo !== 'sinal').forEach((l, i) => { const td = app.querySelector('.pv-parc tr[data-i="' + i + '"] .tot'); if (td) td.textContent = rs(l.total); });
    const x = (id, on) => { const el = document.getElementById(id); if (el) el.hidden = !on; };
    x('cartx', D().V7_forma === 'cartao'); x('v5x', D().V5 === 'sim'); x('v10x', D().V10 === 'sim'); x('a8x', D().A8 === 'sim');
  }
  function lerParcelas() {
    return [...app.querySelectorAll('.pv-parc tr[data-i]')].map(tr => { const o = {}; tr.querySelectorAll('[data-p]').forEach(i => { o[i.dataset.p] = i.value; }); return o; });
  }

  /* ---------------- eventos ---------------- */
  app.addEventListener('click', async e => {
    const t = e.target.closest('button, a'); if (!t) return;
    if (t.id === 'guia-ir') return guiaIr();
    { const cp = t.closest('.pv-comp'); if (cp && (t.dataset.qr || t.dataset.copiar || t.target === '_blank')) { try { localStorage.setItem('pv-link-' + cp.dataset.c, '1'); } catch (x) { /* sem armazenamento */ } const gu = document.getElementById('pv-guia'); if (gu) gu.innerHTML = guiaHtml(); } }
    if (t.dataset.addvis) { const v = lerVisitas(); const tp = D().A4 === 'planta' ? 'projeto' : 'imovel'; v.push(t.dataset.addvis === 'prop' ? {tipo: tp, cod: D().A1, desc: E.obra || [(D().V2 || {}).rua, (D().V2 || {}).bairro].filter(Boolean).join(' - '), data: ''} : {tipo: tp, cod: '', desc: '', data: ''}); await gravarVisitas(v); const ult = app.querySelector('.pv-vis tbody tr:last-child [data-vis=' + (t.dataset.addvis === 'prop' ? 'data' : 'cod') + ']'); if (ult) ult.focus(); return; }
    if (t.dataset.delvis !== undefined) { const v = lerVisitas(); v.splice(Number(t.dataset.delvis), 1); return gravarVisitas(v); }
    if (t.dataset.aba) { aba = t.dataset.aba; history.replaceState(null, '', '#' + aba); desenhar(); return; }
    if (t.dataset.qr) return ampliarQr(E.compradores.find(c => String(c.id) === t.dataset.qr));
    if (t.dataset.copiar) { try { await navigator.clipboard.writeText(t.dataset.copiar); aviso('Link copiado'); } catch (x) { prompt('Copie o link:', t.dataset.copiar); } return; }
    if (t.dataset.conferir) return acao({acao: 'conferir', comprador: Number(t.dataset.conferir), ok: t.dataset.ok === '1'}, null, t.dataset.ok === '1' ? 'Dados conferidos' : '');
    if (t.dataset.novolink) { if (confirm('Gerar um novo link? O link e o QR code atuais deixam de funcionar.')) acao({acao: 'novo_link', comprador: Number(t.dataset.novolink)}, null, 'Novo link gerado'); return; }
    if (t.dataset.remover) { if (confirm('Remover este comprador do processo? As respostas e os documentos dele são apagados.')) acao({acao: 'remover_comprador', comprador: Number(t.dataset.remover)}); return; }
    if (t.dataset.addp) { const p = lerParcelas(), resto = Math.round(((Number(D().V4) || 0) - E.soma) * 100) / 100; p.push({tipo: t.dataset.addp, qtd: 1, valor: ['financiamento', 'fgts', 'outro'].includes(t.dataset.addp) && resto > 0 ? resto.toFixed(2).replace('.', ',') : '', venc: '', desc: ''}); await api({acao: 'salvar', patch: {parcelas: p}}).catch(x => aviso(x.message, true)); document.getElementById('pv-parc').innerHTML = tabelaParcelas(); atualizarCalculados(); const ult = app.querySelector('.pv-parc tbody tr:last-child [data-p=valor]'); if (ult) { ult.focus(); ult.select(); } return; }
    if (t.dataset.delp !== undefined) { const p = lerParcelas(); p.splice(Number(t.dataset.delp), 1); await api({acao: 'salvar', patch: {parcelas: p}}).catch(x => aviso(x.message, true)); document.getElementById('pv-parc').innerHTML = tabelaParcelas(); atualizarCalculados(); return; }
    if (t.dataset.ver) { const l = todosArquivos(); return abrirVisor(l, l.findIndex(a => a.id === Number(t.dataset.ver))); }
    if (t.id === 'drive-copiar') { t.disabled = true; t.textContent = 'Copiando… pode levar um minuto'; return acao({acao: 'drive_copiar'}, null, 'Processo copiado para o Drive'); }
    if (t.id === 'concluir') return acao({acao: 'concluir'}, null, 'Processo concluído');
    if (t.id === 'conferir-docs') return abrirVisor(pendentes(), 0);
    if (t.dataset.zap) {
      const ehContrato = t.dataset.zap === 'contrato', corpo = {acao: 'zapsign_enviar', doc: t.dataset.zap, comprador: Number(t.dataset.comp)};
      if (!confirm(ehContrato ? 'Enviar o contrato para assinatura? Compradores, vendedor e Imobiliária Camargo recebem o link por e-mail.' : t.dataset.zap === 'proposta' ? 'Enviar para assinatura? Vai num envio só: ' + listaPacote() + '. Cada comprador recebe o link no e-mail que informou.' : 'Enviar para assinatura? Cada comprador recebe o link no e-mail que informou.')) return;
      t.disabled = true; t.textContent = 'Enviando…';
      try { await api(corpo); }
      catch (x) {
        if (!x.confirmar) { desenhar(); return aviso(x.message, true); }
        if (!confirm(x.message + '\n\nEnviar para assinatura mesmo assim?')) return desenhar();
        try { await api(Object.assign({ciente: 1}, corpo)); } catch (y) { desenhar(); return aviso(y.message, true); }
      }
      aviso('Enviado para assinatura'); return desenhar();
    }
    if (t.dataset.zapat) { t.disabled = true; return acao({acao: 'zapsign_atualizar', doc: t.dataset.zapat, comprador: Number(t.dataset.comp)}, null, 'Situação atualizada'); }
    if (t.dataset.deldoc) { if (confirm('Apagar este arquivo?')) acao({acao: 'apagar_doc', doc: Number(t.dataset.deldoc)}); return; }
    if (t.id === 'ac-ok') { const r = app.querySelector('input[name=ac-resp]:checked'); if (!r) return aviso('Escolha a resposta do construtor.', true); if (r.value !== 'aceita' && !confirm(r.value === 'recusada' ? 'Registrar a recusa? O processo é encerrado.' : 'Abrir nova versão da proposta?')) return; const corpo = {acao: 'aceite', resposta: r.value, obs: document.getElementById('ac-obs').value}; t.disabled = true;
      try { await api(corpo); }
      catch (x) {
        if (!x.confirmar) { t.disabled = false; return aviso(x.message, true); }
        if (!confirm(x.message + '\n\nRegistrar o aceite mesmo assim? As pendências continuam valendo para a assinatura.')) { t.disabled = false; return; }
        try { await api(Object.assign({ciente: 1}, corpo)); } catch (y) { t.disabled = false; return aviso(y.message, true); }
      }
      aviso('Resposta registrada'); return desenhar(); }
    if (t.id === 'robust-puxar') return puxarRobust(t);
    if (t.dataset.omie) { t.disabled = true; t.textContent = 'cadastrando…'; return acao({acao: 'omie_cadastrar'}, null, 'Omie conferido'); }
    if (t.id === 'zap-cancelar') { if (confirm('Cancelar o envio da proposta para assinatura? O link que o cliente recebeu deixa de valer e você precisará enviar de novo depois de alterar.')) acao({acao: 'zapsign_cancelar'}, null, 'Envio cancelado: a proposta pode ser alterada'); return; }
    if (t.dataset.ajuste !== undefined) {
      const num = v => parseFloat(String(v).replace(/[R$\s]/g, '').replace(/\.(?=\d{3}(\D|$))/g, '').replace(',', '.')) || 0;
      const p = lerParcelas(), dif = Math.round(((Number(D().V4) || 0) - E.soma) * 100) / 100;
      let i = p.length - 1; while (i >= 0 && p[i].tipo === 'parcelamento' && (parseInt(p[i].qtd) || 1) > 1) i--;
      if (i >= 0) p[i].valor = brl(Math.round((num(p[i].valor) + dif) * 100) / 100);
      else if (dif > 0) p.push({tipo: 'outro', desc: 'Ajuste', valor: brl(dif), venc: '', qtd: 1});
      else return aviso('Não há linha para descontar a diferença. Ajuste o valor de uma parcela.', true);
      await api({acao: 'salvar', patch: {parcelas: p}}).catch(x => aviso(x.message, true)); document.getElementById('pv-parc').innerHTML = tabelaParcelas(); atualizarCalculados(); return;
    }
    if (t.id === 'pedir') return acao({acao: 'pedir_contrato'}, null, 'Contrato marcado como pedido');
    if (t.id === 'jur-enviar') { if (!confirm('Enviar agora o pedido de contrato ao jurídico, com os anexos?')) return; t.disabled = true; t.textContent = 'Enviando… pode levar um minuto'; return acao({acao: 'enviar_juridico'}, null, 'Pedido enviado ao jurídico'); }
    if (t.id === 'ct-conferir') { t.disabled = true; return acao({acao: 'contrato_conferir'}, null, 'Conferência refeita'); }
    if (t.id === 'cancelar') { if (confirm('Cancelar este processo?')) acao({acao: 'cancelar', motivo: document.getElementById('canc-motivo').value}); return; }
    if (t.id === 'reabrir') return acao({acao: 'reabrir'}, null, 'Processo reaberto');
    if (t.id === 'excluir') {
      t.disabled = true;
      try {
        const r = await fetch('api.php', {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF': C.csrf}, body: JSON.stringify({id: E.id, acao: 'excluir', confirmar: document.getElementById('exc-conf').value.trim(), motivo: document.getElementById('exc-motivo').value})});
        const j = await r.json();
        if (!j.ok) { t.disabled = false; return aviso(j.erro, true); }
        sessionStorage.setItem('pv-aviso', 'Processo #' + E.id + ' excluído.' + (j.avisos && j.avisos.length ? ' ' + j.avisos.join(' ') : ''));
        location.href = '/processo-venda/';
      } catch (x) { t.disabled = false; aviso('Sem resposta do servidor. Confira a internet e tente de novo.', true); }
      return;
    }
  });
  app.addEventListener('submit', e => {
    if (e.target.id !== 'novo-comp') return;
    e.preventDefault();
    const bt = e.target.querySelector('button'); if (bt.disabled) return; bt.disabled = true;
    acao({acao: 'add_comprador', nome: document.getElementById('nc-nome').value, celular: document.getElementById('nc-cel').value, omie: ncOmie}, null, 'Comprador incluído').then(ok => { if (ok) ncOmie = null; else bt.disabled = false; });
  });
  app.addEventListener('change', async e => {
    const el = e.target;
    if (el.type === 'file') {
      const f = el.files[0]; if (!f) return;
      el.parentElement.firstChild.textContent = 'Preparando…';
      let pronto;
      try { pronto = await PVFoto.preparar(f, E.limite); } catch (x) { aviso(x.message, true); desenhar(); return; }
      if (pronto.aviso && !confirm(pronto.aviso + '\n\nOK para enviar assim mesmo, Cancelar para escolher outra.')) { desenhar(); return; }
      const fd = new FormData(); fd.append('acao', 'upload'); fd.append('tipo', el.dataset.tipo); if (el.dataset.comp) fd.append('comprador', el.dataset.comp); fd.append('arquivo', pronto.arquivo, pronto.arquivo.name);
      const rotulo = app.querySelector('input[type=file][data-tipo="' + el.dataset.tipo + '"]' + (el.dataset.comp ? '[data-comp="' + el.dataset.comp + '"]' : ':not([data-comp])')); if (rotulo) rotulo.parentElement.firstChild.textContent = 'Enviando…';
      return acao(null, fd, 'Arquivo recebido');
    }
    if (el.dataset.k) {
      const t = el.dataset.t;
      if (t === 'radio' && !el.checked) return;
      if (t === 'dec' && el.value.trim()) { const n = parseFloat(el.value.replace(/[R$\s]/g, '').replace(/\.(?=\d{3}(\D|$))/g, '').replace(',', '.')); if (!isNaN(n)) el.value = brl(n); }
      if (t === 'doc') el.value = fmtDoc(el.value);
      if (t === 'cep') { el.value = fmtCep(el.value); await salvar(patchDe(el.dataset.k, el.value)); return enderecoPeloCep(el); }
      if (t === 'fone') el.value = fmtFone(el.value);
      if (/^(R\.vend_|correcao$|cub_op$|cub_base$)/.test(el.dataset.k)) { await salvar(patchDe(el.dataset.k, el.value)); return desenhar(); }   // muda quem assina: refaz a lista e o botão de enviar
      return salvar(patchDe(el.dataset.k, el.value));
    }
    if (el.dataset.vis) {
      const tr = el.closest('tr'), desc = tr.querySelector('[data-vis=desc]'), seq = visSeq;
      if (el.dataset.vis === 'cod' && dig(el.value) && !desc.value.trim()) { try { const j = await robust(dig(el.value)); if (j.ok) desc.value = descImovel(j.imovel); else aviso('Não achei esse código no Robust. Escreva a descrição do imóvel à mão.', true); } catch (x) { /* sem Robust: descreve à mão */ } }
      if (seq !== visSeq || !tr.isConnected) return;
      try { await api({acao: 'salvar', patch: {visitas: lerVisitas()}}); aviso('Salvo'); } catch (x) { aviso(x.message, true); }
      return atualizarCalculados();
    }
    if (el.dataset.col) return salvar({[el.dataset.col]: el.value});
    if (el.dataset.p) {
      await salvar({parcelas: lerParcelas()});
      if (el.dataset.p === 'tipo') { document.getElementById('pv-parc').innerHTML = tabelaParcelas(); }
      return;
    }
    if (el.dataset.eq) return salvar({A7: {[el.dataset.eq]: el.value}});
    if (el.dataset.just) return salvar({justificativas: {[el.dataset.just]: el.value}});
    if (el.dataset.termoir) return salvar({termo_ir: {[el.dataset.termoir]: el.value}});
  });
  app.addEventListener('input', e => { if (e.target.id === 'nc-cel') { const d = dig(e.target.value).slice(0, 11); e.target.value = d.length >= 10 ? fmtFone(d) : d; } });

  /* acompanha o preenchimento do cliente: atualiza a aba Compradores sozinha */
  setInterval(async () => {
    if (aba !== 'compradores' || document.hidden || encerrado()) return;
    if (app.querySelector('details[open]') && app.contains(document.activeElement) && document.activeElement.tagName === 'INPUT') return;
    try {
      const r = await fetch('api.php?acao=estado&id=' + E.id); const j = await r.json(); if (!j.ok) return;
      const antes = JSON.stringify(E.compradores.map(c => [c.ok, c.concluido, c.faltam, c.nome]));
      const abertos = [...app.querySelectorAll('.pv-comp details[open]')].map(d => d.closest('.pv-comp').dataset.c);
      const digitando = ['nc-nome', 'nc-cel'].includes((document.activeElement || {}).id);
      E = j;
      if (antes !== JSON.stringify(E.compradores.map(c => [c.ok, c.concluido, c.faltam, c.nome])) && !digitando) {
        desenhar(); abertos.forEach(id => { const d = app.querySelector('.pv-comp[data-c="' + id + '"] details'); if (d) d.open = true; });
      }
    } catch (x) { /* tenta de novo no próximo ciclo */ }
  }, 12000);

  desenhar();
})();
