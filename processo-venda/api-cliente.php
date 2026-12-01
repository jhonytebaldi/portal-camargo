<?php
/* =====================================================================
   processo-venda/api-cliente.php — API do roteiro do cliente (SEM login).
   Autoriza pelo token do link (?t=). O token só alcança o próprio
   comprador: respostas dele e documentos dele.
   Com &por=corretor exige login no portal e acesso ao processo: é o modo
   "preencher pelo cliente", que registra quem digitou.

   Ações (campo 'acao'):
     estado    devolve tudo que a tela precisa
     comecar   registra o "Concordo e quero começar"
     salvar    {campos:{C1:…}} valida e grava
     upload    arquivo + tipo (multipart)
     apagar    {doc} apaga um documento enviado pelo próprio cliente
     concluir  {cl6, cl9, custas, declaro} fecha o roteiro
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
header('X-Robots-Tag: noindex, nofollow');
pv_checar_envio_descartado();

$t = (string)($_GET['t'] ?? '');
$c = pv_comprador_por_token($t);
if (!$c) pv_json(['ok' => false, 'erro' => 'Este link não vale mais. Peça um novo ao seu corretor.'], 404);
$proc = pv_carregar((int)$c['processo_id']);
if (!$proc || in_array($proc['status'], ['cancelado', 'recusado'], true)) pv_json(['ok' => false, 'erro' => 'Este processo foi encerrado. Fale com o seu corretor.'], 410);

$corretor = null;
if (($_GET['por'] ?? '') === 'corretor') {
    $corretor = current_user();
    if (!$corretor || !user_has_tool('processo-venda', $corretor) || !pv_pode($corretor, $proc)) pv_json(['ok' => false, 'erro' => 'Entre no portal para preencher pelo cliente.'], 403);
}
// processo longo (obra na planta): o link se renova sozinho a cada uso, para não vencer no meio do caminho
if (strtotime((string)$c['token_expira']) < time() + 15 * 86400) db()->prepare('UPDATE pv_compradores SET token_expira = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() + PV_TOKEN_DIAS * 86400), (int)$c['id']]);
$quem = $corretor ? (string)$corretor['nome'] : 'cliente';
// o processo mudou (ex.: à vista virou financiamento) e apareceram perguntas novas: o roteiro volta a ficar aberto
if (!empty($c['concluido_em'])) {
    [$okP, $totP] = Roteiro::progresso($proc, $c['resp']);
    if ($okP < $totP) { db()->prepare('UPDATE pv_compradores SET concluido_em = NULL WHERE id = ?')->execute([(int)$c['id']]); $c['concluido_em'] = null; pv_hist((int)$proc['id'], 'roteiro_reaberto', 'O roteiro de ' . $c['nome'] . ' voltou a ficar aberto: há perguntas novas a responder', null, 'portal'); }
}

$tipo = $_SERVER['CONTENT_TYPE'] ?? '';
$in = str_starts_with($tipo, 'application/json') ? (json_decode((string)file_get_contents('php://input'), true) ?: []) : $_POST;
$acao = (string)($in['acao'] ?? ($_GET['acao'] ?? 'estado'));
if ($acao !== 'estado' && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') pv_json(['ok' => false, 'erro' => 'Método inválido.'], 405);

/** grava as respostas do comprador */
$gravar = function (array $resp, array $extra = []) use (&$c, $corretor) {
    $set = 'respostas = ?, atualizado_em = ?, ultimo_ip = ?'; $args = [json_encode($resp, JSON_UNESCAPED_UNICODE), pv_agora(), substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)];
    if ($corretor && empty($c['digitado_por'])) { $set .= ', digitado_por = ?'; $args[] = (int)$corretor['id']; pv_hist((int)$c['processo_id'], 'digitou_pelo_cliente', 'Preencheu o roteiro de ' . $c['nome'], $corretor); $c['digitado_por'] = (int)$corretor['id']; }
    foreach ($extra as $k => $v) { $set .= ", $k = ?"; $args[] = $v; $c[$k] = $v; }
    $args[] = (int)$c['id'];
    db()->prepare("UPDATE pv_compradores SET $set WHERE id = ?")->execute($args);
    $c['resp'] = $resp;
};

/** tudo que a tela do cliente precisa, recalculado */
$estado = function () use (&$c, $proc) {
    $d = $proc['dados']; $resp = $c['resp'];
    $docs = pv_documentos((int)$proc['id'])[(int)$c['id']] ?? [];
    $lista = Roteiro::documentosComprador($proc, $resp, pv_tem_fgts($d));
    foreach ($lista as &$i) {
        $i['enviados'] = array_map(fn($x) => ['id' => (int)$x['id'], 'nome' => $x['nome_original'], 'meu' => $x['enviado_por'] === 'cliente', 'recusado' => ($x['conferencia'] ?? null) === 'recusado', 'conferido' => ($x['conferencia'] ?? null) === 'ok', 'motivo' => (string)($x['motivo'] ?? '')], $docs[$i['tipo']] ?? []);
    }
    unset($i);
    [$ok, $tot] = Roteiro::progresso($proc, $resp);
    $custas = ($proc['pagamento'] === 'financiamento' && ($d['V5_valor'] ?? '') !== '' && (float)$d['V5_valor'] > 0)
        ? ['valor' => Roteiro::brl($d['V5_valor']), 'quem' => ($d['V6'] ?? '') === 'construtor' ? 'construtor' : 'cliente'] : null;
    return [
        'ok' => true,
        'nome' => (string)$c['nome'],
        'obra' => trim($proc['obra'] . ($proc['unidade'] !== '' ? ' — unidade ' . $proc['unidade'] : '')),
        'corretor' => (string)($proc['criado_nome'] ?? ''),
        'pagamento' => (string)$proc['pagamento'],
        'comecou' => !empty($c['aceite_em']),
        'concluido' => !empty($c['concluido_em']),
        'resp' => (object)$resp,
        'perguntas' => Roteiro::perguntas(),
        'progresso' => [$ok, $tot],
        'sugestao_p15' => Roteiro::sugestaoComprovacao($resp),
        'docs' => $lista,
        'custas' => $custas,
        'correcao' => Roteiro::correcaoExplica($d) ? ['titulo' => Roteiro::correcaoTexto($d), 'textos' => Roteiro::correcaoExplica($d)] : null,
        'visitas' => array_map(fn($v) => ['tipo' => Roteiro::atendimento($v), 'desc' => (string)($v['desc'] ?? ''), 'data' => Roteiro::dataBr((string)($v['data'] ?? ''))], array_values(array_filter(Roteiro::visitas($d), fn($v) => trim((string)($v['desc'] ?? '')) !== ''))),
        'limite' => pv_limite_upload(),
    ];
};

try {
    switch ($acao) {
        case 'estado':
            pv_json($estado());

        case 'comecar':
            if (empty($c['aceite_em'])) $gravar($c['resp'], ['aceite_em' => pv_agora()]);
            pv_json($estado());

        case 'salvar':
            if (!empty($c['concluido_em']) && !$corretor) pv_json(['ok' => false, 'erro' => 'Você já concluiu. Para corrigir alguma resposta, fale com o seu corretor.'], 409);
            $campos = is_array($in['campos'] ?? null) ? $in['campos'] : [];
            [$resp, $erros] = Roteiro::aplicar($c['resp'], $campos);
            if (pv_proposta_enviada($proc) && $resp != $c['resp']) pv_json(['ok' => false, 'erro' => $corretor ? PV_MSG_TRAVADA : 'A proposta já foi enviada para assinatura. Para corrigir alguma resposta, fale com o seu corretor.'], 409);
            // CPF/CNPJ repetido em outro comprador do mesmo processo
            if (isset($campos['C1']) && !isset($erros['C1']) && ($resp['C1'] ?? '') !== '') {
                foreach (pv_compradores((int)$proc['id']) as $o) if ((int)$o['id'] !== (int)$c['id'] && ($o['resp']['C1'] ?? '') === $resp['C1']) $erros['C1'] = 'Esse documento já foi usado por outro comprador desta compra.';
            }
            if ($erros) {
                foreach (array_keys($erros) as $k) { if (isset($c['resp'][$k])) $resp[$k] = $c['resp'][$k]; else unset($resp[$k]); }   // o que deu erro não é gravado
            }
            $mudou = $resp != $c['resp'];
            $gravar($resp);
            if ($mudou) pv_desconferir((int)$proc['id'], (int)$c['id'], 'As respostas de ' . $c['nome'] . ' mudaram depois de conferidas: confira de novo');
            pv_json(['erros' => (object)$erros] + $estado());

        case 'upload':
            $tp = (string)($in['tipo'] ?? '');
            $validos = array_column(Roteiro::documentosComprador($proc, $c['resp'], pv_tem_fgts($proc['dados'])), 'tipo');
            if (!in_array($tp, $validos, true)) pv_json(['ok' => false, 'erro' => 'Documento inesperado.'], 400);
            if (empty($_FILES['arquivo'])) pv_json(['ok' => false, 'erro' => 'Nenhum arquivo chegou.'], 400);
            if (pv_docs_fechados($proc)) pv_json(['ok' => false, 'erro' => 'Esta compra foi encerrada e não recebe mais arquivos. Fale com o seu corretor.'], 409);
            $n = count(pv_documentos((int)$proc['id'])[(int)$c['id']][$tp] ?? []);
            if ($n >= 12) pv_json(['ok' => false, 'erro' => 'Já há muitos arquivos neste item. Apague algum antes de enviar outro.'], 400);
            pv_guardar_upload((int)$proc['id'], (int)$c['id'], $tp, $_FILES['arquivo'], $quem);
            pv_json($estado());

        case 'apagar':
            $st = db()->prepare('SELECT * FROM pv_documentos WHERE id = ? AND processo_id = ? AND comprador_id = ?');
            $st->execute([(int)($in['doc'] ?? 0), (int)$proc['id'], (int)$c['id']]);
            $doc = $st->fetch();
            if (!$doc || (!$corretor && $doc['enviado_por'] !== 'cliente')) pv_json(['ok' => false, 'erro' => 'Não foi possível apagar este arquivo.'], 403);
            if (pv_docs_fechados($proc) || $proc['status'] === 'concluido') pv_json(['ok' => false, 'erro' => 'Este arquivo não pode mais ser apagado.'], 409);
            if (!$corretor && ($doc['conferencia'] ?? null) === 'ok') pv_json(['ok' => false, 'erro' => 'Este arquivo já foi conferido pelo seu corretor. Se precisar trocar, fale com ele.'], 409);
            pv_apagar_documento($doc);
            pv_json($estado());

        case 'concluir':
            [$ok, $tot] = Roteiro::progresso($proc, $c['resp']);
            if ($ok < $tot) pv_json(['ok' => false, 'erro' => 'Ainda falta responder ' . ($tot - $ok) . ' pergunta(s).'], 400);
            if (empty($in['cl6'])) pv_json(['ok' => false, 'erro' => 'Marque que você leu e está ciente da cláusula sobre o sinal.'], 400);
            if (!in_array($in['cl9'] ?? '', ['sim', 'nao'], true)) pv_json(['ok' => false, 'erro' => 'Responda se autoriza o uso da sua imagem.'], 400);
            if (empty($in['declaro'])) pv_json(['ok' => false, 'erro' => 'Marque a declaração final para concluir.'], 400);
            $resp = $c['resp'];
            $resp['X_cl6'] = 'sim'; $resp['X_cl9'] = (string)$in['cl9']; $resp['X_declaro'] = 'sim';
            if (!empty($in['custas'])) $resp['X_custas'] = 'sim';
            if (!empty($in['correcao']) && Roteiro::correcaoTexto($proc['dados']) !== '') { $resp['X_corr'] = Roteiro::correcaoTexto($proc['dados']); $resp['X_corr_em'] = pv_agora(); }
            if (!empty($in['visita']) && Roteiro::visitas($proc['dados'])) { $resp['X_visita'] = 'sim'; $resp['X_visita_em'] = pv_agora(); }
            $gravar($resp, ['concluido_em' => pv_agora()]);
            pv_hist((int)$proc['id'], 'roteiro_concluido', $c['nome'] . ' concluiu o roteiro' . ($corretor ? ' (digitado pelo corretor)' : ''), $corretor, 'cliente');
            pv_json($estado());
    }
    pv_json(['ok' => false, 'erro' => 'Ação desconhecida.'], 400);
} catch (RuntimeException $e) {
    pv_json(['ok' => false, 'erro' => $e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('processo-venda/api-cliente: ' . $e->getMessage());
    pv_json(['ok' => false, 'erro' => 'Algo deu errado do nosso lado. Tente de novo em instantes.'], 500);
}
