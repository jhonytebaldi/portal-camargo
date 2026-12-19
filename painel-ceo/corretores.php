<?php
/* painel-ceo/corretores.php — ranking dos corretores no período (VGV, vendas,
   bônus, % do plano de ação nos últimos 30 dias). Cada nome abre o painel
   individual. Venda dividida: o VGV é repartido igualmente entre os corretores. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
$u = pc_guard();
$p = Periodo::doPedido($_GET);
$ant = $p->anterior();
$vendas = PcDados::vendas($p);
$rank = PcDados::agrupar($vendas, fn($v) => $v['corretores']);
$antes = [];
foreach (PcDados::agrupar(PcDados::vendas($ant), fn($v) => $v['corretores']) as $r) $antes[$r['nome']] = $r['vgv'];
$plano = PcDados::planoPorCorretor(date('Y-m-d', strtotime('-30 days')), date('Y-m-d'));
$equipes = PcDados::equipes();
$t = PcDados::totais($vendas);
$metas = PcPlanilha::configurada() ? PcPlanilha::metas() : [];
$mm = $p->meses();

pc_header('Corretores', 'corretores.php', $p, $u, 'Clique num corretor para abrir o painel dele');
?>
<section class="kpis k4">
  <?= pc_kpi('Corretores que venderam', (string)count(array_filter($rank, fn($r) => $r['nome'] !== '(não informado)')), '', 'destaque') ?>
  <?= pc_kpi('VGV', pc_rs($t['vgv'])) ?>
  <?= pc_kpi('VGV por corretor', pc_rs($rank ? $t['vgv'] / max(1, count($rank)) : 0)) ?>
  <?= pc_kpi('Top 3 fizeram', pc_pct($t['vgv'] > 0 ? array_sum(array_column(array_slice($rank, 0, 3), 'vgv')) / $t['vgv'] : null), 'do VGV') ?>
</section>
<section class="card">
  <?php if (!$rank): ?><p class="vazio">Sem vendas no período.</p><?php else: $mx = $rank[0]['vgv']; ?>
  <div class="rolar"><table class="tab">
    <thead><tr><th scope="col">#</th><th scope="col">Corretor</th><th scope="col">Equipe</th><th scope="col" style="width:30%">VGV</th><th scope="col" class="n">Vendas</th><th scope="col" class="n">Bônus</th><th scope="col" class="n">vs <?= h($ant->curto()) ?></th><?php if ($metas): ?><th scope="col" class="n">% da meta</th><?php endif; ?><th scope="col" class="n">Plano 30d</th></tr></thead>
    <tbody>
    <?php foreach ($rank as $i => $r): $pl = $plano[PcDados::chave($r['nome'])]['pct'] ?? null; $a = $antes[$r['nome']] ?? 0; ?>
      <tr>
        <td><?= $i + 1 ?></td>
        <th scope="row"><?php if ($r['nome'] === '(não informado)'): ?><?= h($r['nome']) ?><?php else: ?><a href="<?= h(pc_url('corretor.php', $p, ['n' => $r['nome']])) ?>"><?= h($r['nome']) ?></a><?php endif; ?></th>
        <td><?= h(PcDados::equipeDe($r['nome'], $equipes)) ?></td>
        <td><span class="ht inline"><span style="width:<?= $mx > 0 ? round($r['vgv'] / $mx * 100, 1) : 0 ?>%"></span></span> <?= pc_rs($r['vgv']) ?></td>
        <td class="n"><?= $r['n'] ?></td>
        <td class="n"><?= $r['bonus'] > 0 ? pc_sens(pc_rs($r['bonus'])) : '—' ?></td>
        <td class="n"><?= $a > 0 ? pc_var($r['vgv'], $a, '') : '—' ?></td>
        <?php if ($metas): $mt = $metas[PcDados::chave($r['nome'])]['mes'] ?? null; ?><td class="n" title="<?= $mt ? 'meta do período ' . h(pc_rs($mt * $mm)) : 'sem meta na planilha' ?>"><?= $mt ? pc_pct($r['vgv'] / ($mt * $mm)) : '—' ?></td><?php endif; ?>
        <td class="n"><?= pc_pct($pl) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<p class="nota">Plano 30d = tarefas do Plano de Ação marcadas como feitas nos últimos 30 dias. <?= $metas ? '% da meta = VGV do período ÷ (meta mensal da aba RANKINGS × ' . h(number_format($mm, 1, ',', '.')) . ' meses).' : 'Metas por corretor aparecem quando a planilha VENDAS CAMARGO estiver ligada.' ?></p>
<?php pc_footer();
