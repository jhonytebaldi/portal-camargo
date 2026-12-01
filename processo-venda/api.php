<?php
/* =====================================================================
   processo-venda/api.php — API das telas do corretor (login + CSRF).
   Entrada JSON (ou multipart no upload). Toda resposta devolve o estado
   completo do processo, já com conferências e checklist recalculados.

   Ações: estado | salvar | robust | add_comprador | remover_comprador |
          novo_link | conferir | upload | apagar_doc | revisar_doc |
          zapsign_enviar | zapsign_atualizar | zapsign_cancelar | aceite | pedir_contrato |
          concluir | drive_copiar | cancelar | reabrir
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/api-estado.inc.php';

$tipo = $_SERVER['CONTENT_TYPE'] ?? '';
$in = str_starts_with($tipo, 'application/json') ? (json_decode((string)file_get_contents('php://input'), true) ?: []) : $_POST;
$acao = (string)($in['acao'] ?? ($_GET['acao'] ?? 'estado'));
$id = (int)($in['id'] ?? ($_GET['id'] ?? 0));

pv_checar_envio_descartado();
// sessão vencida no meio da edição: responde em JSON (a tela avisa e guarda o que estava digitado), em vez de redirecionar para o login
if (!current_user()) pv_json(['ok' => false, 'erro' => 'Sua sessão expirou. Entre de novo no portal (em outra aba) e repita a última alteração.', 'login' => true], 401);

if ($acao === 'robust') {                      // não depende de processo
    $u = require_tool('processo-venda');
    csrf_check();
    pv_json(pv_robust((string)($in['codigo'] ?? '')));
}

[$u, $proc] = pv_guard($id);
if ($acao !== 'estado') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') pv_json(['ok' => false, 'erro' => 'Método inválido.'], 405);
    csrf_check();
}

try {
    switch ($acao) {
        case 'estado':
            pv_json(pv_estado($id, $u));

        case 'salvar':
            $patch = is_array($in['patch'] ?? null) ? $in['patch'] : [];
            // proposta já enviada para assinatura: o que aparece no documento fica travado (protocolo, simulação, equipe e justificativas continuam livres)
            $livres = ['R', 'V3', 'V9', 'V10', 'V10d', 'justificativas', 'termo_ir', 'A7', 'A1'];
            if (pv_proposta_enviada($proc) && array_diff(array_keys($patch), $livres)) pv_json(['ok' => false, 'erro' => PV_MSG_TRAVADA], 409);
            $d = pv_limpar_patch($patch, $proc['dados']);
            // COD definitivo já usado em outra capa/venda/processo/Omie: trava (só admin libera, com o token do modal)
            if (isset($patch['R']) && is_array($patch['R']) && array_key_exists('cod', $patch['R'])) {
                require_once __DIR__ . '/../capa-financeira/_cod.php';
                $codNovo = cf_cod_norm($d['R']['cod'] ?? '');
                if ($codNovo !== '' && $codNovo !== cf_cod_norm($proc['dados']['R']['cod'] ?? '')) {
                    if ($bloq = cf_cod_conferir(db(), $codNovo, cf_cod_ctx_processo(db(), $id, $proc['dados']), $in['cod_token'] ?? null, $codLib))
                        pv_json(['ok' => false, 'erro' => $bloq['msg'], 'cod_em_uso' => $bloq], 409);
                    if ($codLib) { $d['cod_liberacao'] = $codLib; pv_hist($id, 'alterou', 'COD ' . $codLib['cod'] . ' (já em uso) liberado por ' . $codLib['por'] . ' (admin) — ' . $codLib['motivo'], $u); }
                }
            }
            $col = [];
            if (isset($patch['obra'])) $col['obra'] = mb_substr(trim((string)$patch['obra']), 0, 160);
            if (isset($patch['unidade'])) $col['unidade'] = mb_substr(trim((string)$patch['unidade']), 0, 80);
            if (isset($patch['pagamento']) && isset(Roteiro::PAGAMENTOS[$patch['pagamento']])) $col['pagamento'] = (string)$patch['pagamento'];
            if (isset($patch['V1']['nome'])) $col['construtora'] = (string)($d['V1']['nome'] ?? '');
            // mudou valor depois de conferido/aceito? fica no histórico
            foreach (['V4' => 'Valor total', 'V7' => 'Sinal'] as $k => $rot)
                if (array_key_exists($k, $patch) && (string)($proc['dados'][$k] ?? '') !== (string)($d[$k] ?? '') && ($proc['dados'][$k] ?? '') !== '')
                    pv_hist($id, 'alterou', $rot . ': ' . Roteiro::brl($proc['dados'][$k]) . ' → ' . Roteiro::brl($d[$k] ?? ''), $u);
            pv_gravar($proc, (int)($in['rev'] ?? 0), $d, $u, $col);
            // mudou a forma de pagamento: quem já tinha concluído e ganhou perguntas novas volta a ter o roteiro aberto
            if (isset($col['pagamento']) && $col['pagamento'] !== $proc['pagamento']) {
                $novo = ['pagamento' => $col['pagamento']] + $proc;
                foreach (pv_compradores($id) as $cx) { [$okx, $totx] = Roteiro::progresso($novo, $cx['resp']); if (!empty($cx['concluido_em']) && $okx < $totx) { db()->prepare('UPDATE pv_compradores SET concluido_em = NULL WHERE id = ?')->execute([(int)$cx['id']]); pv_desconferir($id, (int)$cx['id'], 'A forma de pagamento mudou: ' . $cx['nome'] . ' tem perguntas novas a responder'); } }
                pv_hist($id, 'alterou', 'Forma de pagamento: ' . (Roteiro::PAGAMENTOS[$proc['pagamento']] ?? '') . ' → ' . Roteiro::PAGAMENTOS[$col['pagamento']], $u);
            }
            // pré-análise dispensada com justificativa: as perguntas de análise saem do roteiro daquele comprador (e voltam se a justificativa for apagada)
            if (isset($patch['justificativas']) && !pv_proposta_enviada($proc)) foreach (pv_compradores($id) as $cx) {
                $quer = (string)($col['pagamento'] ?? $proc['pagamento']) === 'financiamento' && trim((string)($d['justificativas']['sem_pre_' . $cx['id']] ?? '')) !== '';
                if ($quer === ((($cx['resp']['X_sem_pre'] ?? '') === 'sim'))) continue;
                $rx = $cx['resp']; if ($quer) $rx['X_sem_pre'] = 'sim'; else unset($rx['X_sem_pre']);
                db()->prepare('UPDATE pv_compradores SET respostas = ?' . ($quer ? '' : ', concluido_em = NULL') . ' WHERE id = ?')->execute([json_encode($rx, JSON_UNESCAPED_UNICODE), (int)$cx['id']]);
                if (!$quer) pv_desconferir($id, (int)$cx['id'], 'A pré-análise de ' . $cx['nome'] . ' voltou a ser pedida');
                pv_hist($id, 'alterou', $quer ? 'Dispensou a pré-análise de ' . $cx['nome'] . ': ' . $d['justificativas']['sem_pre_' . $cx['id']] : 'A pré-análise de ' . $cx['nome'] . ' voltou a ser pedida', $u);
            }
            if (isset($patch['R'])) pv_obra_salvar((string)($col['obra'] ?? $proc['obra']), (array)($d['R'] ?? []));
            pv_json(pv_estado($id, $u));

        case 'add_comprador':
            if (pv_proposta_enviada($proc)) pv_json(['ok' => false, 'erro' => PV_MSG_TRAVADA], 409);
            $cel = Roteiro::digitos((string)($in['celular'] ?? ''));
            [$nome, $en] = pv_nome_comprador((string)($in['nome'] ?? ''));
            if ($en) pv_json(['ok' => false, 'erro' => $en], 400);
            if (strlen($cel) < 10 || strlen($cel) > 11) pv_json(['ok' => false, 'erro' => 'Digite o celular com DDD.'], 400);
            $n = count(pv_compradores($id));
            if ($n >= 6) pv_json(['ok' => false, 'erro' => 'Limite de 6 compradores por processo.'], 400);
            pv_add_comprador($id, $nome, $cel, $n + 1, pv_pre_respostas($in['omie'] ?? null, $nome));
            pv_hist($id, 'comprador', 'Incluiu o comprador ' . $nome, $u);
            pv_json(pv_estado($id, $u));

        case 'remover_comprador':
        case 'novo_link':
        case 'conferir':
            $st = db()->prepare('SELECT * FROM pv_compradores WHERE id = ? AND processo_id = ?'); $st->execute([(int)($in['comprador'] ?? 0), $id]);
            $c = $st->fetch();
            if (!$c) pv_json(['ok' => false, 'erro' => 'Comprador não encontrado.'], 404);
            if ($acao === 'remover_comprador') {
                if (pv_proposta_enviada($proc)) pv_json(['ok' => false, 'erro' => PV_MSG_TRAVADA], 409);
                if (count(pv_compradores($id)) <= 1) pv_json(['ok' => false, 'erro' => 'O processo precisa de ao menos um comprador.'], 400);
                foreach (pv_documentos($id)[(int)$c['id']] ?? [] as $lista) foreach ($lista as $doc) pv_apagar_documento($doc);
                db()->prepare('DELETE FROM pv_compradores WHERE id = ?')->execute([(int)$c['id']]);
                pv_hist($id, 'comprador', 'Removeu o comprador ' . $c['nome'], $u);
            } elseif ($acao === 'novo_link') {
                db()->prepare('UPDATE pv_compradores SET token = ?, token_expira = ? WHERE id = ?')->execute([pv_novo_token(), date('Y-m-d H:i:s', time() + PV_TOKEN_DIAS * 86400), (int)$c['id']]);
                pv_hist($id, 'link', 'Gerou novo link para ' . $c['nome'] . ' (o anterior deixou de valer)', $u);
            } else {
                $d = $proc['dados']; $d['V11'] = is_array($d['V11'] ?? null) ? $d['V11'] : [];
                if (!empty($in['ok'])) $d['V11'][(int)$c['id']] = ['por' => (string)$u['nome'], 'em' => pv_agora()]; else unset($d['V11'][(int)$c['id']]);
                pv_gravar($proc, (int)($in['rev'] ?? 0), $d, $u);
                pv_hist($id, 'conferiu', (!empty($in['ok']) ? 'Conferiu' : 'Desmarcou a conferência d') . ' os dados de ' . $c['nome'], $u);
            }
            pv_json(pv_estado($id, $u));

        case 'upload':
            $tp = (string)($in['tipo'] ?? ''); $cid = (int)($in['comprador'] ?? 0);
            if ($cid) {
                $comp = null; foreach (pv_compradores($id) as $x) if ((int)$x['id'] === $cid) $comp = $x;
                if (!$comp) pv_json(['ok' => false, 'erro' => 'Comprador não encontrado.'], 404);
                $validos = array_column(Roteiro::documentosComprador($proc, $comp['resp'], true), 'tipo');
            } else $validos = array_column(Roteiro::documentosProcesso($proc, ['V10' => 'sim'] + $proc['dados']), 'tipo');
            if (!in_array($tp, $validos, true)) pv_json(['ok' => false, 'erro' => 'Documento inesperado.'], 400);
            if (empty($_FILES['arquivo'])) pv_json(['ok' => false, 'erro' => 'Nenhum arquivo chegou.'], 400);
            if (pv_docs_fechados($proc)) pv_json(['ok' => false, 'erro' => 'Este processo está encerrado: não recebe mais arquivos.'], 409);
            if ($tp === 'contrato_minuta' && (string)(new finfo(FILEINFO_MIME_TYPE))->file((string)($_FILES['arquivo']['tmp_name'] ?? '')) !== 'application/pdf') pv_json(['ok' => false, 'erro' => 'O contrato para assinatura precisa ser um PDF (peça ao jurídico o arquivo em PDF, não foto nem Word).'], 400);
            if (count(pv_documentos($id)[$cid ?: 0][$tp] ?? []) >= 12) pv_json(['ok' => false, 'erro' => 'Já há muitos arquivos neste item. Apague algum antes de enviar outro.'], 400);
            // todo arquivo passa pela conferência, inclusive o que o corretor sobe: é ela que pega documento no item errado
            pv_guardar_upload($id, $cid ?: null, $tp, $_FILES['arquivo'], (string)$u['nome']);
            if (!$cid && $tp === 'contrato_minuta') { try { pv_contrato_conferir_e_gravar($proc, $u); } catch (Throwable $e) { error_log('processo-venda/contrato: ' . $e->getMessage()); } }
            pv_json(pv_estado($id, $u));

        case 'apagar_doc':
            $st = db()->prepare('SELECT * FROM pv_documentos WHERE id = ? AND processo_id = ?'); $st->execute([(int)($in['doc'] ?? 0), $id]);
            $doc = $st->fetch();
            if (!$doc) pv_json(['ok' => false, 'erro' => 'Arquivo não encontrado.'], 404);
            if (pv_docs_fechados($proc) || $proc['status'] === 'concluido') pv_json(['ok' => false, 'erro' => 'Este processo está ' . ($proc['status'] === 'concluido' ? 'concluído' : 'encerrado') . ': os arquivos não podem mais ser apagados.'], 409);
            if ($doc['enviado_por'] === 'ZapSign') pv_json(['ok' => false, 'erro' => 'Este é o documento assinado que voltou da ZapSign: ele fica guardado e não pode ser apagado.'], 409);
            pv_apagar_documento($doc);
            pv_hist($id, 'documento', 'Apagou o arquivo ' . $doc['nome_original'] . ' (' . $doc['tipo'] . ')', $u);
            pv_json(pv_estado($id, $u));

        case 'revisar_doc':
            $st = db()->prepare('SELECT * FROM pv_documentos WHERE id = ? AND processo_id = ?'); $st->execute([(int)($in['doc'] ?? 0), $id]);
            $doc = $st->fetch();
            if (!$doc) pv_json(['ok' => false, 'erro' => 'Arquivo não encontrado.'], 404);
            if (pv_docs_fechados($proc)) pv_json(['ok' => false, 'erro' => 'Este processo está encerrado: a conferência não pode mais ser alterada.'], 409);
            if ($doc['enviado_por'] === 'ZapSign' && empty($in['ok'])) pv_json(['ok' => false, 'erro' => 'Este é o documento assinado que voltou da ZapSign: não dá para pedir de novo.'], 409);
            $ok = !empty($in['ok']); $motivo = mb_substr(trim((string)($in['motivo'] ?? '')), 0, 200);
            if (!$ok && $motivo === '') pv_json(['ok' => false, 'erro' => 'Diga ao cliente o que há de errado (por exemplo: foto borrada).'], 400);
            db()->prepare('UPDATE pv_documentos SET conferencia = ?, conferido_por = ?, motivo = ? WHERE id = ?')->execute([$ok ? 'ok' : 'recusado', (string)$u['nome'], $ok ? null : $motivo, (int)$doc['id']]);
            if ($ok) pv_drive_agendar($id);
            if ($ok && !$doc['comprador_id'] && $doc['tipo'] === 'contrato') pv_omie_agendar($id);   // contrato assinado conferido: os compradores que faltam entram no Omie
            if (!$ok) pv_hist($id, 'documento', 'Recusou ' . $doc['nome_original'] . ' (' . $doc['tipo'] . '): ' . $motivo, $u);
            pv_json(pv_estado($id, $u));

        case 'zapsign_enviar':
        case 'zapsign_atualizar':
            require_once __DIR__ . '/lib/ZapSign.php'; require_once __DIR__ . '/lib/Pdfs.php';
            $qual = (string)($in['doc'] ?? ''); $cid = (int)($in['comprador'] ?? 0);
            if (!in_array($qual, ['proposta', 'pre_analise', 'termo_quitacao', 'termo_ir', 'contrato', 'ficha_visita'], true)) pv_json(['ok' => false, 'erro' => 'Documento desconhecido.'], 400);
            $doProc = in_array($qual, ['proposta', 'contrato', 'ficha_visita'], true);            // documento do processo (não de um comprador)
            $comps = pv_compradores($id); $comp = null;
            foreach ($comps as $x) if ((int)$x['id'] === $cid) $comp = $x;
            if (!$doProc && !$comp) pv_json(['ok' => false, 'erro' => 'Comprador não encontrado.'], 404);
            if ($doProc) $cid = 0;
            $chave = $qual === 'ficha_visita' ? 'ficha_visita_0' : $qual . ($doProc ? '_v' . (int)$proc['versao'] : '_' . $cid);
            $d = $proc['dados']; $d['zapsign'] = is_array($d['zapsign'] ?? null) ? $d['zapsign'] : [];
            $z = ZapSign::doConfig();
            if ($acao === 'zapsign_enviar') {
                if ((int)($in['rev'] ?? 0) !== (int)$proc['rev']) throw new RuntimeException('rev');       // confere ANTES de criar o documento na ZapSign, para não deixar envio órfão
                if (!empty($d['zapsign'][$chave]) && ($d['zapsign'][$chave]['status'] ?? '') !== 'refused') pv_json(['ok' => false, 'erro' => 'Este documento já foi enviado para assinatura.'], 400);
                $quem = $doProc ? $comps : [$comp];
                $pk = ['pre' => [], 'ficha' => false];
                if ($qual === 'ficha_visita') {
                    if (!Roteiro::visitas($d)) pv_json(['ok' => false, 'erro' => 'Informe na aba Proposta o imóvel apresentado ao cliente.'], 400);
                    foreach (Roteiro::visitas($d) as $vx) if (trim((string)($vx['desc'] ?? '')) === '' || (string)($vx['data'] ?? '') === '') pv_json(['ok' => false, 'erro' => 'Cada imóvel precisa da descrição e da data do atendimento.'], 400);
                }
                if ($qual === 'proposta') {
                    $pk = pv_pacote($proc, $comps, pv_documentos($id));
                    $conf = Roteiro::conferencias($proc, $d, array_map(fn($c) => ['id' => (int)$c['id'], 'nome' => (string)$c['nome'], 'resp' => $c['resp'], 'concluido' => !empty($c['concluido_em'])], $comps), pv_docs_tipos(pv_documentos($id)), pv_docs_sem_conferir(pv_documentos($id)));
                    if (!Roteiro::liberado($conf)) pv_json(['ok' => false, 'erro' => 'A proposta ainda tem pendências na conferência.'], 400);
                }
                $sig = []; $pdfContrato = null;
                if ($qual === 'contrato') {                     // o PDF é o que o jurídico devolveu; assinam compradores, vendedor e Imobiliária Camargo
                    if (!in_array($proc['status'], ['juridico', 'aceito'], true)) pv_json(['ok' => false, 'erro' => 'O contrato só vai para assinatura depois do aceite do construtor.'], 400);
                    $mn = null; foreach (array_reverse(pv_documentos($id)[0]['contrato_minuta'] ?? []) as $x) if (($x['conferencia'] ?? null) !== 'recusado') { $mn = $x; break; }
                    if (!$mn) pv_json(['ok' => false, 'erro' => 'Suba primeiro o contrato que o jurídico enviou (PDF).'], 400);
                    if (($mn['conferencia'] ?? null) !== 'ok') pv_json(['ok' => false, 'erro' => 'Abra o contrato na aba Documentos e marque como conferido antes de enviar para assinatura.'], 400);
                    [$sc, $falta] = pv_contrato_signatarios($proc, $comps);
                    if ($falta) pv_json(['ok' => false, 'erro' => 'Falta para enviar: ' . implode('; ', $falta) . '.'], 400);
                    $cf = $d['contrato_conf'] ?? null; $div = $cf && (int)$cf['doc'] === (int)$mn['id'] ? count(array_filter((array)$cf['itens'], fn($i) => !$i['ok'])) : -1;
                    if (($div !== 0 || !empty($cf['sem_texto'])) && empty($in['ciente'])) pv_json(['ok' => false, 'confirmar' => true, 'erro' => !empty($cf['sem_texto']) || $div < 0 ? 'O portal não conseguiu ler o texto deste contrato, então ele não foi conferido com a proposta.' : 'A conferência não encontrou ' . $div . ' dado(s) da proposta no contrato.'], 409);
                    $sig = $sc; $pdfContrato = (string)file_get_contents(pv_data_dir() . '/' . $id . '/' . basename((string)$mn['arquivo']));
                }
                foreach ($qual === 'contrato' ? [] : $quem as $c) {
                    $r = $c['resp']; $nomeC = Roteiro::nomeComprador($r, (string)$c['nome']);
                    if (empty($c['concluido_em']) && $qual !== 'ficha_visita') pv_json(['ok' => false, 'erro' => "$nomeC ainda não concluiu o roteiro."], 400);
                    if (empty($r['C14'])) pv_json(['ok' => false, 'erro' => "Falta o e-mail de $nomeC."], 400);
                    $pj = strlen((string)($r['C1'] ?? '')) === 14;
                    $sig[] = ['nome' => $pj ? (string)($r['J3'] ?? $nomeC) : $nomeC, 'email' => (string)$r['C14'], 'celular' => (string)($r['C13'] ?? ''), 'cpf' => $pj ? (string)($r['J4'] ?? '') : (string)($r['C1'] ?? '')];
                }
                $pdf = match ($qual) { 'contrato' => $pdfContrato, 'proposta' => Pdfs::pacote($proc, $comps, $pk['pre'], $pk['ficha'], false), 'ficha_visita' => Pdfs::fichaVisita($proc, $comps), 'pre_analise' => Pdfs::preAnalise($proc, $comp), 'termo_quitacao' => Pdfs::termoQuitacao($proc, $comp), default => Pdfs::termoIr($proc, $comp) };
                $rot = ['contrato' => 'Contrato', 'ficha_visita' => 'Ficha de visita', 'proposta' => 'Proposta' . ($pk['pre'] ? ($pk['ficha'] ? ', pré-análise e ficha de visita' : ' e pré-análise') : ($pk['ficha'] ? ' e ficha de visita' : '')), 'pre_analise' => 'Pré-análise', 'termo_quitacao' => 'Termo de quitação de restrição', 'termo_ir' => 'Termo de ciência de IR'][$qual];
                $nomes = implode(' e ', array_map(fn($c) => Roteiro::nomeComprador($c['resp'], (string)$c['nome']), $quem));
                $res = $z->criar("$rot - $nomes - " . $proc['obra'], $pdf, $sig, 'pv' . $id . '-' . $chave);
                if (empty($res['token'])) throw new RuntimeException('A ZapSign não devolveu o identificador do documento.');
                $d['zapsign'][$chave] = ['token' => (string)$res['token'], 'status' => (string)($res['status'] ?? 'pending'), 'doc' => $qual, 'pacote' => $pk, 'comprador' => $cid ?: null, 'por' => (string)$u['nome'], 'em' => pv_agora(),
                    'signers' => array_map(fn($s) => ['nome' => (string)($s['name'] ?? ''), 'status' => (string)($s['status'] ?? ''), 'link' => (string)($s['sign_url'] ?? '')], (array)($res['signers'] ?? []))];
                pv_gravar($proc, (int)($in['rev'] ?? 0), $d, $u);
                pv_hist($id, 'assinatura', "Enviou para assinatura na ZapSign: $rot ($nomes)", $u);
            } else {
                $reg = $d['zapsign'][$chave] ?? null;
                if (!$reg) pv_json(['ok' => false, 'erro' => 'Este documento ainda não foi enviado para assinatura.'], 400);
                $res = $z->detalhar((string)$reg['token']);
                $reg['status'] = (string)($res['status'] ?? $reg['status']);
                $reg['signers'] = array_map(fn($s) => ['nome' => (string)($s['name'] ?? ''), 'status' => (string)($s['status'] ?? ''), 'link' => (string)($s['sign_url'] ?? '')], (array)($res['signers'] ?? []));
                if ($reg['status'] === 'signed' && empty($reg['guardado']) && !empty($res['signed_file'])) {
                    $bytes = ZapSign::baixar((string)$res['signed_file']);
                    $tmp = tempnam(sys_get_temp_dir(), 'pvz'); file_put_contents($tmp, $bytes);
                    $GLOBALS['PV_TESTE'] = true;                 // o arquivo vem da ZapSign, não de um upload do navegador
                    try { pv_guardar_upload($id, $doProc ? null : $cid, $qual, ['error' => UPLOAD_ERR_OK, 'size' => strlen($bytes), 'tmp_name' => $tmp, 'name' => $qual . '-assinado.pdf'], 'ZapSign', 'ok'); }
                    finally { unset($GLOBALS['PV_TESTE']); @unlink($tmp); }
                    // pacote: o mesmo arquivo assinado vale como pré-análise de cada comprador incluído e como ficha de visita
                    $extra = []; foreach ((array)($reg['pacote']['pre'] ?? []) as $pc) $extra[] = [(int)$pc, 'pre_analise'];
                    if (!empty($reg['pacote']['ficha'])) $extra[] = [null, 'ficha_visita'];
                    foreach ($qual === 'proposta' ? $extra : [] as [$pc, $tp]) {
                        $tmp = tempnam(sys_get_temp_dir(), 'pvz'); file_put_contents($tmp, $bytes); $GLOBALS['PV_TESTE'] = true;
                        try { pv_guardar_upload($id, $pc, $tp, ['error' => UPLOAD_ERR_OK, 'size' => strlen($bytes), 'tmp_name' => $tmp, 'name' => $tp . '-assinado-com-a-proposta.pdf'], 'ZapSign', 'ok'); }
                        catch (Throwable $e) { error_log('processo-venda/pacote: ' . $e->getMessage()); }
                        finally { unset($GLOBALS['PV_TESTE']); @unlink($tmp); }
                    }
                    $reg['guardado'] = pv_agora();
                    pv_hist($id, 'assinatura', 'Documento assinado recebido da ZapSign: ' . $qual, $u);
                }
                $d['zapsign'][$chave] = $reg;
                pv_gravar($proc, (int)($in['rev'] ?? 0), $d, $u);
                if (!empty($reg['guardado'])) { pv_drive_agendar($id); if ($qual === 'contrato') pv_omie_agendar($id); }   // contrato assinado: Drive e cadastro no Omie
            }
            pv_json(pv_estado($id, $u));

        case 'omie_cadastrar':                     // "tentar de novo" do cadastro dos compradores no Omie
            if (!pv_omie_carregar()) pv_json(['ok' => false, 'erro' => 'O Omie não está configurado neste portal.'], 400);
            [$nv, $ja, $er] = pv_omie_cadastrar_compradores($id);
            pv_json(['aviso' => $er ? 'Ainda houve erro em ' . $er . ' cadastro(s): veja no cartão do comprador.' : ''] + pv_estado($id, $u));

        case 'drive_copiar':                       // "tentar de novo": roda agora e mostra o erro, se houver
            if (pv_config('drive_pasta') === '') pv_json(['ok' => false, 'erro' => 'A pasta dos processos no Drive ainda não foi cadastrada (Configurações).'], 400);
            if (!pv_drive_ativo($proc)) pv_json(['ok' => false, 'erro' => 'A cópia no Drive começa quando o construtor aceita a proposta.'], 400);
            @set_time_limit(300);
            pv_drive_sincronizar($id);
            pv_json(pv_estado($id, $u));

        case 'concluir':
            if ($proc['status'] !== 'juridico') pv_json(['ok' => false, 'erro' => 'Só dá para concluir depois de pedir o contrato.'], 400);
            $val = pv_docs_validos(pv_documentos($id)[0] ?? []);
            if (empty($val['contrato'])) pv_json(['ok' => false, 'erro' => 'Suba o contrato assinado na aba Documentos antes de concluir.'], 400);
            pv_gravar($proc, (int)($in['rev'] ?? 0), $proc['dados'], $u, ['status' => 'concluido']);
            pv_hist($id, 'concluiu', 'Processo concluído', $u);
            pv_drive_agendar($id);
            pv_omie_agendar($id);
            pv_json(pv_estado($id, $u));

        case 'zapsign_cancelar':
            // só a proposta: é ela que trava a edição. Tira o registro do portal e tenta excluir o documento na ZapSign.
            $chave = 'proposta_v' . (int)$proc['versao']; $d = $proc['dados']; $reg = $d['zapsign'][$chave] ?? null;
            if (!$reg) pv_json(['ok' => false, 'erro' => 'Esta proposta não foi enviada para assinatura.'], 400);
            if (($reg['status'] ?? '') === 'signed') pv_json(['ok' => false, 'erro' => 'A proposta já foi assinada. Para mudar valores agora, registre uma contraproposta: ela abre a versão seguinte.'], 400);
            $naZap = false;
            try { require_once __DIR__ . '/lib/ZapSign.php'; ZapSign::doConfig()->excluir((string)$reg['token']); $naZap = true; } catch (Throwable $e) { error_log('processo-venda/zapsign excluir: ' . $e->getMessage()); }
            $d['zapsign_cancelados'][] = $reg + ['cancelado_por' => (string)$u['nome'], 'cancelado_em' => pv_agora()];
            unset($d['zapsign'][$chave]);
            pv_gravar($proc, (int)($in['rev'] ?? 0), $d, $u);
            pv_hist($id, 'assinatura', 'Cancelou o envio da proposta para assinatura' . ($naZap ? '' : ' (o documento NÃO pôde ser excluído na ZapSign: exclua lá para o cliente não assinar a versão antiga)'), $u);
            pv_json(['aviso' => $naZap ? '' : 'O envio foi cancelado no portal, mas não consegui excluir o documento na ZapSign. Exclua-o no painel da ZapSign para o cliente não assinar a versão antiga.'] + pv_estado($id, $u));

        case 'aceite':
            $resp = (string)($in['resposta'] ?? ''); $obs = mb_substr(trim((string)($in['obs'] ?? '')), 0, 500);
            if (!isset(Roteiro::ACEITE[$resp])) pv_json(['ok' => false, 'erro' => 'Escolha a resposta do construtor.'], 400);
            if ($proc['status'] !== 'aberto') pv_json(['ok' => false, 'erro' => 'A resposta do construtor para esta versão já foi registrada (' . pv_status_rotulo($proc['status']) . ').'], 409);
            if ($resp === 'aceita' && empty($in['ciente'])) {
                $cmp = pv_compradores($id); $dcs = pv_documentos($id);
                $blq = array_values(array_filter(Roteiro::conferencias($proc, $proc['dados'], array_map(fn($c) => ['id' => (int)$c['id'], 'nome' => (string)$c['nome'], 'resp' => $c['resp'], 'concluido' => !empty($c['concluido_em'])], $cmp), pv_docs_tipos($dcs), pv_docs_sem_conferir($dcs)), fn($c) => $c['nivel'] === 'bloqueia'));
                if ($blq) pv_json(['ok' => false, 'confirmar' => true, 'erro' => 'A proposta ainda tem ' . count($blq) . ' pendência' . (count($blq) > 1 ? 's' : '') . ' que bloqueia' . (count($blq) > 1 ? 'm' : '') . ' a assinatura: ' . implode(' ', array_map(fn($c) => $c['msg'], array_slice($blq, 0, 3)))], 409);
            }
            if ($resp === 'recusada' && $obs === '') pv_json(['ok' => false, 'erro' => 'Escreva o motivo da recusa.'], 400);
            $d = $proc['dados']; $col = [];
            $d['aceites'] = is_array($d['aceites'] ?? null) ? $d['aceites'] : [];
            $d['aceites'][] = ['versao' => (int)$proc['versao'], 'resposta' => $resp, 'obs' => $obs, 'por' => (string)$u['nome'], 'em' => pv_agora()];
            if ($resp === 'aceita') $col['status'] = 'aceito';
            elseif ($resp === 'recusada') $col['status'] = 'recusado';
            else { $col['status'] = 'aberto'; $col['versao'] = (int)$proc['versao'] + 1; $d['V11'] = []; }   // contraproposta: nova versão, valores copiados, conferência refeita
            pv_gravar($proc, (int)($in['rev'] ?? 0), $d, $u, $col);
            if ($resp === 'aceita') pv_drive_agendar($id);
            pv_hist($id, 'aceite', 'Resposta do construtor: ' . Roteiro::ACEITE[$resp] . ($obs !== '' ? ' — ' . $obs : ''), $u);
            pv_json(pv_estado($id, $u));

        case 'pedir_contrato':
            if ($proc['status'] !== 'aceito' && $proc['status'] !== 'juridico') pv_json(['ok' => false, 'erro' => 'Registre antes o aceite do construtor.'], 400);
            $pend = Roteiro::pendenciasProtocolo($proc['dados']);
            if ($pend) pv_json(['ok' => false, 'erro' => 'Faltam dados para o protocolo: ' . implode(', ', $pend) . '.'], 400);
            $d = $proc['dados']; $d['pedido_contrato'] = ['por' => (string)$u['nome'], 'em' => pv_agora()];
            pv_gravar($proc, (int)($in['rev'] ?? 0), $d, $u, ['status' => 'juridico']);
            pv_hist($id, 'juridico', 'Pediu o contrato ao jurídico', $u);
            pv_drive_agendar($id);
            pv_json(pv_estado($id, $u));

        case 'enviar_juridico':                    // e-mail ao jurídico com protocolo, proposta e documentos anexados
            if ($proc['status'] !== 'juridico') pv_json(['ok' => false, 'erro' => 'Marque antes o contrato como pedido.'], 400);
            $para = array_filter(array_map('trim', explode(',', pv_config('juridico_email'))));
            if (!$para) pv_json(['ok' => false, 'erro' => 'O e-mail do jurídico ainda não foi cadastrado (Configurações).'], 400);
            $cmp = pv_compradores($id); @set_time_limit(120);
            [$anexos, $fora] = pv_juridico_anexos($proc, $cmp);
            $nomes = implode(' e ', array_map(fn($c) => Roteiro::nomeComprador($c['resp'], (string)$c['nome']), $cmp));
            pv_email_enviar($para, array_filter(array_map('trim', explode(',', pv_config('interno_email')))), 'Pedido de contrato — ' . $nomes . ' — ' . $proc['obra'],
                pv_juridico_texto($proc, $cmp, $anexos, $fora, $u), $anexos, pv_email_do_usuario($u));
            $d = $proc['dados']; $d['pedido_email'] = ['por' => (string)$u['nome'], 'em' => pv_agora(), 'para' => implode(', ', $para), 'anexos' => array_column($anexos, 'nome'), 'fora' => $fora];
            pv_gravar($proc, (int)($in['rev'] ?? 0), $d, $u);
            pv_hist($id, 'juridico', 'Enviou o pedido de contrato por e-mail ao jurídico (' . count($anexos) . ' anexos' . ($fora ? ', ' . count($fora) . ' não couberam' : '') . ')', $u);
            pv_json(['aviso' => $fora ? 'E-mail enviado, mas ' . count($fora) . ' arquivo(s) não couberam: envie à parte.' : ''] + pv_estado($id, $u));

        case 'contrato_conferir':                  // refaz a conferência do contrato (depois de corrigir a proposta ou de subir outro arquivo)
            if (!pv_contrato_conferir_e_gravar($proc, $u)) pv_json(['ok' => false, 'erro' => 'Suba primeiro o contrato que o jurídico enviou (PDF).'], 400);
            pv_json(pv_estado($id, $u));

        case 'cancelar':
            $motivo = mb_substr(trim((string)($in['motivo'] ?? '')), 0, 300);
            if ($motivo === '') pv_json(['ok' => false, 'erro' => 'Escreva o motivo.'], 400);
            pv_gravar($proc, (int)($in['rev'] ?? 0), ['cancelado' => ['motivo' => $motivo, 'antes' => $proc['status']]] + $proc['dados'], $u, ['status' => 'cancelado']);
            pv_hist($id, 'cancelou', $motivo, $u);
            pv_drive_marcar_cancelada($id, true);
            pv_json(pv_estado($id, $u));

        case 'excluir':                            // só admin: apaga de vez um processo aberto por engano ou de teste
            if (!is_admin($u)) pv_json(['ok' => false, 'erro' => 'Só um administrador pode excluir um processo. Para tirar da lista, cancele-o.'], 403);
            if (trim((string)($in['confirmar'] ?? '')) !== 'EXCLUIR') pv_json(['ok' => false, 'erro' => 'Para confirmar, digite EXCLUIR (em maiúsculas).'], 400);
            $zs = (array)($proc['dados']['zapsign'] ?? []);
            $assinado = $proc['status'] === 'concluido';
            foreach ($zs as $z) if (($z['status'] ?? '') === 'signed') $assinado = true;
            foreach (pv_documentos($id) as $porTipo) foreach ($porTipo as $ls) foreach ($ls as $dc) if ($dc['enviado_por'] === 'ZapSign') $assinado = true;
            if ($assinado) pv_json(['ok' => false, 'erro' => 'Este processo está concluído ou já tem documento assinado pela ZapSign: ele não pode ser excluído, para o registro da venda não se perder. Use "Cancelar o processo": ele sai da lista principal.'], 409);
            $avisos = [];
            foreach ($zs as $ch => $z) if (!empty($z['token'])) {       // envio ainda sem assinatura: derruba o link para o cliente não assinar um processo que não existe mais
                try { ZapSign::doConfig()->excluir((string)$z['token']); } catch (Throwable $e) { $avisos[] = 'Não consegui cancelar na ZapSign o envio "' . $ch . '": cancele por lá.'; }
            }
            $nomes = implode(' e ', array_map(fn($c) => Roteiro::nomeComprador($c['resp'], (string)$c['nome']), pv_compradores($id)));
            $dr = pv_drive_estado($id);
            if (!empty($dr['dados']['pasta'])) $avisos[] = 'A pasta deste processo no Google Drive não foi apagada: remova por lá, se quiser.';
            $detalhe = 'Processo #' . $id . ' — ' . ($nomes ?: 'sem comprador') . ' · ' . $proc['obra'] . ' (' . pv_status_rotulo($proc['status']) . ')' . (trim((string)($in['motivo'] ?? '')) !== '' ? ' · motivo: ' . mb_substr(trim((string)$in['motivo']), 0, 200) : '');
            pv_excluidos_registrar($detalhe, $u);                     // registra antes de apagar: se o registro falhar, nada é apagado
            foreach (pv_documentos($id) as $porTipo) foreach ($porTipo as $ls) foreach ($ls as $dc) pv_apagar_documento($dc);
            $dir = pv_data_dir() . '/' . $id; if (is_dir($dir)) { foreach (glob($dir . '/*') ?: [] as $f) @unlink($f); @rmdir($dir); }
            $pdo = db(); $pdo->beginTransaction();
            try {
                foreach (['pv_documentos', 'pv_compradores', 'pv_historico', 'pv_drive'] as $tb) $pdo->prepare("DELETE FROM $tb WHERE processo_id = ?")->execute([$id]);
                $pdo->prepare('DELETE FROM pv_processos WHERE id = ?')->execute([$id]);
                $pdo->commit();
            } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
            pv_json(['ok' => true, 'excluido' => true, 'avisos' => $avisos]);

        case 'reabrir':
            if (!in_array($proc['status'], ['cancelado', 'recusado'], true)) pv_json(['ok' => false, 'erro' => 'Este processo não está encerrado.'], 400);
            pv_gravar($proc, (int)($in['rev'] ?? 0), $proc['dados'], $u, ['status' => 'aberto']);
            pv_hist($id, 'reabriu', null, $u);
            pv_drive_marcar_cancelada($id, false);
            pv_json(pv_estado($id, $u));
    }
    pv_json(['ok' => false, 'erro' => 'Ação desconhecida.'], 400);
} catch (RuntimeException $e) {
    if ($e->getMessage() === 'rev') pv_json(['ok' => false, 'erro' => 'Outra pessoa alterou este processo. Recarregue a página para ver a versão atual.', 'recarregar' => true], 409);
    pv_json(['ok' => false, 'erro' => $e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('processo-venda/api: ' . $e->getMessage());
    pv_json(['ok' => false, 'erro' => 'Algo deu errado: ' . $e->getMessage()], 500);
}
