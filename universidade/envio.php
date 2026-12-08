<?php
/* universidade/envio.php — recebe vídeos e documentos EM PARTES.
   O navegador corta o arquivo em pedaços que cabem no limite do PHP e manda
   um por vez; se a conexão cair, o envio continua de onde parou (o servidor
   responde quanto já tem). Na última parte o arquivo é conferido, guardado
   fora da web e vira (ou substitui) um item do processo. Só quem edita a área. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') uc_json(['ok' => false, 'msg' => 'Método inválido.'], 405);
if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) uc_json(['ok' => false, 'msg' => 'A parte enviada passou do limite do servidor. Recarregue a página e tente de novo.'], 413);
csrf_check();
[$u, $p] = uc_guard_processo((int)($_POST['processo_id'] ?? 0), true, true);

$envio = (string)($_POST['envio'] ?? '');
$tamanho = (int)($_POST['tamanho'] ?? 0);
$offset = (int)($_POST['offset'] ?? 0);
$nome = mb_substr(basename(str_replace('\\', '/', (string)($_POST['nome'] ?? ''))), 0, 200);
$tipo = (string)($_POST['tipo'] ?? '');
$ext = strtolower(pathinfo($nome, PATHINFO_EXTENSION));
if (!preg_match('/^[a-f0-9]{32}$/', $envio)) uc_json(['ok' => false, 'msg' => 'Envio inválido.'], 400);
if (!in_array($tipo, ['video', 'doc'], true)) uc_json(['ok' => false, 'msg' => 'Tipo inválido.'], 400);
$mimes = $tipo === 'video' ? UC_MIMES_VIDEO : UC_MIMES_DOC;
if (!isset($mimes[$ext])) uc_json(['ok' => false, 'msg' => $tipo === 'video' ? 'Envie o vídeo em MP4 (H.264) ou WebM.' : 'Tipo de arquivo não aceito (.' . $ext . ').'], 400);
if ($tamanho <= 0 || $tamanho > UC_MAX_ARQUIVO) uc_json(['ok' => false, 'msg' => 'Arquivo vazio ou maior que ' . uc_bytes(UC_MAX_ARQUIVO) . '.'], 400);

$dir = uc_data_dir();
foreach (['/tmp', '/arquivos'] as $sub) if (!is_dir($dir . $sub)) @mkdir($dir . $sub, 0750, true);
$livre = @disk_free_space($dir);
if ($offset === 0 && $livre !== false && $livre < $tamanho + 209715200) uc_json(['ok' => false, 'msg' => 'Sem espaço no servidor para este arquivo (livre: ' . uc_bytes((int)$livre) . ').'], 507);
// limpeza de envios abandonados há mais de 2 dias
foreach (glob($dir . '/tmp/*.part') ?: [] as $velho) if (@filemtime($velho) < time() - 172800) @unlink($velho);

$part = $dir . '/tmp/' . (int)$u['id'] . '-' . $envio . '.part';
$tem = is_file($part) ? filesize($part) : 0;
if (!empty($_POST['consulta'])) uc_json(['ok' => true, 'recebido' => $tem]);
if ($offset !== $tem) uc_json(['ok' => true, 'recebido' => $tem, 'reposicionar' => true]);   // o navegador retoma do ponto certo

$f = $_FILES['parte'] ?? null;
if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) uc_json(['ok' => false, 'msg' => 'A parte não chegou inteira. Tentando de novo.'], 400);
if ($tem + $f['size'] > $tamanho) uc_json(['ok' => false, 'msg' => 'Recebi mais dados que o tamanho informado.'], 400);
$in = fopen($f['tmp_name'], 'rb'); $out = fopen($part, 'ab');
if (!$in || !$out || !flock($out, LOCK_EX)) uc_json(['ok' => false, 'msg' => 'Não consegui gravar no servidor.'], 500);
$gravou = stream_copy_to_stream($in, $out);
fclose($in); flock($out, LOCK_UN); fclose($out);
if ($gravou !== $f['size']) { clearstatcache(); uc_json(['ok' => true, 'recebido' => filesize($part), 'reposicionar' => true]); }
$tem += $gravou;
if ($tem < $tamanho) uc_json(['ok' => true, 'recebido' => $tem]);

// ---- última parte: confere e publica ----
if ($tipo === 'video') {
    $cab = (string)file_get_contents($part, false, null, 0, 16);
    $ehMp4 = substr($cab, 4, 4) === 'ftyp'; $ehWebm = substr($cab, 0, 4) === "\x1A\x45\xDF\xA3";
    if (!$ehMp4 && !$ehWebm) { @unlink($part); uc_json(['ok' => false, 'msg' => 'O arquivo não é um vídeo MP4 ou WebM válido.'], 400); }
}
$arquivo = bin2hex(random_bytes(16)) . '.' . $ext;
if (!@rename($part, $dir . '/arquivos/' . $arquivo)) uc_json(['ok' => false, 'msg' => 'Não consegui guardar o arquivo.'], 500);
@chmod($dir . '/arquivos/' . $arquivo, 0640);

$pdo = db();
$titulo = mb_substr(trim((string)($_POST['titulo'] ?? '')), 0, 160);
if ($titulo === '') $titulo = mb_substr(pathinfo($nome, PATHINFO_FILENAME), 0, 160);
$dur = max(0, (float)($_POST['duracao'] ?? 0));
$itemId = (int)($_POST['item_id'] ?? 0);
$antigo = $itemId ? uc_item($itemId) : null;
if ($antigo && (int)$antigo['processo_id'] === (int)$p['id'] && $antigo['tipo'] === $tipo) {
    // substitui o arquivo do item: o vídeo mudou, então o progresso e a legenda antigos deixam de valer
    $pdo->prepare('UPDATE uc_itens SET arquivo=?, nome_orig=?, mime=?, tamanho=?, duracao=?, proc_estado=?, proc_info=?, proc_em=? WHERE id=?')
        ->execute([$arquivo, $nome, $mimes[$ext], $tamanho, $dur, $tipo === 'video' && uc_automacao_ligada() ? 'fila' : '', '', uc_agora(), $itemId]);
    if ($tipo === 'video') {
        $pdo->prepare('DELETE FROM uc_progresso WHERE item_id=?')->execute([$itemId]);
        $pdo->prepare('DELETE FROM uc_legendas WHERE item_id=?')->execute([$itemId]);
    }
    if ($antigo['arquivo'] !== '') @unlink($dir . '/arquivos/' . basename($antigo['arquivo']));
} else {
    $ordem = (int)$pdo->query('SELECT COALESCE(MAX(ordem),0)+10 FROM uc_itens WHERE processo_id=' . (int)$p['id'])->fetchColumn();
    $pdo->prepare('INSERT INTO uc_itens (processo_id,tipo,titulo,arquivo,nome_orig,mime,tamanho,duracao,obrigatorio,ordem,criado_em,criado_por,proc_estado,proc_em) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$p['id'], $tipo, $titulo, $arquivo, $nome, $mimes[$ext], $tamanho, $dur, $tipo === 'video' ? 1 : 0, $ordem, uc_agora(), $u['id'], $tipo === 'video' && uc_automacao_ligada() ? 'fila' : '', uc_agora()]);
    $itemId = (int)$pdo->lastInsertId();
}
$pdo->prepare('UPDATE uc_processos SET atualizado_em=?, atualizado_por=? WHERE id=?')->execute([uc_agora(), $u['id'], $p['id']]);
uc_json(['ok' => true, 'recebido' => $tem, 'pronto' => true, 'item_id' => $itemId]);
