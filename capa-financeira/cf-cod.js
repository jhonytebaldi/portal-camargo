/* =====================================================================
   capa-financeira/cf-cod.js — trava de COD já usado (modal grave).
     const r = await CFCod.conferir({cod, ctx: {tipo: 'venda'|'processo'|'capa', id, clientes: [...]}})
       → {ok: true} (livre) | {ok: true, token} (admin liberou) | {ok: false} (travou: corrigir o código)
     const r = await CFCod.modal(bloqueio)   // bloqueio = o que o servidor devolveu em "cod_em_uso"
       → {ok: true, token} | {ok: false}
   Só administrador do portal vê o botão de liberar (motivo obrigatório); o token vai junto ao gravar.
   ===================================================================== */
(() => {
  if (window.CFCod) return;
  const eu = document.currentScript;
  const csrfIni = eu && eu.dataset.csrf;
  const css = `
.cfc-fundo{position:fixed;inset:0;background:rgba(60,10,0,.55);display:flex;align-items:center;justify-content:center;z-index:1200;padding:12px}
.cfc-caixa{background:#fff;border-radius:14px;width:min(720px,96vw);max-height:92vh;overflow:auto;box-shadow:0 18px 60px rgba(0,0,0,.35);border-top:8px solid #b4321f;padding:18px 22px 16px;font-size:14.5px;color:#222}
.cfc-caixa h2{margin:0 0 6px;font-size:21px;color:#9b2a17}.cfc-caixa .cfc-sub{margin:0 0 12px;font-size:14px;color:#444}
.cfc-lista{list-style:none;margin:0 0 12px;padding:0}.cfc-lista li{border:1px solid #f0d2cb;background:#fff7f5;border-radius:8px;padding:8px 10px;margin:6px 0}
.cfc-lista b{color:#7a2010}.cfc-lista small{display:block;color:#555;margin-top:2px}.cfc-lista a{color:#2f6b4f}
.cfc-caixa button{font:inherit;font-size:14px;font-weight:600;padding:8px 16px;border-radius:8px;border:1px solid #2f6b4f;background:#fff;color:#2f6b4f;cursor:pointer}
.cfc-caixa button.pri{background:#2f6b4f;color:#fff}.cfc-caixa button.perigo{background:#b4321f;border-color:#b4321f;color:#fff}
.cfc-adm{border:1px dashed #b4321f;border-radius:8px;padding:10px 12px;margin-top:10px;background:#fffaf8}
.cfc-adm textarea{width:100%;box-sizing:border-box;font:inherit;font-size:13.5px;padding:7px;border:2px solid #d9d6cc;border-radius:6px;margin-top:4px}
.cfc-rod{display:flex;gap:8px;justify-content:flex-end;flex-wrap:wrap;margin-top:12px}.cfc-msg{color:#b4321f;font-size:13px;min-height:16px;margin-top:6px}
.cfc-espera{font-size:13px;color:#555;margin:0 0 10px}
`;
  const st = document.createElement('style'); st.textContent = css; document.head.appendChild(st);
  const esc = s => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  const csrf = () => csrfIni || (document.querySelector('meta[name=csrf]') || {}).content || (window.CV && CV.csrf) || (window.PVC && PVC.csrf) || '';
  async function post(body) {
    try {
      const r = await fetch('/capa-financeira/cod.php', {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF': csrf()}, body: JSON.stringify({...body, csrf: csrf()})});
      let j = null; try { j = await r.json(); } catch (e) {}
      return j || {ok: false, erro: 'O servidor não respondeu direito (erro ' + r.status + ') — tente de novo.'};
    } catch (e) { return {ok: false, erro: 'Sem conexão com o portal — confira a internet e tente de novo.'}; }
  }

  /** janela pequena de "conferindo…" enquanto o Omie é lido */
  function espera() {
    const f = document.createElement('div'); f.className = 'cfc-fundo'; f.style.background = 'rgba(20,30,25,.35)';
    f.innerHTML = '<div class="cfc-caixa" style="border-top-color:#2f6b4f;width:min(460px,92vw)"><h2 style="color:#2f6b4f">Conferindo o COD…</h2><p class="cfc-espera" data-p>no portal e no Omie</p></div>';
    document.body.appendChild(f);
    return {texto: t => { f.querySelector('[data-p]').textContent = t; }, fechar: () => f.remove()};
  }

  function modal(b) {
    return new Promise(res => {
      const f = document.createElement('div'); f.className = 'cfc-fundo';
      const titulos = b.usos.map(u => u.titulo + (u.detalhe ? ' — ' + u.detalhe : ''));
      f.innerHTML = '<div class="cfc-caixa" role="alertdialog" aria-modal="true"><h2>⛔ COD ' + esc(b.cod) + ' já está em uso</h2>'
        + '<p class="cfc-sub">Este código de imóvel já foi usado em outra venda. <b>Um COD é de uma venda só</b>: usar de novo mistura os títulos e os recibos das duas no Omie. Confira o código na planilha / no Robust.</p>'
        + '<ul class="cfc-lista">' + b.usos.map(u => '<li><b>' + esc(u.titulo) + '</b>' + (u.link ? ' · <a href="' + esc(u.link) + '" target="_blank" rel="noopener">abrir</a>' : '') + (u.detalhe ? '<small>' + esc(u.detalhe) + '</small>' : '') + '</li>').join('') + '</ul>'
        + (b.omie_completo === false ? '<p class="cfc-espera">⚠ A leitura dos títulos do Omie ainda não terminou' + (b.omie_progresso ? ' (' + esc(b.omie_progresso) + ')' : '') + ' — pode haver mais usos.</p>' : '')
        + (b.admin ? '<div class="cfc-adm"><b>Você é administrador:</b> pode liberar seguir com este COD mesmo assim. Fica registrado quem liberou, quando e o motivo.'
            + '<label style="display:block;margin-top:8px;font-size:13.5px"><input type="checkbox" data-ent> Conferi os usos acima e é para usar este COD assim mesmo</label>'
            + '<label style="display:block;margin-top:6px;font-size:13px">Motivo (obrigatório)<textarea data-mot rows="2" maxlength="300" placeholder="ex.: distrato da venda anterior, unidade revendida"></textarea></label><div class="cfc-msg" data-msg></div></div>'
          : '<p class="cfc-sub" style="margin-top:8px"><b>Só um administrador do portal pode liberar.</b> Corrija o código — ou peça a um administrador para abrir esta mesma tela e liberar.</p>')
        + '<div class="cfc-rod"><button type="button" class="pri" data-x>Voltar e corrigir o código</button>' + (b.admin ? '<button type="button" class="perigo" data-lib>Liberar mesmo assim</button>' : '') + '</div></div>';
      document.body.appendChild(f);
      const $ = s => f.querySelector(s);
      const fim = v => { f.remove(); res(v); };
      $('[data-x]').onclick = () => fim({ok: false});
      setTimeout(() => $('[data-x]').focus(), 50);
      if (b.admin) $('[data-lib]').onclick = async () => {
        const msg = $('[data-msg]'), mot = $('[data-mot]').value.trim();
        if (!$('[data-ent]').checked) { msg.textContent = 'Marque que você conferiu os usos.'; return; }
        if (mot.length < 5) { msg.textContent = 'Escreva o motivo (ex.: distrato da venda anterior).'; $('[data-mot]').focus(); return; }
        $('[data-lib]').disabled = true; msg.textContent = 'liberando…';
        const chaves = []; b.usos.forEach(u => (u.chaves || []).forEach(k => chaves.push(k)));
        const j = await post({acao: 'liberar', cod: b.cod, chaves, motivo: mot, entendi: 1, titulos});
        $('[data-lib]').disabled = false;
        if (!j.ok) { msg.textContent = j.erro || 'Não foi possível liberar.'; return; }
        fim({ok: true, token: j.token, lib: j.lib});
      };
    });
  }

  async function conferir(o) {
    const cod = String(o.cod || '').replace(/\D+/g, '');
    if (!cod) return {ok: true};
    let w = null, j = null;
    for (let i = 0; i < 40; i++) {
      j = await post({acao: 'conferir', cod, ctx: o.ctx || {}, token: o.token || null});
      if (!j.ok) { if (w) w.fechar(); const t = 'Não consegui conferir o COD ' + cod + ': ' + (j.erro || 'erro') + ' Nada foi gravado com este COD — tente de novo.'; if (window.CFModal) await CFModal.aviso({tipo: 'erro', titulo: 'Conferência do COD', texto: t}); else alert(t); return {ok: false, erro: true}; }
      if (!j.continuar) break;
      if (!w) w = espera();
      w.texto('Lendo os títulos do Omie pela primeira vez (acontece uma vez por semana)… ' + (j.progresso || ''));
    }
    if (w) w.fechar();
    if (!j.bloqueio) return {ok: true};
    return modal(j.bloqueio);
  }
  window.CFCod = {conferir, modal};
})();
