<?php
/* painel-ceo/configurar.php — liga o painel à planilha VENDAS CAMARGO pela
   "ponte do Drive" (Apps Script avulso, só leitura, rodando com a conta do
   Jhony: painel-ceo/apps-script/ponte-drive.gs). Só admin.
   Guarda em pc_config: ponte_url, ponte_senha, vendas_id. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
require_once dirname(__DIR__) . '/admin/comum.php';   // csrf_token() / csrf_check()
$u = pc_guard();
if (!is_admin($u)) { http_response_code(403); exit('Apenas administradores.'); }
$p = Periodo::doPedido($_GET);

$msg = null; $erro = null; $teste = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $acao = (string)($_POST['acao'] ?? '');
    if ($acao === 'salvar') {
        $url = trim((string)($_POST['ponte_url'] ?? ''));
        $senha = trim((string)($_POST['ponte_senha'] ?? ''));
        $id = trim((string)($_POST['vendas_id'] ?? ''));
        if (preg_match('~/d/([A-Za-z0-9_-]{20,})~', $id, $m)) $id = $m[1];   // aceita o link inteiro
        $id25 = trim((string)($_POST['vendas_2025_id'] ?? ''));
        if (preg_match('~/d/([A-Za-z0-9_-]{20,})~', $id25, $m)) $id25 = $m[1];
        try {
            if ($senha === '') $senha = PcPlanilha::senha();
            $j = PcPlanilha::baixar($url, $senha, $id ?: PcPlanilha::ID_PADRAO);
            PcPlanilha::salvarCfg('ponte_url', $url);
            PcPlanilha::salvarCfg('ponte_senha', $senha);
            PcPlanilha::salvarCfg('vendas_id', $id ?: PcPlanilha::ID_PADRAO);
            PcPlanilha::salvarCfg('vendas_2025_id', $id25);
            PcPlanilha::dados(true);
            if ($id25 !== '') { PcPlanilha::dados2025(true); if (PcPlanilha::erro()) throw new RuntimeException('a planilha principal foi salva, mas a de 2025 falhou: ' . PcPlanilha::erro()); }
            $msg = 'Ligação salva. A planilha "' . (string)($j['planilha'] ?? '') . '" foi lida agora.';
        } catch (Throwable $e) { $erro = 'Não salvei: ' . $e->getMessage(); }
    } elseif ($acao === 'atualizar') {
        PcPlanilha::dados(true);
        PcPlanilha::dados2025(true);
        $erro = PcPlanilha::erro();
        if (!$erro) $msg = 'Planilha lida de novo agora.';
    }
}

$senha = PcPlanilha::configurada() ? (string)PcPlanilha::cfg('ponte_senha') : PcPlanilha::senha();
$dados = PcPlanilha::configurada() ? PcPlanilha::dados() : null;
if (!$erro && PcPlanilha::erro()) $erro = 'Última leitura falhou (mostrando a anterior): ' . PcPlanilha::erro();
$linhas = $dados['abas'][PcPlanilha::ABA_VENDAS] ?? null;
$mapa = is_array($linhas) ? PcPlanilha::mapa($linhas) : null;
$vendasPl = $dados ? PcPlanilha::vendas2026() : [];
$dados25 = PcPlanilha::configurada() ? PcPlanilha::dados2025() : null;
$vendas25 = $dados25 ? PcPlanilha::vendas2025() : [];
$linhas25 = $dados25 ? count(array_filter(array_slice($dados25['abas'][PcPlanilha::ABA_VENDAS] ?? [], 1), fn($l) => trim(implode('', array_slice($l, 1))) !== '')) : 0;
$metas = $dados ? PcPlanilha::metas() : [];
$todas = PcDados::todasVendas();
$casadas = count(array_filter($todas, fn($v) => ($v['origem'] ?? '') === 'planilha+capa'));
$soCapa = count(array_filter($todas, fn($v) => !str_starts_with((string)($v['origem'] ?? ''), 'planilha')));

pc_header('Configurar planilha', '', $p, $u, 'Liga o painel à planilha VENDAS CAMARGO pela ponte do Drive (só leitura).');
?>
<?php if ($msg): ?><div class="msg ok"><?= h($msg) ?></div><?php endif; ?>
<?php if ($erro): ?><div class="msg erro"><?= h($erro) ?></div><?php endif; ?>

<section class="card">
  <h2>Situação</h2>
  <?php if (!PcPlanilha::configurada()): ?>
    <p>Ainda não ligada. Hoje o painel mostra só as vendas da capa do portal.</p>
  <?php else: ?>
    <ul class="lista-simples">
      <li>Planilha: <b><?= h((string)($dados['planilha'] ?? '—')) ?></b><?php if ($t = PcPlanilha::lidaEm()): ?> · lida em <?= h(date('d/m/Y H:i', $t)) ?><?php endif; ?></li>
      <li><?= count($vendasPl) ?> linhas de venda na aba <?= h(PcPlanilha::ABA_VENDAS) ?> (<?= count(array_filter($vendasPl, fn($v) => $v['caiu'])) ?> fora do VGV: caídas, distratos e propostas ou contratos ainda não assinados)</li>
      <li><?= $casadas ?> casadas com a capa do portal · <?= $soCapa ?> só na capa (entram também) · <?= count(PcDados::duplicadas()) ?> capas repetidas da mesma venda (ignoradas)</li>
      <li><?= count($metas) ?> metas de corretor achadas na aba <?= h(PcPlanilha::ABA_RANKINGS) ?></li>
      <?php if ($dados25): ?><li>Histórico: <b><?= h((string)($dados25['planilha'] ?? '')) ?></b> · <?= $linhas25 ?> linhas viraram <?= count($vendas25) ?> vendas (parcerias entre equipes juntadas; <?= count(array_filter($vendas25, fn($v) => $v['caiu'])) ?> fora do VGV)</li>
      <?php elseif (PcPlanilha::id2025() === ''): ?><li>Histórico 2025: desligado</li><?php endif; ?>
    </ul>
    <form method="post"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><button name="acao" value="atualizar" class="btn">Ler a planilha agora</button></form>
  <?php endif; ?>
</section>

<?php if ($mapa && $mapa['linha'] !== null): ?>
<section class="card">
  <h2>Colunas reconhecidas</h2>
  <p class="nota">O painel acha as colunas pelo nome do cabeçalho (linha <?= (int)$mapa['linha'] + 1 ?>). Mudar a ordem das colunas não quebra nada; renomear pode quebrar.</p>
  <table class="tab"><thead><tr><th>Campo do painel</th><th>Coluna da planilha</th></tr></thead><tbody>
  <?php foreach (PcPlanilha::COLUNAS as $campo => $_): $i = $mapa[$campo]; ?>
    <tr><th scope="row"><?= h(str_replace('_', ' ', $campo)) ?></th><td><?= $i === null ? '<span class="falta">não achada</span>' : h(trim((string)$mapa['cabecalhos'][$i])) . ' <small>(col. ' . h(pc_col($i)) . ')</small>' ?></td></tr>
  <?php endforeach; ?>
  </tbody></table>
</section>
<?php endif; ?>

<?php $soCapaLista = array_values(array_filter($todas, fn($v) => !str_starts_with((string)($v['origem'] ?? ''), 'planilha')));
if (PcPlanilha::configurada() && $soCapaLista): ?>
<section class="card">
  <h2>Vendas que estão só na capa (<?= count($soCapaLista) ?>)</h2>
  <p class="nota">Estas capas não acharam linha na planilha: vendas de antes do início da planilha (2024 e 2025) ou vendas que não foram lançadas nela. Elas entram no VGV.</p>
  <div class="rolar"><table class="tab"><thead><tr><th scope="col">Data</th><th scope="col">Cliente</th><th scope="col">Corretor</th><th scope="col">Construtora</th><th scope="col" class="n">VGV</th><th scope="col">Origem</th></tr></thead><tbody>
  <?php foreach ($soCapaLista as $v): ?>
    <tr><td><?= h($v['data'] ? date('d/m/Y', strtotime($v['data'])) : '—') ?></td><th scope="row"><?= h($v['cliente']) ?></th><td><?= h(implode(', ', $v['corretores'])) ?></td><td><?= h($v['construtora']) ?></td><td class="n"><?= h(pc_rs($v['vgv'], false)) ?></td><td><?= h((string)$v['origem']) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
</section>
<?php endif; ?>

<section class="card">
  <h2>Ligação</h2>
  <form method="post" class="form-cfg">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <label>URL da ponte do Drive (app da Web, termina em /exec)
      <input name="ponte_url" type="url" required value="<?= h((string)PcPlanilha::cfg('ponte_url')) ?>" placeholder="https://script.google.com/macros/s/…/exec"></label>
    <label>Senha da ponte (a mesma escrita no script)
      <input name="ponte_senha" type="text" autocomplete="off" spellcheck="false" value="<?= h($senha) ?>"></label>
    <label>Planilha de vendas (link ou ID)
      <input name="vendas_id" type="text" value="<?= h(PcPlanilha::idVendas()) ?>"></label>
    <label>Planilha de vendas de 2025, layout antigo (link ou ID; vazio desliga)
      <input name="vendas_2025_id" type="text" value="<?= h(PcPlanilha::id2025()) ?>"></label>
    <button name="acao" value="salvar" class="btn">Testar e salvar</button>
  </form>
  <p class="nota">A ponte é um Apps Script na sua conta Google que só tem permissão de leitura (planilhas e Drive). O código e o passo a passo estão em <code>painel-ceo/apps-script/</code> no GitHub. A senha fica só aqui e no script.</p>
</section>
<?php
pc_footer();

function pc_col(int $i): string { $s = ''; for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s; return $s; }
