<?php
/* =====================================================================
   alterador-omie/api.php — ações JSON da tela do Alterador Omie.
   GET  a=estado|titulos|rodada|historico|exportar
   POST a=atualizar|previa|criar|enviar|conferir|parar|desfazer|reconferir|receita_salvar|receita_excluir
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
require_login();
ao_instalar_se_preciso();   // admin: cria tabelas e registra a ferramenta antes da checagem de acesso (1ª visita)
// ações da ferramenta "Descontos de Corretores" (/descontos/): liberadas para quem tem essa ferramenta OU o Alterador;
// todas as outras exigem o Alterador (quem só lança desconto não altera títulos em massa)
const AO_ACOES_DESCONTO = ['forn', 'desc_opcoes', 'desc_lista', 'desc_executar', 'desc_desfazer', 'fila', 'fila_conferir', 'fila_erro', 'fila_disparar', 'hist_lista', 'hist_sync', 'hist_corrigir', 'hist_vincular', 'acordos_lista', 'acordos_agenda', 'acordo_salvar', 'acordo_excluir', 'acordo_termo', 'acordo_termo_ver'];
$aPedida = (string)($_GET['a'] ?? $_POST['a'] ?? '');
if ($aPedida === '' && isset($_POST['dados'])) $aPedida = (string)((json_decode((string)$_POST['dados'], true) ?: [])['a'] ?? '');
if (in_array($aPedida, AO_ACOES_DESCONTO, true) && user_has_tool('descontos-omie')) $u = require_login();
else $u = require_tool('alterador-omie');
$pdo = db();
$a = (string)($_GET['a'] ?? $_POST['a'] ?? '');
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$in = [];
if ($post) {
    csrf_check();
    $in = json_decode((string)($_POST['dados'] ?? '{}'), true) ?: [];
    $a = (string)($in['a'] ?? $a);
}
session_write_close();   // requisições longas (leitura do Omie) não travam as outras abas
@set_time_limit(90);

try {
    /* ---------------- leitura ---------------- */
    if ($a === 'estado') {
        $emp = ao_empresa((string)($_GET['emp'] ?? ''));
        $cat = null; $erroCat = '';
        try { $cat = AoCache::catalogo($emp); } catch (Throwable $e) { $erroCat = $e->getMessage(); }
        $lista = fn(array $m) => array_map(fn($k, $v) => ['id' => (string)$k] + $v, array_keys($m), $m);
        $rec = $pdo->query('SELECT r.id, r.nome, r.ops, r.opts, us.nome AS por FROM ao_receitas r LEFT JOIN users us ON us.id = r.criado_por ORDER BY r.nome')->fetchAll();
        ao_json(['emp' => $emp, 'empresas' => ao_empresas(), 'cache' => ['P' => AoCache::estado($emp, 'P'), 'R' => AoCache::estado($emp, 'R')],
            'catalogo' => $cat ? ['cat' => $lista($cat['cat']), 'cc' => $lista($cat['cc']), 'deps' => $lista($cat['deps']), 'proj' => $lista($cat['proj']), 'quando' => $cat['quando']] : null,
            'erro_catalogo' => $erroCat, 'agora' => time(),
            'receitas' => array_map(fn($r) => ['id' => (int)$r['id'], 'nome' => $r['nome'], 'por' => $r['por'], 'ops' => json_decode($r['ops'], true), 'opts' => json_decode($r['opts'], true)], $rec)]);
    }
    if ($a === 'titulos') {
        $emp = ao_empresa((string)($_GET['emp'] ?? ''));
        $tipo = ($_GET['tipo'] ?? 'P') === 'R' ? 'R' : 'P';
        $j = AoCache::titulos($emp, $tipo);
        $forn = [];
        try { $forn = AoCache::cadastros($emp); } catch (Throwable $e) {}
        $rows = []; $nomes = [];
        foreach ($j['itens'] ?? [] as $t) { unset($t['_fonte']); $rows[] = $t; $k = (string)$t['forn']; if (!isset($nomes[$k])) $nomes[$k] = $forn[$k]['nome'] ?? ''; }
        ao_json(['tipo' => $tipo, 'estado' => AoCache::estado($emp, $tipo), 'rows' => $rows, 'forn' => $nomes]);
    }
    if ($a === 'forn') {
        $emp = ao_empresa((string)($_GET['emp'] ?? ''));
        $q = mb_strtolower(trim((string)($_GET['q'] ?? ''))); $dig = preg_replace('/\D+/', '', $q);
        $out = [];
        if (mb_strlen($q) >= 2) foreach (AoCache::cadastros($emp) as $id => $c) {
            if ($c['inativo']) continue;
            $ok = str_contains(mb_strtolower($c['nome'] . ' ' . $c['fant']), $q) || ($dig !== '' && strlen($dig) >= 3 && str_contains(preg_replace('/\D+/', '', $c['doc']), $dig));
            if ($ok) { $out[] = ['id' => (string)$id, 'nome' => $c['nome'], 'doc' => $c['doc']]; if (count($out) >= 25) break; }
        }
        ao_json(['itens' => $out]);
    }
    /* ---------------- descontos de corretores + fila do Pix ---------------- */
    if ($a === 'desc_opcoes') {
        $emp = ao_empresa((string)($_GET['emp'] ?? ''));
        $forn = (int)($_GET['forn'] ?? 0); $data = (string)($_GET['data'] ?? '');
        if (!$forn) ao_json(['erro' => 'escolha o corretor/fornecedor'], 400);
        $o = AoDesconto::opcoes($emp, $forn, preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $data) ? $data : '');
        $ad = null; $erroAd = '';
        try { $ad = AoDesconto::contaAdiantamento($emp); } catch (Throwable $e) { $erroAd = $e->getMessage(); }
        $ult = $pdo->prepare("SELECT valor, r_id, obs_desc FROM ao_descontos WHERE empresa = ? AND forn = ? AND status IN ('ok','aviso') ORDER BY id DESC LIMIT 1");
        $ult->execute([$emp, $forn]); $ult = $ult->fetch() ?: null;
        $ctx = AoCache::nomes(AoCache::contexto($emp));
        $lim = fn($t) => ['id' => (string)$t['id'], 'doc' => $t['doc'], 'nf' => $t['nf'], 'parc' => $t['parc'], 'venc' => $t['venc'], 'prev' => $t['prev'], 'valor' => $t['saldo'] ?? $t['valor'], 'original' => $t['valor'],
            'status' => $t['status'], 'obs' => $t['obs'], 'cc' => $ctx['cc'][(string)$t['cc']] ?? (string)$t['cc'], 'cat' => $t['cat'], 'ci' => $t['ci']];
        // acordos da pessoa (PF/PJ) com a sugestão para este relatório (base = valor bruto das contas a pagar da data)
        $acordos = [];
        try {
            $ref = preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $data, $mm) ? "$mm[3]-$mm[2]-$mm[1]" : date('Y-m-d');
            AoAcordos::autoVincular($emp);
            $k = AoAcordos::chaveDe($emp, (string)$forn);
            $acordos = array_values(array_filter(AoAcordos::lista($ref, $emp), fn($x) => $x['chave'] === $k && $x['ativo']));
            $acordos = AoAcordos::marcarParcelas($acordos, array_map(fn($t) => ['id' => $t['id'], 'forn' => $t['forn'], 'valor' => $t['valor'], 'venc' => $t['venc'], 'doc' => $t['doc']], $o['R']), $emp, $ref);
            $base = $data !== '' ? array_sum(array_map(fn($t) => (float)$t['valor'], $o['P'])) : 0;
            $disp = $data !== '' ? array_sum(array_map(fn($t) => (float)($t['saldo'] ?? $t['valor']), $o['P'])) : 0;
            $sug = AoAcordos::sugerir($acordos, $ref, round($base, 2), $data !== '' ? round($disp, 2) : null);
            // conta a receber de cada acordo: parcela fixa → a mais antiga em aberto com esse valor; % → a de maior valor (a dívida consolidada)
            $rs = $o['R']; usort($rs, fn($x, $y) => strcmp(implode('', array_reverse(explode('/', (string)$x['venc']))), implode('', array_reverse(explode('/', (string)$y['venc'])))));
            foreach ($acordos as &$ac) {
                $s = $sug[$ac['id']] ?? ['valor' => 0, 'motivo' => '']; $ac['sugestao'] = $s['valor']; $ac['motivo'] = $s['motivo']; $ac['obs_sug'] = $s['valor'] > 0 ? AoAcordos::obs($ac, $s['valor']) : '';
                $r = null;
                if (!empty($ac['prox'])) foreach ($rs as $x) if ((string)$x['id'] === $ac['prox']['id']) { $r = $x; break; }   // a parcela que vence primeiro
                if (!$r && $rs) { $m = $rs; usort($m, fn($x, $y) => (float)$y['valor'] <=> (float)$x['valor']); $r = $m[0]; }
                $ac['r_sug'] = $r ? (string)$r['id'] : '';
                unset($ac['lanc']);
            }
            unset($ac);
        } catch (Throwable $e) { $acordos = []; }
        ao_json(['acordos' => $acordos, 'P' => array_map($lim, $o['P']), 'R' => array_map($lim, $o['R']), 'ad' => $ad, 'erro_ad' => $erroAd,
            'sugestao' => $ult ? ['valor' => (float)$ult['valor'], 'r_id' => (string)$ult['r_id'], 'obs_desc' => (string)$ult['obs_desc']] : null,
            'cache' => ['P' => AoCache::estado($emp, 'P'), 'R' => AoCache::estado($emp, 'R')]]);
    }
    if ($a === 'hist_lista') {   // histórico de descontos lido do Omie (todas as empresas)
        $ok = fn($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d) ? (string)$d : null;
        $itens = AoHistorico::lista($ok($_GET['de'] ?? null), $ok($_GET['ate'] ?? null));
        // acordos: a que acordo cada baixa está ligada, e quais acordos a pessoa tem (para vincular na linha)
        AoAcordos::tabela($pdo); $lig = [];
        $ligD = [];
        foreach ($pdo->query('SELECT empresa, baixa_id, desconto_id, acordo_id, valor, origem FROM ao_acordo_lanc')->fetchAll() as $l) {
            if ($l['baixa_id'] !== null) $lig[$l['empresa'] . ':' . $l['baixa_id']] = $l; elseif ($l['desconto_id']) $ligD[(int)$l['desconto_id']] = $l;   // lançado pela ferramenta: liga pelo desconto
        }
        $acs = []; foreach ($pdo->query('SELECT id, empresa, chave, titulo FROM ao_acordos')->fetchAll() as $x) $acs[$x['empresa'] . ':' . $x['chave']][] = ['id' => (int)$x['id'], 'titulo' => $x['titulo']];
        foreach ($itens as &$it) {
            $k = AoAcordos::chaveDe($it['emp'], $it['forn_id']); $l = $lig[$it['emp'] . ':' . $it['baixa_id']] ?? ($it['desconto_id'] ? ($ligD[$it['desconto_id']] ?? null) : null);
            $it['acordos'] = $acs[$it['emp'] . ':' . $k] ?? [];
            $it['acordo'] = $l ? ['id' => (int)$l['acordo_id'], 'valor' => (float)$l['valor'], 'origem' => $l['origem']] : null;
        }
        unset($it);
        ao_json(['itens' => $itens, 'adiantados' => AoHistorico::adiantados(), 'sync' => AoHistorico::estado(), 'empresas' => array_keys(ao_empresas())]);
    }
    if ($a === 'hist_sync') {    // relê do Omie as baixas de desconto de UMA empresa (lock: uma leitura por vez)
        if (!$post) ao_json(['erro' => 'use POST'], 405);
        $emp = ao_empresa((string)($in['emp'] ?? ''));
        $lk = fopen(AoCache::dir() . '/desc-hist.lock', 'c');
        if (!$lk || !flock($lk, LOCK_EX | LOCK_NB)) ao_json(['erro' => 'já tem uma atualização do histórico rodando — tente em 1 minuto'], 409);
        @set_time_limit(170);
        try { $r = AoHistorico::sincronizar($emp); $r['vinculadas'] = AoAcordos::autoVincular($emp); } finally { flock($lk, LOCK_UN); fclose($lk); }
        ao_json($r);
    }
    if ($a === 'hist_corrigir') {
        if (!$post) ao_json(['erro' => 'use POST'], 405);
        $jr = trim((string)($in['juros'] ?? ''));
        AoHistorico::corrigir((int)($in['id'] ?? 0), (string)($in['classe'] ?? ''), $jr !== '' ? (float)str_replace(',', '.', str_replace('.', '', $jr)) : null);
        ao_json(['ok' => true]);
    }
    if ($a === 'hist_vincular') {
        if (!$post) ao_json(['erro' => 'use POST'], 405);
        $v = trim((string)($in['valor'] ?? ''));
        AoAcordos::vincular((int)($in['id'] ?? 0), (int)($in['acordo'] ?? 0), $v !== '' ? (float)str_replace(',', '.', str_replace('.', '', $v)) : null);
        ao_json(['ok' => true]);
    }
    if ($a === 'acordos_lista') {
        $ref = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['ref'] ?? '')) ? (string)$_GET['ref'] : null;
        $acs = AoAcordos::lista($ref); $out = [];
        foreach (array_unique(array_column($acs, 'empresa')) as $e) {   // parcelas no contas a receber (cache do Alterador)
            $rs = [];
            foreach ((AoCache::titulos($e, 'R')['itens'] ?? []) as $t) if (empty($t['pago']) && stripos((string)($t['status'] ?? ''), 'CANCEL') === false)
                $rs[] = ['id' => $t['id'], 'forn' => $t['forn'], 'valor' => $t['valor'], 'venc' => $t['venc'], 'doc' => $t['doc']];
            $out = array_merge($out, AoAcordos::marcarParcelas(array_values(array_filter($acs, fn($a) => $a['empresa'] === $e)), $rs, $e, $ref ?: date('Y-m-d')));
        }
        ao_json(['acordos' => $out]);
    }
    if ($a === 'acordos_agenda') {   // quem tem acordo e relatório na data, com a sugestão de cada acordo
        $emp = ao_empresa((string)($_GET['emp'] ?? ''));
        $ref = (string)($_GET['data'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ref)) ao_json(['erro' => 'data inválida'], 400);
        try { AoAcordos::autoVincular($emp); } catch (Throwable $e) {}
        ao_json(['itens' => AoAcordos::agenda($emp, $ref)]);
    }
    if ($a === 'acordo_salvar') {
        if (!$post) ao_json(['erro' => 'use POST'], 405);
        $id = AoAcordos::salvar((array)($in['acordo'] ?? []));
        if (!empty($_FILES['termo']['name'])) AoAcordos::salvarTermo($id, $_FILES['termo']);
        ao_json(['id' => $id]);
    }
    if ($a === 'acordo_excluir') {
        if (!$post) ao_json(['erro' => 'use POST'], 405);
        AoAcordos::excluir((int)($in['id'] ?? 0)); ao_json(['ok' => true]);
    }
    if ($a === 'acordo_termo') {
        if (!$post || empty($_FILES['termo']['name'])) ao_json(['erro' => 'envie o arquivo'], 400);
        AoAcordos::salvarTermo((int)($in['id'] ?? 0), $_FILES['termo']); ao_json(['ok' => true]);
    }
    if ($a === 'acordo_termo_ver') AoAcordos::baixarTermo((int)($_GET['id'] ?? 0));
    if ($a === 'desc_lista') {
        $rs = $pdo->query("SELECT d.*, us.nome AS por FROM ao_descontos d LEFT JOIN users us ON us.id = d.criado_por ORDER BY d.id DESC LIMIT 60")->fetchAll();
        $fila = $pdo->query("SELECT * FROM ao_fila_pix WHERE status = 'pendente' OR feito_em > NOW() - INTERVAL 3 DAY OR criado_em > NOW() - INTERVAL 3 DAY ORDER BY id DESC LIMIT 100")->fetchAll();
        $emps = ao_empresas();
        ao_json(['descontos' => array_map(fn($d) => ['id' => (int)$d['id'], 'empresa' => $emps[$d['empresa']] ?? $d['empresa'], 'forn' => $d['forn_nome'], 'data' => $d['data_prev'], 'valor' => (float)$d['valor'],
                'itens' => json_decode((string)$d['p_itens'], true) ?: [], 'recs' => json_decode((string)($d['r_itens'] ?? ''), true) ?: [], 'obs_desc' => $d['obs_desc'], 'obs_rec' => $d['obs_rec'], 'status' => $d['status'], 'msg' => $d['msg'], 'por' => $d['por'],
                'em' => date('d/m/Y H:i', strtotime($d['criado_em']))], $rs),
            'fila' => array_map(fn($f) => ['id' => (int)$f['id'], 'empresa' => $emps[$f['empresa']] ?? $f['empresa'], 'doc' => $f['doc'], 'forn' => $f['forn_nome'], 'saldo' => (float)$f['saldo'],
                'valor_pag' => (float)$f['valor_pag_antes'], 'status' => $f['status'], 'msg' => $f['msg'], 'em' => date('d/m H:i', strtotime($f['criado_em']))], $fila),
            'rotina' => AoFila::resumoCfg() + AoFila::estado(), 'admin' => is_admin()]);
    }
    if ($a === 'fila') {   // usada pela rotina do Claude (no Chrome do Jhony, logado no portal)
        $st = $pdo->query("SELECT * FROM ao_fila_pix WHERE status = 'pendente' ORDER BY id")->fetchAll();
        $emps = ao_empresas();
        ao_json(['itens' => array_map(fn($f) => ['id' => (int)$f['id'], 'empresa' => $f['empresa'], 'empresa_nome' => $emps[$f['empresa']] ?? $f['empresa'], 'doc' => $f['doc'],
            'p_id' => (string)$f['p_id'], 'fornecedor' => $f['forn_nome'], 'saldo' => (float)$f['saldo'], 'valor_pagamento_atual' => (float)$f['valor_pag_antes'], 'tentativas' => (int)$f['tentativas']], $st),
            'instrucao' => 'Para cada item: no Omie da empresa, Contas a Pagar, filtrar Nº do documento = doc, abrir o título, aba "Integração Bancária e CNAB", Valor do Pagamento = 0,00, Salvar. Depois chamar a=fila_conferir&id=<id>.']);
    }
    if ($a === 'fila_conferir' || $a === 'fila_erro') {
        $ids = $a === 'fila_conferir' && ($_GET['id'] ?? $in['id'] ?? '') === 'todos'
            ? array_column($pdo->query("SELECT id FROM ao_fila_pix WHERE status = 'pendente'")->fetchAll(), 'id')
            : [(int)($_GET['id'] ?? $in['id'] ?? 0)];
        $out = [];
        foreach ($ids as $id) {
            $it = $pdo->query('SELECT * FROM ao_fila_pix WHERE id = ' . (int)$id)->fetch();
            if (!$it) continue;
            if ($a === 'fila_erro') { AoFila::marcar($pdo, (int)$id, 'erro', mb_substr('rotina: ' . (string)($_GET['msg'] ?? $in['msg'] ?? 'falhou'), 0, 500)); $out[$id] = ['status' => 'erro']; continue; }
            if ($it['status'] !== 'pendente' && $it['status'] !== 'erro') { $out[$id] = ['status' => $it['status']]; continue; }
            $out[$id] = AoFila::conferir($pdo, $it);
        }
        ao_json(['resultado' => $out]);
    }
    if ($a === 'historico') {
        $rs = $pdo->query("SELECT r.*, us.nome AS por,
                (SELECT COUNT(*) FROM ao_itens i WHERE i.rodada_id = r.id) AS n,
                (SELECT COUNT(*) FROM ao_itens i WHERE i.rodada_id = r.id AND i.status IN ('conferido','ja_ok')) AS ok,
                (SELECT COUNT(*) FROM ao_itens i WHERE i.rodada_id = r.id AND i.status = 'aviso') AS avisos,
                (SELECT COUNT(*) FROM ao_itens i WHERE i.rodada_id = r.id AND i.status IN ('erro','nao_aplicado','conflito')) AS erros,
                (SELECT COUNT(*) FROM ao_itens i WHERE i.rodada_id = r.id AND i.status IN ('pendente','enviado')) AS abertos
            FROM ao_rodadas r LEFT JOIN users us ON us.id = r.criado_por ORDER BY r.id DESC LIMIT 60")->fetchAll();
        ao_json(['rodadas' => array_map(fn($r) => ['id' => (int)$r['id'], 'empresa' => $r['empresa'], 'tipos' => $r['tipos'], 'resumo' => $r['resumo'], 'por' => $r['por'],
            'em' => date('d/m/Y H:i', strtotime($r['criado_em'])), 'desfaz' => $r['desfaz_id'] ? (int)$r['desfaz_id'] : null, 'n' => (int)$r['n'], 'ok' => (int)$r['ok'],
            'avisos' => (int)$r['avisos'], 'erros' => (int)$r['erros'], 'abertos' => (int)$r['abertos'], 'status' => $r['status']], $rs)]);
    }
    if ($a === 'rodada') {
        ao_json(ao_rodada_view($pdo, (int)($_GET['id'] ?? 0)));
    }
    if ($a === 'exportar') {
        $v = ao_rodada_view($pdo, (int)($_GET['id'] ?? 0));
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="alterador-omie-rodada-' . $v['rodada']['id'] . '.csv"');
        $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
        fputcsv($o, ['Tipo', 'Código Omie', 'Cód. integração', 'Fornecedor/Cliente', 'Campo', 'Antes', 'Pedido', 'Situação', 'Mensagem'], ';');
        foreach ($v['itens'] as $i) {
            $campos = $i['campos'] ?: [['rot' => '', 'antes' => '', 'alvo' => '']];
            foreach ($campos as $c) fputcsv($o, [$i['tipo'] === 'R' ? 'Receber' : 'Pagar', $i['omie_id'], $i['ci'], $i['nome'], $c['rot'], $c['antes'], $c['alvo'], $i['status_rot'], $i['msg']], ';');
        }
        fclose($o); exit;
    }
    if (!$post) ao_json(['erro' => 'ação inválida'], 400);

    /* ---------------- escrita ---------------- */
    if ($a === 'atualizar') {
        $emp = ao_empresa((string)($in['emp'] ?? ''));
        $tipo = ($in['tipo'] ?? 'P') === 'R' ? 'R' : 'P';
        $modo = in_array($in['modo'] ?? '', ['auto', 'incremental', 'completa'], true) ? $in['modo'] : 'auto';
        $prazo = microtime(true) + 20;
        OmieEnvio::$prazo = $prazo;
        $msgs = [];
        if (!empty($in['cadastros'])) {
            try { AoCache::catalogo($emp, $modo !== 'auto'); }
            catch (Throwable $e) { $msgs[] = 'categorias/contas: ' . $e->getMessage(); }
            try { AoCache::cadastros($emp, $modo !== 'auto'); }
            catch (OmieContinuar $e) { ao_json(['ok' => true, 'continuar' => true, 'msg' => 'lendo os cadastros de clientes/fornecedores… (' . $e->getMessage() . ')']); }
            catch (Throwable $e) { $msgs[] = 'cadastros: ' . $e->getMessage(); }
        }
        $r = AoCache::atualizar($emp, $tipo, $modo, $prazo);
        if ($msgs) $r['msg'] .= ' · ' . implode(' · ', $msgs);
        $r['estado'] = AoCache::estado($emp, $tipo);
        ao_json($r);
    }
    if ($a === 'previa' || $a === 'criar') {
        $emp = ao_empresa((string)($in['emp'] ?? ''));
        [$titulos, $tipos] = ao_titulos_escolhidos($emp, (array)($in['itens'] ?? []));
        $ops = array_values((array)($in['ops'] ?? []));
        $opts = ao_opts((array)($in['opts'] ?? []));
        $ctx = AoCache::contexto($emp);
        $erros = AoRegras::validarOps($ops, $tipos, $ctx);
        if ($erros) ao_json(['erros' => $erros]);
        $res = AoRegras::preparar($titulos, $ops, $opts, $ctx);
        if ($a === 'previa') ao_json(['linhas' => array_map(fn($x) => ao_linha_previa($x, $ctx), $res), 'resumo' => AoRegras::resumo($ops, AoCache::nomes($ctx))]);
        $id = ao_criar_rodada($pdo, $u, $emp, $tipos, $ops, $opts, $res, $ctx, null);
        ao_json(ao_rodada_view($pdo, $id));
    }
    if ($a === 'enviar' || $a === 'conferir') {
        $it = ao_item($pdo, (int)($in['item'] ?? 0));
        $rod = $pdo->query('SELECT * FROM ao_rodadas WHERE id = ' . (int)$it['rodada_id'])->fetch();
        $emp = ao_empresa((string)$rod['empresa']);
        $esperado = $a === 'enviar' ? 'pendente' : 'enviado';
        if ($it['status'] !== $esperado) ao_json(['item' => ao_item_view($it, null), 'msg' => 'item já está como ' . $it['status']]);
        $ctx = AoCache::contexto($emp);
        $r = $a === 'enviar' ? AoExec::enviar($pdo, $emp, $rod, $it, $ctx) : AoExec::conferir($pdo, $emp, $it, $ctx);
        $pdo->prepare('UPDATE ao_itens SET status = ?, msg = ? WHERE id = ?')->execute([$r['status'], $r['msg'], $it['id']]);
        if (!empty($r['parar'])) $pdo->prepare("UPDATE ao_rodadas SET status = 'pausada' WHERE id = ?")->execute([$rod['id']]);
        ao_fechar_se_terminou($pdo, (int)$rod['id']);
        $it = ao_item($pdo, (int)$it['id']);
        ao_json(['item' => ao_item_view($it, AoCache::nomes($ctx)), 'tentar_em' => $r['tentar_em'] ?? null, 'parar' => !empty($r['parar'])]);
    }
    if ($a === 'parar') {
        $id = (int)($in['rodada'] ?? 0);
        $pdo->prepare("UPDATE ao_itens SET status = 'pulado', msg = 'não enviado (rodada interrompida por você)' WHERE rodada_id = ? AND status = 'pendente'")->execute([$id]);
        ao_fechar_se_terminou($pdo, $id);
        ao_json(ao_rodada_view($pdo, $id));
    }
    if ($a === 'retomar') {
        $id = (int)($in['rodada'] ?? 0);
        $pdo->prepare("UPDATE ao_rodadas SET status = 'executando' WHERE id = ?")->execute([$id]);
        ao_json(ao_rodada_view($pdo, $id));
    }
    if ($a === 'reconferir') {
        $id = (int)($in['rodada'] ?? 0);
        $pdo->prepare("UPDATE ao_itens SET status = 'enviado', passo = 3, falhas = 0, msg = 'reconferindo…' WHERE rodada_id = ? AND status IN ('aviso','nao_aplicado') AND enviado_em > 0")->execute([$id]);
        $pdo->prepare("UPDATE ao_rodadas SET status = 'executando' WHERE id = ?")->execute([$id]);
        ao_json(ao_rodada_view($pdo, $id));
    }
    if ($a === 'desfazer') {
        $id = (int)($in['rodada'] ?? 0);
        $rod = $pdo->query('SELECT * FROM ao_rodadas WHERE id = ' . $id)->fetch();
        if (!$rod) ao_json(['erro' => 'rodada não encontrada'], 404);
        $emp = ao_empresa((string)$rod['empresa']);
        $st = $pdo->prepare("SELECT * FROM ao_itens WHERE rodada_id = ? AND status IN ('conferido','aviso') AND payload IS NOT NULL"); $st->execute([$id]);
        $fixos = []; $escolha = []; $campos = []; $semVolta = [];
        foreach ($st->fetchAll() as $i) {
            $antes = json_decode((string)$i['antes'], true) ?: []; $pay = json_decode((string)$i['payload'], true) ?: [];
            $f = [];
            foreach ($pay as $c => $v) {
                if ($c === 'obs' || $c === 'pix') { $semVolta[$c] = true; continue; }
                $f[$c] = $antes[$c] ?? null; $campos[$c] = true;
            }
            if ($f) { $fixos[$i['tipo'] . $i['omie_id']] = $f; $escolha[] = [$i['tipo'], (int)$i['omie_id']]; }
        }
        if (!$fixos) ao_json(['erros' => ['não há o que desfazer nesta rodada' . ($semVolta ? ' (observação e forma de pagamento Pix não têm como voltar pela API)' : '')]]);
        [$titulos, $tipos] = ao_titulos_escolhidos($emp, $escolha);
        $ctx = AoCache::contexto($emp);
        $ops = array_map(fn($c) => ['campo' => $c], array_keys($campos));
        $res = AoRegras::preparar($titulos, [], ['ordem' => 'tabela'], $ctx, $fixos);
        $nid = ao_criar_rodada($pdo, $u, $emp, $tipos, $ops, ['ordem' => 'tabela'], $res, $ctx, $id, $fixos);
        $v = ao_rodada_view($pdo, $nid);
        if ($semVolta) $v['aviso'] = 'Observação e forma de pagamento Pix não voltam: o Omie só acrescenta linhas na observação e não devolve a chave Pix antiga.';
        ao_json($v);
    }
    if ($a === 'desc_executar') {
        $emp = ao_empresa((string)($in['emp'] ?? ''));
        $itens = array_values(array_filter(array_map(fn($x) => [(int)($x[0] ?? 0), round((float)($x[1] ?? 0), 2)], (array)($in['itens'] ?? [])), fn($x) => $x[0] && $x[1] > 0));
        if (!$itens) ao_json(['erro' => 'escolha de qual(is) conta(s) a pagar descontar e o valor'], 400);
        // contas a receber: várias ([[id, valor], ...] em "rs") ou uma só ("r_id", recebe tudo)
        $rs = array_values(array_filter(array_map(fn($x) => [(int)($x[0] ?? 0), round((float)($x[1] ?? 0), 2)], (array)($in['rs'] ?? [])), fn($x) => $x[0] && $x[1] > 0));
        if (!$rs && (int)($in['r_id'] ?? 0)) $rs = (int)$in['r_id'];
        if (!$rs) ao_json(['erro' => 'escolha a conta a receber que recebe o valor'], 400);
        $obsDesc = trim((string)($in['obs_desc'] ?? '')); $obsRec = trim((string)($in['obs_rec'] ?? ''));
        if ($obsDesc === '') ao_json(['erro' => 'preencha a observação do desconto'], 400);
        if ($obsRec === '') $obsRec = 'Descontado no relatório {doc}.';
        @set_time_limit(300); ignore_user_abort(true);   // fechar a aba no meio não pode deixar o desconto pela metade
        $r = AoDesconto::executar($pdo, $u, $emp, (int)$in['forn'], (string)($in['forn_nome'] ?? ''), (string)($in['data'] ?? ''), $itens, $rs, $obsDesc, $obsRec);
        $partes = array_values(array_filter(array_map(fn($x) => [(int)($x[0] ?? 0), round((float)($x[1] ?? 0), 2)], (array)($in['acordos'] ?? [])), fn($x) => $x[0] && $x[1] > 0));
        if ($partes && !empty($r['id']) && ($r['ok'] ?? false)) { try { AoAcordos::registrarDesconto((int)$r['id'], $emp, $partes); } catch (Throwable $e) {} }
        // o cache local passa a mostrar as baixas
        foreach ($itens as [$pid]) { try { AoCache::lembrar($emp, ['tipo' => 'P'] + array_diff_key(AoDesconto::ler($emp, 'P', $pid, 1), ['saldo' => 1, 'baixas' => 1])); } catch (Throwable $e) {} }
        foreach (is_int($rs) ? [[$rs]] : $rs as [$xid]) { try { AoCache::lembrar($emp, ['tipo' => 'R'] + array_diff_key(AoDesconto::ler($emp, 'R', (int)$xid, 1), ['saldo' => 1, 'baixas' => 1])); } catch (Throwable $e) {} }
        ao_json($r);
    }
    if ($a === 'desc_desfazer') {
        ao_json(['msg' => AoDesconto::desfazer($pdo, (int)($in['id'] ?? 0))]);
    }
    if ($a === 'rotina_config') {
        if (!is_admin()) ao_json(['erro' => 'só admin configura a rotina'], 403);
        ao_json(['erro' => 'desativado em 08/12/2026: a fila do Pix roda pela tarefa agendada no Chrome do Jhony (seg–sex, 8h–19h)'], 410);
        AoFila::salvarCfg(trim((string)($in['url'] ?? '')), trim((string)($in['token'] ?? '')));
        ao_json(['ok' => true, 'rotina' => AoFila::resumoCfg()]);
    }
    if ($a === 'fila_disparar') {
        ao_json(['msg' => AoFila::disparar($pdo, true)]);
    }
    if ($a === 'receita_salvar') {
        $nome = trim((string)($in['nome'] ?? ''));
        if ($nome === '' || !($in['ops'] ?? null)) ao_json(['erro' => 'dê um nome e escolha as alterações'], 400);
        $pdo->prepare('INSERT INTO ao_receitas (nome, ops, opts, criado_por) VALUES (?,?,?,?)')->execute([mb_substr($nome, 0, 120), json_encode($in['ops'], JSON_UNESCAPED_UNICODE), json_encode($in['opts'] ?? [], JSON_UNESCAPED_UNICODE), $u['id']]);
        ao_json(['ok' => true]);
    }
    if ($a === 'receita_excluir') {
        $pdo->prepare('DELETE FROM ao_receitas WHERE id = ?')->execute([(int)($in['id'] ?? 0)]);
        ao_json(['ok' => true]);
    }
    ao_json(['erro' => 'ação inválida'], 400);
} catch (OmieContinuar $e) {
    ao_json(['ok' => true, 'continuar' => true, 'msg' => $e->getMessage()]);
} catch (Throwable $e) {
    ao_json(['erro' => preg_replace('/^Omie:\s*(ERROR:\s*)?/u', 'Omie: ', $e->getMessage())], 500);
}

/* ---------------- helpers ---------------- */

function ao_opts(array $o): array
{
    return ['ordem' => in_array($o['ordem'] ?? '', ['venc', 'prev', 'emis', 'id', 'forn', 'tabela'], true) ? $o['ordem'] : 'venc',
        'seq' => ['inicio' => (int)($o['seq']['inicio'] ?? 1), 'passo' => (int)($o['seq']['passo'] ?? 1) ?: 1, 'digitos' => max(1, min(10, (int)($o['seq']['digitos'] ?? 3))), 'reinicia' => ($o['seq']['reinicia'] ?? '') === 'forn' ? 'forn' : 'nada'],
        'seqdata' => ['inicio' => (string)($o['seqdata']['inicio'] ?? ''), 'passo' => (int)($o['seqdata']['passo'] ?? 1) ?: 1, 'unidade' => ($o['seqdata']['unidade'] ?? 'm') === 'd' ? 'd' : 'm', 'fmt' => (string)($o['seqdata']['fmt'] ?? 'dd/mm/aaaa')]];
}

/** títulos do cache na ordem em que vieram da tela. @return array{0: list<array>, 1: string} (títulos, tipos P|R|PR) */
function ao_titulos_escolhidos(string $emp, array $itens): array
{
    if (!$itens) ao_json(['erros' => ['selecione pelo menos um título']]);
    if (count($itens) > 2000) ao_json(['erros' => ['no máximo 2.000 títulos por rodada']]);
    $cache = ['P' => AoCache::titulos($emp, 'P')['itens'] ?? [], 'R' => AoCache::titulos($emp, 'R')['itens'] ?? []];
    $out = []; $tp = [];
    foreach ($itens as $x) {
        $tipo = ($x[0] ?? 'P') === 'R' ? 'R' : 'P'; $t = $cache[$tipo][(string)(int)($x[1] ?? 0)] ?? null;
        if (!$t) continue;
        $t['tipo'] = $tipo; $out[] = $t; $tp[$tipo] = true;
    }
    if (!$out) ao_json(['erros' => ['os títulos selecionados não estão mais na lista — atualize os títulos']]);
    ksort($tp);
    return [$out, implode('', array_keys($tp))];
}

function ao_linha_previa(array $x, array $ctx): array
{
    $t = $x['t']; $r = $x['r']; $nomes = AoCache::nomes($ctx);
    $campos = [];
    foreach ($r['novo'] as $c => $v) $campos[] = ['c' => $c, 'rot' => AoTitulo::rotulo($c, $t['tipo']), 'antes' => AoTitulo::mostrar($c, AoTitulo::valor($t, $c), $nomes), 'depois' => AoTitulo::mostrar($c, $v, $nomes)];
    return ['tipo' => $t['tipo'], 'id' => $t['id'], 'nome' => $nomes['forn'][(string)$t['forn']] ?? (string)$t['forn'], 'venc' => $t['venc'], 'valor' => $t['valor'], 'status' => $t['status'],
        'seq' => $x['pos'] + 1, 'total' => $x['total'], 'campos' => $campos, 'avisos' => $r['avisos'],
        'bloqueios' => array_map(fn($c, $m) => ($c === '*' ? '' : AoTitulo::rotulo($c, $t['tipo']) . ': ') . $m, array_keys($r['bloqueios']), $r['bloqueios'])];
}

function ao_criar_rodada(PDO $pdo, array $u, string $emp, string $tipos, array $ops, array $opts, array $res, array $ctx, ?int $desfaz, array $fixos = []): int
{
    $pdo->beginTransaction();
    $resumo = $desfaz ? 'Desfazer a rodada #' . $desfaz . ' (' . implode(', ', array_map(fn($o) => AoTitulo::rotulo($o['campo']), $ops)) . ')' : AoRegras::resumo($ops, AoCache::nomes($ctx));
    $pdo->prepare('INSERT INTO ao_rodadas (empresa, tipos, resumo, ops, opts, desfaz_id, criado_por, n_itens) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$emp, $tipos, $resumo, json_encode($ops, JSON_UNESCAPED_UNICODE), json_encode($opts, JSON_UNESCAPED_UNICODE), $desfaz, $u['id'], count($res)]);
    $rid = (int)$pdo->lastInsertId();
    $ins = $pdo->prepare('INSERT INTO ao_itens (rodada_id, tipo, omie_id, ci, nome, pos, total, antes, alvo, fixos, status, msg) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach ($res as $x) {
        $t = $x['t']; $r = $x['r'];
        $bl = array_map(fn($c, $m) => ($c === '*' ? '' : AoTitulo::rotulo($c, $t['tipo']) . ': ') . $m, array_keys($r['bloqueios']), $r['bloqueios']);
        if ($r['novo']) { $st = 'pendente'; $msg = $bl ? 'parte não será alterada — ' . implode('; ', $bl) : ''; }
        elseif ($bl) { $st = 'bloqueado'; $msg = implode('; ', $bl); }
        else { $st = 'ja_ok'; $msg = 'nada a mudar neste título'; }
        $f = $fixos[$t['tipo'] . $t['id']] ?? null;
        $ins->execute([$rid, $t['tipo'], $t['id'], $t['ci'], mb_substr((string)($ctx['forn'][(string)$t['forn']] ?? ''), 0, 200), $x['pos'], $x['total'],
            json_encode($t, JSON_UNESCAPED_UNICODE), json_encode($r['novo'], JSON_UNESCAPED_UNICODE), $f ? json_encode($f, JSON_UNESCAPED_UNICODE) : null, $st, $msg]);
    }
    $pdo->commit();
    ao_fechar_se_terminou($pdo, $rid);
    return $rid;
}

function ao_item(PDO $pdo, int $id): array
{
    $st = $pdo->prepare('SELECT * FROM ao_itens WHERE id = ?'); $st->execute([$id]);
    $it = $st->fetch(); if (!$it) ao_json(['erro' => 'item não encontrado'], 404);
    return $it;
}

function ao_item_view(array $it, ?array $nomes): array
{
    $nomes = $nomes ?? [];
    $antes = json_decode((string)$it['antes'], true) ?: []; $alvo = json_decode((string)$it['alvo'], true) ?: [];
    $campos = [];
    foreach ($alvo as $c => $v) $campos[] = ['c' => $c, 'rot' => AoTitulo::rotulo($c, (string)$it['tipo']), 'antes' => AoTitulo::mostrar($c, AoTitulo::valor($antes, $c), $nomes), 'alvo' => AoTitulo::mostrar($c, $v, $nomes)];
    return ['id' => (int)$it['id'], 'tipo' => $it['tipo'], 'omie_id' => (string)$it['omie_id'], 'ci' => $it['ci'], 'nome' => $it['nome'], 'seq' => (int)$it['pos'] + 1,
        'status' => $it['status'], 'status_rot' => AO_STATUS[$it['status']] ?? $it['status'], 'msg' => (string)$it['msg'], 'passo' => (int)$it['passo'],
        'venc' => (string)($antes['venc'] ?? ''), 'valor' => (float)($antes['valor'] ?? 0), 'campos' => $campos];
}

function ao_rodada_view(PDO $pdo, int $id): array
{
    $r = $pdo->query('SELECT r.*, us.nome AS por FROM ao_rodadas r LEFT JOIN users us ON us.id = r.criado_por WHERE r.id = ' . $id)->fetch();
    if (!$r) ao_json(['erro' => 'rodada não encontrada'], 404);
    $nomes = null;
    try { $nomes = AoCache::nomes(AoCache::contexto((string)$r['empresa'])); } catch (Throwable $e) {}
    $st = $pdo->prepare('SELECT * FROM ao_itens WHERE rodada_id = ? ORDER BY pos, id'); $st->execute([$id]);
    return ['rodada' => ['id' => (int)$r['id'], 'empresa' => $r['empresa'], 'empresa_nome' => ao_empresas()[$r['empresa']] ?? $r['empresa'], 'tipos' => $r['tipos'], 'resumo' => $r['resumo'],
            'status' => $r['status'], 'por' => $r['por'], 'em' => date('d/m/Y H:i', strtotime($r['criado_em'])), 'desfaz' => $r['desfaz_id'] ? (int)$r['desfaz_id'] : null],
        'itens' => array_map(fn($i) => ao_item_view($i, $nomes), $st->fetchAll())];
}

function ao_fechar_se_terminou(PDO $pdo, int $rid): void
{
    $n = (int)$pdo->query("SELECT COUNT(*) FROM ao_itens WHERE rodada_id = $rid AND status IN ('pendente','enviado')")->fetchColumn();
    if ($n === 0) $pdo->exec("UPDATE ao_rodadas SET status = 'concluida' WHERE id = $rid");
}
