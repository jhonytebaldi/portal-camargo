<?php
/* universidade/acao.php — todas as ações da Universidade (JSON, POST + CSRF).
   Usuário:  progresso, ciencia, aviso
   Editor:   proc_*, item_*, legenda_*, questao_*, aviso_resolver, pratica
   Admin:    area_salvar, area_arquivar, proc_excluir */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') uc_json(['ok' => false, 'msg' => 'Método inválido.'], 405);
$u = require_tool('universidade');
csrf_check();
$pdo = db();
$acao = (string)($_POST['acao'] ?? '');
$txt = fn(string $k, int $max) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max);
$tocar = fn(int $pid) => $pdo->prepare('UPDATE uc_processos SET atualizado_em=?, atualizado_por=? WHERE id=?')->execute([uc_agora(), $u['id'], $pid]);

/** Item + processo com a permissão conferida. */
$itemGuard = function (bool $editar) {
    $it = uc_item((int)($_POST['item_id'] ?? 0));
    if (!$it) uc_json(['ok' => false, 'msg' => 'Item não encontrado.'], 404);
    [, $p] = uc_guard_processo((int)$it['processo_id'], $editar, true);
    return [$it, $p];
};

try {
    switch ($acao) {

    /* ---------------------------------------------------------- usuário */
    case 'progresso':
        [$it] = $itemGuard(false);
        if ($it['tipo'] !== 'video') uc_json(['ok' => false, 'msg' => 'Item inválido.'], 400);
        $dur = (float)$it['duracao'];
        if ($dur <= 0) {            // vídeo sem duração gravada: aprende com o player na primeira vez
            $dur = max(0, min(86400, (float)($_POST['dur'] ?? 0)));
            if ($dur > 0) $pdo->prepare('UPDATE uc_itens SET duracao=? WHERE id=? AND duracao=0')->execute([$dur, $it['id']]);
        }
        $n = max(1, (int)ceil($dur / UC_TRECHO));
        $novo = substr(preg_replace('/[^01]/', '', (string)($_POST['mapa'] ?? '')), 0, $n);
        $st = $pdo->prepare('SELECT mapa, concluido_em FROM uc_progresso WHERE user_id=? AND item_id=?'); $st->execute([$u['id'], $it['id']]);
        $atual = $st->fetch() ?: ['mapa' => '', 'concluido_em' => null];
        $mapa = str_pad(substr((string)$atual['mapa'], 0, $n), $n, '0');
        for ($i = 0, $m = strlen($novo); $i < $m; $i++) if ($novo[$i] === '1') $mapa[$i] = '1';     // só soma: o que já foi assistido nunca se perde
        $pct = $dur > 0 ? (int)floor(substr_count($mapa, '1') / $n * 100) : 0;
        $pos = max(0, min($dur > 0 ? $dur : 86400, (float)($_POST['pos'] ?? 0)));
        $conc = $atual['concluido_em'] ?: ($pct >= UC_PCT_VIDEO ? uc_agora() : null);
        $pdo->prepare('INSERT INTO uc_progresso (user_id,item_id,posicao,mapa,pct,concluido_em,atualizado_em) VALUES (?,?,?,?,?,?,?)
                       ON DUPLICATE KEY UPDATE posicao=VALUES(posicao), mapa=VALUES(mapa), pct=VALUES(pct), concluido_em=VALUES(concluido_em), atualizado_em=VALUES(atualizado_em)')
            ->execute([$u['id'], $it['id'], $pos, $mapa, $pct, $conc, uc_agora()]);
        uc_json(['ok' => true, 'pct' => $pct, 'concluido' => $pct >= UC_PCT_VIDEO]);

    case 'ciencia':
        [, $p] = uc_guard_processo((int)($_POST['processo_id'] ?? 0), false, true);
        $pdo->prepare('INSERT IGNORE INTO uc_ciencias (user_id,processo_id,versao,em) VALUES (?,?,?,?)')->execute([$u['id'], $p['id'], $p['versao'], uc_agora()]);
        uc_json(['ok' => true]);

    case 'aviso':
        [, $p] = uc_guard_processo((int)($_POST['processo_id'] ?? 0), false, true);
        $t = $txt('texto', 600);
        if (mb_strlen($t) < 5) uc_json(['ok' => false, 'msg' => 'Conte em poucas palavras o que está desatualizado.']);
        $pdo->prepare('INSERT INTO uc_avisos (processo_id,user_id,texto,em) VALUES (?,?,?,?)')->execute([$p['id'], $u['id'], $t, uc_agora()]);
        uc_json(['ok' => true]);

    /* ---------------------------------------------------------- editor: processo */
    case 'proc_criar':
        $areaId = (int)($_POST['area_id'] ?? 0);
        if (!isset(uc_areas()[$areaId]) || !uc_edita($u, $areaId)) uc_json(['ok' => false, 'msg' => 'Você não edita esta área.'], 403);
        $titulo = $txt('titulo', 160);
        if ($titulo === '') uc_json(['ok' => false, 'msg' => 'Dê um nome ao processo.']);
        $ordem = (int)$pdo->query('SELECT COALESCE(MAX(ordem),0)+10 FROM uc_processos WHERE area_id=' . $areaId)->fetchColumn();
        $pdo->prepare("INSERT INTO uc_processos (area_id,titulo,status,ordem,dono_user_id,criado_em,atualizado_em,atualizado_por) VALUES (?,?,'rascunho',?,?,?,?,?)")
            ->execute([$areaId, $titulo, $ordem, $u['id'], uc_agora(), uc_agora(), $u['id']]);
        uc_json(['ok' => true, 'id' => (int)$pdo->lastInsertId()]);

    case 'proc_salvar':
        [, $p] = uc_guard_processo((int)($_POST['processo_id'] ?? 0), true, true);
        $titulo = $txt('titulo', 160);
        if ($titulo === '') uc_json(['ok' => false, 'msg' => 'O processo precisa de um nome.']);
        $areaId = (int)($_POST['area_id'] ?? $p['area_id']);
        if (!isset(uc_areas()[$areaId]) || !uc_edita($u, $areaId)) $areaId = (int)$p['area_id'];
        $dono = (int)($_POST['dono_user_id'] ?? 0) ?: null;
        $rev = $txt('revisar_em', 10);
        $pdo->prepare('UPDATE uc_processos SET area_id=?, titulo=?, resumo=?, pop=?, dono_user_id=?, nota_minima=?, n_questoes=?, exige_pratica=?, revisar_em=?, atualizado_em=?, atualizado_por=? WHERE id=?')
            ->execute([$areaId, $titulo, $txt('resumo', 400), (string)($_POST['pop'] ?? ''), $dono, max(1, min(100, (int)($_POST['nota_minima'] ?? 70))),
                       max(1, min(50, (int)($_POST['n_questoes'] ?? 10))), empty($_POST['exige_pratica']) ? 0 : 1,
                       preg_match('/^\d{4}-\d{2}-\d{2}$/', $rev) ? $rev : null, uc_agora(), $u['id'], $p['id']]);
        uc_json(['ok' => true]);

    case 'proc_status':
        [, $p] = uc_guard_processo((int)($_POST['processo_id'] ?? 0), true, true);
        $novo = ($_POST['status'] ?? '') === 'publicado' ? 'publicado' : 'rascunho';
        $pdo->prepare('UPDATE uc_processos SET status=?, publicado_em=COALESCE(publicado_em, ?), atualizado_em=?, atualizado_por=? WHERE id=?')
            ->execute([$novo, $novo === 'publicado' ? uc_agora() : null, uc_agora(), $u['id'], $p['id']]);
        uc_json(['ok' => true]);

    case 'proc_nova_versao':       // mudança relevante: quem já concluiu precisa dar ciência e refazer a prova
        [, $p] = uc_guard_processo((int)($_POST['processo_id'] ?? 0), true, true);
        $nota = $txt('nota', 400);
        if ($nota === '') uc_json(['ok' => false, 'msg' => 'Diga o que mudou — é o que as pessoas vão ler ao refazer.']);
        $pdo->prepare('UPDATE uc_processos SET versao=versao+1, nota_versao=?, atualizado_em=?, atualizado_por=? WHERE id=?')->execute([$nota, uc_agora(), $u['id'], $p['id']]);
        uc_json(['ok' => true, 'versao' => (int)$p['versao'] + 1]);

    case 'proc_excluir':
        [, $p] = uc_guard_processo((int)($_POST['processo_id'] ?? 0), true, true);
        if (!is_admin($u)) uc_json(['ok' => false, 'msg' => 'Só o admin exclui processos.'], 403);
        if ($p['status'] === 'publicado') uc_json(['ok' => false, 'msg' => 'Volte o processo para rascunho antes de excluir.']);
        foreach (uc_itens((int)$p['id']) as $it) {
            if ($it['arquivo'] !== '') @unlink(uc_data_dir() . '/arquivos/' . basename($it['arquivo']));
            $pdo->prepare('DELETE FROM uc_legendas WHERE item_id=?')->execute([$it['id']]);
            $pdo->prepare('DELETE FROM uc_progresso WHERE item_id=?')->execute([$it['id']]);
        }
        foreach (['uc_itens', 'uc_questoes', 'uc_tentativas', 'uc_ciencias', 'uc_praticas', 'uc_avisos'] as $tb) $pdo->prepare("DELETE FROM $tb WHERE processo_id=?")->execute([$p['id']]);
        $pdo->prepare('DELETE FROM uc_processos WHERE id=?')->execute([$p['id']]);
        uc_json(['ok' => true]);

    /* ---------------------------------------------------------- editor: itens */
    case 'item_salvar':
        $id = (int)($_POST['item_id'] ?? 0);
        $titulo = $txt('titulo', 160);
        if ($titulo === '') uc_json(['ok' => false, 'msg' => 'Dê um título ao item.']);
        $corpo = (string)($_POST['corpo'] ?? '');
        if ($id) {
            [$it, $p] = $itemGuard(true);
            if ($it['tipo'] === 'link' && !preg_match('~^https?://~i', trim($corpo))) uc_json(['ok' => false, 'msg' => 'O link precisa começar com http:// ou https://.']);
            $pdo->prepare('UPDATE uc_itens SET titulo=?, corpo=?, obrigatorio=? WHERE id=?')->execute([$titulo, $it['tipo'] === 'link' ? trim($corpo) : $corpo, empty($_POST['obrigatorio']) ? 0 : 1, $id]);
        } else {
            [, $p] = uc_guard_processo((int)($_POST['processo_id'] ?? 0), true, true);
            $tipo = (string)($_POST['tipo'] ?? '');
            if (!in_array($tipo, ['it', 'link'], true)) uc_json(['ok' => false, 'msg' => 'Tipo inválido.']);
            if ($tipo === 'link' && !preg_match('~^https?://~i', trim($corpo))) uc_json(['ok' => false, 'msg' => 'O link precisa começar com http:// ou https://.']);
            $ordem = (int)$pdo->query('SELECT COALESCE(MAX(ordem),0)+10 FROM uc_itens WHERE processo_id=' . (int)$p['id'])->fetchColumn();
            $pdo->prepare('INSERT INTO uc_itens (processo_id,tipo,titulo,corpo,obrigatorio,ordem,criado_em,criado_por) VALUES (?,?,?,?,0,?,?,?)')
                ->execute([$p['id'], $tipo, $titulo, $tipo === 'link' ? trim($corpo) : $corpo, $ordem, uc_agora(), $u['id']]);
            $id = (int)$pdo->lastInsertId();
        }
        $tocar((int)$p['id']);
        uc_json(['ok' => true, 'item_id' => $id]);

    case 'item_excluir':
        [$it, $p] = $itemGuard(true);
        if ($it['arquivo'] !== '') @unlink(uc_data_dir() . '/arquivos/' . basename($it['arquivo']));
        $pdo->prepare('DELETE FROM uc_legendas WHERE item_id=?')->execute([$it['id']]);
        $pdo->prepare('DELETE FROM uc_progresso WHERE item_id=?')->execute([$it['id']]);
        $pdo->prepare('DELETE FROM uc_itens WHERE id=?')->execute([$it['id']]);
        $tocar((int)$p['id']);
        uc_json(['ok' => true]);

    case 'item_mover':
        [$it, $p] = $itemGuard(true);
        $ids = array_map(fn($x) => (int)$x['id'], array_values(array_filter(uc_itens((int)$p['id']), fn($x) => $x['tipo'] === $it['tipo'])));
        $i = array_search((int)$it['id'], $ids, true); $j = $i + (($_POST['dir'] ?? '') === 'cima' ? -1 : 1);
        if ($i !== false && isset($ids[$j])) { [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]]; }
        $st = $pdo->prepare('UPDATE uc_itens SET ordem=? WHERE id=?');
        foreach ($ids as $k => $iid) $st->execute([($k + 1) * 10, $iid]);
        uc_json(['ok' => true]);

    case 'legenda_salvar':
        [$it, $p] = $itemGuard(true);
        if ($it['tipo'] !== 'video') uc_json(['ok' => false, 'msg' => 'Legenda só em vídeo.']);
        $bruto = (string)($_POST['texto'] ?? '');
        if (!empty($_FILES['arquivo']['tmp_name']) && is_uploaded_file($_FILES['arquivo']['tmp_name'])) {
            if ($_FILES['arquivo']['size'] > 5242880) uc_json(['ok' => false, 'msg' => 'Legenda grande demais.']);
            $bruto = (string)file_get_contents($_FILES['arquivo']['tmp_name']);
        }
        $falas = uc_ler_legenda($bruto);
        if (!$falas && trim($bruto) !== '') uc_json(['ok' => false, 'msg' => 'Não reconheci a legenda. Envie um arquivo .vtt ou .srt.']);
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM uc_legendas WHERE item_id=?')->execute([$it['id']]);
        $ins = $pdo->prepare('INSERT INTO uc_legendas (item_id,ini,fim,texto) VALUES (?,?,?,?)');
        foreach ($falas as [$a, $b, $t]) $ins->execute([$it['id'], $a, $b, $t]);
        $pdo->commit();
        $tocar((int)$p['id']);
        uc_json(['ok' => true, 'falas' => count($falas)]);

    /* ---------------------------------------------------------- editor: processamento automático e rascunhos */
    case 'item_liberar':          // libera o vídeo sem esperar a automação (fica sem legenda até alguém enviar)
        [$it, $p] = $itemGuard(true);
        $pdo->prepare("UPDATE uc_itens SET proc_estado='', proc_info='liberado manualmente', proc_em=? WHERE id=? AND tipo='video'")->execute([uc_agora(), $it['id']]);
        uc_json(['ok' => true]);

    case 'item_reprocessar':      // devolve o vídeo para a fila (refaz legenda, capítulos e o rascunho do tutorial)
        [$it, $p] = $itemGuard(true);
        if (!uc_automacao_ligada()) uc_json(['ok' => false, 'msg' => 'O processamento automático ainda não foi ligado pelo admin.']);
        $pdo->prepare("UPDATE uc_itens SET proc_estado='fila', proc_info='', proc_em=? WHERE id=? AND tipo='video'")->execute([uc_agora(), $it['id']]);
        uc_json(['ok' => true]);

    case 'item_aprovar':          // instrução gerada automaticamente: passa a valer para todos
        [$it, $p] = $itemGuard(true);
        $pdo->prepare('UPDATE uc_itens SET rascunho=0 WHERE id=?')->execute([$it['id']]);
        $tocar((int)$p['id']);
        uc_json(['ok' => true]);

    case 'pop_sugerido_descartar':
        [, $p] = uc_guard_processo((int)($_POST['processo_id'] ?? 0), true, true);
        $pdo->prepare('UPDATE uc_processos SET pop_sugerido=NULL, pop_sugerido_em=NULL WHERE id=?')->execute([$p['id']]);
        uc_json(['ok' => true]);

    case 'questao_aprovar':       // questao_id=0 aprova todas as sugeridas do processo
        [, $p] = uc_guard_processo((int)($_POST['processo_id'] ?? 0), true, true);
        $qid = (int)($_POST['questao_id'] ?? 0);
        $pdo->prepare('UPDATE uc_questoes SET ativo=1, sugerida=0 WHERE processo_id=? AND sugerida=1' . ($qid ? ' AND id=' . $qid : ''))->execute([$p['id']]);
        uc_json(['ok' => true]);

    /* ---------------------------------------------------------- editor: prova */
    case 'questao_salvar':
        [, $p] = uc_guard_processo((int)($_POST['processo_id'] ?? 0), true, true);
        $en = $txt('enunciado', 2000);
        $ops = array_values(array_filter(array_map(fn($o) => mb_substr(trim((string)$o), 0, 500), (array)($_POST['opcoes'] ?? [])), fn($o) => $o !== ''));
        $certa = (int)($_POST['correta'] ?? -1);
        // a correta é enviada pelo índice do formulário; converte para o índice depois de tirar as opções vazias
        $orig = (array)($_POST['opcoes'] ?? []); $mapa = []; $k = 0;
        foreach ($orig as $i => $o) if (trim((string)$o) !== '') $mapa[(int)$i] = $k++;
        if ($en === '' || count($ops) < 2 || !isset($mapa[$certa])) uc_json(['ok' => false, 'msg' => 'A questão precisa de enunciado, ao menos 2 opções e a correta marcada.']);
        $id = (int)($_POST['questao_id'] ?? 0);
        $dados = [$en, json_encode($ops, JSON_UNESCAPED_UNICODE), $mapa[$certa], $txt('explicacao', 2000)];
        if ($id) $pdo->prepare('UPDATE uc_questoes SET enunciado=?, opcoes=?, correta=?, explicacao=? WHERE id=? AND processo_id=?')->execute([...$dados, $id, $p['id']]);
        else { $pdo->prepare('INSERT INTO uc_questoes (enunciado,opcoes,correta,explicacao,processo_id) VALUES (?,?,?,?,?)')->execute([...$dados, $p['id']]); $id = (int)$pdo->lastInsertId(); }
        uc_json(['ok' => true, 'questao_id' => $id]);

    case 'questao_excluir':
        [, $p] = uc_guard_processo((int)($_POST['processo_id'] ?? 0), true, true);
        $pdo->prepare('DELETE FROM uc_questoes WHERE id=? AND processo_id=?')->execute([(int)($_POST['questao_id'] ?? 0), $p['id']]);
        uc_json(['ok' => true]);

    case 'questoes_importar':
        /* Formato (uma questão por bloco, separados por linha em branco):
             Q: enunciado
             A) opção
             *B) opção correta        ← asterisco na correta
             C) opção
             E: explicação (opcional) */
        [, $p] = uc_guard_processo((int)($_POST['processo_id'] ?? 0), true, true);
        $ins = $pdo->prepare('INSERT INTO uc_questoes (processo_id,enunciado,opcoes,correta,explicacao) VALUES (?,?,?,?,?)');
        $n = 0; $ruins = 0;
        foreach (preg_split('/\R\s*\R/', trim((string)($_POST['texto'] ?? ''))) as $bloco) {
            $en = ''; $ops = []; $certa = -1; $exp = '';
            foreach (preg_split('/\R/', $bloco) as $l) {
                $l = trim($l);
                if (preg_match('/^Q\s*[:.)]\s*(.+)$/iu', $l, $m)) $en = $m[1];
                elseif (preg_match('/^E\s*:\s*(.+)$/iu', $l, $m)) $exp = $m[1];
                elseif (preg_match('/^(\*)?\s*[A-Ha-h]\s*[).]\s*(.+)$/u', $l, $m)) { if ($m[1] === '*') $certa = count($ops); $ops[] = $m[2]; }
                elseif ($l !== '' && !$ops && $exp === '') $en = trim($en . ' ' . $l);
            }
            if ($en !== '' && count($ops) >= 2 && $certa >= 0) { $ins->execute([$p['id'], mb_substr($en, 0, 2000), json_encode($ops, JSON_UNESCAPED_UNICODE), $certa, mb_substr($exp, 0, 2000)]); $n++; }
            elseif (trim($bloco) !== '') $ruins++;
        }
        uc_json(['ok' => $n > 0, 'importadas' => $n, 'ignoradas' => $ruins, 'msg' => $n ? '' : 'Nenhuma questão reconhecida. Confira o formato.']);

    /* ---------------------------------------------------------- editor: acompanhamento */
    case 'aviso_resolver':
        $st = $pdo->prepare('SELECT processo_id FROM uc_avisos WHERE id=?'); $st->execute([(int)($_POST['aviso_id'] ?? 0)]);
        [, $p] = uc_guard_processo((int)$st->fetchColumn(), true, true);
        $pdo->prepare('UPDATE uc_avisos SET resolvido_em=?, resolvido_por=? WHERE id=?')->execute([uc_agora(), $u['id'], (int)$_POST['aviso_id']]);
        uc_json(['ok' => true]);

    case 'pratica':
        [, $p] = uc_guard_processo((int)($_POST['processo_id'] ?? 0), true, true);
        $alvo = (int)($_POST['user_id'] ?? 0);
        if (!$alvo) uc_json(['ok' => false, 'msg' => 'Usuário inválido.']);
        $pdo->prepare('INSERT INTO uc_praticas (user_id,processo_id,versao,aprovado,obs,avaliador_id,em) VALUES (?,?,?,?,?,?,?)
                       ON DUPLICATE KEY UPDATE aprovado=VALUES(aprovado), obs=VALUES(obs), avaliador_id=VALUES(avaliador_id), em=VALUES(em)')
            ->execute([$alvo, $p['id'], $p['versao'], empty($_POST['aprovado']) ? 0 : 1, $txt('obs', 400), $u['id'], uc_agora()]);
        uc_json(['ok' => true]);

    /* ---------------------------------------------------------- admin: áreas */
    case 'area_salvar':
        if (!is_admin($u)) uc_json(['ok' => false, 'msg' => 'Só o admin mexe nas áreas.'], 403);
        $nome = $txt('nome', 120);
        if ($nome === '') uc_json(['ok' => false, 'msg' => 'Dê um nome à área.']);
        $pai = (int)($_POST['parent_id'] ?? 0) ?: null;
        $id = (int)($_POST['area_id'] ?? 0);
        if ($pai !== null && (!isset(uc_areas()[$pai]) || $pai === $id)) uc_json(['ok' => false, 'msg' => 'Área de cima inválida.']);
        if ($id) $pdo->prepare('UPDATE uc_areas SET nome=?, descricao=?, parent_id=?, ordem=? WHERE id=?')->execute([$nome, $txt('descricao', 255), $pai, (int)($_POST['ordem'] ?? 0), $id]);
        else {
            $pdo->prepare('INSERT INTO uc_areas (nome,descricao,parent_id,ordem) VALUES (?,?,?,?)')->execute([$nome, $txt('descricao', 255), $pai, (int)($_POST['ordem'] ?? 0)]); $id = (int)$pdo->lastInsertId();
            // área nova já entra como "ver e treinar" para todo mundo que tem a ferramenta liberada (restrições são feitas depois, à mão, no admin)
            $pdo->prepare("INSERT IGNORE INTO uc_user_areas (user_id, area_id, nivel)
                           SELECT ut.user_id, ?, 'ver' FROM user_tools ut JOIN tools t ON t.id=ut.tool_id WHERE t.slug='universidade'")->execute([$id]);
        }
        uc_json(['ok' => true, 'area_id' => $id]);

    case 'token_gerar':           // chave de serviço da automação: mostrada uma única vez, guardada só como hash
        if (!is_admin($u)) uc_json(['ok' => false, 'msg' => 'Só o admin gera a chave.'], 403);
        $tok = bin2hex(random_bytes(32));
        uc_cfg_gravar('api_token_hash', hash('sha256', $tok));
        uc_json(['ok' => true, 'token' => $tok]);

    case 'glossario_salvar':
        if (!is_admin($u)) uc_json(['ok' => false, 'msg' => 'Só o admin edita o glossário.'], 403);
        uc_cfg_gravar('glossario', mb_substr(trim((string)($_POST['glossario'] ?? '')), 0, 4000));
        uc_json(['ok' => true]);

    case 'area_arquivar':
        if (!is_admin($u)) uc_json(['ok' => false, 'msg' => 'Só o admin mexe nas áreas.'], 403);
        $id = (int)($_POST['area_id'] ?? 0);
        $tem = (int)$pdo->query('SELECT (SELECT COUNT(*) FROM uc_processos WHERE area_id=' . $id . ') + (SELECT COUNT(*) FROM uc_areas WHERE ativo=1 AND parent_id=' . $id . ')')->fetchColumn();
        if ($tem) uc_json(['ok' => false, 'msg' => 'A área ainda tem processos ou subáreas. Mova ou exclua antes.']);
        $pdo->prepare('UPDATE uc_areas SET ativo=0 WHERE id=?')->execute([$id]);
        uc_json(['ok' => true]);

    default:
        uc_json(['ok' => false, 'msg' => 'Ação desconhecida.'], 400);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('universidade/acao: ' . $e->getMessage());
    uc_json(['ok' => false, 'msg' => 'Erro ao gravar. Tente de novo.'], 500);
}
