<?php
/* processo-venda/omie.php — busca no Omie para o autopreenchimento (só usuário logado, com a ferramenta).
   POST JSON: {acao:'buscar', termo, tipo:'pj'|'pf'|''} → {lista:[{codigo,nome,doc}]}
              {acao:'detalhe', codigo}                   → {cadastro:{nome,doc,email,cep,rua,numero,bairro,cidade,uf,celular}} */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
if (!current_user()) pv_json(['ok' => false, 'erro' => 'Sua sessão expirou.', 'login' => true], 401);
require_tool('processo-venda');
csrf_check();
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
try {
    if (($in['acao'] ?? '') === 'buscar') {
        $termo = trim((string)($in['termo'] ?? ''));
        if (mb_strlen($termo) < 3) pv_json(['ok' => true, 'lista' => []]);
        $fonte = (string)($in['fonte'] ?? ''); $lista = []; $chave = fn(string $s) => mb_strtoupper(trim($s));
        $tem = fn(string $n) => mb_stripos($n, $termo) !== false;
        if ($fonte === 'pessoa') {                // testemunhas: primeiro o cadastro de Pessoas do portal
            try { foreach (db()->query('SELECT nome, cpf FROM cf_pessoas WHERE ativo = 1 ORDER BY nome') as $r) if ($tem((string)$r['nome'])) $lista[$chave((string)$r['nome'])] = ['codigo' => 0, 'nome' => trim((string)$r['nome']), 'doc' => Roteiro::digitos((string)$r['cpf']), 'origem' => 'Pessoas']; } catch (Throwable $e) {}
        }
        try { foreach (pv_omie_buscar($termo, $fonte === 'pessoa' ? 'pf' : '') as $c) $lista[$chave($c['nome'])] ??= $c + ['origem' => 'Omie']; }
        catch (Throwable $e) { error_log('processo-venda/omie buscar: ' . $e->getMessage()); }
        if ($fonte === 'construtora') foreach (pv_construtoras() as $n) if ($tem($n)) $lista[$chave($n)] ??= ['codigo' => 0, 'nome' => $n, 'doc' => '', 'origem' => 'já usada no portal'];
        pv_json(['ok' => true, 'lista' => array_slice(array_values($lista), 0, 10)]);
    }
    if (($in['acao'] ?? '') === 'detalhe') pv_json(['ok' => true, 'cadastro' => pv_omie_detalhe((int)($in['codigo'] ?? 0))]);
    pv_json(['ok' => false, 'erro' => 'Ação desconhecida.'], 400);
} catch (Throwable $e) {
    pv_json(['ok' => false, 'erro' => 'Não consegui consultar o Omie agora: ' . mb_substr($e->getMessage(), 0, 200)]);
}
