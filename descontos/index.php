<?php
/* =====================================================================
   descontos/index.php — "Descontos de Corretores": desconto semanal de dívida
   de corretor/fornecedor no Omie (baixa de desconto no contas a pagar +
   recebimento no contas a receber) e a fila do "Valor do Pagamento" do Pix.
   Ferramenta própria (slug descontos-omie), separada do Alterador Omie:
   quem lança desconto não precisa de acesso à alteração em massa.
   A lógica é a do Alterador (alterador-omie/lib/AoDesconto.php); as ações
   JSON ficam em alterador-omie/api.php, liberadas para as duas ferramentas.
   Histórico (09/12/2026): todos os descontos dados no Omie, lidos das baixas
   do contas a pagar e separados em dívida × juros de adiantamento — regras em
   alterador-omie/lib/AoHistorico.php.
   Acordos (09/12/2026): termos de desconto por corretor, com sugestão do
   desconto de cada relatório — alterador-omie/lib/AoAcordos.php.
   Visual: linguagem da Área do Construtor (marinho #2A4797, dourado #F2B705,
   Barlow Condensed + Ubuntu).
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/../alterador-omie/_comum.php';
require_login();
ao_instalar_se_preciso();   // admin: registra a ferramenta na 1ª visita
$u = require_tool('descontos-omie');
$empresas = ao_empresas();
$css = '/descontos/dc.css?v=' . (@filemtime(__DIR__ . '/dc.css') ?: 1);
?><!DOCTYPE html>
<html lang="pt-BR"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Descontos de Corretores — Camargo</title>
<meta name="robots" content="noindex,nofollow">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@500;700&family=Ubuntu:wght@400;500;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= h($css) ?>">
</head><body>
<div class="topo">
  <a href="/" class="volta">← Portal Camargo</a>
  <span class="esp"></span>
  <span><?= h($u['nome'] ?? '') ?></span><a href="/logout.php">Sair</a>
</div>
<div id="ao" data-csrf="<?= h(csrf_token()) ?>" data-api="/alterador-omie/api.php" data-pagina="descontos">
<header class="band hero"><div class="wrap">
  <div class="brand"><svg width="22" height="28" viewBox="0 0 22 28" aria-hidden="true"><path d="M11 0C4.9 0 0 4.9 0 11c0 8.2 11 17 11 17s11-8.8 11-17C22 4.9 17.1 0 11 0z" fill="#fff"/><circle cx="11" cy="11" r="4.5" fill="#2a4797"/></svg>IMOBILIÁRIA CAMARGO · FINANCEIRO</div>
  <h1>Descontos de <b>corretores</b></h1>
  <p class="kick">Descontos nos relatórios dos corretores e adiantamentos concedidos.</p>
<?php if ($empresas): ?>
  <div class="emp"><label for="ao-emp">Empresa</label>
    <select id="ao-emp"><?php foreach ($empresas as $id => $nome): ?><option value="<?= h($id) ?>"<?= $id === 'vertical' ? ' selected' : '' ?>><?= h($nome) ?></option><?php endforeach; ?></select></div>
<?php endif; ?>
  <div class="kpis" id="dc-kpis"></div>
</div></header>
<?php if (!$empresas): ?>
  <section class="band"><div class="wrap"><div class="erro">Nenhuma empresa com a API do Omie configurada.</div></div></section>
<?php else: ?>
<div id="ao-desc"></div>
<?php endif; ?>
</div>
<footer class="rodape">Portal interno — Imobiliária Camargo</footer>
<script src="<?= h(ao_asset('ao-desc.js')) ?>"></script>
</body></html>
