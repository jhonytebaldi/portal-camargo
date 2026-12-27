<?php
/* =====================================================================
   design-system/casco.php — casco das telas no design system da Camargo.

     cg_abrir('Performance', 'Campanhas e atendimento', $u, 'texto de apoio');
     ... indicadores (cg_kpi) ...
     cg_conteudo();        // fecha a abertura em marinho
     ... <section class="cg-secao"> ...
     cg_fechar();
   ===================================================================== */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/auth.php';

/** Abre a página: barra do portal e abertura em marinho com a logo. $destaque sai em dourado no título. */
function cg_abrir(string $titulo, string $area, array $u, string $apoio = '', string $destaque = ''): void
{
    $css = '/design-system/camargo.css?v=' . (@filemtime(__DIR__ . '/camargo.css') ?: 1);
    ?><!DOCTYPE html>
<html lang="pt-BR"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= h($titulo) ?> · Portal Camargo</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@500;700&family=Ubuntu:wght@400;500;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= h($css) ?>">
</head><body class="cg">
<nav class="cg-barra" aria-label="Portal"><a href="/">← Portal Camargo</a><?php if (is_admin($u)): ?><a href="/admin/">Admin</a><?php endif; ?><span><?= h($u['nome']) ?></span><a href="/logout.php">Sair</a></nav>
<header class="cg-secao cg-abertura"><div class="cg-largura">
  <div class="cg-marca"><img src="/design-system/logo-branca.svg" alt="Imobiliária Camargo" width="191" height="52"><span><?= h($area) ?></span></div>
  <h1><?= h($titulo) ?><?= $destaque !== '' ? ' <b>' . h($destaque) . '</b>' : '' ?></h1>
  <?php if ($apoio !== ''): ?><p class="cg-apoio"><?= h($apoio) ?></p><?php endif;
}

function cg_kpi(string $rotulo, string $valor, string $nota = ''): void
{
    echo '<div class="cg-kpi"><small>' . h($rotulo) . '</small><div class="cg-num">' . h($valor) . '</div>' . ($nota !== '' ? '<small>' . h($nota) . '</small>' : '') . '</div>';
}

function cg_conteudo(): void { echo '</div></header><main>'; }

function cg_fechar(): void { echo '</main></body></html>'; }
