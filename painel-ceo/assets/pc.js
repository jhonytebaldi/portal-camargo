/* Painel do CEO — o olho do modo apresentação revela/oculta um valor.
   O clique no olho dentro de uma venda não abre/fecha a venda. */
document.addEventListener('click', function (e) {
  var b = e.target.closest('.olho');
  if (!b) return;
  e.preventDefault();
  e.stopPropagation();
  var s = b.closest('.sens');
  var aberto = s.getAttribute('data-oculto') === '1';
  s.setAttribute('data-oculto', aberto ? '0' : '1');
  b.setAttribute('aria-pressed', aberto ? 'true' : 'false');
  b.setAttribute('aria-label', aberto ? 'Ocultar valor' : 'Revelar valor');
});
