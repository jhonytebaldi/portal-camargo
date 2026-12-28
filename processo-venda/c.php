<?php
/* =====================================================================
   processo-venda/c.php?t=<token> — roteiro do cliente, no celular dele.
   SEM login: o token do link (QR code) dá acesso só ao próprio comprador.
   Uma pergunta por tela, grava a cada resposta (dá para parar e voltar),
   documentos por foto ou arquivo. Toda regra vem de lib/Roteiro.php pela
   api-cliente.php; aqui é só a tela.
   &por=corretor → modo "preencher pelo cliente" (exige login no portal).
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$t = (string)($_GET['t'] ?? '');
$porCorretor = ($_GET['por'] ?? '') === 'corretor';
if ($porCorretor) require_tool('processo-venda');
$c = pv_comprador_por_token($t);
$proc = $c ? pv_carregar((int)$c['processo_id']) : null;
$erro = '';
if (!$c || !$proc) $erro = 'Este link não vale mais. Peça um novo ao seu corretor.';
elseif (in_array($proc['status'], ['cancelado', 'recusado'], true)) $erro = 'Este processo foi encerrado. Fale com o seu corretor.';
$v = @filemtime(__DIR__ . '/c.js') ?: 1;
?><!DOCTYPE html>
<html lang="pt-BR"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#2a4797">
<title>Seus dados para a proposta — Imobiliária Camargo</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@500;700&family=Ubuntu:wght@400;500;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/processo-venda/c.css?v=<?= @filemtime(__DIR__ . '/c.css') ?: 1 ?>">
</head><body>
<header class="topo">
  <img src="/processo-venda/logo.jpg?v=<?= @filemtime(__DIR__ . '/logo.jpg') ?: 1 ?>" alt="Imobiliária Camargo" width="132" height="36">
  <div class="barra" aria-hidden="true"><i id="barra"></i></div>
</header>
<?php if ($erro !== ''): ?>
<main class="tela"><div class="cartao centro"><h1>Link indisponível</h1><p><?= h($erro) ?></p></div></main>
<?php else: ?>
<?php if ($porCorretor): ?><div class="faixa">Você está preenchendo por <b><?= h((string)$c['nome']) ?></b>. Fica registrado no processo.</div><?php endif; ?>
<main class="tela" id="tela" aria-live="polite"><div class="cartao centro"><p>Carregando…</p></div></main>
<script>window.PV = <?= json_encode(['api' => '/processo-venda/api-cliente.php?t=' . $t . ($porCorretor ? '&por=corretor' : ''), 'corretor' => $porCorretor, 'voltar' => $porCorretor ? '/processo-venda/processo.php?id=' . (int)$proc['id'] : null]) ?>;</script>
<script src="/processo-venda/pv-foto.js?v=<?= @filemtime(__DIR__ . '/pv-foto.js') ?: 1 ?>"></script>
<script src="/processo-venda/c.js?v=<?= $v ?>"></script>
<?php endif; ?>
</body></html>
