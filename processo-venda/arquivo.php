<?php
/* processo-venda/arquivo.php?id=<processo>&doc=<documento> — entrega um documento guardado
   fora da web, só para quem está logado e tem acesso ao processo. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
[$u, $proc] = pv_guard((int)($_GET['id'] ?? 0));
$st = db()->prepare('SELECT * FROM pv_documentos WHERE id = ? AND processo_id = ?');
$st->execute([(int)($_GET['doc'] ?? 0), (int)$proc['id']]);
$doc = $st->fetch();
if (!$doc) { http_response_code(404); exit('Arquivo não encontrado.'); }
pv_enviar_arquivo($doc, isset($_GET['baixar']));
