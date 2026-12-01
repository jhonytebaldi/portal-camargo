<?php
/* =====================================================================
   capa-financeira/upload.php — recebe a capa (.xlsx), extrai os
   lançamentos, cruza com o que já existe (duplicatas/alterações) e grava
   tudo em "revisão". Depois manda para revisar.php.
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';

$u = require_tool('capa-financeira');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: /capa-financeira/'); exit; }
csrf_check();
$pdo = db();

if (session_status() !== PHP_SESSION_ACTIVE) session_start();
/* ---- 2º passo: COD já usado — só administrador segue (com motivo); quem não é admin só pode desistir ---- */
$tok = (string)($_POST['pendente'] ?? '');
if ($tok !== '') {
    $p = $_SESSION['cf_upload_pend'][$tok] ?? null;
    unset($_SESSION['cf_upload_pend'][$tok]);
    if (!$p || !is_file($p['destino'])) { header('Location: /capa-financeira/'); exit; }
    require_once __DIR__ . '/_importar.php';
    require_once __DIR__ . '/_cod.php';
    $dec = (string)($_POST['decisao'] ?? '');
    if (!in_array($dec, ['versao', 'separada'], true)) { @unlink($p['destino']); header('Location: /capa-financeira/'); exit; }   // desistiu
    $erroPasso = null; $motivo = mb_substr(trim((string)($_POST['motivo'] ?? '')), 0, 300);
    if (!is_admin($u)) $erroPasso = 'Só um administrador do portal pode liberar um COD que já está em uso. Corrija o COD na planilha e envie de novo.';
    elseif (empty($_POST['entendi']) || mb_strlen($motivo) < 5) $erroPasso = 'Para liberar, marque que conferiu os usos do COD e escreva o motivo. Envie o arquivo de novo.';
    if ($erroPasso) { @unlink($p['destino']); portal_header('Capa Financeira', $u); echo '<div class="erro">' . h($erroPasso) . '</div><p><a class="btn" href="/capa-financeira/">Voltar</a></p>'; portal_footer(); exit; }
    try {
        $capaUp = cf_parser()->parse($p['destino'])['capa'];
        $imp = cf_cod_importacao($pdo, $capaUp);
        $lib = null;
        if ($b = $imp['bloqueio']) $lib = ['cod' => $b['cod'], 'chaves' => cf_cod_chaves($b['usos']), 'usos' => array_map(fn($x) => $x['titulo'], $b['usos']), 'por' => (string)$u['nome'], 'por_id' => (int)$u['id'], 'em' => date('Y-m-d H:i:s'), 'motivo' => $motivo, 'ts' => time()];
        $ant = $dec === 'versao' && !empty($p['versao_de']) ? (int)$p['versao_de'] : $imp['anterior'];
        $capaId = cf_importar_capa($p['destino'], $p['empresa'], $p['nome'], $u, $ant, false);
        if ($lib) cf_cod_gravar_lib($pdo, 'cf_capas', $capaId, $lib);
    } catch (Throwable $e) { @unlink($p['destino']); portal_header('Capa Financeira', $u); echo '<div class="erro">' . h($e->getMessage()) . '</div>'; portal_footer(); exit; }
    header('Location: /capa-financeira/revisar.php?id=' . $capaId); exit;
}

$empresa = (string)($_POST['empresa'] ?? '');
$empresas = array_column(cf_config('empresas', []), null, 'id');
if (!isset($empresas[$empresa])) { portal_header('Capa Financeira', $u); echo '<div class="erro">Escolha a empresa (Vertical ou Camargo).</div>'; portal_footer(); exit; }

/* ---- vários arquivos de uma vez: importa os que não têm aviso e lista o resultado ---- */
$varios = [];
if (isset($_FILES['capas']) && is_array($_FILES['capas']['name'] ?? null)) {
    foreach ($_FILES['capas']['name'] as $i => $n) {
        if (($_FILES['capas']['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        $varios[] = ['name' => (string)$n, 'tmp_name' => (string)$_FILES['capas']['tmp_name'][$i], 'error' => (int)$_FILES['capas']['error'][$i]];
    }
}
if (count($varios) > 1) {
    require_once __DIR__ . '/_importar.php';
    @set_time_limit(110);
    $t0 = microtime(true); $res = [];
    $dir = cf_data_dir() . '/capas/' . date('Y/m');
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    foreach ($varios as $v) {
        $nome = $v['name'];
        if ((microtime(true) - $t0) > 25) { $res[] = ['nome' => $nome, 'st' => 'pulada', 'msg' => 'Não deu tempo de processar neste envio (o servidor limita a duração). Envie de novo só as que faltaram.']; continue; }
        if ($v['error'] !== UPLOAD_ERR_OK) { $res[] = ['nome' => $nome, 'st' => 'erro', 'msg' => 'O envio do arquivo falhou (código ' . $v['error'] . '). Tente enviar este arquivo de novo.']; continue; }
        if (!preg_match('/\.xlsx$/i', $nome)) { $res[] = ['nome' => $nome, 'st' => 'erro', 'msg' => 'Não é .xlsx. Exporte a capa do Excel/Google Sheets como .xlsx e envie de novo.']; continue; }
        $seguro = preg_replace('/[^A-Za-z0-9._ -]+/u', '_', $nome) ?: 'capa.xlsx';
        $destino = $dir . '/' . date('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6) . '-' . $seguro;
        if (!move_uploaded_file($v['tmp_name'], $destino)) { $res[] = ['nome' => $nome, 'st' => 'erro', 'msg' => 'Não consegui gravar o arquivo no servidor. Tente de novo; se persistir, me avise.']; continue; }
        $res[] = ['nome' => $nome] + cf_importar_item_lote($pdo, $destino, $empresa, $nome, $u);
    }
    $nOk = count(array_filter($res, fn($r) => $r['st'] === 'ok'));
    portal_header('Capas enviadas', $u);
    cf_cabecalho('Envio de várias capas', $nOk . ' de ' . count($res) . ' importadas e em revisão. Nada foi confirmado nem enviado ao Omie.', [['Capa Financeira', '/capa-financeira/'], ['Enviar capas', null]], 'capas');
    $rot = ['ok' => ['cf-ok', 'importada'], 'cod' => ['cf-grave', 'COD já usado — envie sozinha (admin libera)'], 'sozinha' => ['cf-leve', 'enviar sozinha'], 'pulada' => ['cf-leve', 'não processada'], 'erro' => ['cf-grave', 'erro']];
    echo '<div class="cf-tbl-wrap"><table class="grid cf-tbl"><thead><tr><th>Arquivo</th><th>Situação</th><th>Detalhe</th></tr></thead><tbody>';
    foreach ($res as $r) echo '<tr><td>' . h($r['nome']) . '</td><td><span class="cf-flag ' . $rot[$r['st']][0] . '">' . $rot[$r['st']][1] . '</span></td><td>' . (isset($r['id']) ? '<a href="/capa-financeira/revisar.php?id=' . (int)$r['id'] . '">Capa #' . (int)$r['id'] . '</a> · ' : '') . h($r['msg']) . '</td></tr>';
    echo '</tbody></table></div><p style="margin-top:14px"><a class="btn" href="/capa-financeira/lote.php">Resolver alertas repetidos em lote</a> <a class="btn cf-btn-sec" href="/capa-financeira/?status=revisao">Ver capas em revisão</a></p>';
    portal_footer(); exit;
}

$f = $varios[0] ?? ($_FILES['capa'] ?? null);
if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) { portal_header('Capa Financeira', $u); echo '<div class="erro">Envio falhou. Selecione um arquivo .xlsx.</div>'; portal_footer(); exit; }
$nomeOrig = (string)$f['name'];
if (!preg_match('/\.xlsx$/i', $nomeOrig)) { portal_header('Capa Financeira', $u); echo '<div class="erro">Só arquivos .xlsx (a capa exportada do Excel/Google Sheets).</div>'; portal_footer(); exit; }

/* ---- guarda o arquivo fora da web ---- */
$dir = cf_data_dir() . '/capas/' . date('Y/m');
if (!is_dir($dir)) @mkdir($dir, 0750, true);
$seguro = preg_replace('/[^A-Za-z0-9._ -]+/u', '_', $nomeOrig) ?: 'capa.xlsx';
$destino = $dir . '/' . date('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6) . '-' . $seguro;
if (!move_uploaded_file($f['tmp_name'], $destino)) { portal_header('Capa Financeira', $u); echo '<div class="erro">Não consegui gravar o arquivo no servidor.</div>'; portal_footer(); exit; }

/* ---- COD já usado (outra capa, venda do formulário, processo de venda ou Omie)? TRAVA: só administrador libera ---- */
require_once __DIR__ . '/_importar.php';
require_once __DIR__ . '/_cod.php';
try { $capaUp = cf_parser()->parse($destino)['capa']; $imp = cf_cod_importacao($pdo, $capaUp); }
catch (Throwable $e) { $capaUp = []; $imp = ['bloqueio' => null, 'anterior' => null]; }   // planilha ilegível: o erro aparece na importação, logo abaixo
if ($b = $imp['bloqueio']) {
    $q = $pdo->prepare("SELECT id, versao, cliente, construtora FROM cf_capas WHERE cod = ? AND status IN ('revisao','confirmada') ORDER BY versao DESC, id DESC LIMIT 1"); $q->execute([(string)$capaUp['cod']]);
    $ult = $q->fetch() ?: null;
    $tok = bin2hex(random_bytes(8));
    $_SESSION['cf_upload_pend'][$tok] = ['tipo' => 'cod', 'destino' => $destino, 'empresa' => $empresa, 'nome' => $nomeOrig, 'versao_de' => $ult ? (int)$ult['id'] : null];
    $admin = is_admin($u);
    portal_header('COD já usado', $u);
    cf_cabecalho('⛔ COD ' . h($b['cod']) . ' já está em uso', '', [['Capa Financeira', '/capa-financeira/'], ['Enviar capa', null]], 'capas');
    ?>
    <div class="erro" style="font-size:15px;border-left:8px solid #b4321f"><b>A capa "<?= h($nomeOrig) ?>" (<?= h((string)($capaUp['cliente'] ?? '')) ?>) NÃO foi importada.</b><br>
      O COD <b><?= h($b['cod']) ?></b> já está em uso em outra venda. Um COD é de uma venda só: usar de novo mistura os títulos e os recibos das duas no Omie.
      <ul><?php foreach ($b['usos'] as $us): ?><li><b><?= h($us['titulo']) ?></b><?php if ($us['link']): ?> · <a href="<?= h($us['link']) ?>" target="_blank">abrir</a><?php endif; ?><?= $us['detalhe'] !== '' ? '<br><small>' . h($us['detalhe']) . '</small>' : '' ?></li><?php endforeach; ?></ul>
      <?= $b['omie_completo'] ? '' : '<small>A leitura dos títulos do Omie ainda não terminou (' . h($b['omie_progresso']) . ') — pode haver mais usos.</small><br>' ?>
      <b>Causa mais comum:</b> o COD ficou copiado de outra planilha. O certo é corrigir o COD no arquivo e enviar de novo.</div>
    <form method="post" action="/capa-financeira/upload.php" class="card" style="padding:16px">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="pendente" value="<?= h($tok) ?>">
      <p><button type="submit" name="decisao" value="" class="btn" style="font-size:16px;padding:12px 22px" formnovalidate>Não enviar (vou corrigir o COD)</button></p>
      <?php if ($admin): ?>
      <hr style="margin:16px 0">
      <div class="aviso"><b>Você é administrador:</b> pode liberar e importar assim mesmo. Fica registrado na capa quem liberou, quando e o motivo.
        <label style="display:flex;gap:8px;margin-top:8px"><input type="checkbox" name="entendi" value="1" required> Conferi os usos acima e é para usar este COD assim mesmo</label>
        <label style="display:block;margin-top:8px">Motivo (obrigatório)<br><input name="motivo" class="cf-in" style="width:100%;max-width:560px" minlength="5" maxlength="300" required placeholder="ex.: distrato da venda anterior, unidade revendida"></label>
        <p style="margin:12px 0 0"><button type="submit" name="decisao" value="separada" class="btn cf-btn-sec cf-btn-perigo">Liberar e importar como capa nova</button>
        <?php if ($ult): ?> <button type="submit" name="decisao" value="versao" class="btn cf-btn-sec cf-btn-perigo" onclick="return confirm('Importar como NOVA VERSÃO da capa #<?= (int)$ult['id'] ?> (<?= h(addslashes((string)$ult['cliente'])) ?>)? As linhas que não estiverem nesta planilha saem da capa.')">Liberar e importar como nova versão da capa #<?= (int)$ult['id'] ?></button>
        <br><span class="cf-dica">Nova versão: só quando é a mesma venda (ex.: aditivo trocando o titular, ou a planilha que corrige a venda do formulário). Ela substitui a capa #<?= (int)$ult['id'] ?>.</span><?php endif; ?></p>
      </div>
      <?php else: ?>
      <p class="cf-dica">Só um administrador do portal pode liberar um COD que já está em uso. Se for mesmo para seguir (ex.: unidade revendida depois de distrato), peça a um administrador para enviar este arquivo.</p>
      <?php endif; ?>
    </form>
    <?php
    portal_footer(); exit;
}

/* ---- parse + gravação (mesma rotina do formulário de vendas) ---- */
try { $capaId = cf_importar_capa($destino, $empresa, $nomeOrig, $u, $imp['anterior'] ?? null, false); }
catch (Throwable $e) {
    @unlink($destino);
    portal_header('Capa Financeira', $u);
    echo '<div class="erro">' . h($e->getMessage()) . '</div>';
    portal_footer(); exit;
}
header('Location: /capa-financeira/revisar.php?id=' . $capaId);
