<?php
/* aprovacoes/api.php — ações JSON da tela.
   GET  a=pendentes (emp) | acompanhar | situacao (id) | historico | anexo (emp, id, anexo → abre o arquivo)
   POST a=detalhe (titulo) | decidir | decisor (só admin) */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
$u = ap_guard();
$pdo = db();
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$in = $_GET;
if ($post) { csrf_check(); $in = json_decode((string)($_POST['dados'] ?? '{}'), true) ?: []; }
$a = (string)($in['a'] ?? '');
session_write_close();   // leituras longas do Omie não travam as outras abas
@set_time_limit(120);
ignore_user_abort(true);   // fechar a tela no meio não deixa uma decisão sem registro

try {
    if (!$post && $a === 'pendentes') {
        $emp = ao_empresa((string)($in['emp'] ?? ''));
        ao_json(Aprovacao::pendentes($pdo, $emp) + ['lido_em' => date('H:i')]);
    }
    if ($post && $a === 'detalhe') {
        $t = (array)($in['titulo'] ?? []); $emp = ao_empresa((string)($t['emp'] ?? ''));
        foreach (['id', 'forn', 'ci', 'doc', 'nf', 'parcela', 'venc', 'situacao'] as $k) $t[$k] = (string)($t[$k] ?? '');
        $t['valor'] = (float)($t['valor'] ?? 0);
        $t['pagamento'] = array_map('strval', array_filter((array)($t['pagamento'] ?? []), 'is_scalar')) + ['tipo' => '', 'titular' => '', 'titular_doc' => ''];
        ao_json(Aprovacao::detalhe($pdo, $emp, $t));
    }
    if (!$post && $a === 'anexo') {
        $emp = ao_empresa((string)($in['emp'] ?? ''));
        header('Referrer-Policy: no-referrer');
        header('Location: ' . Aprovacao::linkAnexo($emp, (int)($in['id'] ?? 0), (int)($in['anexo'] ?? 0)));
        exit;
    }
    if ($post && $a === 'decidir') {
        if (!ap_pode_decidir($u)) throw new ApErro('Seu usuário só visualiza as aprovações. Peça a um administrador para liberar a decisão em "Quem decide".');
        $emp = ao_empresa((string)($in['emp'] ?? ''));
        ao_json(Aprovacao::decidir($pdo, $u, $emp, (int)($in['id'] ?? 0), (string)($in['acao'] ?? ''), (string)($in['motivo'] ?? ''), (string)($in['marca'] ?? '')));
    }
    if (!$post && $a === 'acompanhar') ao_json(['aprovados' => Aprovacao::acompanhar($pdo)]);
    if (!$post && $a === 'situacao') ao_json(['titulo' => Aprovacao::situacao($pdo, (int)($in['id'] ?? 0))]);
    if (!$post && $a === 'historico') {
        $l = $pdo->query('SELECT id, empresa, omie_id, acao, motivo, fornecedor, valor, vencimento, status, msg, desfecho, por_nome, DATE_FORMAT(quando, "%d/%m/%Y %H:%i") AS quando FROM ap_decisoes ORDER BY id DESC LIMIT 300')->fetchAll();
        ao_json(['decisoes' => $l]);
    }
    if ($post && $a === 'decisor') {
        if (!is_admin($u)) throw new ApErro('Só administradores definem quem decide.');
        $id = (int)($in['user'] ?? 0);
        $pdo->prepare(!empty($in['pode']) ? 'INSERT IGNORE INTO ap_decisores (user_id) VALUES (?)' : 'DELETE FROM ap_decisores WHERE user_id = ?')->execute([$id]);
        ao_json(['ok' => true]);
    }
    ao_json(['erro' => 'Ação desconhecida. Recarregue a página.'], 400);
} catch (Throwable $e) {
    if ($a === 'anexo') {   // abre em outra aba: mensagem legível em vez de JSON
        http_response_code(502); header('Content-Type: text/plain; charset=utf-8');
        exit($e instanceof ApErro ? $e->getMessage() : 'Não consegui abrir o anexo: ' . $e->getMessage() . '. Aguarde 1 minuto e tente de novo, ou abra o título no Omie.');
    }
    if ($e instanceof ApErro) ao_json(['erro' => $e->getMessage()], 409);

    error_log('aprovacoes/' . $a . ': ' . $e->getMessage());
    if ($e instanceof PDOException) ao_json(['erro' => 'O banco do portal não respondeu como esperado. Peça a um administrador para abrir /admin/migrar.php e tente de novo.'], 500);
    ao_json(['erro' => 'Não consegui falar com o Omie: ' . $e->getMessage() . '. Aguarde 1 minuto e toque em Atualizar.'], 502);
}
