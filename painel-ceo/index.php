<?php
/* painel-ceo/index.php — Visão geral (o "cockpit"): indicadores do período,
   VGV mês a mês do ano, trimestres, vendas do período (abrem ao clicar),
   resumo do financeiro e ranking dos corretores. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
$u = pc_guard();
$p = Periodo::doPedido($_GET);
$ant = $p->anterior();

$vendas = PcDados::vendas($p);
$t = PcDados::totais($vendas);
$ta = PcDados::totais(PcDados::vendas($ant));
$ano = (int)substr($p->ate, 0, 4);
$porMes = PcDados::vgvPorMes($ano);
$tAno = PcDados::totais(PcDados::vendas(Periodo::ano($ano)));
$fin = PcDados::financeiro();
$ft = PcDados::finTotais($fin);
$ranking = array_slice(PcDados::agrupar($vendas, fn($v) => $v['corretores']), 0, 6);
$plano = PcDados::planoPorCorretor(date('Y-m-d', strtotime('-30 days')), date('Y-m-d'));

pc_header('Visão geral', 'index.php', $p, $u, 'Comparando com ' . $ant->rotulo);
?>
<section class="kpis k6">
  <?= pc_kpi('VGV', pc_rs($t['vgv']), pc_var($t['vgv'], $ta['vgv'], $ant->curto()), 'destaque') ?>
  <?= pc_kpi('Vendas', (string)$t['n'], 'Ticket médio ' . pc_rs($t['ticket'])) ?>
  <?= pc_kpi('Bônus', pc_sens(pc_rs($t['bonus'])), $t['n_bonus'] . ' venda' . ($t['n_bonus'] === 1 ? '' : 's') . ' com bônus') ?>
  <?= pc_kpi('Comissão das vendas', pc_sens(pc_rs($t['comissao'])), pc_sens(pc_var($t['comissao'], $ta['comissao'], $ant->curto()))) ?>
  <?= pc_kpi('A receber (Omie)', $ft['ok'] ? pc_sens(pc_rs($ft['receber'])) : '—', $ft['ok'] ? 'em atraso ' . pc_sens(pc_rs($ft['receber_atraso'])) : 'Omie não configurado') ?>
  <?= pc_kpi('Caixa hoje (Omie)', $ft['ok'] ? pc_sens(pc_rs($ft['saldo'])) : '—', $ft['ok'] ? $ft['ok'] . ' empresa' . ($ft['ok'] > 1 ? 's' : '') : 'Omie não configurado') ?>
</section>

<section class="linha">
  <div class="card cresce">
    <div class="ch"><h2>VGV mês a mês · <?= $ano ?></h2><a href="<?= h(pc_url('vendas.php', Periodo::ano($ano))) ?>">ver vendas do ano</a></div>
    <?php
    $itens = [];
    $mAtual = $p->tipo === 'mes' ? (int)substr($p->de, 5, 2) : 0;
    foreach ($porMes as $m => $vv) $itens[] = [Periodo::MES3[$m], $vv, $m === $mAtual];
    echo pc_barras($itens, "VGV por mês em $ano");
    ?>
  </div>
  <div class="col-lateral">
    <div class="card">
      <h2><?= $ano ?> até agora</h2>
      <div class="big"><?= pc_rs($tAno['vgv']) ?></div>
      <p class="mut"><?= $tAno['n'] ?> vendas · ticket médio <?= pc_rs($tAno['ticket']) ?></p>
    </div>
    <div class="card tris">
      <?php for ($q = 1; $q <= 4; $q++): $tq = PcDados::totais(PcDados::vendas(Periodo::tri($ano, $q))); ?>
        <a href="<?= h(pc_url('index.php', Periodo::tri($ano, $q))) ?>"><span><?= $q ?>º tri</span><b><?= pc_rs($tq['vgv']) ?></b><small><?= $tq['n'] ?> vendas</small></a>
      <?php endfor; ?>
    </div>
  </div>
</section>

<section class="card">
  <div class="ch"><h2>Vendas do período · clique numa venda para abrir</h2><span class="mut"><?= $t['n'] ?> vendas · <?= pc_rs($t['vgv']) ?></span></div>
  <?= pc_lista_vendas($vendas, 8, $p) ?>
</section>

<section class="linha tres">
  <div class="card">
    <div class="ch"><h2>Financeiro · Omie</h2><a href="<?= h(pc_url('financeiro.php', $p)) ?>">abrir</a></div>
    <?php if (!$ft['ok']): ?>
      <p class="vazio">O Omie não respondeu agora<?= $fin ? '' : ' (chaves não configuradas no portal)' ?>.</p>
    <?php else: ?>
      <dl class="mini">
        <div><dt>Caixa hoje</dt><dd><?= pc_sens(pc_rs($ft['saldo'])) ?></dd></div>
        <div><dt>A pagar hoje</dt><dd><?= pc_sens(pc_rs($ft['pagar'])) ?></dd></div>
        <div><dt>A receber hoje</dt><dd><?= pc_sens(pc_rs($ft['receber'])) ?></dd></div>
        <div><dt>Recebimentos atrasados</dt><dd class="ruim"><?= pc_sens(pc_rs($ft['receber_atraso'])) ?></dd></div>
      </dl>
    <?php endif; ?>
  </div>
  <div class="card">
    <div class="ch"><h2>Construtoras do período</h2><a href="<?= h(pc_url('clientes.php', $p)) ?>">abrir</a></div>
    <?php
    $cons = array_slice(PcDados::agrupar($vendas, fn($v) => $v['construtora']), 0, 5);
    if (pc_apresentando()) echo '<p class="oculto-bloco">Oculto no modo apresentação.</p>';
    elseif (!$cons) echo '<p class="vazio">Sem vendas no período.</p>';
    else { $mx = $cons[0]['vgv']; foreach ($cons as $c) echo pc_hbar(h($c['nome']), $c['vgv'], $mx, $c['n'] . ' · ' . pc_rs($c['vgv'])); }
    ?>
  </div>
  <div class="card">
    <div class="ch"><h2>Corretores do período</h2><a href="<?= h(pc_url('corretores.php', $p)) ?>">abrir</a></div>
    <?php if (!$ranking): ?><p class="vazio">Sem vendas no período.</p><?php else: ?>
    <table class="tab">
      <thead><tr><th scope="col">Corretor</th><th scope="col" class="n">VGV</th><th scope="col" class="n">Plano 30d</th></tr></thead>
      <tbody>
        <?php foreach ($ranking as $r): $pl = $plano[PcDados::chave($r['nome'])]['pct'] ?? null; ?>
          <tr><th scope="row"><a href="<?= h(pc_url('corretor.php', $p, ['n' => $r['nome']])) ?>"><?= h($r['nome']) ?></a></th><td class="n"><?= pc_rs($r['vgv']) ?></td><td class="n"><?= pc_pct($pl) ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</section>
<?php pc_footer();
