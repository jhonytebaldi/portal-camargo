/* processo-venda/pv-util.js — peças de preenchimento usadas na abertura e no painel do corretor:
   dinheiro que se formata sozinho, endereço pelo CEP e busca de cadastros do Omie enquanto digita. */
(function () {
  'use strict';
  const dig = s => String(s ?? '').replace(/\D+/g, '');
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
  const fmtDoc = d => { d = dig(d); return d.length === 11 ? d.replace(/(\d{3})(\d{3})(\d{3})(\d{2})/, '$1.$2.$3-$4') : d.length === 14 ? d.replace(/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/, '$1.$2.$3/$4-$5') : d; };

  /** Dinheiro: a pessoa digita só números e os centavos entram sozinhos (34700000 → 347.000,00). Pontos e vírgulas digitados são ignorados. */
  function dinheiro(v) {
    let d = dig(v).replace(/^0+/, '').slice(0, 13);
    if (!d) return '';
    d = d.padStart(3, '0');
    return d.slice(0, -2).replace(/\B(?=(\d{3})+(?!\d))/g, '.') + ',' + d.slice(-2);
  }
  function ligarDinheiro(raiz, seletor) {
    // ao entrar no campo o valor fica selecionado: digitar substitui tudo (o cursor nunca fica no meio do número)
    raiz.addEventListener('focusin', e => { if (e.target.matches && e.target.matches(seletor)) { const el = e.target; setTimeout(() => { if (document.activeElement === el) el.select(); }, 0); } });
    raiz.addEventListener('input', e => { if (e.target.matches && e.target.matches(seletor)) { const el = e.target; el.value = dinheiro(el.value); el.setSelectionRange(el.value.length, el.value.length); } });
  }

  /** Endereço pelo CEP (ViaCEP). Devolve {cep,rua,bairro,cidade,uf} ou null se o CEP não existe. */
  async function cep(valor) {
    const d = dig(valor);
    if (d.length !== 8) return null;
    try {
      const r = await fetch('https://viacep.com.br/ws/' + d + '/json/'); const j = await r.json();
      if (j.erro) return null;
      return {cep: d, rua: j.logradouro || '', bairro: j.bairro || '', cidade: j.localidade || '', uf: j.uf || ''};
    } catch (e) { return undefined; }            // undefined = sem internet/serviço fora: a pessoa digita à mão
  }

  /**
   * Busca de cadastros enquanto digita. o: {fonte:'construtora'|'pessoa'|'' (clientes do Omie), csrf, aoEscolher(cadastro completo), url}
   * Mostra nome + CPF/CNPJ para o corretor não confundir homônimos.
   */
  function omie(input, o) {
    const url = o.url || 'omie.php';
    const caixa = document.createElement('div'); caixa.className = 'pv-sug'; caixa.hidden = true; caixa.setAttribute('role', 'listbox');
    input.setAttribute('autocomplete', 'off'); input.setAttribute('aria-autocomplete', 'list');
    input.parentElement.style.position = 'relative'; input.after(caixa);
    let t = null, seq = 0, itens = [], ativo = -1;
    const post = corpo => fetch(url, {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF': o.csrf}, body: JSON.stringify(corpo)}).then(r => r.json());
    const fechar = () => { caixa.hidden = true; ativo = -1; };
    function desenhar() {
      if (!itens.length) return fechar();
      caixa.innerHTML = '<div class="pv-sug-tit">Cadastros encontrados</div>' + itens.map((c, i) => '<button type="button" role="option" class="' + (i === ativo ? 'on' : '') + '" data-i="' + i + '"><b>' + esc(c.nome) + '</b><span>' + esc([fmtDoc(c.doc), c.origem].filter(Boolean).join(' · ')) + '</span></button>').join('');
      caixa.style.top = (input.offsetTop + input.offsetHeight) + 'px'; caixa.hidden = false;
    }
    async function escolher(i) {
      const c = itens[i]; if (!c) return; fechar(); input.value = c.nome;
      let completo = c;
      try { if (c.codigo) { const j = await post({acao: 'detalhe', codigo: c.codigo}); if (j.ok) completo = j.cadastro; } } catch (e) { /* fica só com nome e documento */ }
      o.aoEscolher(completo);
    }
    input.addEventListener('input', () => {
      clearTimeout(t); const termo = input.value.trim(); if (termo.length < 3) return fechar();
      t = setTimeout(async () => { const n = ++seq; try { const j = await post({acao: 'buscar', termo, fonte: o.fonte || ''}); if (n !== seq) return; itens = (j.ok && j.lista) || []; ativo = -1; desenhar(); } catch (e) { fechar(); } }, 280);
    });
    input.addEventListener('keydown', e => {
      if (caixa.hidden) return;
      if (e.key === 'ArrowDown') { e.preventDefault(); ativo = Math.min(itens.length - 1, ativo + 1); desenhar(); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); ativo = Math.max(0, ativo - 1); desenhar(); }
      else if (e.key === 'Enter' && ativo >= 0) { e.preventDefault(); escolher(ativo); }
      else if (e.key === 'Escape') fechar();
    });
    caixa.addEventListener('mousedown', e => { const b = e.target.closest('[data-i]'); if (b) { e.preventDefault(); escolher(Number(b.dataset.i)); } });
    input.addEventListener('blur', () => setTimeout(fechar, 150));
  }
  window.PVU = {dinheiro, ligarDinheiro, cep, omie, fmtDoc};
})();
