<?php
/* =====================================================================
   processo-venda/api.php — API das telas do corretor (login + CSRF).
   Entrada JSON (ou multipart no upload). Toda resposta devolve o estado
   completo do processo, já com conferências e checklist recalculados.

   Ações: estado | salvar | robust | add_comprador | remover_comprador |
          novo_link | conferir | upload | apagar_doc | aceite |
          pedir_contrato | cancelar | reabrir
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
            pv_guardar_upload($id, $cid ?: null, $tp, $_FILES['arquivo'], (string)$u['nome']);
            pv_json(pv_estado($id, $u));

        case 'apagar_doc':
            $st = db()->prepare('SELECT * FROM pv_documentos WHERE id = ? AND processo_id = ?'); $st->execute([(int)($in['doc'] ?? 0), $id]);
            $doc = $st->fetch();
            if (!$doc) pv_json(['ok' => false, 'erro' => 'Arquivo não encontrado.'], 404);
            pv_apagar_documento($doc);
            pv_hist($id, 'documento', 'Apagou o arquivo ' . $doc['nome_original'] . ' (' . $doc['tipo'] . ')', $u);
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
