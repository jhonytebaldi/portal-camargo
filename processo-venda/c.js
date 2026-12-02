/* processo-venda/c.js — tela do roteiro do cliente. Uma pergunta por vez;
   as regras (quais perguntas, validação, documentos) vêm do servidor. */
(function () {
  'use strict';
  const tela = document.getElementById('tela'), barra = document.getElementById('barra');
  let S = null;          // estado vindo da api
  let passo = null;      // id da pergunta atual ou 'inicio' | 'docs' | 'aut' | 'resumo' | 'fim'
  let voltarResumo = false;
  const FINAIS = ['docs', 'aut', 'resumo'];

  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
  const dig = s => String(s ?? '').replace(/\D+/g, '');

  async function api(corpo, form) {
    const op = form ? {method: 'POST', body: form} : {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(corpo)};
    let r, j;
    try { r = await fetch(PV.api, op); j = await r.json(); }
    catch (e) { throw new Error('Sem conexão. Confira a internet e tente de novo.'); }
    if (!j.ok) throw new Error(j.erro || 'Algo deu errado. Tente de novo.');
    return j;
  }

  /* ---------- regras espelhadas do servidor (Roteiro::visivel / subcampos) ---------- */
  function ctx() { return {_pag: S.pagamento, _pj: dig(S.resp.C1).length === 14, _pre: S.pagamento === 'financiamento' && S.resp.X_sem_pre !== 'sim'}; }
  function visivel(q) {
    const c = ctx();
    for (const [campo, valores] of Object.entries(q.se || {})) {
      const neg = campo.endsWith('!'), k = neg ? campo.slice(0, -1) : campo;
      const v = k in c ? c[k] : (S.resp[k] ?? null);
      const bate = valores.includes(v);
      if (neg ? bate : !bate) return false;
    }
    return true;
  }
  const visiveis = () => S.perguntas.filter(visivel);
  function subcampos(q, v) {
    let s = (q.sempre || []).slice();
    if (v === 'sim') s = s.concat(q.sub || []);
    if (q.quando && q.quando[v]) s = s.concat(q.quando[v]);
    return s;
  }
  function respondida(q) {
    const v = S.resp[q.id];
    if (v === undefined || v === null || v === '') return false;
    for (const s of subcampos(q, v)) { if (s.opc) continue; const sv = S.resp[q.id + '_' + s.id]; if (sv === undefined || sv === null || sv === '') return false; }
    if (q.tipo === 'cep') for (const k of ['rua', 'numero', 'bairro', 'cidade', 'uf']) if (!String(S.resp[q.id + '_' + k] ?? '').trim()) return false;
    return true;
  }

  /* ---------- máscaras e formatos ---------- */
  function fmtDoc(d, soCpf) {
    d = dig(d).slice(0, soCpf ? 11 : 14);
    if (d.length <= 11) return d.replace(/^(\d{3})(\d)/, '$1.$2').replace(/^(\d{3})\.(\d{3})(\d)/, '$1.$2.$3').replace(/\.(\d{3})(\d{1,2})$/, '.$1-$2');
    return d.replace(/^(\d{2})(\d)/, '$1.$2').replace(/^(\d{2})\.(\d{3})(\d)/, '$1.$2.$3').replace(/\.(\d{3})(\d)/, '.$1/$2').replace(/(\d{4})(\d{1,2})$/, '$1-$2');
  }
  function fmtFone(d) { d = dig(d).slice(0, 11); if (d.length < 3) return d; if (d.length < 7) return '(' + d.slice(0, 2) + ') ' + d.slice(2); if (d.length < 11) return '(' + d.slice(0, 2) + ') ' + d.slice(2, 6) + '-' + d.slice(6); return '(' + d.slice(0, 2) + ') ' + d.slice(2, 7) + '-' + d.slice(7); }
  function fmtData(d) { d = dig(d).slice(0, 8); return d.replace(/^(\d{2})(\d)/, '$1/$2').replace(/^(\d{2})\/(\d{2})(\d)/, '$1/$2/$3'); }
  function fmtCep(d) { d = dig(d).slice(0, 8); return d.replace(/^(\d{5})(\d)/, '$1-$2'); }
  function fmtDin(d) { d = dig(d).replace(/^0+/, '').slice(0, 11); if (!d) return ''; d = d.padStart(3, '0'); return d.slice(0, -2).replace(/\B(?=(\d{3})+(?!\d))/g, '.') + ',' + d.slice(-2); }
  const dinDoServidor = v => (v === undefined || v === null || v === '') ? '' : Number(v).toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
  const dataDoServidor = v => /^\d{4}-\d{2}-\d{2}$/.test(v || '') ? v.slice(8) + '/' + v.slice(5, 7) + '/' + v.slice(0, 4) : (v || '');
  function exibir(tipo, v) {
    if (v === undefined || v === null) return '';
    if (tipo === 'dinheiro') return dinDoServidor(v);
    if (tipo === 'data') return dataDoServidor(v);
    if (tipo === 'doc') return fmtDoc(v);
    if (tipo === 'fone') return fmtFone(v);
    if (tipo === 'cep') return fmtCep(v);
    return String(v);
  }
  function rotulo(q, v) {
    if (v === undefined || v === null || v === '') return '';
    if (q.tipo === 'simnao' || q.tipo === 'simnaosei') return {sim: 'Sim', nao: 'Não', naosei: 'Não sei'}[v] || v;
    if (q.tipo === 'escolha') { const o = (q.opcoes || []).find(o => o[0] === v); return o ? o[1] : v; }
    if (q.tipo === 'dinheiro') return 'R$ ' + dinDoServidor(v);
    return exibir(q.tipo, v);
  }
  const opcoesDe = q => q.tipo === 'simnao' ? [['sim', 'Sim'], ['nao', 'Não']] : q.tipo === 'simnaosei' ? [['nao', 'Não'], ['sim', 'Sim'], ['naosei', 'Não sei']] : (q.opcoes || []);

  function inputHtml(id, tipo, valor, extra) {
    const modo = {dinheiro: 'numeric', numero: 'numeric', doc: 'numeric', cep: 'numeric', data: 'numeric', fone: 'tel', email: 'email'}[tipo] || 'text';
    const tp = tipo === 'email' ? 'email' : (tipo === 'fone' ? 'tel' : 'text');
    const ex = {data: '15/03/1990', dinheiro: '3.500,00', cep: '89201-000', fone: '(47) 99999-0000', email: 'nome@email.com'}[tipo] || '';
    const ac = {email: 'email', fone: 'tel', cep: 'postal-code', nome: 'name'}[tipo] || 'off';
    return '<input type="' + tp + '" id="' + id + '" data-tipo="' + tipo + '" inputmode="' + modo + '" autocomplete="' + ac + '" value="' + esc(exibir(tipo, valor)) + '"' + (extra || '') + '>' + (ex ? '<small class="ex">ex.: ' + ex + '</small>' : '');
  }
  function ligarMascara(el) {
    const t = el.dataset.tipo, so = el.dataset.so;
    const f = {doc: v => fmtDoc(v, so === 'cpf'), fone: fmtFone, data: fmtData, cep: fmtCep, dinheiro: fmtDin, numero: v => dig(v).slice(0, 3)}[t];
    if (f) el.addEventListener('input', () => { el.value = f(el.value); });
  }

  /* ---------- navegação ---------- */
  function sequencia() { return visiveis().map(q => q.id).concat(FINAIS); }
  function primeiroPendente() {
    for (const q of visiveis()) if (!respondida(q)) return q.id;
    return 'docs';
  }
  /* O botão "voltar" do celular volta uma pergunta em vez de sair do roteiro: cada tela entra no histórico do navegador. */
  let noHist = null, dentro = false;
  function ir(p, semHist) {
    passo = p;
    if (!semHist) { try { if (noHist === null || dentro) history.replaceState({pv: p}, ''); else if (noHist !== p) history.pushState({pv: p}, ''); } catch (e) { /* navegador sem histórico: segue normal */ } noHist = p; }
    dentro = true; try { desenhar(); } finally { dentro = false; }
    window.scrollTo(0, 0);
  }
  window.addEventListener('popstate', e => {
    const p = e.state && e.state.pv; if (!p || !S) return;
    voltarResumo = false; noHist = p;
    ir(S.concluido && p !== 'docs' ? 'fim' : p, true);
  });
  function proximo() {
    if (voltarResumo) { voltarResumo = false; return ir('resumo'); }
    const seq = sequencia(), i = seq.indexOf(passo);
    ir(i >= 0 && i < seq.length - 1 ? seq[i + 1] : 'resumo');
  }
  function anterior() {
    voltarResumo = false;
    const seq = sequencia(), i = seq.indexOf(passo);
    ir(i > 0 ? seq[i - 1] : 'inicio');
  }
  function progresso() {
    const seq = sequencia(), i = seq.indexOf(passo);
    barra.style.width = (passo === 'fim' ? 100 : passo === 'inicio' ? 0 : Math.round(100 * (i + 1) / (seq.length + 1))) + '%';
  }
  function erroGeral(msg) {
    let e = tela.querySelector('.erro.geral');
    if (!e) { e = document.createElement('p'); e.className = 'erro geral'; e.setAttribute('role', 'alert'); (tela.querySelector('.acoes') || tela.firstElementChild).before(e); }
    e.textContent = msg;
  }

  /* ---------- telas ---------- */
  function desenhar() {
    progresso();
    if (passo === 'inicio') return telaInicio();
    if (passo === 'docs') return telaDocs();
    if (passo === 'aut') return telaAut();
    if (passo === 'resumo') return telaResumo();
    if (passo === 'fim') return telaFim();
    const q = S.perguntas.find(q => q.id === passo);
    if (!q || !visivel(q)) return ir(primeiroPendente());
    telaPergunta(q);
  }

  function telaInicio() {
    const primeiro = esc((S.nome || '').trim().split(/\s+/)[0] || '');
    tela.innerHTML = '<div class="cartao"><h1>Olá' + (primeiro ? ', ' + primeiro : '') + '!</h1>'
      + '<p>Vamos preencher seus dados para a proposta do seu imóvel' + (S.obra ? ' (<b>' + esc(S.obra) + '</b>)' : '') + '. Leva uns 10 minutos.</p>'
      + '<p>Você pode parar e voltar depois por este mesmo link: o que já respondeu fica guardado.</p>'
      + '<p class="ajuda">Seus dados e documentos são usados só para a proposta e a análise de crédito.</p>'
      + '<div class="acoes"><button class="btn" id="go">Concordo e quero começar</button></div></div>';
    document.getElementById('go').onclick = async function () {
      this.disabled = true;
      try { S = await api({acao: 'comecar'}); ir(primeiroPendente()); } catch (e) { this.disabled = false; erroGeral(e.message); }
    };
  }

  function telaPergunta(q) {
    const seq = visiveis(), n = seq.findIndex(x => x.id === q.id) + 1;
    let v = S.resp[q.id];
    if ((v === undefined || v === '') && q.padrao) v = q.padrao;
    if ((v === undefined || v === '') && q.id === 'P15' && S.sugestao_p15) v = S.sugestao_p15;
    if ((v === undefined || v === '') && q.id === 'C2' && S.nome && /\S\s+\S/.test(S.nome)) v = S.nome;   // o corretor já digitou o nome na abertura: o cliente só confere
    const ehEscolha = ['escolha', 'simnao', 'simnaosei'].includes(q.tipo);
    let h = '<div class="cartao"><p class="passo">Pergunta ' + n + ' de ' + seq.length + '</p><h1 id="tit">' + esc(q.titulo) + '</h1>';
    if (q.ajuda) h += '<p class="ajuda">' + esc(q.ajuda) + '</p>';
    if (ehEscolha) {
      const ops = opcoesDe(q);
      h += '<div class="opcoes' + (ops.length === 2 ? ' duas' : '') + '" role="radiogroup" aria-labelledby="tit">';
      for (const [val, rot] of ops) h += '<button type="button" class="op' + (v === val ? ' on' : '') + '" role="radio" aria-checked="' + (v === val) + '" data-v="' + esc(val) + '">' + esc(rot) + '</button>';
      h += '</div>';
    } else {
      h += inputHtml('f_main', q.tipo, v, (q.so ? ' data-so="' + q.so + '"' : '') + ' aria-labelledby="tit"');
    }
    h += '<div id="subs"></div><p class="erro" id="err" role="alert" hidden></p>';
    h += '<div class="acoes"><button class="btn sec" id="volta" type="button">Voltar</button><button class="btn" id="segue" type="button">Continuar</button></div></div>';
    tela.innerHTML = h;
    let escolhido = ehEscolha ? (v ?? '') : null;
    const subs = document.getElementById('subs'), err = document.getElementById('err');
    const main = document.getElementById('f_main');
    if (main) { ligarMascara(main); if (!('ontouchstart' in window)) main.focus(); }

    function desenharSubs() {
      let lista = subcampos(q, ehEscolha ? escolhido : 'x');
      let s = '';
      if (q.tipo === 'cep') {
        const tem = k => esc(S.resp[q.id + '_' + k] ?? '');
        s += '<label class="campo">Rua<input type="text" id="s_rua" autocomplete="address-line1" value="' + tem('rua') + '"></label>'
           + '<div class="dupla"><label class="campo">Número<input type="text" id="s_numero" inputmode="numeric" maxlength="20" value="' + tem('numero') + '"><small class="ex">sem número? escreva S/N</small></label>'
           + '<label class="campo">Complemento<input type="text" id="s_compl" maxlength="60" autocomplete="address-line2" value="' + tem('compl') + '"><small class="ex">se tiver · ex.: apto 302, bloco B</small></label></div>'
           + '<label class="campo">Bairro<input type="text" id="s_bairro" value="' + tem('bairro') + '"></label>'
           + '<label class="campo">Cidade<input type="text" id="s_cidade" autocomplete="address-level2" value="' + tem('cidade') + '"></label>'
           + '<label class="campo">Estado (sigla)<input type="text" id="s_uf" maxlength="2" autocomplete="address-level1" value="' + tem('uf') + '"></label>';
      }
      for (const sc of lista) {
        const sv = S.resp[q.id + '_' + sc.id];
        if (sc.tipo === 'simnao' || sc.tipo === 'escolha') {
          const ops = sc.tipo === 'simnao' ? [['sim', 'Sim'], ['nao', 'Não']] : sc.opcoes;
          s += '<p class="campo" id="l_' + sc.id + '">' + esc(sc.rotulo) + '</p><div class="opcoes duas" role="radiogroup" aria-labelledby="l_' + sc.id + '" data-sub="' + sc.id + '">';
          for (const [val, rot] of ops) s += '<button type="button" class="op' + (sv === val ? ' on' : '') + '" role="radio" aria-checked="' + (sv === val) + '" data-v="' + esc(val) + '">' + esc(rot) + '</button>';
          s += '</div>';
        } else s += '<label class="campo">' + esc(sc.rotulo) + inputHtml('s_' + sc.id, sc.tipo, sv) + '</label>';
      }
      subs.innerHTML = s;
      subs.querySelectorAll('input').forEach(ligarMascara);
      subs.querySelectorAll('[data-sub] .op').forEach(b => b.onclick = () => {
        b.parentElement.querySelectorAll('.op').forEach(o => { o.classList.remove('on'); o.setAttribute('aria-checked', 'false'); });
        b.classList.add('on'); b.setAttribute('aria-checked', 'true');
      });
      return lista;
    }
    desenharSubs();

    if (q.tipo === 'cep') {
      let ultimo = '';
      main.addEventListener('input', async () => {
        const d = dig(main.value);
        if (d.length !== 8 || d === ultimo) return;
        ultimo = d;
        try {
          const r = await fetch('https://viacep.com.br/ws/' + d + '/json/'); const j = await r.json();
          if (j.erro) return;
          const p = (id, val) => { const el = document.getElementById(id); if (el && val) el.value = val; };
          p('s_rua', j.logradouro); p('s_bairro', j.bairro); p('s_cidade', j.localidade); p('s_uf', j.uf);
          const n = document.getElementById('s_numero'); if (n && !n.value) n.focus();
        } catch (e) { /* sem busca automática: a pessoa digita */ }
      });
    }

    tela.querySelectorAll('.opcoes:not([data-sub]) .op').forEach(b => b.onclick = () => {
      tela.querySelectorAll('.opcoes:not([data-sub]) .op').forEach(o => { o.classList.remove('on'); o.setAttribute('aria-checked', 'false'); });
      b.classList.add('on'); b.setAttribute('aria-checked', 'true');
      escolhido = b.dataset.v;
      const lista = desenharSubs();
      if (!lista.length) salvar();            // escolha simples: já segue
      else { const i = subs.querySelector('input'); if (i) i.focus(); }
    });

    async function salvar() {
      err.hidden = true;
      const campos = {};
      if (ehEscolha) { if (!escolhido) { err.textContent = 'Escolha uma opção para continuar.'; err.hidden = false; return; } campos[q.id] = escolhido; }
      else { if (!main.value.trim() && q.obrig) { err.textContent = 'Preencha para continuar.'; err.hidden = false; main.focus(); return; } campos[q.id] = main.value; }
      for (const sc of subcampos(q, ehEscolha ? escolhido : 'x')) {
        let val;
        const grupo = subs.querySelector('[data-sub="' + sc.id + '"]');
        if (grupo) { const on = grupo.querySelector('.op.on'); val = on ? on.dataset.v : ''; }
        else val = (document.getElementById('s_' + sc.id) || {}).value || '';
        if (!String(val).trim() && !sc.opc) { err.textContent = 'Falta preencher: ' + sc.rotulo.replace(/\?$/, '') + '.'; err.hidden = false; return; }
        campos[q.id + '_' + sc.id] = val;
      }
      if (q.tipo === 'cep') {
        const nomes = {rua: 'a rua', numero: 'o número (ou S/N)', bairro: 'o bairro', cidade: 'a cidade', uf: 'o estado'};
        for (const k of ['rua', 'numero', 'bairro', 'cidade', 'uf']) {
          const val = document.getElementById('s_' + k).value.trim();
          if (!val) { err.textContent = 'Falta preencher ' + nomes[k] + '.'; err.hidden = false; document.getElementById('s_' + k).focus(); return; }
          campos[q.id + '_' + k] = val;
        }
        campos[q.id + '_compl'] = document.getElementById('s_compl').value.trim();
      }
      if (q.id === 'C12') {   // vírgula no lugar do ponto vira R$ 6,00: confirma valores improváveis
        const n = parseFloat(String(main.value).replace(/\./g, '').replace(',', '.'));
        if (!isNaN(n) && (n < 500 || n > 100000) && !confirm('Você digitou R$ ' + n.toLocaleString('pt-BR', {minimumFractionDigits: 2}) + ' por mês. Está certo?')) { main.focus(); return; }
      }
      // subcampos que deixaram de valer são limpos
      for (const sc of (q.sub || []).concat(...Object.values(q.quando || {}))) if (!((q.id + '_' + sc.id) in campos)) campos[q.id + '_' + sc.id] = '';
      const b = document.getElementById('segue'); b.disabled = true; b.textContent = 'Salvando…';
      try {
        const r = await api({acao: 'salvar', campos});
        S = r;
        const erros = Object.values(r.erros || {});
        if (erros.length) { b.disabled = false; b.textContent = 'Continuar'; err.textContent = erros[0]; err.hidden = false; if (main) main.classList.add('ruim'); return; }
        proximo();
      } catch (e) { b.disabled = false; b.textContent = 'Continuar'; err.textContent = e.message; err.hidden = false; }
    }
    document.getElementById('segue').onclick = salvar;
    document.getElementById('volta').onclick = anterior;
    tela.querySelectorAll('input').forEach(i => i.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); salvar(); } }));
  }

  function docsHtml(soPendentes) {
    let h = '';
    for (const d of S.docs) {
      if (d.gerado) continue;
      const n = d.enviados.filter(e => !e.recusado).length;
      if (soPendentes && n) continue;
      h += '<div class="doc"><b>' + esc(d.nome) + '</b>' + (d.dica ? '<p class="dica">' + esc(d.dica) + '</p>' : '<p class="dica"></p>')
        + (n ? '<span class="ok">Recebido (' + n + (n > 1 ? ' arquivos' : ' arquivo') + ')</span>' : '<span class="pend">' + (d.obrig ? 'Falta enviar' : 'Opcional') + '</span>');
      if (d.enviados.some(e => !e.recusado)) { h += '<ul>'; for (const e of d.enviados) if (!e.recusado) h += '<li><span>' + esc(e.nome) + '</span>' + (e.conferido && !PV.corretor ? '<small class="ex">conferido</small>' : e.meu || PV.corretor ? '<button class="link" data-apagar="' + e.id + '">remover</button>' : '') + '</li>'; h += '</ul>'; }
      const rec = d.enviados.filter(e => e.recusado);
      if (rec.length && !n) h += '<p class="erro">Precisamos que você envie de novo: ' + esc(rec[rec.length - 1].motivo || 'o arquivo não ficou legível') + '.</p>';
      h += '<div><label class="enviar">' + (n ? 'Enviar mais um' : 'Enviar foto ou arquivo') + '<input type="file" accept="image/*,application/pdf" data-tipo="' + esc(d.tipo) + '"></label></div></div>';
    }
    return h;
  }
  function ligarDocs(redesenhar) {
    tela.querySelectorAll('input[type=file]').forEach(inp => inp.onchange = async () => {
      const f = inp.files[0]; if (!f) return;
      const rot = inp.parentElement; rot.classList.add('ocupado'); rot.firstChild.textContent = 'Preparando…';
      let pronto;
      try { pronto = await PVFoto.preparar(f, S.limite); } catch (e) { redesenhar(); erroGeral(e.message); return; }
      if (pronto.aviso && !confirm(pronto.aviso + '\n\nToque em OK para enviar assim mesmo, ou em Cancelar para tirar outra foto.')) { redesenhar(); return; }
      rot.firstChild.textContent = 'Enviando…';
      const fd = new FormData(); fd.append('acao', 'upload'); fd.append('tipo', inp.dataset.tipo); fd.append('arquivo', pronto.arquivo, pronto.arquivo.name);
      try { S = await api(null, fd); redesenhar(); } catch (e) { redesenhar(); erroGeral(e.message); }
    });
    tela.querySelectorAll('[data-apagar]').forEach(b => b.onclick = async () => {
      b.disabled = true;
      try { S = await api({acao: 'apagar', doc: Number(b.dataset.apagar)}); redesenhar(); } catch (e) { erroGeral(e.message); }
    });
  }

  function telaDocs() {
    const assinar = S.docs.filter(d => d.gerado);
    let h = '<div class="cartao"><p class="passo">Documentos</p><h1>Agora os seus documentos</h1>'
      + '<p class="ajuda">Tire uma foto ou escolha o arquivo. O que você não tiver agora pode enviar depois, por este mesmo link.</p>' + docsHtml(false);
    if (assinar.length) h += '<h2>Para assinar depois</h2><p class="ajuda">' + assinar.map(d => esc(d.nome)).join('; ') + '. O corretor envia para você assinar pelo celular.</p>';
    h += '<div class="acoes"><button class="btn sec" id="volta" type="button">Voltar</button><button class="btn" id="segue" type="button">Continuar</button></div></div>';
    tela.innerHTML = h;
    ligarDocs(telaDocs);
    document.getElementById('volta').onclick = anterior;
    document.getElementById('segue').onclick = () => S.concluido ? ir('fim') : proximo();
  }

  const AUT = {cl6: false, cl9: '', custas: false, visita: false, correcao: false, declaro: false};
  function telaAut() {
    let h = '<div class="cartao"><p class="passo">Quase lá</p><h1>Antes de concluir, confirme estes pontos</h1>'
      + '<h2>Sinal de negócio (arras)</h2><div class="clausula">Se uma das partes desistir do negócio, o valor dado como sinal não pode ser cobrado da imobiliária, nem indenizações ou compensações. A imobiliária aproxima as partes e tem direito aos honorários pelo serviço (art. 725 do Código Civil).</div>'
      + '<label class="marca"><input type="checkbox" id="cl6"' + (AUT.cl6 ? ' checked' : '') + '><span>Li e estou ciente.</span></label>'
      + '<h2 id="t9">Uso de imagem</h2><div class="clausula">Você autoriza a Imobiliária Camargo a publicar nas redes sociais dela as fotos tiradas durante o atendimento (a entrega das chaves, por exemplo), sem custo?</div>'
      + '<div class="opcoes duas" role="radiogroup" aria-labelledby="t9"><button type="button" class="op' + (AUT.cl9 === 'sim' ? ' on' : '') + '" data-v="sim" role="radio" aria-checked="' + (AUT.cl9 === 'sim') + '">Autorizo</button><button type="button" class="op' + (AUT.cl9 === 'nao' ? ' on' : '') + '" data-v="nao" role="radio" aria-checked="' + (AUT.cl9 === 'nao') + '">Não autorizo</button></div>';
    if (S.custas) h += '<h2>Custas de documentação</h2><div class="clausula">' + (S.custas.quem === 'construtor'
        ? 'As custas de documentação do imóvel, de <b>' + esc(S.custas.valor) + '</b>, serão pagas pelo construtor.'
        : 'Você precisa ter <b>' + esc(S.custas.valor) + '</b> para as custas de documentação do imóvel até o dia do financiamento.')
      + ' Esse valor pode mudar para mais ou para menos conforme o ITBI, o FRJ e o valor financiado pelo banco.</div>'
      + '<label class="marca"><input type="checkbox" id="custas"' + (AUT.custas ? ' checked' : '') + '><span>Estou ciente.</span></label>';
    if (S.correcao) h += '<h2>Correção</h2><div class="clausula">' + S.correcao.textos.map(esc).join('<br><br>') + '</div>'
      + '<label class="marca"><input type="checkbox" id="correcao"' + (AUT.correcao ? ' checked' : '') + '><span>O corretor me explicou e eu compreendi.</span></label>';
    if (S.visitas && S.visitas.length) h += '<h2>Ficha de atendimento</h2><div class="clausula">A Imobiliária Camargo' + (S.corretor ? ', por ' + esc(S.corretor) + ',' : '') + ' apresentou a você ' + (S.visitas.length > 1 ? 'estes imóveis' : 'este imóvel') + ':<br>' + S.visitas.map(v => '<b>' + esc(v.desc) + '</b><br>' + esc(v.tipo) + (v.data ? ', em ' + esc(v.data) : '')).join('<br>') + '</div>'
      + '<label class="marca"><input type="checkbox" id="visita"' + (AUT.visita ? ' checked' : '') + '><span>Confirmo.</span></label>';
    h += '<p class="erro" id="err" role="alert" hidden></p><div class="acoes"><button class="btn sec" id="volta" type="button">Voltar</button><button class="btn" id="segue" type="button">Continuar</button></div></div>';
    tela.innerHTML = h;
    tela.querySelectorAll('.opcoes .op').forEach(b => b.onclick = () => { AUT.cl9 = b.dataset.v; tela.querySelectorAll('.opcoes .op').forEach(o => { o.classList.toggle('on', o === b); o.setAttribute('aria-checked', String(o === b)); }); });
    document.getElementById('volta').onclick = anterior;
    document.getElementById('segue').onclick = () => {
      AUT.cl6 = document.getElementById('cl6').checked; const cu = document.getElementById('custas'); AUT.custas = cu ? cu.checked : false; const vi = document.getElementById('visita'); AUT.visita = vi ? vi.checked : false; const co = document.getElementById('correcao'); AUT.correcao = co ? co.checked : false;
      const err = document.getElementById('err');
      const msg = !AUT.cl6 ? 'Marque que você leu a cláusula do sinal.' : !AUT.cl9 ? 'Responda se autoriza o uso da sua imagem.' : (cu && !AUT.custas) ? 'Marque que está ciente das custas de documentação.' : (co && !AUT.correcao) ? 'Marque que o corretor explicou a correção. Se ficou dúvida, peça para ele explicar de novo.' : (vi && !AUT.visita) ? 'Confirme o atendimento. Se a lista estiver errada, fale com o corretor.' : '';
      if (msg) { err.textContent = msg; err.hidden = false; return; }
      proximo();
    };
  }

  function telaResumo() {
    const pend = visiveis().filter(q => !respondida(q));
    if (pend.length) return ir(pend[0].id);
    if (!AUT.cl6 || !AUT.cl9) return ir('aut');
    let h = '<div class="cartao"><p class="passo">Revisão</p><h1>Confira as suas respostas</h1><p class="ajuda">Se algo estiver errado, toque em alterar.</p><ul class="resumo">';
    for (const q of visiveis()) {
      const v = S.resp[q.id]; let txt = rotulo(q, v);
      if (q.tipo === 'cep') txt = [[S.resp[q.id + '_rua'], S.resp[q.id + '_numero']].filter(Boolean).join(' '), S.resp[q.id + '_compl'], S.resp[q.id + '_bairro'], S.resp[q.id + '_cidade'] + '/' + S.resp[q.id + '_uf'], 'CEP ' + txt].filter(Boolean).join(', ');
      const extras = subcampos(q, v).map(sc => { const sv = S.resp[q.id + '_' + sc.id]; return (sv === undefined || sv === '') ? '' : rotulo(sc, sv); }).filter(Boolean);
      if (extras.length) txt += ' — ' + extras.join(' · ');
      h += '<li><small>' + esc(q.titulo) + '</small><div class="v"><span>' + esc(txt) + '</span><button class="link" data-ir="' + q.id + '">alterar</button></div></li>';
    }
    h += '</ul><label class="marca"><input type="checkbox" id="declaro"><span>Confirmo que preenchi esta ficha com informações verdadeiras e sei que elas serão verificadas pela construtora e pelo banco.</span></label>'
      + '<p class="erro" id="err" role="alert" hidden></p><div class="acoes"><button class="btn sec" id="volta" type="button">Voltar</button><button class="btn" id="segue" type="button">Concluir</button></div></div>';
    tela.innerHTML = h;
    tela.querySelectorAll('[data-ir]').forEach(b => b.onclick = () => { voltarResumo = true; ir(b.dataset.ir); });
    document.getElementById('volta').onclick = anterior;
    document.getElementById('segue').onclick = async function () {
      const err = document.getElementById('err');
      if (!document.getElementById('declaro').checked) { err.textContent = 'Marque a confirmação acima para concluir.'; err.hidden = false; return; }
      this.disabled = true; this.textContent = 'Enviando…';
      try { S = await api({acao: 'concluir', cl6: true, cl9: AUT.cl9, custas: AUT.custas, visita: AUT.visita, correcao: AUT.correcao, declaro: true}); ir('fim'); }
      catch (e) { this.disabled = false; this.textContent = 'Concluir'; err.textContent = e.message; err.hidden = false; }
    };
  }

  function telaFim() {
    const faltam = S.docs.filter(d => !d.gerado && d.obrig && !d.enviados.filter(e => !e.recusado).length);
    let h = '<div class="cartao"><div class="centro"><div class="selo" aria-hidden="true">✓</div><h1>Tudo certo, obrigado!</h1>'
      + '<p>Suas respostas foram enviadas' + (S.corretor ? ' para ' + esc(S.corretor) : '') + '. O próximo passo é assinar os documentos: o link chega no seu e-mail.</p></div>';
    if (faltam.length) h += '<h2>Ainda falta enviar</h2><p class="ajuda">Guarde este link: você pode enviar por aqui quando tiver os documentos em mãos.</p>' + docsHtml(true);
    h += '<div class="acoes"><button class="btn sec" id="ver" type="button">Ver todos os documentos</button>' + (PV.voltar ? '<a class="btn" style="text-align:center;text-decoration:none" href="' + esc(PV.voltar) + '">Voltar ao processo</a>' : '') + '</div></div>';
    tela.innerHTML = h;
    ligarDocs(telaFim);
    document.getElementById('ver').onclick = () => ir('docs');
  }

  /* ---------- início ---------- */
  (async function () {
    try {
      const r = await fetch(PV.api + '&acao=estado'); S = await r.json();
      if (!S.ok) throw new Error(S.erro);
      if (S.resp.X_cl9) { AUT.cl6 = true; AUT.cl9 = S.resp.X_cl9; AUT.custas = !!S.resp.X_custas; AUT.visita = !!S.resp.X_visita; AUT.correcao = !!S.correcao && S.resp.X_corr === S.correcao.titulo; }
      ir(S.concluido ? 'fim' : (S.comecou || PV.corretor) ? primeiroPendente() : 'inicio');
    } catch (e) {
      tela.innerHTML = '<div class="cartao centro"><h1>Não foi possível abrir</h1><p>' + esc(e.message || 'Confira a internet e tente de novo.') + '</p></div>';
    }
  })();
})();
