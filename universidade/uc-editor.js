/* universidade/uc-editor.js — tela de edição de um processo.
   Tudo grava por acao.php; depois de mudanças que alteram listas a página recarrega na mesma aba. */
(function () {
  'use strict';
  const PID = window.UC_PID, PARTE = window.UC_PARTE || 2097152, MAX = window.UC_MAX;
  const $ = (s, r) => (r || document).querySelector(s);
  const $$ = (s, r) => [...(r || document).querySelectorAll(s)];
  function msg(el, texto, tipo) { if (!el) return; el.className = 'uc-msg ' + (tipo || ''); el.textContent = texto; }
  function recarregar() { location.reload(); }
  async function gravar(form, acao, dados, aoDar) {
    const m = $('.uc-msg', form), b = $('button[type=submit]', form);
    if (b) b.disabled = true; msg(m, 'Salvando…');
    const j = await ucPost(acao, dados);
    if (b) b.disabled = false;
    if (j.ok) { msg(m, 'Salvo.', 'ok'); if (aoDar) aoDar(j); } else msg(m, j.msg || 'Não foi possível salvar.', 'erro');
    return j;
  }

  /* ---- dados do processo + regras da prova (gravam juntos) ---- */
  const fp = $('#formProc'), fv = $('#formProva');
  var sujo = false;
  function dadosProc() {
    return { processo_id: PID, titulo: fp.titulo.value, area_id: fp.area_id.value, resumo: fp.resumo.value, dono_user_id: fp.dono_user_id.value, revisar_em: fp.revisar_em.value,
      exige_pratica: fp.exige_pratica.checked ? 1 : '', pop: fp.pop.value, nota_minima: fv.nota_minima.value, n_questoes: fv.n_questoes.value };
  }
  [fp, fv].forEach(f => {
    f.addEventListener('input', () => { sujo = true; });
    f.addEventListener('submit', e => { e.preventDefault(); gravar(f, 'proc_salvar', dadosProc(), () => { sujo = false; }); });
  });
  window.addEventListener('beforeunload', e => { if (sujo) { e.preventDefault(); e.returnValue = ''; } });

  /* ---- itens: salvar, mover, excluir ---- */
  $$('.uc-f-item').forEach(f => f.addEventListener('submit', e => {
    e.preventDefault();
    const caixa = f.closest('[data-item]');
    const d = { processo_id: PID, titulo: f.titulo.value, corpo: f.corpo ? f.corpo.value : '' };
    if (caixa) { d.item_id = caixa.dataset.item; if (f.obrigatorio) d.obrigatorio = f.obrigatorio.checked ? 1 : ''; else d.obrigatorio = ''; }
    else d.tipo = f.dataset.tipo;
    gravar(f, 'item_salvar', d, () => { if (!caixa) recarregar(); else { const t = $('.cab b', caixa); if (t && !/^[📄🔗]/u.test(t.textContent)) t.textContent = f.titulo.value; } });
  }));
  $$('[data-mover]').forEach(b => b.addEventListener('click', async () => {
    const j = await ucPost('item_mover', { item_id: b.closest('[data-item]').dataset.item, dir: b.dataset.mover });
    if (j.ok) recarregar();
  }));
  function confirmarDuasVezes(b, texto, fazer) {
    b.addEventListener('click', async () => {
      if (b.dataset.c !== '1') { b.dataset.c = '1'; b.dataset.orig = b.textContent; b.textContent = texto; setTimeout(() => { b.dataset.c = ''; b.textContent = b.dataset.orig; }, 5000); return; }
      b.disabled = true; await fazer();
    });
  }
  $$('[data-excluir-item]').forEach(b => confirmarDuasVezes(b, 'Confirmar exclusão', async () => {
    const j = await ucPost('item_excluir', { item_id: b.closest('[data-item]').dataset.item });
    if (j.ok) recarregar(); else { b.disabled = false; alert(j.msg || 'Não foi possível excluir.'); }
  }));

  /* ---- processamento automático e rascunhos ---- */
  $$('[data-proc]').forEach(b => b.addEventListener('click', async () => {
    b.disabled = true;
    const j = await ucPost(b.dataset.proc, { item_id: b.closest('[data-item]').dataset.item });
    if (j.ok) recarregar(); else { b.disabled = false; alert(j.msg || 'Não foi possível.'); }
  }));
  const psu = $('#popSugUsar'), psd = $('#popSugDescartar');
  if (psu) psu.addEventListener('click', () => {
    fp.pop.value = $('#popSugTexto').value; sujo = true; fp.pop.scrollIntoView({ block: 'center', behavior: 'smooth' }); fp.pop.focus();
    msg($('#popSugMsg'), 'Copiado para o campo do POP. Ajuste e clique em “Salvar dados e POP”; depois descarte a sugestão.', 'ok');
  });
  if (psd) confirmarDuasVezes(psd, 'Confirmar descarte', async () => { const j = await ucPost('pop_sugerido_descartar', { processo_id: PID }); if (j.ok) { if (!sujo) recarregar(); else $('#popSugerido').remove(); } });
  $$('[data-aprovar-questao]').forEach(b => b.addEventListener('click', async () => {
    b.disabled = true; const j = await ucPost('questao_aprovar', { processo_id: PID, questao_id: b.dataset.aprovarQuestao });
    if (j.ok) recarregar(); else b.disabled = false;
  }));

  /* ---- legenda ---- */
  $$('.uc-f-legenda').forEach(f => f.addEventListener('submit', e => {
    e.preventDefault();
    const arq = f.arquivo.files[0];
    if (!arq) return msg($('.uc-msg', f), 'Escolha o arquivo .vtt ou .srt.', 'erro');
    const fd = new FormData(); fd.set('item_id', f.closest('[data-item]').dataset.item); fd.set('arquivo', arq);
    gravar(f, 'legenda_salvar', fd, j => { msg($('.uc-msg', f), j.falas + ' falas importadas.', 'ok'); setTimeout(recarregar, 900); });
  }));

  /* ---- envio em partes (vídeo e documento) ---- */
  function duracaoDe(arq) {
    return new Promise(res => {
      if (!arq.type.startsWith('video/')) return res(0);
      const v = document.createElement('video'); v.preload = 'metadata'; const url = URL.createObjectURL(arq);
      const fim = d => { URL.revokeObjectURL(url); res(isFinite(d) && d > 0 ? d : 0); };
      v.onloadedmetadata = () => fim(v.duration); v.onerror = () => fim(0); setTimeout(() => fim(0), 8000); v.src = url;
    });
  }
  function idEnvio() { const a = new Uint8Array(16); crypto.getRandomValues(a); return [...a].map(x => x.toString(16).padStart(2, '0')).join(''); }
  const espera = ms => new Promise(r => setTimeout(r, ms));

  async function enviar(arq, extra, aoAndar) {
    const dur = await duracaoDe(arq);
    const base = Object.assign({ processo_id: PID, envio: idEnvio(), nome: arq.name, tamanho: arq.size, duracao: dur }, extra);
    let offset = 0, falhas = 0;
    while (true) {
      const fd = new FormData();
      for (const k in base) if (base[k] !== undefined && base[k] !== '') fd.set(k, base[k]);
      fd.set('offset', offset);
      fd.set('parte', arq.slice(offset, Math.min(arq.size, offset + PARTE)), 'parte');
      const j = await ucPost(null, fd, '/universidade/envio.php');
      if (j.ok) {
        falhas = 0; offset = j.recebido; aoAndar(offset / arq.size, false);
        if (j.pronto) return j;
        if (offset >= arq.size && !j.pronto && !j.reposicionar) return { ok: false, msg: 'O servidor não confirmou o fim do envio.' };
      } else {
        if (++falhas > 6 || /não aceito|MP4|válido|maior que|espaço|acesso|inválido/i.test(j.msg || '')) return j;
        aoAndar(offset / arq.size, true); await espera(1500 * falhas);      // conexão caiu: espera e retoma do ponto em que o servidor parou
      }
    }
  }
  let enviando = 0;
  window.addEventListener('beforeunload', e => { if (enviando) { e.preventDefault(); e.returnValue = ''; } });
  $$('.uc-envio').forEach(cx => {
    const btn = $('.e-btn', cx), arqEl = $('.e-arq', cx), prog = $('.e-prog', cx), m = $('.e-msg', cx), tit = $('.e-titulo', cx);
    btn.addEventListener('click', async () => {
      const arq = arqEl.files[0];
      if (!arq) return msg(m, 'Escolha o arquivo.', 'erro');
      if (arq.size > MAX) return msg(m, 'Arquivo grande demais.', 'erro');
      btn.disabled = true; arqEl.disabled = true; prog.hidden = false; prog.value = 0; enviando++;
      const mb = x => (x / 1048576).toFixed(0);
      const j = await enviar(arq, { tipo: cx.dataset.tipo, titulo: tit ? tit.value : '', item_id: cx.dataset.itemId || '' },
        (f, tentando) => { prog.value = Math.round(f * 100); msg(m, tentando ? 'Conexão instável, tentando de novo…' : 'Enviando… ' + mb(f * arq.size) + ' de ' + mb(arq.size) + ' MB (' + Math.round(f * 100) + '%)'); });
      enviando--;
      if (j.ok) { msg(m, 'Enviado.', 'ok'); setTimeout(recarregar, 700); }
      else { msg(m, j.msg || 'O envio falhou.', 'erro'); btn.disabled = false; arqEl.disabled = false; }
    });
  });

  /* ---- prova ---- */
  $$('.uc-f-questao').forEach(f => {
    f.addEventListener('submit', e => {
      e.preventDefault();
      const ops = [0, 1, 2, 3, 4].map(i => f['opcao' + i].value);
      const certa = f.correta.value;
      if (certa === '' || !ops[+certa].trim()) return msg($('.uc-msg', f), 'Marque como correta uma opção que tenha texto.', 'erro');
      const fd = new FormData();
      fd.set('processo_id', PID); fd.set('questao_id', f.dataset.qid); fd.set('enunciado', f.enunciado.value); fd.set('correta', certa); fd.set('explicacao', f.explicacao.value);
      ops.forEach((o, i) => fd.set('opcoes[' + i + ']', o));
      gravar(f, 'questao_salvar', fd, () => { if (f.dataset.qid === '0') recarregar(); });
    });
    const x = $('[data-excluir-questao]', f);
    if (x) confirmarDuasVezes(x, 'Confirmar exclusão', async () => { const j = await ucPost('questao_excluir', { processo_id: PID, questao_id: f.dataset.qid }); if (j.ok) recarregar(); });
  });
  const fi = $('#formImportar');
  if (fi) fi.addEventListener('submit', e => { e.preventDefault(); gravar(fi, 'questoes_importar', { processo_id: PID, texto: fi.texto.value },
    j => { msg($('.uc-msg', fi), j.importadas + ' importada(s)' + (j.ignoradas ? ', ' + j.ignoradas + ' bloco(s) fora do formato' : '') + '.', 'ok'); setTimeout(recarregar, 1200); }); });

  /* ---- publicação ---- */
  const bs = $('#btnStatus');
  if (bs) bs.addEventListener('click', async () => {
    bs.disabled = true;
    if (sujo) await ucPost('proc_salvar', dadosProc());
    const j = await ucPost('proc_status', { processo_id: PID, status: bs.dataset.status });
    if (j.ok) { sujo = false; recarregar(); } else { bs.disabled = false; msg($('#statusMsg'), j.msg || 'Não foi possível mudar.', 'erro'); }
  });
  const fver = $('#formVersao');
  if (fver) fver.addEventListener('submit', e => { e.preventDefault(); gravar(fver, 'proc_nova_versao', { processo_id: PID, nota: fver.nota.value }, () => setTimeout(recarregar, 600)); });
  const bx = $('#btnExcluirProc');
  if (bx) confirmarDuasVezes(bx, 'Confirmar: excluir tudo', async () => {
    const j = await ucPost('proc_excluir', { processo_id: PID });
    if (j.ok) { sujo = false; location.href = '/universidade/'; } else { bx.disabled = false; msg($('#excluirMsg'), j.msg || 'Não foi possível excluir.', 'erro'); }
  });
  $$('[data-resolver]').forEach(b => b.addEventListener('click', async () => { b.disabled = true; const j = await ucPost('aviso_resolver', { aviso_id: b.dataset.resolver }); if (j.ok) b.closest('.uc-aviso-item').remove(); else b.disabled = false; }));
})();
