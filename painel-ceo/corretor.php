<?php
/* painel-ceo/corretor.php?n=<nome> — painel individual do corretor:
   VGV e vendas no período e no ano, VGV por mês, plano de ação, construtoras
   e as vendas dele (abrem ao clicar). */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
$u = pc_guard();
$p = Periodo::doPedido($_GET);
$nome = trim((string)($_GET['n'] ?? ''));
$minhas = fn(array $vs) => array_values(array_filter($vs, fn($v) => in_array($nome, $v['corretores'], true)));
$vendas = $minhas(PcDados::vendas($p));
$t = PcDados::totais($vendas);
$ano = (int)substr($p->ate, 0, 4);
$doAno = $minhas(PcDados::vendas(Periodo::ano($ano)));
$tAno = PcDados::totais($doAno);
$porMes = array_fill(1, 12, 0.0);
foreach ($doAno as $v) $porMes[(int)substr($v['data'], 5, 2)] += $v['vgv'] / max(1, count($v['corretores']));
$rankAno = PcDados::agrupar(PcDados::vendas(Periodo::ano($ano)), fn($v) => $v['corretores']);
$pos = array_search($nome, array_column($rankAno, 'nome'), true);
$plano = PcDados::planoPorCorretor(date('Y-m-d', strtotime('-30 days')), date('Y-m-d'))[PcDados::chave($nome)] ?? null;
$equipe = PcDados::equipeDe($nome, PcDados::equipes());
$meta = PcPlanilha::configurada() ? (PcPlanilha::metas()[PcDados::chave($nome)] ?? null) : null;

pc_header($nome !== '' ? $nome : 'Corretor', 'corretores.php', $p, $u, trim(($equipe ? 'Equipe ' . $equipe : '') . ' · VGV de venda dividida conta só a parte dele', ' ·'));
if ($nome === ''): ?><div class="card aviso">Escolha um corretor em <a href="<?= h(pc_url('corretores.php', $p)) ?>">Corretores</a>.</div><?php pc_footer(); exit; endif; ?>
<section class="kpis k5">
  <?= pc_kpi('VGV no período', pc_rs(array_sum(array_map(fn($v) => $v['vgv'] / max(1, count($v['corretores'])), $vendas))), $t['n'] . ' venda' . ($t['n'] === 1 ? '' : 's'), 'destaque') ?>
  <?= pc_kpi("VGV em $ano", pc_rs(array_sum($porMes)), trim(($pos !== false ? ($pos + 1) . 'º no ranking do ano' : '') . ($meta ? ' · ' . pc_pct(array_sum($porMes) / max(1, $meta['anual'])) . ' da meta de ' . pc_rs($meta['anual']) : ''), ' ·')) ?>
  <?= pc_kpi("Vendas em $ano", (string)$tAno['n'], 'ticket médio ' . pc_rs($tAno['ticket'])) ?>
  <?= pc_kpi('Bônus no período', pc_sens(pc_rs($t['bonus']))) ?>
  <?= pc_kpi('Plano de ação', pc_pct($plano['pct'] ?? null), $plano ? $plano['feitos'] . ' de ' . $plano['total'] . ' tarefas (30 dias)' : 'sem plano nos últimos 30 dias') ?>
</section>
<section class="linha">
  <div class="card cresce">
    <h2>VGV por mês · <?= $ano ?></h2>
    <?php $it = []; foreach ($porMes as $m => $vv) $it[] = [Periodo::MES3[$m], $vv, $p->tipo === 'mes' && (int)substr($p->de, 5, 2) === $m]; echo pc_barras($it, "VGV de $nome por mês em $ano"); ?>
  </div>
  <div class="col-lateral">
    <div class="card">
      <h2>Com quais construtoras</h2>
      <?php $cs = array_slice(PcDados::agrupar($doAno, fn($v) => $v['construtora']), 0, 6);
      if (pc_apresentando()) echo '<p class="oculto-bloco">Oculto no modo apresentação.</p>';
      elseif (!$cs) echo '<p class="vazio">Sem vendas no ano.</p>'; else { $mx = $cs[0]['vgv']; foreach ($cs as $c) echo pc_hbar(h($c['nome']), $c['vgv'], $mx, (string)$c['n']); } ?>
    </div>
  </div>
</section>
<section class="card">
  <div class="ch"><h2>Vendas no período</h2><span class="mut"><?= h($p->rotulo) ?></span></div>
  <?= pc_lista_vendas($vendas) ?>
</section>
<p class="nota">Ainda não estão aqui: funil pessoal do Robust, presença no CRM (GHL), ligações (3C+), comissão recebida e saldo devedor (Omie). Entram na próxima etapa.</p>
<?php pc_footer();
