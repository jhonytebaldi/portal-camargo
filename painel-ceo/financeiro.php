<?php
/* painel-ceo/financeiro.php — financeiro das empresas pelo Omie
   (ObterResumoFinancas do dia: saldo de bancos, a pagar e a receber,
   atrasados e categorias). Só leitura; cache de 10 min por empresa. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
$u = pc_guard();
$p = Periodo::doPedido($_GET);
$fin = PcDados::financeiro();
$ft = PcDados::finTotais($fin);

/** lista de títulos atrasados de todas as empresas, maiores primeiro */
function pc_atrasos(array $fin, string $chave): array
{
    $out = [];
    foreach ($fin as $f) foreach (($f['dados'][$chave] ?? []) as $x) {
        $out[] = ['empresa' => $f['nome'], 'nome' => PcDados::nomeBonito((string)($x['cNomeCliente'] ?? '')), 'valor' => (float)($x['vDoc'] ?? 0),
                  'venc' => (string)($x['dVencimento'] ?? ''), 'dias' => (int)($x['nDiasAtraso'] ?? 0), 'cat' => (string)($x['cDescCateg'] ?? '')];
    }
    usort($out, fn($a, $b) => $b['valor'] <=> $a['valor']);
    return $out;
}
function pc_categorias(array $fin, string $chave): array
{
    $g = [];
    foreach ($fin as $f) foreach (($f['dados'][$chave] ?? []) as $x) {
        $k = (string)($x['cDescCateg'] ?? '(sem categoria)');
        $g[$k] = ($g[$k] ?? 0) + (float)($x['vTotal'] ?? 0);
    }
    arsort($g);
    return $g;
}

pc_header('Financeiro', 'financeiro.php', $p, $u, 'Situação de hoje no Omie, somando as empresas. O seletor de período não muda estes números.');
if (!$fin): ?>
  <div class="card aviso">As chaves do Omie não estão configuradas no portal (OMIE_CONTAS no config.php). Quando estiverem, esta tela mostra saldo, contas a pagar e a receber das empresas.</div>
<?php pc_footer(); exit; endif; ?>

<section class="kpis k4">
  <?= pc_kpi('Caixa hoje', pc_sens(pc_rs($ft['saldo'])), 'soma das contas bancárias', 'destaque') ?>
  <?= pc_kpi('A receber hoje', pc_sens(pc_rs($ft['receber'])), 'em atraso ' . pc_sens(pc_rs($ft['receber_atraso']))) ?>
  <?= pc_kpi('A pagar hoje', pc_sens(pc_rs($ft['pagar'])), 'em atraso ' . pc_sens(pc_rs($ft['pagar_atraso']))) ?>
  <?= pc_kpi('Saldo depois de hoje', pc_sens(pc_rs($ft['saldo'] + $ft['receber'] - $ft['pagar'])), 'caixa + receber − pagar') ?>
</section>

<section class="linha tres">
  <?php foreach ($fin as $id => $f): $d = $f['dados']; ?>
  <div class="card">
    <div class="ch"><h2><?= h(PcDados::nomeBonito($f['nome'])) ?></h2><?php if ($f['em']): ?><span class="mut">Omie <?= h(date('H:i', (int)$f['em'])) ?></span><?php endif; ?></div>
    <?php if (!$f['ok']): ?>
      <p class="vazio">O Omie não respondeu: <?= h((string)$f['erro']) ?></p>
    <?php else: ?>
      <?php if ($f['erro']): ?><p class="alerta">Mostrando a última leitura que deu certo. Erro agora: <?= h($f['erro']) ?></p><?php endif; ?>
      <dl class="mini">
        <div><dt>Caixa</dt><dd><?= pc_sens(pc_rs((float)($d['contaCorrente']['vTotal'] ?? 0))) ?></dd></div>
        <div><dt>A receber hoje</dt><dd><?= pc_sens(pc_rs((float)($d['contaReceber']['vTotal'] ?? 0))) ?></dd></div>
        <div><dt>A pagar hoje</dt><dd><?= pc_sens(pc_rs((float)($d['contaPagar']['vTotal'] ?? 0))) ?></dd></div>
        <div><dt>Receber atrasado</dt><dd class="ruim"><?= pc_sens(pc_rs((float)($d['contaReceber']['vAtraso'] ?? 0))) ?></dd></div>
      </dl>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
</section>

<section class="linha">
  <div class="card cresce">
    <h2>Recebimentos em atraso</h2>
    <?php $ra = array_slice(pc_atrasos($fin, 'contaReceberAtraso'), 0, 15); if (!$ra): ?><p class="vazio">Nada em atraso.</p><?php else: ?>
    <div class="rolar"><table class="tab">
      <thead><tr><th scope="col">Devedor</th><th scope="col">Empresa</th><th scope="col">Categoria</th><th scope="col" class="n">Dias</th><th scope="col" class="n">Valor</th></tr></thead>
      <tbody><?php foreach ($ra as $x): ?><tr><th scope="row"><?= pc_apresentando() ? '••••' : h($x['nome']) ?></th><td><?= h(PcDados::nomeBonito($x['empresa'])) ?></td><td><?= h($x['cat']) ?></td><td class="n<?= $x['dias'] > 30 ? ' ruim' : '' ?>"><?= $x['dias'] ?></td><td class="n"><?= pc_sens(pc_rs($x['valor'], false)) ?></td></tr><?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
  </div>
  <div class="col-lateral">
    <div class="card">
      <h2>A receber hoje por categoria</h2>
      <?php $cr = array_slice(pc_categorias($fin, 'contaReceberCategoria'), 0, 6, true); if (!$cr) echo '<p class="vazio">Nada para hoje.</p>'; else { $mx = max($cr); foreach ($cr as $k => $v) echo pc_hbar(h($k), $v, $mx, pc_sens(pc_rs($v))); } ?>
    </div>
    <div class="card">
      <h2>A pagar hoje por categoria</h2>
      <?php $cp = array_slice(pc_categorias($fin, 'contaPagarCategoria'), 0, 6, true); if (!$cp) echo '<p class="vazio">Nada para hoje.</p>'; else { $mx = max($cp); foreach ($cp as $k => $v) echo pc_hbar(h($k), $v, $mx, pc_sens(pc_rs($v))); } ?>
    </div>
  </div>
</section>

<section class="card">
  <h2>Pagamentos em atraso</h2>
  <?php $pa = array_slice(pc_atrasos($fin, 'contaPagarAtraso'), 0, 15); if (!$pa): ?><p class="vazio">Nada em atraso.</p><?php else: ?>
  <div class="rolar"><table class="tab">
    <thead><tr><th scope="col">Fornecedor</th><th scope="col">Empresa</th><th scope="col">Categoria</th><th scope="col" class="n">Dias</th><th scope="col" class="n">Valor</th></tr></thead>
    <tbody><?php foreach ($pa as $x): ?><tr><th scope="row"><?= h($x['nome']) ?></th><td><?= h(PcDados::nomeBonito($x['empresa'])) ?></td><td><?= h($x['cat']) ?></td><td class="n"><?= $x['dias'] ?></td><td class="n"><?= pc_sens(pc_rs($x['valor'], false)) ?></td></tr><?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</section>
<p class="nota">Ainda falta a DRE gerencial: para mostrar receita, impostos, repasses e resultado do mês, as categorias do Omie precisam ser agrupadas nas linhas da DRE.</p>
<?php pc_footer();
