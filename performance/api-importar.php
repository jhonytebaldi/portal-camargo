<?php
/* =====================================================================
   performance/api-importar.php — recebe a coleta de UMA campanha (POST JSON).
   Header X-Portal-Token = PERFORMANCE_TOKEN (config.php, fora da web).
   Formato completo em LEIA-setup.md.

   Reenviar é seguro: cada lead, anúncio-dia e avaliação é atualizado pela
   sua chave, e o que não veio no envio fica como estava. Qualquer campo
   inválido recusa o envio INTEIRO (422) com a lista de erros, para um dado
   torto não virar indicador errado em silêncio.
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
header('Content-Type: application/json; charset=utf-8');

function pf_sair(int $http, array $r): void
{
    http_response_code($http);
    exit(json_encode($r, JSON_UNESCAPED_UNICODE));
}

portal_load_config();
if (!defined('PERFORMANCE_TOKEN') || strlen(PERFORMANCE_TOKEN) < 32 || str_starts_with(PERFORMANCE_TOKEN, 'COLE_')) {
    pf_sair(500, ['ok' => false, 'erro' => 'PERFORMANCE_TOKEN não configurado no config.php']);
}
if (!hash_equals(PERFORMANCE_TOKEN, (string)($_SERVER['HTTP_X_PORTAL_TOKEN'] ?? ''))) pf_sair(401, ['ok' => false, 'erro' => 'token inválido']);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') pf_sair(405, ['ok' => false, 'erro' => 'use POST']);

$body = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($body)) pf_sair(400, ['ok' => false, 'erro' => 'JSON inválido']);

/* ---- validação ---- */
$erros = [];
$erro = function (string $onde, string $msg) use (&$erros): void { $erros[] = "$onde: $msg"; };
// Data e hora com fuso obrigatório, gravada no horário de Brasília.
$hora = function (array $r, string $campo, string $onde, bool $exigido = false) use ($erro): ?string {
    $v = $r[$campo] ?? null;
    if ($v === null || $v === '') { if ($exigido) $erro($onde, "falta $campo"); return null; }
    $d = is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $v) && pf_data(substr($v, 0, 10)) ? date_create_immutable($v) : false;
    if (!$d) { $erro($onde, "$campo deve ser data e hora com fuso, ex.: 2027-01-04T09:30:00-03:00"); return null; }
    return $d->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('Y-m-d H:i:s');
};
$dia = function (array $r, string $campo, string $onde, bool $exigido = false) use ($erro): ?string {
    $v = $r[$campo] ?? null;
    if ($v === null || $v === '') { if ($exigido) $erro($onde, "falta $campo"); return null; }
    $d = pf_data($v);
    if (!$d) $erro($onde, "$campo deve ser AAAA-MM-DD");
    return $d;
};
$id = function (array $r, string $campo, string $onde, bool $exigido = false) use ($erro): ?string {
    $v = $r[$campo] ?? null;
    if ($v === null || $v === '') { if ($exigido) $erro($onde, "falta $campo"); return null; }
    // Id do Meta como número perde dígitos no JSON de várias linguagens: exige texto.
    if (!is_string($v) || !preg_match('/^[A-Za-z0-9_-]{1,40}$/', $v)) { $erro($onde, "$campo deve ser um id em texto"); return null; }
    return $v;
};
$numero = function (array $r, string $campo, string $onde, bool $exigido = false) use ($erro) {
    $v = $r[$campo] ?? null;
    if ($v === null) { if ($exigido) $erro($onde, "falta $campo"); return null; }
    if (!(is_int($v) || is_float($v)) || $v < 0) { $erro($onde, "$campo deve ser um número maior ou igual a zero"); return null; }
    return $v;
};
$sn = function (array $r, string $campo, string $onde, bool $exigido = false) use ($erro): ?int {
    $v = $r[$campo] ?? null;
    if ($v === null) { if ($exigido) $erro($onde, "falta $campo"); return null; }
    if (!in_array($v, [true, false, 0, 1], true)) { $erro($onde, "$campo deve ser verdadeiro ou falso"); return null; }
    return (int)$v;
};
$opcao = function (array $r, string $campo, array $op, string $onde, bool $exigido = false) use ($erro): ?string {
    $v = $r[$campo] ?? null;
    if ($v === null || $v === '') { if ($exigido) $erro($onde, "falta $campo"); return null; }
    if (!in_array($v, $op, true)) { $erro($onde, "$campo deve ser " . implode(', ', $op)); return null; }
    return $v;
};
$texto = function (array $r, string $campo, string $onde, int $max, bool $exigido = false) use ($erro): string {
    $v = $r[$campo] ?? '';
    if (!is_string($v)) { $erro($onde, "$campo deve ser texto"); return ''; }
    $v = trim($v);
    if ($v === '' && $exigido) $erro($onde, "falta $campo");
    return mb_substr($v, 0, $max);
};
$lista = function (string $campo) use ($body, $erro): array {
    $v = $body[$campo] ?? [];
    if (!is_array($v) || !array_is_list_compat($v)) { $erro($campo, 'deve ser uma lista'); return []; }
    $ok = [];
    foreach ($v as $i => $r) { if (is_array($r)) $ok[$i] = $r; else $erro("{$campo}[$i]", 'deve ser um objeto'); }
    return $ok;
};
function array_is_list_compat(array $v): bool { return $v === [] || array_keys($v) === range(0, count($v) - 1); }

$c = is_array($body['campanha'] ?? null) ? $body['campanha'] : [];
$camp = [
    'id' => $id($c, 'id', 'campanha', true), 'nome' => $texto($c, 'nome', 'campanha', 160, true),
    'conta' => $texto($c, 'conta', 'campanha', 80), 'orcamento_dia' => $numero($c, 'orcamento_dia', 'campanha'),
    'inicio' => $dia($c, 'inicio', 'campanha'), 'fim' => $dia($c, 'fim', 'campanha'),
];
$coletado = $hora($body, 'coletado_em', 'envio', true);

$anuncios = []; $dias = [];
foreach ($lista('anuncios') as $i => $r) {
    $o = "anuncios[$i]";
    $aid = $id($r, 'id', $o, true);
    $anuncios[] = [$aid, $texto($r, 'nome', $o, 190, true), $numero($r, 'frequencia', $o)];
    if (!is_array($r['dias'] ?? [])) { $erro($o, 'dias deve ser uma lista'); continue; }
    foreach ($r['dias'] ?? [] as $j => $d) {
        $od = "{$o}.dias[$j]";
        if (!is_array($d)) { $erro($od, 'deve ser um objeto'); continue; }
        $dias[] = [$aid, $dia($d, 'data', $od, true), $numero($d, 'gasto', $od, true), $numero($d, 'conversas', $od, true),
                   $numero($d, 'impressoes', $od, true), $numero($d, 'cliques', $od, true)];
    }
}

$leads = []; $vistos = [];
foreach ($lista('leads') as $i => $r) {
    $o = "leads[$i]";
    $l = [
        'contato_id' => $id($r, 'contato_id', $o, true), 'nome' => $texto($r, 'nome', $o, 160),
        'broker_id' => $id($r, 'broker_id', $o), 'corretor_nome' => $texto($r, 'corretor_nome', $o, 160),
        'anuncio_id' => $id($r, 'anuncio_id', $o),
        'entrou_em' => $hora($r, 'entrou_em', $o, true), 'primeira_resposta_em' => $hora($r, 'primeira_resposta_em', $o),
        'cliente_respondeu' => $sn($r, 'cliente_respondeu', $o, true),
        'aguardando' => $opcao($r, 'aguardando', ['corretor', 'cliente'], $o, true),
        'aguardando_desde' => $hora($r, 'aguardando_desde', $o),
        'estagio_robust' => $numero($r, 'estagio_robust', $o), 'interesse' => $sn($r, 'interesse', $o),
        'prioridade' => $opcao($r, 'prioridade', ['alta', 'media', 'baixa'], $o), 'resumo' => $texto($r, 'resumo', $o, 2000),
    ];
    if ($l['estagio_robust'] !== null && (!is_int($l['estagio_robust']) || $l['estagio_robust'] > 9)) $erro($o, 'estagio_robust deve ser um inteiro de 0 a 9');
    if ($l['entrou_em'] && $l['primeira_resposta_em'] && $l['primeira_resposta_em'] < $l['entrou_em']) $erro($o, 'primeira_resposta_em é anterior a entrou_em');
    if ($l['cliente_respondeu'] === 1 && empty($r['primeira_resposta_em'])) $erro($o, 'cliente_respondeu sem primeira_resposta_em');
    foreach (['entrou_em', 'primeira_resposta_em', 'aguardando_desde'] as $k) {
        if ($coletado && $l[$k] && $l[$k] > $coletado) $erro($o, "$k é posterior a coletado_em");
    }
    if ($l['contato_id'] !== null && isset($vistos[$l['contato_id']])) $erro($o, 'contato_id repetido no envio');
    $vistos[(string)$l['contato_id']] = true;
    $leads[] = $l;
}

$avaliacoes = [];
foreach ($lista('avaliacoes') as $i => $r) {
    $o = "avaliacoes[$i]";
    $pontos = $r['pontos'] ?? null;
    if (!is_array($pontos) || !$pontos || array_filter($pontos, fn($p) => !is_string($p) || trim($p) === '')) { $erro($o, 'pontos deve ser uma lista de frases'); $pontos = []; }
    $avaliacoes[] = [$id($r, 'broker_id', $o) ?? '', $dia($r, 'data', $o, true), $texto($r, 'titulo', $o, 190), json_encode(array_values($pontos), JSON_UNESCAPED_UNICODE)];
}
if ($erros) pf_sair(422, ['ok' => false, 'erro' => 'nada foi gravado', 'total_erros' => count($erros), 'erros' => array_slice($erros, 0, 50)]);

/* ---- gravação ---- */
$pdo = db();
$pdo->beginTransaction();
try {
    // Uma coleta atrasada não pode passar por cima de uma mais nova.
    $st = $pdo->prepare('SELECT coletado_em FROM pf_campanhas WHERE id = ? FOR UPDATE');
    $st->execute([$camp['id']]);
    $anterior = $st->fetchColumn();
    if ($anterior && $anterior > $coletado) {
        $pdo->rollBack();
        pf_sair(409, ['ok' => false, 'erro' => "já existe uma coleta mais nova desta campanha ($anterior)"]);
    }
    $pdo->prepare('INSERT INTO pf_campanhas (id,nome,conta,orcamento_dia,inicio,fim,coletado_em) VALUES (?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE nome=VALUES(nome), conta=VALUES(conta), orcamento_dia=VALUES(orcamento_dia), inicio=VALUES(inicio), fim=VALUES(fim), coletado_em=VALUES(coletado_em)')
        ->execute([$camp['id'], $camp['nome'], $camp['conta'], $camp['orcamento_dia'], $camp['inicio'], $camp['fim'], $coletado]);

    $st = $pdo->prepare('INSERT INTO pf_anuncios (campanha_id,id,nome,frequencia) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE nome=VALUES(nome), frequencia=VALUES(frequencia)');
    foreach ($anuncios as $a) $st->execute([$camp['id'], ...$a]);
    $st = $pdo->prepare('INSERT INTO pf_anuncio_dias (campanha_id,anuncio_id,data,gasto,conversas,impressoes,cliques) VALUES (?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE gasto=VALUES(gasto), conversas=VALUES(conversas), impressoes=VALUES(impressoes), cliques=VALUES(cliques)');
    foreach ($dias as $d) $st->execute([$camp['id'], ...$d]);

    if ($leads) {
        $cols = array_merge(['campanha_id'], array_keys($leads[0]), ['coletado_em']);
        $up = implode(',', array_map(fn($k) => "$k=VALUES($k)", array_slice($cols, 2)));
        $st = $pdo->prepare('INSERT INTO pf_leads (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ") ON DUPLICATE KEY UPDATE $up");
        foreach ($leads as $l) $st->execute([$camp['id'], ...array_values($l), $coletado]);
    }
    $st = $pdo->prepare('INSERT INTO pf_avaliacoes (campanha_id,broker_id,data,titulo,pontos) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE titulo=VALUES(titulo), pontos=VALUES(pontos)');
    foreach ($avaliacoes as $a) $st->execute([$camp['id'], ...$a]);
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('performance: importação falhou: ' . $e->getMessage());
    pf_sair(500, ['ok' => false, 'erro' => 'falha ao gravar; nada foi gravado']);
}

$conhecidos = array_flip($pdo->query('SELECT id FROM brokers')->fetchAll(PDO::FETCH_COLUMN));
$fora = array_values(array_unique(array_filter(array_merge(array_column($leads, 'broker_id'), array_column($avaliacoes, 0)), fn($b) => $b && !isset($conhecidos[$b]))));
pf_sair(200, ['ok' => true, 'campanha' => $camp['id'], 'anuncios' => count($anuncios), 'dias' => count($dias), 'leads' => count($leads),
    'avaliacoes' => count($avaliacoes), 'corretores_desconhecidos' => $fora]);
