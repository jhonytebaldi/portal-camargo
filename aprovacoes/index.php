<?php
/* aprovacoes/index.php — Aprovação de Pagamentos: tudo o que está em aprovação no Omie, com os
   detalhes de cada título, para aprovar ou reprovar. Pensada primeiro para o celular.
   Visual: linguagem da Área do Construtor (marinho #2A4797, dourado #F2B705, Barlow Condensed + Ubuntu). */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
$u = ap_guard();
$v = fn(string $f) => '/aprovacoes/assets/' . $f . '?v=' . (@filemtime(__DIR__ . '/assets/' . $f) ?: 1);
$cfg = ['empresas' => ao_empresas(), 'decide' => ap_pode_decidir($u), 'csrf' => csrf_token()];
?><!DOCTYPE html>
<html lang="pt-BR"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<title>Aprovação de Pagamentos — Camargo</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@500;700&family=Ubuntu:wght@400;500;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= h($v('ap.css')) ?>">
<script src="<?= h($v('ap.js')) ?>" defer></script>
</head><body>
<div class="topo"><a href="/">← Portal Camargo</a><span><?= h($u['nome']) ?></span></div>
<header class="hero"><div class="wrap">
  <h1>Aprovação de pagamentos</h1>
  <div class="tot"><b id="total">—</b><span id="resumo">lendo o Omie</span></div>
</div></header>
<nav class="abas wrap" aria-label="Telas">
  <button type="button" data-aba="pendentes" aria-current="page">Em aprovação</button>
  <button type="button" data-aba="pagar">Falta pagar</button>
  <button type="button" data-aba="historico">Decisões</button>
  <?php if (is_admin($u)): ?><button type="button" data-aba="quem">Quem decide</button><?php endif; ?>
</nav>
<main class="wrap">
  <section id="t-pendentes">
    <div class="ferr">
      <input type="search" id="busca" placeholder="Buscar fornecedor, categoria, observação" aria-label="Buscar">
      <select id="emp" aria-label="Empresa"><option value="">Todas as empresas</option><?php foreach ($cfg['empresas'] as $id => $n): ?><option value="<?= h((string)$id) ?>"><?= h($n) ?></option><?php endforeach; ?></select>
      <button type="button" class="btn claro" id="atualizar">Atualizar</button>
    </div>
    <div id="prog" class="prog" hidden><span id="progt" role="status"></span><progress id="progb" max="1" value="0" aria-labelledby="progt"></progress></div>
    <div id="avisos" role="alert"></div>
    <?php if (!$cfg['decide']): ?><p class="info">Seu usuário só visualiza. Quem libera a decisão é um administrador.</p><?php endif; ?>
    <label class="todos" id="ltodos" hidden><input type="checkbox" id="todos"> Selecionar todos os que aparecem</label>
    <div id="lista"></div>
  </section>
  <section id="t-pagar" hidden>
    <div class="linha"><p id="ptot" role="status"></p><button type="button" class="btn claro" id="patual">Atualizar</button></div>
    <div id="pprog" class="prog" hidden><span id="pprogt"></span><progress id="pprogb" max="1" value="0" aria-labelledby="pprogt"></progress></div>
    <div id="pavisos" role="alert"></div>
    <div id="plista"></div>
  </section>
  <section id="t-historico" hidden><div id="hist"></div></section>
  <?php if (is_admin($u)): ?>
  <section id="t-quem" hidden>
    <p>Administradores sempre podem decidir. Marque quem mais pode aprovar e reprovar; os outros só visualizam. Para alguém aparecer aqui, libere a ferramenta em <a href="/admin/usuarios.php">Admin → Usuários</a>.</p>
    <?php $us = ap_usuarios(); if (!$us): ?><p class="info">Nenhum usuário além dos administradores tem acesso a esta ferramenta.</p><?php endif; ?>
    <?php foreach ($us as $x): ?><label class="quem"><input type="checkbox" data-user="<?= (int)$x['id'] ?>"<?= $x['decide'] ? ' checked' : '' ?>> <span><?= h($x['nome']) ?></span> <small role="status"></small></label><?php endforeach; ?>
  </section>
  <?php endif; ?>
</main>
<div id="barra" class="barra" hidden><div class="wrap"><span id="bsel"></span><button type="button" class="btn ruim" data-lote="reprovar">Reprovar</button><button type="button" class="btn ok" data-lote="aprovar">Aprovar</button></div></div>
<dialog id="dlg" aria-labelledby="dt"><form method="dialog">
  <h2 id="dt"></h2><div id="dc"></div>
  <label id="dml">Motivo da reprovação<textarea id="dm" rows="3" maxlength="500"></textarea></label>
  <p id="de" class="erro" role="alert" hidden></p>
  <div class="acoes"><button type="button" class="btn claro" id="dn">Voltar</button><button type="button" class="btn" id="ds"></button></div>
</form></dialog>
<dialog id="lote" class="lote" aria-labelledby="lt">
  <div class="lcab">
    <h2 id="lt"></h2>
    <p class="lnum"><b id="ln">0</b> <span id="lde"></span></p>
    <div class="lbar" role="progressbar" aria-labelledby="lt" aria-valuemin="0" aria-valuenow="0"><div id="lb"></div></div>
    <p class="lsub"><span id="lp">0%</span><span id="ltempo"></span></p>
  </div>
  <div class="lcor">
    <p id="lav" class="lav"><b>Não feche esta tela até terminar.</b> Não troque de aplicativo nem bloqueie o celular. Se fechar, os títulos que faltam não serão enviados.</p>
    <p id="lat" class="lat" role="status"></p>
    <dl class="lk"><div><dt id="lk1"></dt><dd id="lv1"></dd></div><div><dt>Faltam</dt><dd id="lv2"></dd></div></dl>
    <div class="acoes"><button type="button" class="btn claro" id="lparar">Parar após este título</button><button type="button" class="btn" id="lfechar" hidden>Fechar</button></div>
  </div>
</dialog>
<script type="application/json" id="cfg"><?= json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>
</body></html>
