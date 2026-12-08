<?php
/* universidade/midia.php — entrega vídeos e documentos que ficam fora da web.
   Confere login + ferramenta + permissão na área a cada pedido e atende
   pedidos parciais (Range), que é o que deixa o player pular para qualquer
   ponto e retomar de onde parou sem baixar o arquivo inteiro. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';

$item = uc_item((int)($_GET['i'] ?? 0));
if (!$item || $item['arquivo'] === '') { http_response_code(404); exit('Arquivo não encontrado.'); }
[, , $edita] = uc_guard_processo((int)$item['processo_id']);
if (!$edita && uc_item_oculto($item)) { http_response_code(404); exit('Arquivo ainda não liberado.'); }
session_write_close();                       // não segura a sessão enquanto o vídeo toca (senão o resto do portal trava)

$caminho = uc_data_dir() . '/arquivos/' . basename($item['arquivo']);
if (!is_file($caminho)) { http_response_code(404); exit('Arquivo não encontrado no servidor.'); }
$tam = filesize($caminho);
$mime = $item['mime'] ?: 'application/octet-stream';
$naTela = str_starts_with($mime, 'video/') || str_starts_with($mime, 'image/') || $mime === 'application/pdf';

$ini = 0; $fim = $tam - 1; $parcial = false;
if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m) && ($m[1] !== '' || $m[2] !== '')) {
    if ($m[1] === '') { $ini = max(0, $tam - (int)$m[2]); }
    else { $ini = (int)$m[1]; if ($m[2] !== '') $fim = min($fim, (int)$m[2]); }
    if ($ini > $fim || $ini >= $tam) { http_response_code(416); header("Content-Range: bytes */$tam"); exit; }
    $parcial = true;
}

while (ob_get_level()) ob_end_clean();
@set_time_limit(0);
http_response_code($parcial ? 206 : 200);
header('Content-Type: ' . $mime);
header('Accept-Ranges: bytes');
header('Content-Length: ' . ($fim - $ini + 1));
if ($parcial) header("Content-Range: bytes $ini-$fim/$tam");
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
$nome = $item['nome_orig'] !== '' ? $item['nome_orig'] : $item['arquivo'];
header('Content-Disposition: ' . ($naTela && empty($_GET['baixar']) ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode($nome));
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;

$fp = fopen($caminho, 'rb');
fseek($fp, $ini);
$falta = $fim - $ini + 1;
while ($falta > 0 && !feof($fp) && !connection_aborted()) {
    $bloco = fread($fp, (int)min(262144, $falta));
    if ($bloco === false || $bloco === '') break;
    echo $bloco; flush();
    $falta -= strlen($bloco);
}
fclose($fp);
