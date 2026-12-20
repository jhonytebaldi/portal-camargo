<?php
/* painel-ceo/index.php — Visão geral (o "cockpit"). Desenho aprovado pelo Jhony em 20/12/2026:
   indicadores sem comissão e bônus; VGV mês a mês com barra do ano + linhas dos anos anteriores
   (opção B), meta mensal e projeção do mês corrente; funil do mês (Robust), vendas em andamento e
   caídas; clientes e mercado; resumo de financeiro e corretores. A lista de vendas fica na tela
   Vendas e VGV (cada barra do gráfico leva às vendas daquele mês). */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
require_once __DIR__ . '/lib/Robust.php';
$u = pc_guard();
$p = Periodo::doPedido($_GET);
$ant = $p->anterior();

$vendas = PcDados::vendas($p);
$t = PcDados::totais($vendas);
$ta = PcDados::totais(PcDados::vendas($ant));
$ano = (int)substr($p->ate, 0, 4);
$tAno = PcDados::totais(PcDados::vendas(Periodo::ano($ano)));
$fin = PcDados::financeiro();
$ft = PcDados::finTotais($fin);
$ranking = array_slice(PcDados::agrupar($vendas, fn($v) => $v['corretores']), 0, 6);
$plano = PcDados::planoPorCorretor(date('Y-m-d', strtotime('-30 days')), date('Y-m-d'));
$fora = PcDados::foraDoVgv($p);
$foraAno = PcDados::foraDoVgv(Periodo::ano($ano));
$vgvAnd = array_sum(array_column($fora['andamento'], 'vgv'));

// gráfico: ano das barras + anos anteriores que têm planilha (só capas não representa o ano inteiro)
$temPlanilha = function (int $a): bool {
    foreach (PcDados::vendas(Periodo::ano($a)) as $v) if (str_starts_with((string)$v['origem'], 'planilha')) return true;
    return false;
};
$anos = [$ano => PcDados::vgvPorMes($ano)];
foreach ([$ano - 1, $ano - 2] as $a) if ($temPlanilha($a)) $anos[$a] = PcDados::vgvPorMes($a);
$semAno = array_values(array_filter([$ano - 1, $ano - 2], fn($a) => !isset($anos[$a])));
$metaMes = null;
if ($ano === PcPlanilha::ANO_PRINCIPAL) { $mt = PcPlanilha::metas(); if ($mt) $metaMes = array_sum(array_map(fn($x) => (float)($x['mes'] ?? 0), $mt)) ?: null; }
$proj = [];
if ($ano === (int)date('Y')) {
    $mH = (int)date('n'); $dia = (int)date('j'); $dias = (int)date('t');
    if ($dia < $dias && $anos[$ano][$mH] > 0) $proj[$mH] = $anos[$ano][$mH] / $dia * $dias;
}
$links = [];
for ($m = 1; $m <= 12; $m++) $links[$m] = pc_url('vendas.php', Periodo::mes($ano, $m));
$mesOn = $p->tipo === 'mes' ? (int)substr($p->de, 5, 2) : 0;

// funil do mês: o mês escolhido, ou o mês corrente se o período não for um mês
$ymFunil = $p->tipo === 'mes' ? substr($p->de, 0, 7) : date('Y-m');
$funil = PcRobust::funil($ymFunil);

// clientes e mercado
$fluxo = [];
foreach ($vendas as $v) {
    $o = $v['perfil']['bairro_origem'] ?? ''; if ($o === '' || !$v['bairro']) continue;
    $k = $o . '→' . $v['bairro'];
    $fluxo[$k] ??= ['de' => $o, 'para' => $v['bairro'], 'n' => 0]; $fluxo[$k]['n']++;
}
usort($fluxo, fn($a, $b) => $b['n'] <=> $a['n']); $fluxo = array_slice($fluxo, 0, 5);
$bairros = array_slice(PcDados::agrupar($vendas, fn($v) => $v['bairro']), 0, 5);
$cons = array_slice(PcDados::agrupar($vendas, fn($v) => $v['construtora']), 0, 5);
$idades = [];
foreach ($vendas as $v) {
    $achou = false;
    foreach ($v['compradores'] as $c) if (($i = PcDados::idade($c['nascimento'], $v['data'])) !== null) { $idades[] = $i; $achou = true; }
    if (!$achou && !empty($v['perfil']['idade']) && $v['perfil']['idade'] > 16 && $v['perfil']['idade'] < 100) $idades[] = $v['perfil']['idade'];
}
$topo = function (callable $fn) use ($vendas): ?array {
    $g = array_values(array_filter(PcDados::agrupar($vendas, $fn), fn($x) => $x['nome'] !== '(não informado)'));
    if (!$g) return null;
    usort($g, fn($a, $b) => $b['n'] <=> $a['n']);
    $tot = array_sum(array_column($g, 'n'));
    return ['nome' => $g[0]['nome'], 'pct' => $tot ? $g[0]['n'] / $tot : null];
};
$civil = $topo(fn($v) => $v['perfil']['estado_civil'] ?? '');
$tipo = $topo(fn($v) => $v['tipo'] ?? '');
$canal = $topo(fn($v) => $v['perfil']['canal'] ?? '');
$prof = $topo(fn($v) => $v['perfil']['profissao'] ?? '');
$sem = fn(?array $x) => $x === null;

pc_header('Visão geral', 'index.php', $p, $u, 'Comparando com ' . $ant->rotulo);
?>
<section class="kpis k5">
  <?= pc_kpi('VGV', pc_rs($t['vgv']), pc_var($t['vgv'], $ta['vgv'], $ant->curto()), 'destaque') ?>
  <?= pc_kpi('Vendas', (string)$t['n'], 'Ticket médio ' . pc_rs($t['ticket'])) ?>
  <?= pc_kpi('Em andamento', pc_rs($vgvAnd), count($fora['andamento']) . ' em proposta ou contrato') ?>
  <?= pc_kpi('A receber (Omie)', $ft['ok'] ? pc_sens(pc_rs($ft['receber'])) : '—', $ft['ok'] ? 'em atraso ' . pc_sens(pc_rs($ft['receber_atraso'])) : 'Omie não configurado') ?>
  <?= pc_kpi('Caixa hoje (Omie)', $ft['ok'] ? pc_sens(pc_rs($ft['saldo'])) : '—', $ft['ok'] ? $ft['ok'] . ' empresa' . ($ft['ok'] > 1 ? 's' : '') : 'Omie não configurado') ?>
</section>

<section class="linha">
  <div class="card cresce">
    <div class="ch"><h2>VGV mês a mês · <?= $ano ?></h2><span class="mut">clique num mês para ver as vendas dele</span></div>
    <?= pc_grafico_vgv($anos, $metaMes, $proj, $links, $mesOn) ?>
    <?php if ($semAno): ?><p class="nota"><?= h(implode(' e ', $semAno)) ?> entra<?= count($semAno) > 1 ? 'm' : '' ?> no gráfico quando a planilha de vendas <?= count($semAno) > 1 ? 'desses anos for ligada' : 'desse ano for ligada' ?> (Configurar planilha).</p><?php endif; ?>
    <?php if ($metaMes): ?><p class="nota">Meta mensal = soma das metas por mês dos corretores na aba RANKINGS.</p><?php endif; ?>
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
  <div class="ch"><h2>Funil de <?= h(Periodo::MESES[(int)substr($ymFunil, 5, 2)] . '/' . substr($ymFunil, 2, 2)) ?> · Robust</h2>
    <span class="mut"><?= $funil ? 'atendimentos criados no mês, pela etapa em que estão hoje · lido às ' . date('H:i', (int)$funil['lido_em']) : '' ?></span></div>
  <?php if (!$funil): ?>
    <p class="vazio">O Robust não respondeu agora<?= PcRobust::erro() ? ' (' . h(PcRobust::erro()) . ')' : '' ?>.</p>
  <?php else: ?>
    <div class="funil">
      <?php foreach ($funil['etapas'] as $s => $e): ?>
        <div><span><?= h($e['nome']) ?></span><b><?= number_format($e['chegaram'], 0, ',', '.') ?></b><span><?= $s ? pc_pct($funil['etapas'][0]['chegaram'] ? $e['chegaram'] / $funil['etapas'][0]['chegaram'] : null) . ' dos leads' : 'atendimentos no mês' ?></span></div>
      <?php endforeach; ?>
    </div>
    <p class="nota">Cada número conta quem chegou pelo menos até aquela etapa.</p>
  <?php endif; ?>
</section>

<section class="linha">
  <div class="card">
    <div class="ch"><h2>Vendas em andamento</h2><span class="mut"><?= count($fora['andamento']) ?> · <?= pc_rs($vgvAnd) ?></span></div>
    <?php if (!$fora['andamento']): ?><p class="vazio">Nenhuma venda em proposta ou contrato no período.</p><?php else: ?>
    <table class="tab"><thead><tr><th scope="col">Cliente</th><th scope="col">Status</th><th scope="col" class="n">VGV</th></tr></thead><tbody>
      <?php foreach (array_slice($fora['andamento'], 0, 6) as $v): ?>
        <tr><th scope="row"><?= pc_apresentando() ? 'Cliente ' . h(mb_substr($v['cliente'], 0, 1)) . '.' : h($v['cliente']) ?><br><span class="mut"><?= h(trim($v['construtora'] . ' · ' . PcDados::juntarNomes($v['corretores']), ' ·')) ?></span></th><td><?= h(ucfirst(mb_strtolower($v['status']))) ?></td><td class="n"><?= pc_rs($v['vgv']) ?></td></tr>
      <?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
  </div>
  <div class="card">
    <?php $cA = $foraAno['caidas']; $vgvC = array_sum(array_column($cA, 'vgv')); ?>
    <div class="ch"><h2>Caídas em <?= $ano ?></h2><span class="mut"><?= count($cA) ?> · <?= pc_rs($vgvC) ?> perdidos</span></div>
    <?php if (!$cA): ?><p class="vazio">Nenhuma venda caída em <?= $ano ?>.</p><?php else:
      $taxa = ($tAno['n'] + count($cA)) ? count($cA) / ($tAno['n'] + count($cA)) : null;
      $porCons = array_slice(PcDados::agrupar($cA, fn($v) => $v['construtora']), 0, 4); ?>
      <p class="mut" style="margin:0 0 8px"><?= pc_pct($taxa) ?> das vendas do ano caíram<?= count(array_filter($cA, fn($v) => str_starts_with(PcDados::chave($v['status']), 'distrat'))) ? ' (' . count(array_filter($cA, fn($v) => str_starts_with(PcDados::chave($v['status']), 'distrat'))) . ' distratos)' : '' ?>.</p>
      <?php if (pc_apresentando()) echo '<p class="oculto-bloco">Construtoras ocultas no modo apresentação.</p>';
      else { $mx = $porCons[0]['vgv'] ?: 1; foreach ($porCons as $c) echo pc_hbar(h($c['nome']), $c['vgv'], $mx, $c['n'] . ' · ' . pc_rs($c['vgv'])); } ?>
      <p class="nota">A planilha não tem uma coluna de motivo; o que houver em OBSERVAÇÃO aparece na tela Vendas e VGV.</p>
    <?php endif; ?>
  </div>
</section>

<div class="ch"><h2 class="mt">Clientes e mercado</h2><a href="<?= h(pc_url('clientes.php', $p)) ?>">ver tudo de clientes e mercado</a></div>
<section class="linha tres">
  <div class="card">
    <h2>De onde vieram → onde compraram</h2>
    <?php if (!$fluxo) echo '<p class="vazio">Sem bairro de origem no período.</p>';
    else { $mx = $fluxo[0]['n']; foreach ($fluxo as $f) echo pc_hbar(h($f['de'] . ' → ' . $f['para']), $f['n'], $mx, $f['n'] . ' venda' . ($f['n'] === 1 ? '' : 's')); } ?>
  </div>
  <div class="card">
    <h2>Bairros que mais venderam</h2>
    <?php if (!$bairros) echo '<p class="vazio">Sem vendas no período.</p>'; else { $mx = $bairros[0]['vgv']; foreach ($bairros as $b) echo pc_hbar(h($b['nome']), $b['vgv'], $mx, $b['n'] . ' · ' . pc_rs($b['vgv'])); } ?>
  </div>
  <div class="card">
    <h2>Construtoras que mais venderam</h2>
    <?php
    if (pc_apresentando()) echo '<p class="oculto-bloco">Oculto no modo apresentação.</p>';
    elseif (!$cons) echo '<p class="vazio">Sem vendas no período.</p>';
    else { $mx = $cons[0]['vgv']; foreach ($cons as $c) echo pc_hbar(h($c['nome']), $c['vgv'], $mx, $c['n'] . ' · ' . pc_rs($c['vgv'])); }
    ?>
  </div>
</section>
<section class="card">
  <h2>Perfil médio do cliente</h2>
  <div class="perfil">
    <div><span>Idade média</span><b><?= $idades ? number_format(array_sum($idades) / count($idades), 0) . ' anos' : '—' ?></b></div>
    <div><span>Estado civil</span><b><?= $civil ? pc_pct($civil['pct']) . ' ' . h(mb_strtolower($civil['nome'])) : '—' ?></b></div>
    <div><span>Imóvel</span><b><?= $tipo ? pc_pct($tipo['pct']) . ' ' . h(mb_strtolower($tipo['nome'])) : '—' ?></b></div>
    <div><span>Canal nº 1</span><b><?= $canal ? h($canal['nome']) : '—' ?></b></div>
    <div><span>Profissão mais comum</span><b><?= $prof ? h($prof['nome']) : '—' ?></b></div>
    <div><span>Ticket médio</span><b><?= pc_rs($t['ticket']) ?></b></div>
  </div>
</section>

<section class="linha">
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
