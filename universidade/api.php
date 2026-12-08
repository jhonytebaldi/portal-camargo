<?php
/* universidade/api.php — porta da automação que prepara os vídeos (sem login,
   com chave de serviço no cabeçalho X-Portal-Token; a chave é gerada pelo
   admin em Universidade › Áreas).

   GET  ?acao=fila                 vídeos esperando processamento (+ contexto do processo)
   GET  ?acao=video&i=ID           baixa o arquivo do vídeo (aceita Range)
   POST acao=pegar    item_id      marca "em processamento"
   POST acao=imagem   item_id + arquivo [+ titulo]   guarda imagem/GIF para usar na instrução → devolve o código de marcação
   POST acao=entregar item_id + legenda (VTT/SRT) + capitulos [+ it_titulo + it_corpo] [+ pop] [+ questoes] [+ resumo]
        Legenda e capítulos entram direto e o vídeo é liberado.
        Instrução, POP e questões entram como RASCUNHO para o responsável aprovar.
   POST acao=erro     item_id + msg                  devolve o vídeo com erro (fica visível para quem edita) */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';

if (!uc_token_valido((string)($_SERVER['HTTP_X_PORTAL_TOKEN'] ?? ''))) { usleep(400000); uc_json(['ok' => false, 'msg' => 'Chave inválida.'], 401); }
$pdo = db();
$acao = (string)($_REQUEST['acao'] ?? '');
$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
if ($post && !$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) uc_json(['ok' => false, 'msg' => 'Envio maior que o limite do servidor (' . ini_get('post_max_size') . ').'], 413);

/** Vídeo pelo id, ou erro. */
$video = function () use ($pdo): array {
    $it = uc_item((int)($_REQUEST['item_id'] ?? $_REQUEST['i'] ?? 0));
    if (!$it || $it['tipo'] !== 'video' || $it['arquivo'] === '') uc_json(['ok' => false, 'msg' => 'Vídeo não encontrado.'], 404);
    return $it;
};

try {
    switch ($acao) {

    case 'fila':
        // "processando" há mais de 3 horas volta para a fila (a rodada anterior morreu no meio)
        $pdo->exec("UPDATE uc_itens SET proc_estado='fila', proc_info='retomado: a rodada anterior não terminou' WHERE tipo='video' AND proc_estado='processando' AND proc_em < DATE_SUB(NOW(), INTERVAL 3 HOUR)");
        $itens = [];
        foreach ($pdo->query("SELECT i.id, i.processo_id, i.titulo, i.tamanho, i.duracao, i.nome_orig, i.proc_em, p.titulo proc_titulo, p.resumo, p.pop, p.area_id, p.status
                              FROM uc_itens i JOIN uc_processos p ON p.id=i.processo_id WHERE i.tipo='video' AND i.proc_estado='fila' AND i.arquivo<>'' ORDER BY i.proc_em, i.id LIMIT 20") as $r) {
            $pid = (int)$r['processo_id'];
            $outros = $pdo->query("SELECT titulo, tipo FROM uc_itens WHERE embutido=0 AND processo_id=$pid AND id<>" . (int)$r['id'] . ' ORDER BY ordem, id')->fetchAll();
            $itens[] = ['item_id' => (int)$r['id'], 'titulo' => $r['titulo'], 'arquivo' => $r['nome_orig'], 'tamanho' => (int)$r['tamanho'], 'duracao' => (float)$r['duracao'], 'enviado_em' => $r['proc_em'],
                'processo' => ['id' => $pid, 'titulo' => $r['proc_titulo'], 'area' => uc_caminho_area((int)$r['area_id']), 'resumo' => $r['resumo'], 'status' => $r['status'],
                               'tem_pop' => trim((string)$r['pop']) !== '', 'pop' => mb_substr((string)$r['pop'], 0, 6000),
                               'n_questoes' => (int)$pdo->query("SELECT COUNT(*) FROM uc_questoes WHERE processo_id=$pid")->fetchColumn(), 'outros_itens' => $outros]];
        }
        uc_json(['ok' => true, 'fila' => $itens, 'limite_envio' => uc_tamanho_parte(), 'glossario' => uc_cfg('glossario')]);

    case 'video':
        $it = $video();
        $caminho = uc_data_dir() . '/arquivos/' . basename($it['arquivo']);
        if (!is_file($caminho)) uc_json(['ok' => false, 'msg' => 'Arquivo não está no servidor.'], 404);
        $tam = filesize($caminho); $ini = 0; $fim = $tam - 1; $parcial = false;
        if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d+)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m)) {
            $ini = (int)$m[1]; if ($m[2] !== '') $fim = min($fim, (int)$m[2]);
            if ($ini > $fim) { http_response_code(416); header("Content-Range: bytes */$tam"); exit; }
            $parcial = true;
        }
        while (ob_get_level()) ob_end_clean();
        @set_time_limit(0);
        http_response_code($parcial ? 206 : 200);
        header('Content-Type: ' . ($it['mime'] ?: 'application/octet-stream')); header('Accept-Ranges: bytes'); header('Content-Length: ' . ($fim - $ini + 1)); header('Cache-Control: no-store');
        if ($parcial) header("Content-Range: bytes $ini-$fim/$tam");
        $fp = fopen($caminho, 'rb'); fseek($fp, $ini); $falta = $fim - $ini + 1;
        while ($falta > 0 && !feof($fp) && !connection_aborted()) { $b = fread($fp, (int)min(262144, $falta)); if ($b === false || $b === '') break; echo $b; flush(); $falta -= strlen($b); }
        fclose($fp); exit;

    case 'pegar':
        $it = $video();
        if (!in_array($it['proc_estado'], ['fila', 'processando', 'erro'], true)) uc_json(['ok' => false, 'msg' => 'Este vídeo não está na fila (' . ($it['proc_estado'] ?: 'sem processamento') . ').']);
        $pdo->prepare("UPDATE uc_itens SET proc_estado='processando', proc_info='', proc_em=? WHERE id=?")->execute([uc_agora(), $it['id']]);
        uc_json(['ok' => true]);

    case 'imagem':
        $it = $video();
        $f = $_FILES['arquivo'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) uc_json(['ok' => false, 'msg' => 'Imagem não recebida.'], 400);
        $info = @getimagesize($f['tmp_name']);
        $tipos = [IMAGETYPE_PNG => ['png', 'image/png'], IMAGETYPE_JPEG => ['jpg', 'image/jpeg'], IMAGETYPE_GIF => ['gif', 'image/gif'], IMAGETYPE_WEBP => ['webp', 'image/webp']];
        if (!$info || !isset($tipos[$info[2]])) uc_json(['ok' => false, 'msg' => 'Só PNG, JPG, GIF ou WebP.'], 400);
        [$ext, $mime] = $tipos[$info[2]];
        $dir = uc_data_dir() . '/arquivos'; if (!is_dir($dir)) @mkdir($dir, 0750, true);
        $arq = bin2hex(random_bytes(16)) . '.' . $ext;
        if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $arq)) uc_json(['ok' => false, 'msg' => 'Não consegui guardar a imagem.'], 500);
        @chmod($dir . '/' . $arq, 0640);
        $titulo = mb_substr(trim((string)($_POST['titulo'] ?? '')), 0, 160) ?: 'Tela';
        $pdo->prepare("INSERT INTO uc_itens (processo_id,tipo,titulo,arquivo,nome_orig,mime,tamanho,obrigatorio,ordem,criado_em,embutido,origem_item_id) VALUES (?,'doc',?,?,?,?,?,0,0,?,1,?)")
            ->execute([$it['processo_id'], $titulo, $arq, mb_substr(basename((string)$f['name']), 0, 200), $mime, (int)$f['size'], uc_agora(), $it['id']]);
        $id = (int)$pdo->lastInsertId();
        uc_json(['ok' => true, 'imagem_id' => $id, 'marcacao' => '![' . str_replace(['[', ']'], '', $titulo) . '](midia.php?i=' . $id . ')']);

    case 'entregar':
        $it = $video();
        $pid = (int)$it['processo_id']; $vid = (int)$it['id'];
        $falas = uc_ler_legenda((string)($_POST['legenda'] ?? ''));
        if (!$falas) uc_json(['ok' => false, 'msg' => 'Legenda vazia ou fora do formato VTT/SRT.'], 400);
        $caps = (string)($_POST['capitulos'] ?? '');
        $feito = ['falas' => count($falas), 'capitulos' => count(uc_capitulos($caps))];
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM uc_legendas WHERE item_id=?')->execute([$vid]);
        $ins = $pdo->prepare('INSERT INTO uc_legendas (item_id,ini,fim,texto) VALUES (?,?,?,?)');
        foreach ($falas as [$a, $b, $t]) $ins->execute([$vid, $a, $b, $t]);
        $pdo->prepare("UPDATE uc_itens SET corpo=?, proc_estado='pronto', proc_info=?, proc_em=? WHERE id=?")
            ->execute([$caps, mb_substr(trim((string)($_POST['nota'] ?? '')), 0, 400), uc_agora(), $vid]);

        // instrução gerada a partir do vídeo: rascunho (substitui o rascunho anterior deste mesmo vídeo, nunca uma IT já aprovada)
        $itTitulo = mb_substr(trim((string)($_POST['it_titulo'] ?? '')), 0, 160); $itCorpo = (string)($_POST['it_corpo'] ?? '');
        if ($itTitulo !== '' && trim($itCorpo) !== '') {
            $pdo->prepare("DELETE FROM uc_itens WHERE tipo='it' AND rascunho=1 AND origem_item_id=?")->execute([$vid]);
            $ordem = (int)$pdo->query("SELECT COALESCE(MAX(ordem),0)+10 FROM uc_itens WHERE embutido=0 AND processo_id=$pid")->fetchColumn();
            $pdo->prepare("INSERT INTO uc_itens (processo_id,tipo,titulo,corpo,obrigatorio,ordem,criado_em,rascunho,origem_item_id) VALUES (?,'it',?,?,0,?,?,1,?)")->execute([$pid, $itTitulo, $itCorpo, $ordem, uc_agora(), $vid]);
            $feito['instrucao'] = (int)$pdo->lastInsertId();
        }
        $pop = (string)($_POST['pop'] ?? '');
        if (trim($pop) !== '') { $pdo->prepare('UPDATE uc_processos SET pop_sugerido=?, pop_sugerido_em=? WHERE id=?')->execute([$pop, uc_agora(), $pid]); $feito['pop_sugerido'] = true; }
        $resumo = mb_substr(trim((string)($_POST['resumo'] ?? '')), 0, 400);
        if ($resumo !== '') $pdo->prepare("UPDATE uc_processos SET resumo=? WHERE id=? AND resumo=''")->execute([$resumo, $pid]);

        // questões sugeridas (mesmo formato de "colar várias"): entram inativas, aguardando aprovação
        $n = 0;
        $insQ = $pdo->prepare('INSERT INTO uc_questoes (processo_id,enunciado,opcoes,correta,explicacao,ativo,sugerida) VALUES (?,?,?,?,?,0,1)');
        foreach (preg_split('/\R\s*\R/', trim((string)($_POST['questoes'] ?? ''))) as $bloco) {
            $en = ''; $ops = []; $certa = -1; $exp = '';
            foreach (preg_split('/\R/', $bloco) as $l) {
                $l = trim($l);
                if (preg_match('/^Q\s*[:.)]\s*(.+)$/iu', $l, $m)) $en = $m[1];
                elseif (preg_match('/^E\s*:\s*(.+)$/iu', $l, $m)) $exp = $m[1];
                elseif (preg_match('/^(\*)?\s*[A-Ha-h]\s*[).]\s*(.+)$/u', $l, $m)) { if ($m[1] === '*') $certa = count($ops); $ops[] = $m[2]; }
            }
            if ($en !== '' && count($ops) >= 2 && $certa >= 0) { $insQ->execute([$pid, mb_substr($en, 0, 2000), json_encode($ops, JSON_UNESCAPED_UNICODE), $certa, mb_substr($exp, 0, 2000)]); $n++; }
        }
        if ($n) $feito['questoes_sugeridas'] = $n;
        $pdo->prepare('UPDATE uc_processos SET atualizado_em=? WHERE id=?')->execute([uc_agora(), $pid]);
        $pdo->commit();
        uc_json(['ok' => true] + $feito);

    case 'erro':
        $it = $video();
        $pdo->prepare("UPDATE uc_itens SET proc_estado='erro', proc_info=?, proc_em=? WHERE id=?")->execute([mb_substr(trim((string)($_POST['msg'] ?? 'erro')), 0, 400), uc_agora(), $it['id']]);
        uc_json(['ok' => true]);

    default:
        uc_json(['ok' => false, 'msg' => 'Ação desconhecida.'], 400);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('universidade/api: ' . $e->getMessage());
    uc_json(['ok' => false, 'msg' => 'Erro interno.'], 500);
}
