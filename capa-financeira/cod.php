<?php
/* =====================================================================
   capa-financeira/cod.php — API da trava de COD já usado (JSON, POST).
     {acao:'conferir', cod, ctx:{tipo: venda|processo|capa, id, clientes?}}
        → {ok, livre, bloqueio?, continuar?, progresso?}   (continuar = o Omie ainda está sendo lido: chame de novo)
     {acao:'liberar', cod, chaves[], motivo, entendi}  → só administrador: {ok, token, lib}
        O token vai junto quando a tela grava (venda, capa, processo); é lá que a liberação fica registrada.
     {acao:'reler'}  → só administrador: recomeça a leitura completa dos títulos do Omie
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/_cod.php';

header('Content-Type: application/json; charset=utf-8');
$u = current_user();
$sai = function (array $r, int $c = 200): never { http_response_code($c); exit(json_encode($r, JSON_UNESCAPED_UNICODE)); };
if (!$u) $sai(['ok' => false, 'erro' => 'Sua sessão expirou. Entre de novo no portal (em outra aba) e repita.'], 401);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $sai(['ok' => false, 'erro' => 'Método inválido.'], 405);
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$_POST['csrf'] = $in['csrf'] ?? ($_SERVER['HTTP_X_CSRF'] ?? ''); csrf_check();
$pdo = db();
$acao = (string)($in['acao'] ?? '');

try {
    if ($acao === 'conferir') {
        $cod = cf_cod_norm($in['cod'] ?? '');
        if ($cod === '') $sai(['ok' => true, 'livre' => true]);
        $c = (array)($in['ctx'] ?? []); $tipo = (string)($c['tipo'] ?? ''); $id = (int)($c['id'] ?? 0);
        $nomes = array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 160), (array)($c['clientes'] ?? []))));
        if ($tipo === 'venda') $ctx = cf_cod_ctx_venda($pdo, $id, $nomes);
        elseif ($tipo === 'processo') { $ctx = cf_cod_ctx_processo($pdo, $id); if ($nomes) $ctx['clientes'] = $nomes; }
        elseif ($tipo === 'capa') {
            $q = $pdo->prepare('SELECT * FROM cf_capas WHERE id = ?'); $q->execute([$id]);
            $capa = $q->fetch(); if (!$capa) $sai(['ok' => false, 'erro' => 'Capa não encontrada — atualize a página.'], 404);
            $ctx = cf_cod_ctx_capa($pdo, $capa);
        } else $sai(['ok' => false, 'erro' => 'Contexto inválido — atualize a página.'], 400);
        $r = cf_cod_conferir($pdo, $cod, $ctx, $in['token'] ?? null, $lixo, true, 8.0);   // aqui pode esperar: continua a leitura do Omie
        $ix = OmieApi::contas() ? cf_cod_omie_indice(false, 0) : ['completo' => true, 'progresso' => ''];   // já lido acima: só o estado
        if (!$ix['completo']) $sai(['ok' => true, 'continuar' => true, 'progresso' => $ix['progresso'], 'bloqueio' => $r]);
        $sai(['ok' => true, 'livre' => $r === null, 'bloqueio' => $r]);
    }
    if ($acao === 'liberar') {
        if (!is_admin($u)) $sai(['ok' => false, 'erro' => 'Só um administrador do portal pode liberar um COD que já está em uso. Corrija o código ou peça a um administrador.'], 403);
        $cod = cf_cod_norm($in['cod'] ?? '');
        $motivo = mb_substr(trim((string)($in['motivo'] ?? '')), 0, 300);
        $chaves = array_values(array_unique(array_filter(array_map('strval', (array)($in['chaves'] ?? [])), fn($k) => (bool)preg_match('/^(capa|venda|proc|omie):[\w:.-]{1,60}$/', $k))));
        if ($cod === '' || !$chaves) $sai(['ok' => false, 'erro' => 'Nada para liberar — confira o COD de novo.'], 400);
        if (empty($in['entendi'])) $sai(['ok' => false, 'erro' => 'Marque que você conferiu onde o COD já está em uso.'], 400);
        if (mb_strlen($motivo) < 5) $sai(['ok' => false, 'erro' => 'Escreva o motivo da liberação (ex.: "distrato da venda anterior, unidade revendida").'], 400);
        $lib = ['cod' => $cod, 'chaves' => $chaves, 'usos' => array_slice(array_map(fn($x) => mb_substr((string)$x, 0, 160), (array)($in['titulos'] ?? [])), 0, 20),
                'por' => (string)$u['nome'], 'por_id' => (int)$u['id'], 'em' => date('Y-m-d H:i:s'), 'motivo' => $motivo, 'ts' => time()];
        $sai(['ok' => true, 'token' => cf_cod_token($lib), 'lib' => $lib]);
    }
    if ($acao === 'reler') {
        if (!is_admin($u)) $sai(['ok' => false, 'erro' => 'Só administrador pode reler o Omie inteiro.'], 403);
        $ix = cf_cod_omie_indice(true, 8.0);
        $sai(['ok' => true, 'continuar' => !$ix['completo'], 'progresso' => $ix['progresso']]);
    }
    $sai(['ok' => false, 'erro' => 'Ação inválida — atualize a página.'], 400);
} catch (Throwable $e) {
    $sai(['ok' => false, 'erro' => 'Não consegui conferir o COD: ' . $e->getMessage() . ' — tente de novo; se repetir, avise o administrador.'], 500);
}
