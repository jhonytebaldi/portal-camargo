<?php
/* =====================================================================
   processo-venda/api.php — API das telas do corretor (login + CSRF).
   Entrada JSON (ou multipart no upload). Toda resposta devolve o estado
   completo do processo, já com conferências e checklist recalculados.

   Ações: estado | salvar | robust | add_comprador | remover_comprador |
          novo_link | conferir | upload | apagar_doc | revisar_doc |
          zapsign_enviar | zapsign_atualizar | aceite | pedir_contrato |
          cancelar | reabrir
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/api-estado.inc.php';

$tipo = $_SERVER['CONTENT_TYPE'] ?? '';
$in = str_starts_with($tipo, 'application/json') ? (json_decode((string)file_get_contents('php://input'), true) ?: []) : $_POST;
$acao = (string)($in['acao'] ?? ($_GET['acao'] ?? 'estado'));
$id = (int)($in['id'] ?? ($_GET['id'] ?? 0));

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
            $d = pv_limpar_patch($patch, $proc['dados']);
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
            if (isset($patch['R'])) pv_obra_salvar((string)($col['obra'] ?? $proc['obra']), (array)($d['R'] ?? []));
            pv_json(pv_estado($id, $u));

        case 'add_comprador':
            $nome = mb_substr(trim((string)($in['nome'] ?? '')), 0, 160); $cel = Roteiro::digitos((string)($in['celular'] ?? ''));
            if (mb_strlen($nome) < 3) pv_json(['ok' => false, 'erro' => 'Digite o nome completo do comprador.'], 400);
            if (strlen($cel) < 10 || strlen($cel) > 11) pv_json(['ok' => false, 'erro' => 'Digite o celular com DDD.'], 400);
            $n = count(pv_compradores($id));
            if ($n >= 6) pv_json(['ok' => false, 'erro' => 'Limite de 6 compradores por processo.'], 400);
            pv_add_comprador($id, $nome, $cel, $n + 1);
            pv_hist($id, 'comprador', 'Incluiu o comprador ' . $nome, $u);
            pv_json(pv_estado($id, $u));

        case 'remover_comprador':
        case 'novo_link':
        case 'conferir':
            $st = db()->prepare('SELECT * FROM pv_compradores WHERE id = ? AND processo_id = ?'); $st->execute([(int)($in['comprador'] ?? 0), $id]);
            $c = $st->fetch();
            if (!$c) pv_json(['ok' => false, 'erro' => 'Comprador não encontrado.'], 404);
            if ($acao === 'remover_comprador') {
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
            pv_guardar_upload($id, $cid ?: null, $tp, $_FILES['arquivo'], (string)$u['nome'], 'ok');
            pv_json(pv_estado($id, $u));

        case 'apagar_doc':
            $st = db()->prepare('SELECT * FROM pv_documentos WHERE id = ? AND processo_id = ?'); $st->execute([(int)($in['doc'] ?? 0), $id]);
            $doc = $st->fetch();
            if (!$doc) pv_json(['ok' => false, 'erro' => 'Arquivo não encontrado.'], 404);
            pv_apagar_documento($doc);
            pv_hist($id, 'documento', 'Apagou o arquivo ' . $doc['nome_original'] . ' (' . $doc['tipo'] . ')', $u);
            pv_json(pv_estado($id, $u));

        case 'revisar_doc':
            $st = db()->prepare('SELECT * FROM pv_documentos WHERE id = ? AND processo_id = ?'); $st->execute([(int)($in['doc'] ?? 0), $id]);
            $doc = $st->fetch();
            if (!$doc) pv_json(['ok' => false, 'erro' => 'Arquivo não encontrado.'], 404);
            $ok = !empty($in['ok']); $motivo = mb_substr(trim((string)($in['motivo'] ?? '')), 0, 200);
            if (!$ok && $motivo === '') pv_json(['ok' => false, 'erro' => 'Diga ao cliente o que há de errado (por exemplo: foto borrada).'], 400);
            db()->prepare('UPDATE pv_documentos SET conferencia = ?, conferido_por = ?, motivo = ? WHERE id = ?')->execute([$ok ? 'ok' : 'recusado', (string)$u['nome'], $ok ? null : $motivo, (int)$doc['id']]);
            if (!$ok) pv_hist($id, 'documento', 'Recusou ' . $doc['nome_original'] . ' (' . $doc['tipo'] . '): ' . $motivo, $u);
            pv_json(pv_estado($id, $u));

        case 'zapsign_enviar':
        case 'zapsign_atualizar':
            require_once __DIR__ . '/lib/ZapSign.php'; require_once __DIR__ . '/lib/Pdfs.php';
            $qual = (string)($in['doc'] ?? ''); $cid = (int)($in['comprador'] ?? 0);
            if (!in_array($qual, ['proposta', 'pre_analise', 'termo_quitacao', 'termo_ir'], true)) pv_json(['ok' => false, 'erro' => 'Documento desconhecido.'], 400);
            $comps = pv_compradores($id); $comp = null;
            foreach ($comps as $x) if ((int)$x['id'] === $cid) $comp = $x;
            if ($qual !== 'proposta' && !$comp) pv_json(['ok' => false, 'erro' => 'Comprador não encontrado.'], 404);
            $chave = $qual . ($qual === 'proposta' ? '_v' . (int)$proc['versao'] : '_' . $cid);
            $d = $proc['dados']; $d['zapsign'] = is_array($d['zapsign'] ?? null) ? $d['zapsign'] : [];
            $z = ZapSign::doConfig();
            if ($acao === 'zapsign_enviar') {
                if (!empty($d['zapsign'][$chave]) && ($d['zapsign'][$chave]['status'] ?? '') !== 'refused') pv_json(['ok' => false, 'erro' => 'Este documento já foi enviado para assinatura.'], 400);
                $quem = $qual === 'proposta' ? $comps : [$comp];
                if ($qual === 'proposta') {
                    $conf = Roteiro::conferencias($proc, $d, array_map(fn($c) => ['id' => (int)$c['id'], 'nome' => (string)$c['nome'], 'resp' => $c['resp']], $comps), pv_docs_tipos(pv_documentos($id)), pv_docs_sem_conferir(pv_documentos($id)));
                    if (!Roteiro::liberado($conf)) pv_json(['ok' => false, 'erro' => 'A proposta ainda tem pendências na conferência.'], 400);
                }
                $sig = [];
                foreach ($quem as $c) {
                    $r = $c['resp']; $nomeC = Roteiro::nomeComprador($r, (string)$c['nome']);
                    if (empty($c['concluido_em'])) pv_json(['ok' => false, 'erro' => "$nomeC ainda não concluiu o roteiro."], 400);
                    if (empty($r['C14'])) pv_json(['ok' => false, 'erro' => "Falta o e-mail de $nomeC."], 400);
                    $pj = strlen((string)($r['C1'] ?? '')) === 14;
                    $sig[] = ['nome' => $pj ? (string)($r['J3'] ?? $nomeC) : $nomeC, 'email' => (string)$r['C14'], 'celular' => (string)($r['C13'] ?? ''), 'cpf' => $pj ? (string)($r['J4'] ?? '') : (string)($r['C1'] ?? '')];
                }
                $pdf = match ($qual) { 'proposta' => Pdfs::proposta($proc, $comps, false), 'pre_analise' => Pdfs::preAnalise($proc, $comp), 'termo_quitacao' => Pdfs::termoQuitacao($proc, $comp), default => Pdfs::termoIr($proc, $comp) };
                $rot = ['proposta' => 'Proposta', 'pre_analise' => 'Pré-análise', 'termo_quitacao' => 'Termo de quitação de restrição', 'termo_ir' => 'Termo de ciência de IR'][$qual];
                $nomes = implode(' e ', array_map(fn($c) => Roteiro::nomeComprador($c['resp'], (string)$c['nome']), $quem));
                $res = $z->criar("$rot - $nomes - " . $proc['obra'], $pdf, $sig, 'pv' . $id . '-' . $chave);
                if (empty($res['token'])) throw new RuntimeException('A ZapSign não devolveu o identificador do documento.');
                $d['zapsign'][$chave] = ['token' => (string)$res['token'], 'status' => (string)($res['status'] ?? 'pending'), 'doc' => $qual, 'comprador' => $cid ?: null, 'por' => (string)$u['nome'], 'em' => pv_agora(),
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
                    try { pv_guardar_upload($id, $qual === 'proposta' ? null : $cid, $qual, ['error' => UPLOAD_ERR_OK, 'size' => strlen($bytes), 'tmp_name' => $tmp, 'name' => $qual . '-assinado.pdf'], 'ZapSign', 'ok'); }
                    finally { unset($GLOBALS['PV_TESTE']); @unlink($tmp); }
                    $reg['guardado'] = pv_agora();
                    pv_hist($id, 'assinatura', 'Documento assinado recebido da ZapSign: ' . $qual, $u);
                }
                $d['zapsign'][$chave] = $reg;
                pv_gravar($proc, (int)($in['rev'] ?? 0), $d, $u);
            }
            pv_json(pv_estado($id, $u));

        case 'drive_copiar':
            if (pv_config('drive_pasta') === '') pv_json(['ok' => false, 'erro' => 'A pasta dos processos no Drive ainda não foi cadastrada (Configurações).'], 400);
            require_once dirname(__DIR__) . '/capa-financeira/_comum.php'; require_once __DIR__ . '/lib/Pdfs.php';
            @set_time_limit(180);
            $comps = pv_compradores($id); $docs = pv_documentos($id); $d = $proc['dados'];
            $nomes = implode(' e ', array_map(fn($c) => Roteiro::nomeComprador($c['resp'], (string)$c['nome']), $comps));
            $drv = is_array($d['drive'] ?? null) ? $d['drive'] : ['arquivos' => []];
            $ano = CfDrive::garantirPasta(pv_config('drive_pasta'), date('Y', strtotime((string)$proc['criado_em'])));
            $pasta = CfDrive::garantirPasta($ano, mb_strtoupper($nomes) . ' - ' . $proc['obra'] . ($proc['unidade'] !== '' ? ' un ' . $proc['unidade'] : ''));
            $limpo = fn(string $s) => trim(preg_replace('/[^\p{L}\p{N} ._()-]+/u', ' ', $s) ?? '');
            $manda = function (string $chave, string $nome, string $mime, string $bytes) use (&$drv, $pasta) { $drv['arquivos'][$chave] = CfDrive::enviarArquivo($pasta, $nome, $mime, $bytes, $drv['arquivos'][$chave] ?? null); };
            $n = 0;
            // PDFs montados pelo portal (sempre na versão atual)
            $manda('pdf_capa', '00 Capa CPV.pdf', 'application/pdf', Pdfs::capa($proc, $comps, $docs)); $n++;
            $manda('pdf_proposta', '01 Proposta (gerada pelo portal).pdf', 'application/pdf', Pdfs::proposta($proc, $comps, false)); $n++;
            if (in_array($proc['status'], ['aceito', 'juridico', 'concluido'], true)) { $manda('pdf_protocolo', '02 Protocolo de contrato.pdf', 'application/pdf', Pdfs::protocolo($proc, $comps, false)); $n++; }
            // arquivos recebidos e não recusados: só os que ainda não foram copiados
            $rot = [];
            foreach ($comps as $c) foreach (Roteiro::documentosComprador($proc, $c['resp'], true) as $i) $rot[(int)$c['id']][$i['tipo']] = $i['nome'] . ' - ' . Roteiro::nomeComprador($c['resp'], (string)$c['nome']);
            foreach (Roteiro::documentosProcesso($proc, ['V10' => 'sim'] + $d) as $i) $rot[0][$i['tipo']] = $i['nome'];
            foreach ($docs as $cid => $porTipo) foreach ($porTipo as $tp => $ls) { $k = 0; foreach ($ls as $x) {
                if (($x['conferencia'] ?? null) === 'recusado') continue; $k++;
                if (isset($drv['arquivos']['doc_' . $x['id']])) continue;
                $arq = pv_data_dir() . '/' . $id . '/' . basename((string)$x['arquivo']); if (!is_file($arq)) continue;
                $manda('doc_' . $x['id'], $limpo(($rot[$cid][$tp] ?? $tp) . ($k > 1 ? ' ' . $k : '')) . '.' . pathinfo($arq, PATHINFO_EXTENSION), (string)$x['mime'], (string)file_get_contents($arq)); $n++;
            } }
            $drv['pasta'] = $pasta; $drv['em'] = pv_agora(); $drv['por'] = (string)$u['nome'];
            $d['drive'] = $drv;
            pv_gravar($proc, (int)($in['rev'] ?? 0), $d, $u);
            pv_hist($id, 'drive', "Copiou o processo para o Drive ($n arquivos enviados ou atualizados)", $u);
            pv_json(pv_estado($id, $u));

        case 'aceite':
            $resp = (string)($in['resposta'] ?? ''); $obs = mb_substr(trim((string)($in['obs'] ?? '')), 0, 500);
            if (!isset(Roteiro::ACEITE[$resp])) pv_json(['ok' => false, 'erro' => 'Escolha a resposta do construtor.'], 400);
            if ($resp === 'recusada' && $obs === '') pv_json(['ok' => false, 'erro' => 'Escreva o motivo da recusa.'], 400);
            $d = $proc['dados']; $col = [];
            $d['aceites'] = is_array($d['aceites'] ?? null) ? $d['aceites'] : [];
            $d['aceites'][] = ['versao' => (int)$proc['versao'], 'resposta' => $resp, 'obs' => $obs, 'por' => (string)$u['nome'], 'em' => pv_agora()];
            if ($resp === 'aceita') $col['status'] = 'aceito';
            elseif ($resp === 'recusada') $col['status'] = 'recusado';
            else { $col['status'] = 'aberto'; $col['versao'] = (int)$proc['versao'] + 1; $d['V11'] = []; }   // contraproposta: nova versão, valores copiados, conferência refeita
            pv_gravar($proc, (int)($in['rev'] ?? 0), $d, $u, $col);
            pv_hist($id, 'aceite', 'Resposta do construtor: ' . Roteiro::ACEITE[$resp] . ($obs !== '' ? ' — ' . $obs : ''), $u);
            pv_json(pv_estado($id, $u));

        case 'pedir_contrato':
            if ($proc['status'] !== 'aceito' && $proc['status'] !== 'juridico') pv_json(['ok' => false, 'erro' => 'Registre antes o aceite do construtor.'], 400);
            $pend = Roteiro::pendenciasProtocolo($proc['dados']);
            if ($pend) pv_json(['ok' => false, 'erro' => 'Faltam dados para o protocolo: ' . implode(', ', $pend) . '.'], 400);
            $d = $proc['dados']; $d['pedido_contrato'] = ['por' => (string)$u['nome'], 'em' => pv_agora()];
            pv_gravar($proc, (int)($in['rev'] ?? 0), $d, $u, ['status' => 'juridico']);
            pv_hist($id, 'juridico', 'Pediu o contrato ao jurídico', $u);
            pv_json(pv_estado($id, $u));

        case 'cancelar':
            $motivo = mb_substr(trim((string)($in['motivo'] ?? '')), 0, 300);
            if ($motivo === '') pv_json(['ok' => false, 'erro' => 'Escreva o motivo.'], 400);
            pv_gravar($proc, (int)($in['rev'] ?? 0), ['cancelado' => ['motivo' => $motivo, 'antes' => $proc['status']]] + $proc['dados'], $u, ['status' => 'cancelado']);
            pv_hist($id, 'cancelou', $motivo, $u);
            pv_json(pv_estado($id, $u));

        case 'reabrir':
            if (!in_array($proc['status'], ['cancelado', 'recusado'], true)) pv_json(['ok' => false, 'erro' => 'Este processo não está encerrado.'], 400);
            pv_gravar($proc, (int)($in['rev'] ?? 0), $proc['dados'], $u, ['status' => 'aberto']);
            pv_hist($id, 'reabriu', null, $u);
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
