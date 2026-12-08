<?php
/* universidade/legenda.php — legenda do vídeo em WebVTT, montada a partir de uc_legendas. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
$item = uc_item((int)($_GET['i'] ?? 0));
if (!$item || $item['tipo'] !== 'video') { http_response_code(404); exit; }
[, , $edita] = uc_guard_processo((int)$item['processo_id']);
if (!$edita && uc_item_oculto($item)) { http_response_code(404); exit; }
session_write_close();
$st = db()->prepare('SELECT ini, fim, texto FROM uc_legendas WHERE item_id=? ORDER BY ini, id'); $st->execute([$item['id']]);
header('Content-Type: text/vtt; charset=utf-8');
header('Cache-Control: private, no-cache');
$t = fn(float $s) => sprintf('%02d:%02d:%06.3f', intdiv((int)$s, 3600), intdiv((int)$s % 3600, 60), fmod($s, 60));
echo "WEBVTT\n\n";
foreach ($st as $l) echo $t((float)$l['ini']) . ' --> ' . $t(max((float)$l['fim'], (float)$l['ini'] + 0.5)) . "\n" . str_replace(['-->', "\n"], ['→', ' '], $l['texto']) . "\n\n";
