<?php
/* painel-ceo/vendas.php — todas as vendas do período, com filtro por corretor,
   construtora e busca livre; cada venda abre com o detalhe. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
$u = pc_guard();
$p = Periodo::doPedido($_GET);
$todas = PcDados::vendas($p);
$fc = trim((string)($_GET['corretor'] ?? ''));
$fk = trim((string)($_GET['construtora'] ?? ''));
$fq = PcDados::chave((string)($_GET['q'] ?? ''));
$vendas = array_values(array_filter($todas, function ($v) use ($fc, $fk, $fq) {
    if ($fc !== '' && !in_array($fc, $v['corretores'], true)) return false;
    if ($fk !== '' && $v['construtora'] !== $fk) return false;
    if ($fq !== '' && !str_contains(PcDados::chave($v['cliente'] . ' ' . $v['construtora'] . ' ' . $v['unidade'] . ' ' . $v['bairro'] . ' ' . implode(' ', $v['corretores']) . ' ' . $v['cod']), $fq)) return false;
    return true;
}));
$t = PcDados::totais($vendas);
$corretores = array_column(PcDados::agrupar($todas, fn($v) => $v['corretores']), 'nome');
sort($corretores);
$construtoras = array_column(PcDados::agrupar($todas, fn($v) => $v['construtora']), 'nome');
sort($construtoras);

pc_header('Vendas e VGV', 'vendas.php', $p, $u);
?>
<section class="kpis k4">
  <?= pc_kpi('VGV', pc_rs($t['vgv']), '', 'destaque') ?>
  <?= pc_kpi('Vendas', (string)$t['n'], 'Ticket médio ' . pc_rs($t['ticket'])) ?>
  <?= pc_kpi('Bônus', pc_sens(pc_rs($t['bonus'])), $t['n_bonus'] . ' com bônus') ?>
  <?= pc_kpi('Comissão das vendas', pc_sens(pc_rs($t['comissao']))) ?>
</section>

<form class="card filtros" method="get">
  <?php foreach ($p->query() as $k => $v): ?><input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>"><?php endforeach; ?>
  <label>Corretor<select name="corretor"><option value="">Todos</option><?php foreach ($corretores as $c): if ($c === '(não informado)') continue; ?><option<?= $c === $fc ? ' selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?></select></label>
  <?php if (!pc_apresentando()): ?>
  <label>Construtora<select name="construtora"><option value="">Todas</option><?php foreach ($construtoras as $c): if ($c === '(não informado)') continue; ?><option<?= $c === $fk ? ' selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?></select></label>
  <?php endif; ?>
  <label>Buscar<input type="search" name="q" value="<?= h((string)($_GET['q'] ?? '')) ?>" placeholder="cliente, unidade, bairro, código"></label>
  <button class="btn" type="submit">Filtrar</button>
  <?php if ($fc !== '' || $fk !== '' || $fq !== ''): ?><a href="<?= h(pc_url('vendas.php', $p)) ?>">limpar</a><?php endif; ?>
</form>

<section class="card">
  <div class="ch"><h2><?= $t['n'] ?> venda<?= $t['n'] === 1 ? '' : 's' ?></h2><span class="mut">VGV = valor para cálculo da capa (contrato − bônus − documentação − descontos)</span></div>
  <?= pc_lista_vendas($vendas) ?>
</section>
<?php pc_footer();
