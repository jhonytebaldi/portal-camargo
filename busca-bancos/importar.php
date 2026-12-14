<?php
/* busca-bancos/importar.php — enviar novos .ofx, ver o histórico e ligar a sincronização com o Drive. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
require_once __DIR__ . '/lib/DrivePush.php';
$u = require_tool('busca-bancos');
$pdo = db();
$resultados = []; $erros = []; $ligadas = []; $boletos = []; $push = null; $relPrev = null; $relFeito = null; $planilhas = [];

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
    if ($acao === 'relat_gravar') {   // relatórios .xlsx do Sicoob conferidos no envio: grava depois da confirmação
        require_once __DIR__ . '/lib/PixRelatorio.php'; @set_time_limit(300);
        $tok = (string)($_POST['token'] ?? ''); $arq = sys_get_temp_dir() . '/bbrel_' . preg_replace('/[^a-f0-9]/', '', $tok) . '.json';
        if ($tok === '' || $tok !== ($_SESSION['bb_rel'] ?? '') || !is_file($arq)) $erros[] = 'A conferência expirou: envie os relatórios de novo.';
        else {
            $relFeito = ['gravados' => 0, 'arquivos' => 0];
            foreach ((array)json_decode((string)file_get_contents($arq), true) as $rel) {
                try { $c = BbRelatorioSicoob::casar($pdo, $rel); $relFeito['gravados'] += BbRelatorioSicoob::gravar($pdo, $rel, $c['pares']); $relFeito['arquivos']++; }
                catch (Throwable $ex) { $erros[] = h((string)($rel['arquivo'] ?? '')) . ': ' . h($ex->getMessage()); }
            }
            @unlink($arq); unset($_SESSION['bb_rel']);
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
    // PDFs da Caixa: lidos no navegador (assets/pdf-caixa.js) e enviados já conferidos, em "dados"
    foreach ((array)json_decode((string)($_POST['dados'] ?? ''), true) as $e) {
        $nome = (string)($e['arquivo'] ?? 'extrato.pdf');
        try { $resultados[] = BbImportador::importarCaixaPdf($pdo, (array)$e, ['nome' => $nome, 'usuario' => (int)$u['id']]) + ['arquivo' => $nome]; }
        catch (Throwable $ex) { $erros[] = h($nome) . ': ' . h($ex instanceof RuntimeException ? $ex->getMessage() : 'não foi possível importar') . '.'; if (!$ex instanceof RuntimeException) error_log('busca-bancos pdf: ' . $ex->getMessage()); }
    }
    $temArq = $fs && is_array($fs['name']) && ($fs['name'][0] ?? '') !== '';
    if (!$temArq && !$resultados && !$erros) $erros[] = 'Escolha pelo menos um arquivo.';
    if ($temArq) {
    // .zip (ex.: pasta baixada do Drive): abre e trata cada .ofx de dentro como um arquivo enviado, com a pasta de origem
    $entradas = []; $pdfsZip = 0;
    foreach ($fs['name'] as $i => $nome) {
        if ($fs['error'][$i] !== UPLOAD_ERR_OK) { $erros[] = h($nome) . ': o envio falhou (arquivo grande demais ou conexão interrompida).'; continue; }
        if (preg_match('/\.xlsx$/i', (string)$nome)) { $tmpX = tempnam(sys_get_temp_dir(), 'bbx'); move_uploaded_file($fs['tmp_name'][$i], $tmpX); $planilhas[] = ['nome' => (string)$nome, 'tmp' => $tmpX]; continue; }
        if (preg_match('/\.pdf$/i', (string)$nome)) { $erros[] = h($nome) . ': o PDF da Caixa é lido no navegador antes do envio. Espere a leitura terminar (aparece a conferência logo abaixo do quadro) e envie de novo.'; continue; }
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
        if (!$achou && !$pdfsZip) $erros[] = h($nome) . ': o .zip não tem nenhum arquivo .ofx.';
    }
    if ($pdfsZip) $avisoZip = $pdfsZip . ' PDF(s) dentro do .zip foram ignorados: o PDF da Caixa precisa ser arrastado solto (fora do .zip), porque é lido aqui no navegador.';
    foreach ($entradas as $i => $ent) { $nome = $ent['nome'];
        if (!preg_match('/\.(ofx|qfx)$/i', (string)$nome)) { $erros[] = h($nome) . ': tipo de arquivo não aceito. Aceito .ofx, .zip com .ofx, PDF da Caixa e as planilhas do Sicoob (.xlsx).'; continue; }
        // arquivo vindo do Drive pelo navegador: guarda a pasta e o link (a pasta sugere a empresa de conta nova)
        $dm = is_array($ent['drive'] ?? null) ? $ent['drive'] : null;
        $meta = $dm && preg_match('/^[A-Za-z0-9_-]{20,}$/', (string)($dm['id'] ?? ''))
            ? ['origem' => 'drive', 'drive_id' => (string)$dm['id'], 'drive_caminho' => mb_substr(trim((string)($dm['caminho'] ?? '')), 0, 300) ?: null]
            : ['origem' => 'upload', 'drive_caminho' => $dm && trim((string)($dm['caminho'] ?? '')) !== '' ? mb_substr(trim((string)$dm['caminho']), 0, 300) : null];
        try { foreach (BbImportador::importarOfx($pdo, (string)file_get_contents($ent['tmp']), $meta + ['nome' => (string)$nome, 'usuario' => (int)$u['id'], 'empresa' => $empresa]) as $r) $resultados[] = $r + ['arquivo' => (($dm['caminho'] ?? '') !== '' ? $dm['caminho'] . '/' : '') . (string)$nome]; }
        catch (Throwable $e) { $erros[] = h(($dm['caminho'] ?? '') !== '' ? $dm['caminho'] . '/' . $nome : $nome) . ': ' . h($e instanceof RuntimeException ? $e->getMessage() : 'não foi possível ler o arquivo'); if (!$e instanceof RuntimeException) error_log('busca-bancos upload: ' . $e->getMessage()); }
        if (!empty($ent['zip'])) @unlink($ent['tmp']);
    }
    }
    // manda para a pasta do Drive o .ofx atualizado de cada conta e mês mexido
    if ($resultados && BbDrivePush::configurado($pdo)) { @set_time_limit(300); $push = BbDrivePush::enviar($pdo, BbDrivePush::mesesDe($resultados)); }
    // planilhas do Sicoob: lê e confere agora (depois dos OFX do mesmo envio); grava só quando confirmar
    if ($planilhas) {
        require_once __DIR__ . '/lib/PixRelatorio.php'; @set_time_limit(300);
        $rels = [];
        foreach ($planilhas as $pl) {
            try { $rels[] = BbRelatorioSicoob::ler($pl['tmp'], $pl['nome']); }
            catch (Throwable $ex) { $erros[] = h($ex instanceof RuntimeException ? $ex->getMessage() : $pl['nome'] . ': não consegui ler a planilha.'); }
            @unlink($pl['tmp']);
        }
        if ($rels) {
            $tok = bin2hex(random_bytes(12)); file_put_contents(sys_get_temp_dir() . '/bbrel_' . $tok . '.json', json_encode($rels)); $_SESSION['bb_rel'] = $tok;
            $relPrev = ['token' => $tok, 'arquivos' => []];
            foreach ($rels as $rel) {
                try { $relPrev['arquivos'][] = ['rel' => $rel, 'casado' => BbRelatorioSicoob::casar($pdo, $rel)]; }
                catch (Throwable $ex) { $erros[] = h($rel['arquivo']) . ': ' . h($ex->getMessage()); }
            }
        }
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

<section class="bb-card" id="enviar">
  <h2>Enviar extratos</h2>
  <p>Arraste aqui <b>qualquer arquivo de extrato</b>, de bancos e meses diferentes, tudo junto. O portal reconhece cada um:</p>
  <ul style="margin:0 0 10px 18px;padding:0;color:#5d6278">
    <li><b>.ofx</b> de qualquer banco — o banco, a conta e o período são lidos de dentro do arquivo; lançamento repetido não entra duas vezes.</li>
    <li><b>.zip</b> com .ofx dentro — ex.: a pasta do Drive baixada (botão direito → Fazer download).</li>
    <li><b>PDF da Caixa</b> ("Extrato por período") — lido aqui no navegador (o arquivo não sai do computador) e só entra se a conta fechar, linha a linha.</li>
    <li><b>Planilhas do Sicoob (.xlsx)</b> — o <b>Extrato conta corrente</b> (traz inteiras as informações que o OFX corta: nome completo de quem mandou o Pix, mensagem, TED…) e o <b>Extrato Pix</b> detalhado (nome de quem recebeu os Pix enviados, chave, descrição) e o relatório de <b>títulos liquidados</b> da cobrança (quem pagou cada boleto). Elas completam os lançamentos que já estão aqui; o portal mostra antes o que vai completar e só grava quando você confirmar.</li>
  </ul>
  <form method="post" enctype="multipart/form-data" data-upload="Arquivos recebidos. Importando e conferindo… aguarde.">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="dados" value="">
    <div class="bb-solta"><b>Arraste os arquivos para cá</b> (.ofx, .zip, PDF da Caixa, planilhas do Sicoob) ou escolha:<input type="file" name="arquivos[]" multiple accept=".ofx,.qfx,.zip,.pdf,.xlsx,application/pdf" required><span data-nomes></span></div>
    <div data-saida-pdf style="margin-top:12px"></div>
    <div class="bb-linha-form" style="margin-top:12px">
      <label>Se aparecer uma conta nova, ela é da empresa
        <select name="empresa" class="bb-campo"><option value="">perguntar depois (em Contas)</option><?php foreach (BbImportador::EMPRESAS as $k => $t): ?><option value="<?= $k ?>"><?= h($t) ?></option><?php endforeach; ?></select></label>
      <button class="bb-btn" type="submit">Enviar</button>
    </div>
  </form>
  <p class="bb-nota" style="margin-top:10px"><small>No Sicoob: <b>Extrato conta corrente</b> → período → exportar em Excel; <b>Pix → Extrato Pix</b> → tipo Pagamentos ou Recebimentos → Excel (detalhado); <b>Cobrança → Títulos por período</b> → Liquidação e baixa → Excel. Prefira sempre o .ofx como base: as planilhas só completam.</small></p>
</section>

<?php if ($relFeito): ?><div class="bb-alerta ok" data-rolar><b><?= (int)$relFeito['gravados'] ?> lançamento(s)</b> completados com as planilhas do Sicoob (<?= (int)$relFeito['arquivos'] ?> planilha(s)). Já dá para procurar pelos nomes e descrições novos.</div><?php endif; ?>
<?php if ($relPrev): $tp = 0;
  $vis = fn(array $rel, array $r) => match ($rel['tipo']) {
      'extrato' => ['quando' => BbTexto::dataBr($r['data']), 'quem' => BbExtratoSicoob::nome($r['compl']), 'texto' => trim($r['historico'] . ' — ' . str_replace("\n", ' · ', $r['compl']), ' —'), 'valor' => (float)$r['valor'], 'ord' => $r['data'] . sprintf('%06d', $r['ordem'])],
      'boletos' => ['quando' => BbTexto::dataBr($r['data']), 'quem' => $r['sacado'], 'texto' => 'Boleto nosso nº ' . $r['nosso'] . ($r['seu'] !== '' ? ' · seu nº ' . $r['seu'] : '') . ($r['liquidacao'] ? ' · pago em ' . BbTexto::dataBr($r['liquidacao']) : ''), 'valor' => (float)$r['valor'], 'ord' => $r['data'] . $r['nosso']],
      default => ['quando' => BbTexto::dataBr($r['data']) . ' ' . substr($r['quando'], 11, 5), 'quem' => $r['nome'], 'texto' => $r['descricao'], 'valor' => (float)$r['valor'], 'ord' => $r['quando']],
  }; ?>
<section class="bb-card" id="relatorios">
  <h2 data-rolar>Planilhas do Sicoob: o que vai ser completado</h2>
  <div class="bb-tab-wrap"><table class="bb-tab">
    <thead><tr><th>Planilha</th><th>Tipo</th><th>Conta</th><th>Período</th><th class="num">Linhas</th><th class="num">Vão ser completados</th><th class="num">… desempatados</th><th class="num">Já completados antes</th><th class="num">Sem lançamento igual</th><th class="num">Dia sem OFX</th></tr></thead><tbody>
    <?php foreach ($relPrev['arquivos'] as $a): $c = $a['casado']; $rel = $a['rel']; $tp += count($c['pares']); ?>
      <tr><td><?= h($rel['arquivo']) ?></td><td><?= ['extrato' => 'Extrato conta corrente', 'boletos' => 'Boletos recebidos (liquidação)', 'pix' => 'Extrato Pix'][$rel['tipo']] ?? $rel['tipo'] ?><?= $rel['tipo'] === 'boletos' && $rel['baixas'] ? '<br><small title="Títulos baixados a pedido (pagos por fora ou cancelados): não geram crédito na conta">+ ' . count($rel['baixas']) . ' baixado(s) a pedido, sem crédito</small>' : '' ?></td><td><?= bb_banco($c['conta']['banco']) ?> <?= h($c['conta']['apelido']) ?></td>
        <td class="mono"><?= BbTexto::dataBr($rel['de']) ?> a <?= BbTexto::dataBr($rel['ate']) ?></td><td class="num"><?= count($rel['linhas']) ?></td><td class="num"><b><?= count($c['pares']) ?></b></td>
        <td class="num" title="Havia mais de um lançamento do mesmo valor no dia: ligado pelo CPF/CNPJ, pela descrição ou pela ordem"><?= count(array_filter($c['pares'], fn($p) => $p[2] !== 'unico')) ?></td>
        <td class="num"><?= (int)$c['ja'] ?></td><td class="num"><?= count($c['sem_par']) ?></td><td class="num"><?= count($c['sem_extrato']) ?></td></tr>
      <?php if ($rel['tipo'] === 'extrato' && ($rel['saldo_erros'] || $rel['max_linhas'])): ?><tr><td colspan="10"><small class="bb-incompleto">⚠ <?= $rel['saldo_erros'] ? 'Os saldos diários não fecham em ' . count($rel['saldo_erros']) . ' dia(s) (' . h(implode(', ', array_map([BbTexto::class, 'dataBr'], array_slice($rel['saldo_erros'], 0, 5)))) . '): a planilha pode estar incompleta. ' : '' ?><?= $rel['max_linhas'] ? 'A planilha tem exatamente ' . number_format($rel['max_linhas'], 0, ',', '.') . ' linhas: pode ser o limite da exportação do Sicoob. Os saldos de cada dia fecham, mas confira se o último dia (' . BbTexto::dataBr($rel['ate']) . ') é mesmo o fim do período pedido; se não for, exporte o resto em outro arquivo.' : '' ?></small></td></tr><?php endif; ?>
    <?php endforeach; ?></tbody></table></div>
  <?php $todos = []; foreach ($relPrev['arquivos'] as $a) foreach ($a['casado']['pares'] as $p) $todos[] = [$vis($a['rel'], $p[1]), $p[2], $p[3]];
    if ($todos): usort($todos, fn($x, $y) => strcmp($x[0]['ord'], $y[0]['ord'])); ?>
    <details style="margin-top:8px"><summary>Ver como cada linha foi ligada (<?= count($todos) ?>)</summary>
      <div class="bb-tab-wrap"><table class="bb-tab"><thead><tr><th>Quando</th><th>Nome (planilha)</th><th>Texto (planilha)</th><th>Hoje no extrato do banco</th><th class="num">Valor</th><th>Como</th></tr></thead><tbody>
      <?php foreach (array_slice($todos, 0, 3000) as [$v, $como, $memo]): ?><tr><td class="mono"><?= h($v['quando']) ?></td><td><?= h($v['quem']) ?></td><td><small><?= h(mb_substr($v['texto'], 0, 160)) ?></small></td><td><small><?= h($memo) ?></small></td><td class="num"><?= BbTexto::brl($v['valor']) ?></td>
        <td><small><?= ['unico' => 'único no dia', 'pelo_doc' => 'pelo CPF/CNPJ', 'pela_descricao' => 'pela descrição', 'pela_ordem' => 'pela ordem', 'dia_util' => 'no dia útil seguinte'][$como] ?? $como ?></small></td></tr><?php endforeach; ?>
      </tbody></table></div></details><?php endif; ?>
  <?php $faltam = []; foreach ($relPrev['arquivos'] as $a) foreach ($a['casado']['sem_par'] as $r) $faltam[] = $vis($a['rel'], $r); if ($faltam): ?>
    <details style="margin-top:8px"><summary><?= count($faltam) ?> linha(s) sem lançamento igual no extrato (mesmo dia e valor)</summary>
      <div class="bb-tab-wrap"><table class="bb-tab"><thead><tr><th>Quando</th><th>Nome</th><th>Texto</th><th class="num">Valor</th></tr></thead><tbody>
      <?php foreach (array_slice($faltam, 0, 300) as $v): ?><tr><td class="mono"><?= h($v['quando']) ?></td><td><?= h($v['quem']) ?></td><td><small><?= h(mb_substr($v['texto'], 0, 160)) ?></small></td><td class="num"><?= BbTexto::brl($v['valor']) ?></td></tr><?php endforeach; ?>
      </tbody></table></div></details><?php endif; ?>
  <?php $semExt = []; foreach ($relPrev['arquivos'] as $a) foreach ($a['casado']['sem_extrato'] as $r) $semExt[] = $r['data']; if ($semExt): $ds = array_values(array_unique($semExt)); sort($ds); ?>
    <p><small><?= count($semExt) ?> linha(s) são de dias sem OFX importado nessa conta (<?= h(implode(', ', array_map([BbTexto::class, 'dataBr'], array_slice($ds, 0, 8)))) ?><?= count($ds) > 8 ? '…' : '' ?>): elas não entram agora. Importe o OFX desses dias e mande a planilha de novo.</small></p><?php endif; ?>
  <?php if ($tp): ?>
    <form method="post" data-demora="Gravando… aguarde." style="margin-top:10px"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="acao" value="relat_gravar"><input type="hidden" name="token" value="<?= h($relPrev['token']) ?>">
      <button class="bb-btn" type="submit">Gravar: completar <?= $tp ?> lançamento(s)</button></form>
  <?php else: ?><p>Nada novo para completar.</p><?php endif; ?>
</section>
<?php endif; ?>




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
