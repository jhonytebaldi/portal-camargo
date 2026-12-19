<?php
/* painel-ceo/clientes.php — "quem comprou, onde e o quê": os números da
   apresentação trimestral, para qualquer período. Perfil (idade, profissão,
   estado civil, bairro de origem, canal) vem da planilha VENDAS CAMARGO;
   compradores, CPF/CNPJ e nascimento vêm da capa de venda. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
$u = pc_guard();
$p = Periodo::doPedido($_GET);
$ant = $p->anterior();
$vendas = PcDados::vendas($p);
$t = PcDados::totais($vendas);

// perfil
$idades = []; $ncomp = []; $pj = 0;
foreach ($vendas as $v) {
    $ncomp[] = count($v['compradores']);
    $achou = false;
    foreach ($v['compradores'] as $c) {
        if (strlen($c['doc']) === 14) $pj++;
        if (($i = PcDados::idade($c['nascimento'], $v['data'])) !== null) { $idades[] = $i; $achou = true; }
    }
    if (!$achou && !empty($v['perfil']['idade']) && $v['perfil']['idade'] > 16 && $v['perfil']['idade'] < 100) $idades[] = $v['perfil']['idade'];
}
$temPlanilha = (bool)array_filter($vendas, fn($v) => isset($v['perfil']));
$pf = fn(string $k) => fn($v) => $v['perfil'][$k] ?? '';
$origem = array_slice(PcDados::agrupar($vendas, $pf('bairro_origem')), 0, 8);
$fluxo = [];
foreach ($vendas as $v) {
    $o = $v['perfil']['bairro_origem'] ?? ''; if ($o === '' || !$v['bairro']) continue;
    $k = $o . '→' . $v['bairro'];
    $fluxo[$k] ??= ['de' => $o, 'para' => $v['bairro'], 'n' => 0]; $fluxo[$k]['n']++;
}
usort($fluxo, fn($a, $b) => $b['n'] <=> $a['n']); $fluxo = array_slice($fluxo, 0, 10);
$mesmo = $fluxo ? array_sum(array_map(fn($f) => $f['de'] === $f['para'] ? $f['n'] : 0, $fluxo)) : 0;
$profissoes = array_slice(PcDados::agrupar($vendas, $pf('profissao')), 0, 8);
$civil = PcDados::agrupar($vendas, $pf('estado_civil'));
$canais = array_slice(PcDados::agrupar($vendas, $pf('canal')), 0, 8);
$tipos = PcDados::agrupar($vendas, fn($v) => $v['tipo'] ?? '');
/** barras por número de vendas; "(não informado)" vai para o fim */
function pc_barras_n(array $g, string $vazio = 'Sem dado no período.'): string
{
    $g = array_values(array_filter($g, fn($x) => $x['nome'] !== '(não informado)'));
    if (!$g) return '<p class="vazio">' . h($vazio) . '</p>';
    usort($g, fn($a, $b) => $b['n'] <=> $a['n']);
    $mx = $g[0]['n']; $o = '';
    foreach ($g as $x) $o .= pc_hbar(h($x['nome']), $x['n'], $mx, $x['n'] . ' venda' . ($x['n'] === 1 ? '' : 's'));
    return $o;
}
$media = fn(array $a) => $a ? array_sum($a) / count($a) : null;
$sozinho = $ncomp ? count(array_filter($ncomp, fn($n) => $n === 1)) / count($ncomp) : null;
// faixas de preço (VGV)
$faixas = ['até 200 mil' => [0, 200e3], '200–300 mil' => [200e3, 300e3], '300–400 mil' => [300e3, 400e3], '400–600 mil' => [400e3, 600e3], 'acima de 600 mil' => [600e3, INF]];
$fx = array_fill_keys(array_keys($faixas), 0);
foreach ($vendas as $v) foreach ($faixas as $k => [$a, $b]) if ($v['vgv'] >= $a && $v['vgv'] < $b) { $fx[$k]++; break; }
$planta = PcDados::agrupar($vendas, fn($v) => $v['status_imovel'] ? ucfirst(strtolower($v['status_imovel'])) : '');
$bairros = array_slice(PcDados::agrupar($vendas, fn($v) => $v['bairro']), 0, 8);
$cons = array_slice(PcDados::agrupar($vendas, fn($v) => $v['construtora']), 0, 8);
$capt = array_slice(PcDados::agrupar($vendas, fn($v) => $v['captadores']), 0, 6);

pc_header('Clientes e mercado', 'clientes.php', $p, $u, 'Quem comprou, onde e o quê · comparando com ' . $ant->rotulo);
?>
<section class="card">
  <h2>Perfil médio de quem comprou</h2>
  <div class="kpis k5 planos">
    <?= pc_kpi('Vendas', (string)$t['n'], pc_var((float)$t['n'], (float)count(PcDados::vendas($ant)), $ant->curto())) ?>
    <?= pc_kpi('Idade média', $media($idades) !== null ? number_format($media($idades), 0) . ' anos' : '—', count($idades) . ' comprador' . (count($idades) === 1 ? '' : 'es') . ' com nascimento') ?>
    <?= pc_kpi('Compraram sozinhos', pc_pct($sozinho), 'o resto com cônjuge ou sócio') ?>
    <?= pc_kpi('Ticket médio', pc_rs($t['ticket'])) ?>
    <?= pc_kpi('Pessoa jurídica', (string)$pj, 'compradores com CNPJ') ?>
  </div>
</section>

<section class="linha tres">
  <div class="card">
    <h2>Bairros que mais venderam</h2>
    <?php if (!$bairros) echo '<p class="vazio">Sem vendas.</p>'; else { $mx = $bairros[0]['vgv']; foreach ($bairros as $b) echo pc_hbar(h($b['nome']), $b['vgv'], $mx, $b['n'] . ' · ' . pc_rs($b['vgv'])); } ?>
  </div>
  <div class="card">
    <h2>Construtoras que mais venderam</h2>
    <?php if (pc_apresentando()): ?>
      <p class="oculto-bloco">Oculto no modo apresentação.</p>
    <?php elseif (!$cons): ?><p class="vazio">Sem vendas.</p>
    <?php else: $mx = $cons[0]['vgv']; foreach ($cons as $c) echo pc_hbar(h($c['nome']), $c['vgv'], $mx, $c['n'] . ' · ' . pc_rs($c['vgv'])); endif; ?>
  </div>
  <div class="card">
    <h2>Faixa de preço</h2>
    <?php $mx = max(1, ...array_values($fx)); foreach ($fx as $k => $n) echo pc_hbar(h($k), $n, $mx, $n . ' venda' . ($n === 1 ? '' : 's')); ?>
    <h2 class="mt">Planta × pronto</h2>
    <?php if (!$planta) echo '<p class="vazio">—</p>'; else { $mx = max(array_column($planta, 'n')); foreach ($planta as $x) echo pc_hbar(h($x['nome']), $x['n'], $mx, (string)$x['n']); } ?>
  </div>
</section>

<?php if ($temPlanilha): ?>
<section class="linha">
  <div class="card cresce">
    <h2>De onde vieram → onde compraram</h2>
    <?php if (!$fluxo): ?><p class="vazio">A planilha não tem o bairro de origem nas vendas do período.</p><?php else: ?>
    <table class="tab"><thead><tr><th scope="col">Morava em</th><th scope="col">Comprou em</th><th scope="col" class="n">Vendas</th></tr></thead><tbody>
    <?php foreach ($fluxo as $f): ?><tr><td><?= h($f['de']) ?></td><td><?= h($f['para']) ?></td><td class="n"><?= $f['n'] ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <p class="nota"><?= $mesmo ?> das vendas acima ficaram no mesmo bairro.</p>
    <?php endif; ?>
  </div>
  <div class="col-lateral">
    <div class="card"><h2>Bairros de onde vieram</h2><?= pc_barras_n($origem) ?></div>
  </div>
</section>
<section class="linha tres">
  <div class="card"><h2>Profissão</h2><?= pc_barras_n($profissoes) ?></div>
  <div class="card"><h2>Estado civil</h2><?= pc_barras_n($civil) ?><h2 class="mt">Tipo do imóvel</h2><?= pc_barras_n($tipos) ?></div>
  <div class="card"><h2>Canal de origem</h2><?= pc_barras_n($canais) ?></div>
</section>
<?php endif; ?>

<?php if ($capt && !(count($capt) === 1 && $capt[0]['nome'] === '(não informado)')): ?>
<section class="card">
  <h2>Captadores dos imóveis vendidos</h2>
  <?php $mx = $capt[0]['vgv']; foreach ($capt as $c) echo pc_hbar(h($c['nome']), $c['vgv'], $mx, $c['n'] . ' · ' . pc_rs($c['vgv'])); ?>
</section>
<?php endif; ?>

<?php if (!$temPlanilha): ?>
<section class="card falta">
  <h2>Falta ligar a planilha VENDAS CAMARGO</h2>
  <p class="mut">Com ela, esta tela mostra de onde os clientes vieram e onde compraram, profissão, estado civil, tipo do imóvel e canal de origem.<?php if (is_admin($u)): ?> <a href="<?= h(pc_url('configurar.php', $p)) ?>">Configurar planilha</a>.<?php endif; ?></p>
</section>
<?php endif; ?>
<p class="nota">Ainda fora do painel: renda familiar, FGTS e primeiro imóvel (estão na pré-análise do Processo de Venda).</p>
<?php pc_footer();
