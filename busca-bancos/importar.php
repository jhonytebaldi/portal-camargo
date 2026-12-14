<?php
/* busca-bancos/importar.php — enviar novos .ofx, ver o histórico e ligar a sincronização com o Drive. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
require_once __DIR__ . '/lib/DrivePush.php';
$u = require_tool('busca-bancos');
$pdo = db();
$resultados = []; $erros = []; $ligadas = []; $boletos = []; $push = null; $pixPrev = null; $pixFeito = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $acao = (string)($_POST['acao'] ?? 'enviar');
    if ($acao === 'push_url') {
        $url = trim((string)($_POST['push_url'] ?? ''));
        if ($url !== '' && !preg_match('~^https://script\.google\.com/macros/s/[A-Za-z0-9_-]+/exec$~', $url)) { header('Location: /busca-bancos/importar.php?push=url#drive-envio'); exit; }
        BbImportador::configSet($pdo, 'push_url', $url);
        if ($url !== '') { try { $t = BbDrivePush::testar($pdo); header('Location: /busca-bancos/importar.php?push=ok&pasta=' . rawurlencode((string)($t['pasta'] ?? '')) . '#drive-envio'); } catch (Throwable $e) { header('Location: /busca-bancos/importar.php?push=erro&msg=' . rawurlencode($e->getMessage()) . '#drive-envio'); } exit; }
        header('Location: /busca-bancos/importar.php#drive-envio'); exit;
    }
    if ($acao === 'push_token') { BbImportador::configSet($pdo, 'push_token', bin2hex(random_bytes(24))); header('Location: /busca-bancos/importar.php?push=token#drive-envio'); exit; }
    if ($acao === 'push_pasta') { if (preg_match('~([A-Za-z0-9_-]{20,})~', (string)($_POST['push_pasta'] ?? ''), $mm)) BbImportador::configSet($pdo, 'push_pasta', $mm[1]); header('Location: /busca-bancos/importar.php?push=pasta#drive-envio'); exit; }
    if (in_array($acao, ['push_testar', 'push_limpar', 'push_parte'], true)) {
        // "Enviar o que mudou" em pedaços curtos (o gateway corta pedidos longos), com a barra de progresso na tela
        @set_time_limit(300); header('Content-Type: application/json; charset=utf-8');
        try {
            if ($acao === 'push_testar') {
                $t = BbDrivePush::testar($pdo);
                echo json_encode(['ok' => true, 'pasta' => $t['pasta'] ?? '', 'pastas' => array_values((array)($t['pastas'] ?? [])), 'total' => count(BbDrivePush::todos($pdo))], JSON_UNESCAPED_UNICODE); exit;
            }
            if ($acao === 'push_limpar') {
                $l = BbDrivePush::limpar($pdo, (string)($_POST['caminho'] ?? ''));
                echo json_encode(['ok' => true, 'apagadas' => (int)($l['apagadas'] ?? 0), 'presas' => array_values((array)($l['presas'] ?? []))], JSON_UNESCAPED_UNICODE); exit;
            }
            $pares = BbDrivePush::todos($pdo); $de = max(0, (int)($_POST['de'] ?? 0)); $qtd = 8;
            $r = BbDrivePush::enviar($pdo, array_slice($pares, $de, $qtd), false);
            if ($de + $qtd >= count($pares) && !$r['erros']) BbImportador::configSet($pdo, 'push_ultimo', date('Y-m-d H:i:s') . ' · conferência completa: tudo em dia');
            echo json_encode(['ok' => true, 'total' => count($pares), 'proximo' => min(count($pares), $de + $qtd), 'enviados' => $r['enviados'], 'iguais' => $r['iguais'], 'erros' => $r['erros']], JSON_UNESCAPED_UNICODE); exit;
        } catch (Throwable $e) { echo json_encode(['ok' => false, 'erros' => [$e->getMessage()]], JSON_UNESCAPED_UNICODE); exit; }
    }
    if ($acao === 'pix_conferir' || $acao === 'pix_gravar') {   // relatório "Extrato Pix" do Sicoob (.xlsx): confere primeiro, grava depois
        require_once __DIR__ . '/lib/PixRelatorio.php'; @set_time_limit(300);
        $tmpPix = fn(string $t) => sys_get_temp_dir() . '/bbpix_' . preg_replace('/[^a-f0-9]/', '', $t) . '.json';
        if ($acao === 'pix_conferir') {
            $rels = []; $fs = $_FILES['pix'] ?? null;
            if (!$fs || !is_array($fs['name']) || ($fs['name'][0] ?? '') === '') $erros[] = 'Escolha o(s) relatório(s) Pix (.xlsx).';
            else foreach ($fs['name'] as $i => $nome) {
                if (($fs['error'][$i] ?? 1) !== UPLOAD_ERR_OK) { $erros[] = h($nome) . ': o envio falhou.'; continue; }
                try { $rels[] = ['arquivo' => (string)$nome] + BbPixRelatorio::ler((string)$fs['tmp_name'][$i], (string)$nome); }
                catch (Throwable $ex) { $erros[] = h($ex instanceof RuntimeException ? $ex->getMessage() : $nome . ': não consegui ler a planilha.'); }
            }
            if ($rels) {
                $tok = bin2hex(random_bytes(12)); file_put_contents($tmpPix($tok), json_encode($rels)); $_SESSION['bb_pix'] = $tok;
                $pixPrev = ['token' => $tok, 'arquivos' => []];
                foreach ($rels as $rel) {
                    try { $c = BbPixRelatorio::casar($pdo, $rel); $pixPrev['arquivos'][] = ['rel' => $rel, 'casado' => $c]; }
                    catch (Throwable $ex) { $erros[] = h($rel['arquivo']) . ': ' . h($ex->getMessage()); }
                }
            }
        } else {
            $tok = (string)($_POST['token'] ?? '');
            if ($tok === '' || $tok !== ($_SESSION['bb_pix'] ?? '') || !is_file($tmpPix($tok))) $erros[] = 'A conferência expirou: envie os relatórios de novo.';
            else {
                $pixFeito = ['gravados' => 0, 'arquivos' => 0];
                foreach ((array)json_decode((string)file_get_contents($tmpPix($tok)), true) as $rel) {
                    try { $c = BbPixRelatorio::casar($pdo, $rel); $pixFeito['gravados'] += BbPixRelatorio::gravar($pdo, $c['pares']); $pixFeito['arquivos']++; }
                    catch (Throwable $ex) { $erros[] = h((string)($rel['arquivo'] ?? '')) . ': ' . h($ex->getMessage()); }
                }
                @unlink($tmpPix($tok)); unset($_SESSION['bb_pix']);
            }
        }
    } elseif ($acao === 'omie_cash') {   // Omie Cash direto da API do Omie + liga as contas pelo cadastro do Omie
        require_once __DIR__ . '/lib/Conferencia.php'; require_once __DIR__ . '/../recibos-omie/lib/OmieApi.php';
        @set_time_limit(180); $porEmp = [];
        foreach (array_keys(BbImportador::EMPRESAS) as $emp) {
            if (!isset(OmieApi::contas()[$emp])) { $erros[] = 'Omie Cash da ' . h(BbImportador::EMPRESAS[$emp]) . ': a chave da API do Omie desta empresa não está configurada no portal.'; continue; }
            try { $porEmp[$emp] = BbOmie::contasCorrentes($emp); foreach (BbOmie::sincronizarCash($pdo, $emp, $porEmp[$emp], (int)$u['id']) as $r) $resultados[] = $r; }
            catch (Throwable $ex) { $erros[] = 'Omie Cash da ' . h(BbImportador::EMPRESAS[$emp]) . ': ' . h($ex->getMessage()); }
        }
        foreach (BbOmie::vincular($pdo, $porEmp) as $v) $ligadas[] = $v;
        // quem pagou os boletos (crédito de cobrança sem nome no extrato × título recebido no Omie)
        foreach (array_keys($porEmp) as $emp) {
            try { $x = BbOmie::identificarRecebimentos($pdo, $emp); if ($x['ligados'] || $x['sem_par'] || $x['duvida']) $boletos[] = BbImportador::EMPRESAS[$emp] . ': ' . $x['ligados'] . ' crédito(s) de boleto identificados' . ($x['duvida'] ? ', ' . $x['duvida'] . ' com mais de um cliente possível (escolha em "Ligar boletos", no aviso do topo)' : '') . ($x['sem_par'] ? ', ' . $x['sem_par'] . ' ainda sem título correspondente no Omie' : '') . ($x['detalhe'] ? ' — ' . implode(', ', array_slice($x['detalhe'], 0, 12)) . (count($x['detalhe']) > 12 ? '…' : '') : ''); }
            catch (Throwable $ex) { $erros[] = 'Boletos da ' . h(BbImportador::EMPRESAS[$emp]) . ': ' . h($ex->getMessage()); }
        }
        BbImportador::configSet($pdo, 'omie_cash_ultima', date('Y-m-d H:i:s'));
    } elseif ($acao === 'pdf') {   // extratos da Caixa lidos do PDF no navegador
        foreach ((array)json_decode((string)($_POST['dados'] ?? ''), true) as $e) {
            $nome = (string)($e['arquivo'] ?? 'extrato.pdf');
            try { $resultados[] = BbImportador::importarCaixaPdf($pdo, (array)$e, ['nome' => $nome, 'usuario' => (int)$u['id']]) + ['arquivo' => $nome]; }
            catch (Throwable $ex) { $erros[] = h($nome) . ': ' . h($ex instanceof RuntimeException ? $ex->getMessage() : 'não foi possível importar') . '.'; if (!$ex instanceof RuntimeException) error_log('busca-bancos pdf: ' . $ex->getMessage()); }
        }
        if (!$resultados && !$erros) $erros[] = 'Nenhum extrato recebido.';
    } else {
    $ligarOmie = true;
    $drive = json_decode((string)($_POST['drive'] ?? ''), true) ?: [];   // [i => {id, caminho}] opcional, alinhado com arquivos[]
    $fs = $_FILES['arquivos'] ?? null; $empresa = array_key_exists($_POST['empresa'] ?? '', BbImportador::EMPRESAS) ? (string)$_POST['empresa'] : '';
    if (!$fs || !is_array($fs['name']) || ($fs['name'][0] ?? '') === '') $erros[] = 'Escolha pelo menos um arquivo .ofx.';
    else {
    // .zip (ex.: pasta baixada do Drive): abre e trata cada .ofx de dentro como um arquivo enviado, com a pasta de origem
    $entradas = []; $pdfsZip = 0;
    foreach ($fs['name'] as $i => $nome) {
        if ($fs['error'][$i] !== UPLOAD_ERR_OK) { $erros[] = h($nome) . ': o envio falhou (arquivo grande demais ou conexão interrompida).'; continue; }
        if (!preg_match('/\.zip$/i', (string)$nome)) { $entradas[] = ['nome' => (string)$nome, 'tmp' => $fs['tmp_name'][$i], 'drive' => $drive[$i] ?? null]; continue; }
        $z = new ZipArchive();
        if ($z->open($fs['tmp_name'][$i]) !== true) { $erros[] = h($nome) . ': não consegui abrir o .zip.'; continue; }
        $achou = 0;
        for ($k = 0; $k < $z->numFiles && $k < 2000; $k++) {
            $st = $z->statIndex($k); $cam = str_replace('\\', '/', (string)$st['name']);
            if (str_ends_with($cam, '/') || str_contains($cam, '__MACOSX/')) continue;
            if (preg_match('/\.pdf$/i', $cam)) { $pdfsZip++; continue; }
            if (!preg_match('/\.(ofx|qfx)$/i', $cam) || $st['size'] > 8 * 1024 * 1024) continue;
            $tmp = tempnam(sys_get_temp_dir(), 'bbz'); file_put_contents($tmp, (string)$z->getFromIndex($k));
            $nomeZip = mb_convert_encoding($cam, 'UTF-8', mb_check_encoding($cam, 'UTF-8') ? 'UTF-8' : 'CP437');
            $entradas[] = ['nome' => basename($nomeZip), 'tmp' => $tmp, 'zip' => true, 'drive' => ['caminho' => trim(dirname($nomeZip), './')]];
            $achou++;
        }
        $z->close();
        if (!$achou) $erros[] = h($nome) . ': o .zip não tem nenhum arquivo .ofx.';
    }
    if ($pdfsZip) $avisoZip = $pdfsZip . ' PDF(s) dentro do .zip foram ignorados: o extrato da Caixa em PDF entra pelo quadro "Extrato da Caixa em PDF".';
    foreach ($entradas as $i => $ent) { $nome = $ent['nome'];
        if (!preg_match('/\.(ofx|qfx)$/i', (string)$nome)) { $erros[] = h($nome) . ': não é um arquivo .ofx nem .zip. Para o extrato da Caixa em PDF use o quadro "Extrato da Caixa em PDF", logo abaixo.'; continue; }
        // arquivo vindo do Drive pelo navegador: guarda a pasta e o link (a pasta sugere a empresa de conta nova)
        $dm = is_array($ent['drive'] ?? null) ? $ent['drive'] : null;
        $meta = $dm && preg_match('/^[A-Za-z0-9_-]{20,}$/', (string)($dm['id'] ?? ''))
            ? ['origem' => 'drive', 'drive_id' => (string)$dm['id'], 'drive_caminho' => mb_substr(trim((string)($dm['caminho'] ?? '')), 0, 300) ?: null]
            : ['origem' => 'upload', 'drive_caminho' => $dm && trim((string)($dm['caminho'] ?? '')) !== '' ? mb_substr(trim((string)$dm['caminho']), 0, 300) : null];
        try { foreach (BbImportador::importarOfx($pdo, (string)file_get_contents($ent['tmp']), $meta + ['nome' => (string)$nome, 'usuario' => (int)$u['id'], 'empresa' => $empresa]) as $r) $resultados[] = $r + ['arquivo' => (($dm['caminho'] ?? '') !== '' ? $dm['caminho'] . '/' : '') . (string)$nome]; }
        catch (Throwable $e) { $erros[] = h(($dm['caminho'] ?? '') !== '' ? $dm['caminho'] . '/' . $nome : $nome) . ': ' . h($e instanceof RuntimeException ? $e->getMessage() : 'não foi possível ler o arquivo'); if (!$e instanceof RuntimeException) error_log('busca-bancos upload: ' . $e->getMessage()); }
        if (!empty($ent['zip'])) @unlink($ent['tmp']);
    }
    // manda para a pasta do Drive o .ofx atualizado de cada conta e mês mexido
    if ($resultados && BbDrivePush::configurado($pdo)) { @set_time_limit(300); $push = BbDrivePush::enviar($pdo, BbDrivePush::mesesDe($resultados)); }
    }
    }
}

if ((string)BbImportador::config($pdo, 'push_token', '') === '') BbImportador::configSet($pdo, 'push_token', bin2hex(random_bytes(24)));
$pushUrl = (string)BbImportador::config($pdo, 'push_url', ''); $pushPasta = (string)BbImportador::config($pdo, 'push_pasta', BbDrivePush::PASTA_PADRAO);
$pushUltimo = (string)BbImportador::config($pdo, 'push_ultimo', ''); $pushScript = BbDrivePush::script($pdo);
$envios = $pdo->query('SELECT e.*, c.banco, c.apelido, us.nome AS por FROM bb_envios e LEFT JOIN bb_contas c ON c.id = e.conta_id LEFT JOIN users us ON us.id = e.usuario ORDER BY e.id DESC LIMIT 100')->fetchAll();
$hist = $pdo->query('SELECT a.*, (SELECT 1 FROM bb_arquivo_bruto b WHERE b.arquivo_id = a.id) AS tem_bruto, c.banco, c.apelido, c.empresa, us.nome AS por FROM bb_arquivos a JOIN bb_contas c ON c.id = a.conta_id LEFT JOIN users us ON us.id = a.enviado_por ORDER BY a.id DESC LIMIT 300')->fetchAll();

bb_cabecalho('importar', $u);
?>
<?php foreach ($erros as $e): ?><div class="bb-alerta erro"><?= $e ?></div><?php endforeach; ?>
<?php if (!empty($avisoZip)): ?><div class="bb-alerta info"><?= h($avisoZip) ?></div><?php endif; ?>
<?php if ($resultados): $novos = array_sum(array_column($resultados, 'novos')); $dup = array_sum(array_column($resultados, 'dup')); ?>
  <div class="bb-alerta ok"><b><?= $novos ?> lançamento(s) novo(s)</b> entraram na busca; <?= $dup ?> já existiam e foram ignorados (sem duplicar).</div>
  <div class="bb-tab-wrap" style="margin-bottom:14px"><table class="bb-tab">
    <thead><tr><th>Arquivo</th><th>Conta</th><th>Empresa</th><th>Período do arquivo</th><th class="num">Novos</th><th class="num">Já existiam</th><th>Observações</th></tr></thead><tbody>
    <?php foreach ($resultados as $r): ?>
      <tr><td><?= h($r['arquivo']) ?></td><td><?= bb_banco($r['conta']['banco']) ?> <?= h($r['conta']['apelido']) ?><?= $r['conta_nova'] ? ' <span class="bb-tag amb">conta nova</span>' : '' ?></td><td><?= h(bb_empresa($r['conta']['empresa'])) ?></td>
        <td class="mono"><?= BbTexto::dataBr($r['de']) ?> a <?= BbTexto::dataBr($r['ate']) ?></td><td class="num"><?= $r['novos'] ?></td><td class="num"><?= $r['dup'] ?></td><td><small><?= h(implode(' ', $r['avisos'])) ?></small></td></tr>
    <?php endforeach; ?></tbody></table></div>
<?php endif; ?>

<section class="bb-card">
  <h2>Enviar extratos (.ofx)</h2>
  <p>Pode mandar vários de uma vez, de bancos e meses diferentes: o banco, a conta e o período são lidos de dentro de cada arquivo, e lançamentos repetidos não entram duas vezes. <b>Para trazer a pasta inteira do Drive:</b> no Drive, clique com o botão direito na pasta → <b>Fazer download</b>, e arraste aqui o .zip que baixar (se o Drive dividir em vários .zip, mande todos).</p>
  <form method="post" enctype="multipart/form-data" data-upload="Arquivos recebidos. Lendo, importando os lançamentos e atualizando a pasta do Drive… aguarde.">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <div class="bb-solta"><b>Arraste os arquivos .ofx (ou o .zip da pasta baixada do Drive) para cá</b> ou escolha:<input type="file" name="arquivos[]" multiple accept=".ofx,.qfx,.zip" required><span data-nomes></span></div>
    <div class="bb-linha-form" style="margin-top:12px">
      <label>Se aparecer uma conta nova, ela é da empresa
        <select name="empresa" class="bb-campo"><option value="">perguntar depois (em Contas)</option><?php foreach (BbImportador::EMPRESAS as $k => $t): ?><option value="<?= $k ?>"><?= h($t) ?></option><?php endforeach; ?></select></label>
      <button class="bb-btn" type="submit">Importar</button>
    </div>
  </form>
</section>

<section class="bb-card" id="pix-sicoob">
  <h2>Relatório Pix do Sicoob (.xlsx)</h2>
  <p>O OFX do Sicoob traz pouca coisa no Pix ("PIX EMITIDO OUTRA IF" + CPF mascarado). O relatório <b>Extrato Pix</b> do Sicoob traz o nome de quem recebeu, a chave, o banco, a descrição e o ID da transação. Mande os relatórios aqui (um por mês, pode vários de uma vez): cada Pix é ligado ao lançamento do extrato (mesma conta, dia e valor; quando há mais de um igual, desempata pelo CPF/CNPJ e pela descrição) e passa a aparecer e a ser encontrado pelo nome e pela descrição. Nada do extrato é apagado ou trocado. <b>Primeiro o portal mostra o que vai ligar; só grava quando você confirmar.</b></p>
  <p><small>No Sicoob: Pix → Extrato Pix → escolha o período e o tipo (Pagamentos e/ou Recebimentos) → exportar em Excel (detalhado).</small></p>
  <form method="post" enctype="multipart/form-data" data-upload="Lendo os relatórios e procurando cada Pix no extrato… aguarde.">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="acao" value="pix_conferir">
    <div class="bb-solta"><b>Arraste os relatórios Pix (.xlsx) para cá</b> ou escolha:<input type="file" name="pix[]" multiple accept=".xlsx" required><span data-nomes></span></div>
    <div class="bb-linha-form" style="margin-top:12px"><button class="bb-btn" type="submit">Conferir</button></div>
  </form>
  <?php if ($pixFeito): ?><div class="bb-alerta ok" style="margin-top:12px" data-rolar><b><?= (int)$pixFeito['gravados'] ?> Pix</b> ligados aos lançamentos (<?= (int)$pixFeito['arquivos'] ?> relatório(s)). Já dá para procurar pelo nome de quem recebeu e pela descrição.</div><?php endif; ?>
  <?php if ($pixPrev): $tp = ['pares' => 0, 'ja' => 0, 'sem_par' => 0, 'sem_extrato' => 0]; ?>
    <h3 style="margin-top:16px" data-rolar>O que vai ser ligado</h3>
    <div class="bb-tab-wrap"><table class="bb-tab">
      <thead><tr><th>Relatório</th><th>Conta</th><th>Período</th><th class="num">Pix no relatório</th><th class="num">Vão ser ligados</th><th class="num">… desempatados</th><th class="num">Já ligados antes</th><th class="num">Sem lançamento igual</th><th class="num">Dia sem extrato</th></tr></thead><tbody>
      <?php foreach ($pixPrev['arquivos'] as $a): $c = $a['casado']; $des = count(array_filter($c['pares'], fn($p) => $p[2] !== 'unico'));
        $tp['pares'] += count($c['pares']); $tp['ja'] += $c['ja']; $tp['sem_par'] += count($c['sem_par']); $tp['sem_extrato'] += count($c['sem_extrato']); ?>
        <tr><td><?= h($a['rel']['arquivo']) ?></td><td><?= h($c['conta']['apelido']) ?></td><td class="mono"><?= BbTexto::dataBr($a['rel']['de']) ?> a <?= BbTexto::dataBr($a['rel']['ate']) ?></td>
          <td class="num"><?= count($a['rel']['linhas']) ?></td><td class="num"><b><?= count($c['pares']) ?></b></td><td class="num" title="Havia mais de um Pix do mesmo valor no dia: ligado pelo CPF/CNPJ, pelas letras da descrição ou pela ordem"><?= $des ?></td>
          <td class="num"><?= (int)$c['ja'] ?></td><td class="num"><?= count($c['sem_par']) ?></td><td class="num"><?= count($c['sem_extrato']) ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
    <?php $todos = array_merge(...array_map(fn($a) => $a['casado']['pares'], $pixPrev['arquivos'] ?: [['casado' => ['pares' => []]]])); if ($todos): usort($todos, fn($x, $y) => strcmp($x[1]['quando'], $y[1]['quando'])); ?>
      <details style="margin-top:8px"><summary>Ver como cada Pix foi ligado (<?= count($todos) ?>)</summary>
        <div class="bb-tab-wrap"><table class="bb-tab"><thead><tr><th>Quando</th><th>Para / de (relatório)</th><th>Descrição (relatório)</th><th>No extrato do banco</th><th class="num">Valor</th><th>Como</th></tr></thead><tbody>
        <?php foreach (array_slice($todos, 0, 1500) as [$lid, $r, $como, $memo]): ?><tr><td class="mono"><?= h(BbTexto::dataBr($r['data']) . ' ' . substr($r['quando'], 11, 5)) ?></td><td><?= h($r['nome']) ?></td><td><?= h($r['descricao']) ?></td><td><small><?= h($memo) ?></small></td><td class="num"><?= BbTexto::brl((float)$r['valor']) ?></td>
          <td><small><?= ['unico' => 'único no dia', 'pelo_doc' => 'pelo CPF/CNPJ', 'pela_descricao' => 'pela descrição', 'pela_ordem' => 'pela ordem', 'dia_util' => 'no dia útil seguinte'][$como] ?? $como ?></small></td></tr><?php endforeach; ?>
        </tbody></table></div></details><?php endif; ?>
    <?php $faltam = array_merge(...array_map(fn($a) => $a['casado']['sem_par'], $pixPrev['arquivos'] ?: [['casado' => ['sem_par' => []]]])); if ($faltam): ?>
      <details style="margin-top:8px"><summary><?= count($faltam) ?> Pix sem lançamento igual no extrato (mesmo dia e valor)</summary>
        <div class="bb-tab-wrap"><table class="bb-tab"><thead><tr><th>Quando</th><th>Para / de</th><th>Descrição</th><th class="num">Valor</th></tr></thead><tbody>
        <?php foreach (array_slice($faltam, 0, 200) as $r): ?><tr><td class="mono"><?= h(BbTexto::dataBr($r['data']) . ' ' . substr($r['quando'], 11, 5)) ?></td><td><?= h($r['nome']) ?></td><td><?= h($r['descricao']) ?></td><td class="num"><?= BbTexto::brl((float)$r['valor']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div></details><?php endif; ?>
    <?php $semExt = array_merge(...array_map(fn($a) => $a['casado']['sem_extrato'], $pixPrev['arquivos'] ?: [['casado' => ['sem_extrato' => []]]])); if ($semExt): ?>
      <p><small><?= count($semExt) ?> Pix são de dias sem extrato importado nesta conta (<?= h(implode(', ', array_slice(array_unique(array_map(fn($r) => BbTexto::dataBr($r['data']), $semExt)), 0, 8))) ?><?= count($semExt) > 8 ? '…' : '' ?>): importe o OFX desses dias e mande o relatório de novo.</small></p><?php endif; ?>
    <?php if ($tp['pares']): ?>
      <form method="post" data-demora="Gravando… aguarde." style="margin-top:10px"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="acao" value="pix_gravar"><input type="hidden" name="token" value="<?= h($pixPrev['token']) ?>">
        <button class="bb-btn" type="submit">Gravar: ligar <?= $tp['pares'] ?> Pix aos lançamentos</button></form>
    <?php else: ?><p>Nada novo para ligar.</p><?php endif; ?>
  <?php endif; ?>
</section>

<?php if (!empty($ligarOmie) && array_filter($resultados, fn($r) => $r['conta_nova'])) { require_once __DIR__ . '/lib/Conferencia.php'; try { $ligadas = array_merge($ligadas, BbOmie::vincularTudo($pdo)); } catch (Throwable $e) {} } ?>
<?php if ($push): ?><div class="bb-alerta <?= $push['erros'] ? 'erro' : 'ok' ?>"><b>Google Drive:</b> <?php if ($push['enviados']): ?><?= (int)$push['enviados'] ?> arquivo(s) atualizado(s) na pasta (<?= h(implode(', ', array_slice($push['arquivos'], 0, 6))) . (count($push['arquivos']) > 6 ? '…' : '') ?>).<?php elseif (!$push['erros']): ?>a pasta já estava em dia (nada mudou nos meses deste arquivo).<?php endif; ?><?php if ($push['erros']): ?> Falhou: <?= h(implode(' · ', array_slice($push['erros'], 0, 3))) ?>. A importação valeu mesmo assim; use "Enviar o que mudou" (seção do Google Drive, abaixo) para tentar de novo.<?php endif; ?></div><?php endif; ?>
<?php if ($boletos): ?><div class="bb-alerta ok"><b>Quem pagou os boletos (pelo Omie):</b><ul><?php foreach ($boletos as $v): ?><li><?= h($v) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<?php if ($ligadas): ?><div class="bb-alerta info"><b>Contas ligadas ao cadastro do Omie:</b><ul><?php foreach ($ligadas as $v): ?><li><?= h($v) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<section class="bb-card" id="bb-omie-cash">
  <h2>Atualizar do Omie (Omie Cash e quem pagou os boletos)</h2>
  <p>O Omie Cash não precisa de extrato: os lançamentos vêm da API do Omie das três empresas. Entram só os <b>conciliados</b> (o que de fato passou pela conta), com nome, CPF/CNPJ e número da transação Pix. Na primeira vez traz todo o histórico; depois, só os últimos dias.</p>
  <p>Também identifica <b>quem pagou cada boleto</b>: o extrato do Sicoob só diz "CRÉD.LIQUIDAÇÃO COBRANÇA", sem nome. Para cada crédito desses, a ferramenta procura no Omie o título recebido na mesma conta, com o mesmo valor e pago no dia ou até 5 dias antes, e grava no lançamento o cliente, o CPF/CNPJ e o título — aí a busca pelo nome do cliente acha o crédito. Só liga quando não há dúvida (um único título para um único crédito).
    <?php $uo = BbImportador::config($pdo, 'omie_cash_ultima'); echo $uo ? 'Última atualização: <b>' . h(date('d/m/Y H:i', strtotime((string)$uo))) . '</b>.' : '<b>Ainda não foi atualizado nenhuma vez.</b>'; ?></p>
  <form method="post" data-demora="Buscando os extratos no Omie e identificando quem pagou os boletos… pode levar alguns minutos."><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="acao" value="omie_cash"><button class="bb-btn" type="submit">Atualizar do Omie</button></form>
</section>

<section class="bb-card" id="bb-pdf">
  <h2>Extrato da Caixa em PDF</h2>
  <p>Para a Caixa, que só entrega o "Extrato por período" em PDF. O PDF é uma foto da tela, então a leitura é feita aqui no seu navegador (o arquivo não sai do computador) e <b>só é importado se a conta fechar</b>: saldo anterior ± cada lançamento tem que dar o saldo impresso em cada linha. Se um número for lido errado, o arquivo é recusado.</p>
  <div class="bb-solta"><b>Arraste os PDFs da Caixa para cá</b> ou escolha:<input type="file" multiple accept=".pdf,application/pdf"><span data-nomes></span></div>
  <div data-saida style="margin-top:12px"></div>
  <form method="post" data-envio hidden><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="acao" value="pdf"><input type="hidden" name="dados" value=""></form>
  <p class="bb-nota" style="margin-top:10px">A sincronização automática do Drive só envia arquivos .ofx. Os PDFs da Caixa precisam passar por este quadro. Os outros bancos (Sicoob, Sicredi, Inter, Asaas) têm .ofx: prefira sempre o .ofx.</p>
</section>

<section class="bb-card" id="drive-envio">
  <h2>Cópia na pasta do Google Drive</h2>
  <p>Cada vez que um extrato é importado aqui, o .ofx de cada conta e mês mexido vai sozinho para a pasta do Drive, na mesma estrutura do "Baixar completo" (<code>ANO / MM - MÊS / EMPRESA - BANCO CONTA.ofx</code>): o original do banco quando houver; senão o recorte do mês ou o recriado. Se já existe um arquivo com o mesmo nome, o conteúdo dele é atualizado (fica o mesmo arquivo, com o histórico de versões do Drive).
    <?= !$pushUrl ? '<b>Ainda não ligado</b> — siga os passos abaixo (uma vez só).' : (($pushUltimo ? 'Último envio: <b>' . h($pushUltimo) . '</b>. ' : 'Ligado. ') . BbDrivePush::jaEnviados($pdo) . ' conta(s)/mês(es) já no Drive. Só vai de novo o que mudar.') ?></p>
  <?php $pq = (string)($_GET['push'] ?? ''); if ($pq === 'ok'): ?><div class="bb-alerta ok">Ligado! O script respondeu e enxerga a pasta "<?= h((string)($_GET['pasta'] ?? '')) ?>".</div>
  <?php elseif ($pq === 'erro'): ?><div class="bb-alerta erro">O script não respondeu como esperado: <?= h((string)($_GET['msg'] ?? '')) ?></div>
  <?php elseif ($pq === 'url'): ?><div class="bb-alerta erro">Cole a URL do app da Web, que termina em <code>/exec</code>.</div>
  <?php elseif ($pq === 'token'): ?><div class="bb-alerta">Código novo gerado: copie o script de novo, substitua no Google e publique uma nova versão.</div>
  <?php elseif ($pq === 'pasta'): ?><div class="bb-alerta">Pasta trocada: copie o script de novo, substitua no Google e publique uma nova versão.</div>
  <?php endif; ?>
  <details<?= $pushUrl ? '' : ' open' ?>><summary><b>Instalar ou atualizar o script no Google</b></summary>
  <ol style="margin:0 0 10px 18px;padding:0;color:#5d6278">
    <li>Entre em <a href="https://script.google.com/home/projects/create" target="_blank" rel="noopener">script.google.com</a> com a conta dona da pasta e crie um projeto.</li>
    <li>Apague o que estiver lá, cole o script abaixo e salve.</li>
    <li>No topo do editor, escolha a função <b>autorizar</b> e clique em <b>Executar</b>; aceite as permissões (Drive e "conectar a um serviço externo").</li>
    <li>Clique em <b>Implantar → Nova implantação</b>, tipo <b>App da Web</b>: "Executar como" = <b>Eu</b>; "Quem pode acessar" = <b>Qualquer pessoa</b>. Autorize e copie a <b>URL do app da Web</b> (termina em <code>/exec</code>).</li>
    <li>Cole a URL aqui embaixo e clique em <b>Ligar</b> — o portal testa na hora.</li>
    <li>Quando o portal avisar que o script está desatualizado: copie de novo, cole no lugar do antigo, salve, rode <b>autorizar</b> e publique em <b>Implantar → Gerenciar implantações → lápis → Versão: Nova versão</b> (a URL continua a mesma).</li>
  </ol>
  <button type="button" class="bb-btn sec" data-copiar="#bb-script-push">Copiar script</button>
  <pre class="bb-codigo" id="bb-script-push"><?= h($pushScript) ?></pre>
  </details>
  <div class="bb-linha-form">
    <form method="post" class="bb-linha-form" data-demora="Testando o script do Google…"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="acao" value="push_url">
      <label>URL do app da Web <input class="bb-campo" type="url" name="push_url" value="<?= h($pushUrl) ?>" size="60" placeholder="https://script.google.com/macros/s/…/exec"></label><button class="bb-btn" type="submit"><?= $pushUrl ? 'Salvar e testar' : 'Ligar' ?></button></form>
    <?php if ($pushUrl): ?><form method="post" id="bb-push-tudo"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><button class="bb-btn sec" type="submit">Enviar o que mudou</button></form><?php endif; ?>
  </div>
  <div id="bb-push-prog"></div>
  <script>
  (function () {
    const f = document.getElementById('bb-push-tudo'); if (!f) return;
    const pede = async (dados) => {
      for (let t = 0; t < 3; t++) {
        try { const r = await fetch(location.pathname, {method: 'POST', body: new URLSearchParams(dados)}); return await r.json(); }
        catch (e) { await new Promise(r => setTimeout(r, 3000)); }
      }
      return {ok: false, erros: ['o portal não respondeu']};
    };
    f.addEventListener('submit', async function (ev) {
      ev.preventDefault();
      const btn = f.querySelector('button'), csrf = f.querySelector('[name=csrf]').value, b = bbProgresso(document.getElementById('bb-push-prog'));
      const para = (txt) => { b.fim(false, txt); btn.disabled = false; };
      btn.disabled = true;
      b.passo('Testando o script do Google…', null);
      const t = await pede({csrf: csrf, acao: 'push_testar'});
      if (!t.ok) return para('Nada foi enviado. ' + (t.erros || []).join(' · '));
      // 1) cópias repetidas, pasta por pasta (5% a 25%)
      let apagadas = 0, presas = [];
      for (let i = 0; i < t.pastas.length; i++) {
        b.passo('Procurando cópias repetidas: ' + t.pastas[i] + ' (' + (i + 1) + ' de ' + t.pastas.length + ')', 0.05 + 0.2 * i / t.pastas.length);
        const l = await pede({csrf: csrf, acao: 'push_limpar', caminho: t.pastas[i]});
        if (!l.ok) return para('Parei ao limpar ' + t.pastas[i] + ': ' + (l.erros || []).join(' · '));
        apagadas += l.apagadas || 0; presas = presas.concat(l.presas || []);
      }
      let txt0 = apagadas ? apagadas + ' cópia(s) repetida(s) foram para a lixeira. ' : '';
      if (presas.length) txt0 += presas.length + ' cópia(s) repetida(s) que a conta do script não pode apagar: ' + presas.slice(0, 5).join(', ') + '. ';
      // 2) arquivos novos ou alterados (25% a 100%)
      let de = 0, env = 0, iguais = 0; const total = t.total;
      while (de < total) {
        b.passo(txt0 + 'Conferindo ' + de + ' de ' + total + ' contas/meses — ' + env + ' atualizados, ' + iguais + ' já em dia', 0.25 + 0.75 * de / total);
        const j = await pede({csrf: csrf, acao: 'push_parte', de: String(de)});
        env += j.enviados || 0; iguais += j.iguais || 0;
        if (!j.ok || (j.erros && j.erros.length)) return para(txt0 + 'Parei em ' + de + ' de ' + total + ' para não repetir o erro (' + env + ' atualizados antes disso): ' + (j.erros || []).slice(0, 2).join(' · '));
        de = j.proximo;
      }
      b.fim(true, txt0 + 'Pronto: ' + env + ' arquivo(s) atualizados no Drive; ' + iguais + ' já estavam em dia.'); btn.disabled = false;
    });
  })();
  </script>
  <div class="bb-linha-form" style="margin-top:8px">
    <form method="post" class="bb-linha-form"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="acao" value="push_pasta">
      <label>Pasta do Drive (link ou código) <input class="bb-campo" type="text" name="push_pasta" value="<?= h($pushPasta) ?>" size="44"></label><button class="bb-btn sec" type="submit">Trocar pasta</button></form>
    <form method="post" onsubmit="return confirm('Gerar um código novo? O script publicado no Google para de aceitar até você colar o novo e publicar de novo.')"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="acao" value="push_token"><button class="bb-btn perigo" type="submit">Gerar código novo</button></form>
  </div>
</section>

<section class="bb-card">
  <h2>Todas as tentativas de envio</h2>
  <p>Cada vez que um arquivo .ofx é enviado (pelo portal; até 09/12/2026 também pela sincronização antiga da pasta do Drive), inclusive quando ele já tinha sido importado ou deu erro. Registro a partir de 11/11/2026, 20h.</p>
  <?php if (!$envios): ?><p>Nenhuma ainda.</p><?php else: ?>
  <div class="bb-tab-wrap"><table class="bb-tab">
    <thead><tr><th>Quando</th><th>Quem</th><th>Arquivo</th><th>Conta</th><th>Resultado</th><th class="num">Novos</th><th class="num">Já existiam</th><th class="num">Tempo</th></tr></thead><tbody>
    <?php foreach ($envios as $e): ?>
      <tr><td class="mono"><?= h(date('d/m/Y H:i:s', strtotime($e['inicio']))) ?></td><td><?= $e['origem'] === 'drive' ? 'Drive' : h($e['por'] ?? '—') ?></td><td><?= h($e['nome']) ?></td>
        <td><?= $e['banco'] ? bb_banco($e['banco']) . ' ' . h($e['apelido']) : '—' ?></td>
        <td><?= ['ok' => '<span class="bb-tag ok">importado</span>', 'repetido' => '<span class="bb-tag">já tinha sido importado</span>', 'erro' => '<span class="bb-tag nao">erro</span>'][$e['status']] ?? h($e['status']) ?><?= $e['erro'] ? ' <small>' . h($e['erro']) . '</small>' : '' ?></td>
        <td class="num"><?= (int)$e['novos'] ?></td><td class="num"><?= (int)$e['dup'] ?></td><td class="num"><?= h(number_format((float)$e['segundos'], 1, ',', '')) ?> s</td></tr>
    <?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>

<section class="bb-card">
  <h2>Arquivos já importados</h2>
  <?php if (!$hist): ?><p>Nenhum ainda.</p><?php else: ?>
  <div class="bb-tab-wrap"><table class="bb-tab">
    <thead><tr><th>Quando</th><th>Conta</th><th>Arquivo</th><th>Período</th><th class="num">Novos</th><th class="num">Repetidos</th><th>Origem</th></tr></thead><tbody>
    <?php foreach ($hist as $a): ?>
      <tr><td class="mono"><?= h(date('d/m/Y H:i', strtotime($a['enviado_em']))) ?></td><td><?= bb_banco($a['banco']) ?> <?= h($a['apelido']) ?></td>
        <td><?= h(($a['drive_caminho'] ? $a['drive_caminho'] . '/' : '') . $a['nome']) ?><?php if ($a['drive_id']): ?> <a href="https://drive.google.com/file/d/<?= h(rawurlencode($a['drive_id'])) ?>/view" target="_blank" rel="noopener">abrir</a><?php endif; ?><?php if (!empty($a['tem_bruto'])): ?> <a href="/busca-bancos/exportar-ofx.php?original=<?= (int)$a['id'] ?>">baixar</a><?php endif; ?></td>
        <td class="mono"><?php if ($a['periodo_ate'] < $a['periodo_de']): ?>nada fechado ainda<?php else: ?><?= BbTexto::dataBr($a['periodo_de']) ?> a <?= BbTexto::dataBr($a['periodo_ate']) ?><?php endif; ?>
          <?php if (!empty($a['periodo_declarado_ate']) && $a['periodo_declarado_ate'] > $a['periodo_ate']): ?><br><span class="bb-incompleto" title="O banco escreveu no arquivo que ele ia até <?= BbTexto::dataBr($a['periodo_declarado_ate']) ?>, mas ele foi gerado<?= $a['gerado_em'] ? ' em ' . BbTexto::dataBr($a['gerado_em']) : ' antes disso' ?>. Os dias depois disso não estão nele.">⚠ incompleto: dizia até <?= BbTexto::dataBr($a['periodo_declarado_ate']) ?></span><?php endif; ?></td><td class="num"><?= (int)$a['n_novos'] ?></td><td class="num"><?= (int)$a['n_dup'] ?></td>
        <td><?= ['upload' => 'enviado por ' . h($a['por'] ?? '—'), 'drive' => 'Drive', 'pdf' => 'PDF da Caixa', 'omie' => 'Omie (API)'][$a['origem']] ?? h($a['origem']) ?></td></tr>
    <?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<script src="/busca-bancos/assets/ocr/tesseract.min.js?v=5.1.1"></script>
<script src="/busca-bancos/assets/pdf-caixa.js?v=<?= @filemtime(__DIR__ . '/assets/pdf-caixa.js') ?: 1 ?>"></script>
<?php bb_rodape();
