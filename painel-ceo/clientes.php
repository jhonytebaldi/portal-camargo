<?php
/* painel-ceo/clientes.php — "quem comprou, onde e o quê": os números da
   apresentação trimestral, para qualquer período. Lê só o que a capa de venda
   já guarda (bairro, construtora, planta/pronto, valor, compradores com
   nascimento). O que a capa ainda não guarda aparece como pendência no fim. */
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
    foreach ($v['compradores'] as $c) {
        if (strlen($c['doc']) === 14) $pj++;
        if (($i = PcDados::idade($c['nascimento'], $v['data'])) !== null) $idades[] = $i;
    }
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

<?php if ($capt && !(count($capt) === 1 && $capt[0]['nome'] === '(não informado)')): ?>
<section class="card">
  <h2>Captadores dos imóveis vendidos</h2>
  <?php $mx = $capt[0]['vgv']; foreach ($capt as $c) echo pc_hbar(h($c['nome']), $c['vgv'], $mx, $c['n'] . ' · ' . pc_rs($c['vgv'])); ?>
</section>
<?php endif; ?>

<section class="card falta">
  <h2>O que a apresentação trimestral usa e a capa ainda não guarda</h2>
  <ul>
    <li><b>Onde o cliente morava</b> (bairro e cidade de origem, se pagava aluguel): hoje só está no contrato em PDF e na ficha de atendimento.</li>
    <li><b>Renda familiar, FGTS, entrada e primeiro imóvel</b>: estão na pré-análise do Processo de Venda, mas não chegam à capa.</li>
    <li><b>Estado civil e origem do lead</b> (Meta, indicação, plantão, portal): o Robust tem a origem; falta ligar o atendimento à venda.</li>
    <li><b>Tipo do imóvel</b> (apartamento, geminado, casa, terreno): a capa só diz planta ou pronto.</li>
  </ul>
  <p class="mut">Quando esses campos existirem, esta tela ganha o "de onde vieram → onde compraram" e o perfil completo.</p>
</section>
<?php pc_footer();
