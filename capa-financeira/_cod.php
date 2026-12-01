<?php
/* =====================================================================
   capa-financeira/_cod.php — trava de COD (código do imóvel) já usado.

   Um COD é de UMA venda. Antes de usar um COD (formulário de vendas, envio de capa — arquivo, lote ou Drive —,
   edição na revisão, processo de venda) o portal procura se ele já está em:
     · outra capa (em revisão/confirmada) que não seja versão da mesma capa;
     · outra venda do formulário (não cancelada);
     · outro processo de venda (campo "COD definitivo");
     · títulos do Omie (todas as empresas com API): código de integração 1234-P001/1234-R001 ou "COD: 1234" na observação.
   Achou: TRAVA. Só administrador do portal libera, depois de ver a lista, com motivo. A liberação fica gravada
   ({cod, chaves dos usos vistos, por, em, motivo}) e só vale para aquele COD e aqueles usos — surgiu uso novo, trava de novo.

   Não contam: versões da mesma capa (capa_anterior_id), a venda dona da capa e as capas dela, venda cancelada,
   capa descartada/substituída. Processo de venda × capa/venda do MESMO cliente é a mesma venda (o processo vem antes).
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
require_once __DIR__ . '/../recibos-omie/lib/OmieApi.php';

const CF_COD_OBS_RE = '/\bC[OÓ]D(?:IGO)?\.?\s*:?\s*(\d{2,6})\b/iu';

function cf_cod_norm(mixed $c): string
{
    $d = preg_replace('/\D+/', '', (string)$c) ?? '';
    return $d === '' ? '' : (ltrim($d, '0') ?: '0');
}

/* ---------------- índice dos CODs no Omie (cache por empresa) ----------------
   Lido com PesquisarLancamentos (traz a observação e as duas naturezas). Leitura completa a cada 7 dias, em pedaços
   de até ~8 s por requisição (a Hostinger corta requisições longas); no meio, atualização pelo que mudou desde a última. */
function cf_cod_omie_arq(string $emp): string
{
    $d = cf_data_dir() . '/omie-cache';
    if (!is_dir($d)) @mkdir($d, 0750, true);
    return $d . '/cods-' . preg_replace('/\W+/', '', $emp) . '.json';
}

/** COD de um título do Omie (código de integração nosso ou "COD: 1234" na observação); '' = sem COD */
function cf_cod_do_titulo(array $cab): array
{
    $ci = trim((string)($cab['cCodIntTitulo'] ?? ''));
    if (preg_match('/^(\d{1,6})-[PR]\d{3}$/', $ci, $m)) return [cf_cod_norm($m[1]), false];
    if (preg_match(CF_COD_OBS_RE, (string)($cab['observacao'] ?? ''), $m)) return [cf_cod_norm($m[1]), true];
    return ['', false];
}

function cf_cod_omie_reg(array $t, string $emp): ?array
{
    $c = $t['cabecTitulo'] ?? $t;
    [$cod, $manual] = cf_cod_do_titulo($c);
    if ($cod === '' || strtoupper((string)($c['cStatus'] ?? '')) === 'CANCELADO') return null;
    $cl = preg_match('/CLIENTE:\s*([^|\n]+)/u', (string)($c['observacao'] ?? ''), $m) ? trim($m[1]) : '';
    return ['cod' => $cod, 'e' => $emp, 'id' => (int)($c['nCodTitulo'] ?? 0), 'n' => (string)($c['cNatureza'] ?? ''), 'ci' => (string)($c['cCodIntTitulo'] ?? ''),
            'doc' => (string)($c['cCPFCNPJCliente'] ?? ''), 'v' => (float)($c['nValorTitulo'] ?? 0), 'd' => (string)($c['dDtVenc'] ?? ''), 's' => (string)($c['cStatus'] ?? ''),
            'cl' => mb_substr($cl, 0, 80), 'm' => $manual];
}

/**
 * Índice {cod: [títulos]} de todas as empresas. $forcarCompleta reinicia a leitura completa.
 * @return array{cods: array, completo: bool, progresso: string}
 */
function cf_cod_omie_indice(bool $forcarCompleta = false, float $orcamento = 3.0): array
{
    static $mem = null;   // na mesma requisição o índice é lido uma vez só (a revisão confere várias vezes)
    if ($mem !== null && !$forcarCompleta && ($mem['completo'] || $orcamento <= 0)) return $mem;
    $t0 = microtime(true); $tudo = []; $completo = true; $prog = [];
    foreach (OmieApi::contas() as $emp => $info) {
        $arq = cf_cod_omie_arq($emp);
        $ix = is_file($arq) ? (json_decode((string)file_get_contents($arq), true) ?: []) : [];
        $ix += ['completa_em' => 0, 'sync' => 0, 'parcial' => null, 'ids' => []];
        // reler pedido por admin: refaz a leitura inteira, mas continua usando a anterior até a nova terminar
        if ($forcarCompleta && empty($ix['refazer'])) { $ix['refazer'] = 1; $ix['parcial'] = null; @file_put_contents($arq, json_encode($ix, JSON_UNESCAPED_UNICODE)); }
        $velha = (time() - (int)$ix['completa_em']) > 7 * 86400 || !empty($ix['refazer']);
        $fh = @fopen($arq . '.lock', 'c');
        $livre = $fh && flock($fh, LOCK_EX | LOCK_NB);   // outra requisição já está lendo: usa o que tem
        try {
            if ($livre && OmieApi::bloqueadoPor($emp) <= 0) {
                if ($velha && $orcamento >= 5) {
                    // leitura completa (retomável) — só quando quem chama pode esperar (conferência na tela, relatório);
                    // gravações e a revisão usam o índice que já existe (a releitura semanal não trava ninguém)
                    $p = $ix['parcial'] ?? ['pag' => 1, 'tot' => 1, 'ids' => []];
                    while ((microtime(true) - $t0) < $orcamento) {
                        try { $r = OmieApi::call($emp, 'financas/pesquisartitulos/', 'PesquisarLancamentos', ['nPagina' => (int)$p['pag'], 'nRegPorPagina' => 100]); }
                        catch (RuntimeException $e) { if (preg_match('/n[ãa]o existem registros|Client-5113/iu', $e->getMessage())) { $p['tot'] = 0; break; } throw $e; }
                        foreach ($r['titulosEncontrados'] ?? [] as $t) if ($g = cf_cod_omie_reg($t, $emp)) $p['ids'][$g['id']] = $g;
                        $p['tot'] = max(1, (int)($r['nTotPaginas'] ?? 1)); $p['pag']++;
                        if ($p['pag'] > $p['tot'] || $p['pag'] > 400) break;
                    }
                    if ($p['pag'] > $p['tot'] || $p['tot'] === 0) { $ix['ids'] = $p['ids']; $ix['completa_em'] = time(); $ix['sync'] = time(); $ix['parcial'] = null; unset($ix['refazer']); }
                    else $ix['parcial'] = $p;
                    @file_put_contents($arq, json_encode($ix, JSON_UNESCAPED_UNICODE));
                } elseif ((int)$ix['completa_em'] && (time() - (int)$ix['sync']) > 600 && $orcamento > 0 && (microtime(true) - $t0) < $orcamento) {
                    // atualização: o que foi incluído/alterado desde a última (1 dia de folga)
                    $desde = date('d/m/Y', (int)$ix['sync'] - 86400); $mudou = [];
                    foreach (['dDtAltDe', 'dDtIncDe'] as $filtro) {
                        $pag = 1; $tot = 1;
                        do {
                            try { $r = OmieApi::call($emp, 'financas/pesquisartitulos/', 'PesquisarLancamentos', ['nPagina' => $pag, 'nRegPorPagina' => 100, $filtro => $desde]); }
                            catch (RuntimeException $e) { if (preg_match('/n[ãa]o existem registros|Client-5113/iu', $e->getMessage())) break; throw $e; }
                            foreach ($r['titulosEncontrados'] ?? [] as $t) { $c = $t['cabecTitulo'] ?? $t; $mudou[(int)($c['nCodTitulo'] ?? 0)] = cf_cod_omie_reg($t, $emp); }
                            $tot = max(1, (int)($r['nTotPaginas'] ?? 1)); $pag++;
                        } while ($pag <= $tot && $pag <= 40 && (microtime(true) - $t0) < $orcamento + 6);
                    }
                    foreach ($mudou as $id => $g) { if ($g) $ix['ids'][$id] = $g; else unset($ix['ids'][$id]); }
                    $ix['sync'] = time();
                    @file_put_contents($arq, json_encode($ix, JSON_UNESCAPED_UNICODE));
                }
            }
        } catch (Throwable $e) {
            $prog[] = $info['nome'] . ': não consegui ler o Omie agora (' . mb_substr($e->getMessage(), 0, 120) . ')';
        } finally { if ($fh) { if ($livre) flock($fh, LOCK_UN); fclose($fh); } }
        if (!(int)$ix['completa_em']) {
            $completo = false;
            $p = $ix['parcial'];
            $prog[] = $info['nome'] . ': lendo os títulos do Omie' . ($p ? ' (página ' . max(1, (int)$p['pag'] - 1) . ' de ' . (int)$p['tot'] . ')' : '');
        }
        // primeira leitura ainda no meio: confere com o que já foi lido
        $fonte = (int)$ix['completa_em'] ? $ix['ids'] : (array)($ix['parcial']['ids'] ?? []);
        foreach ($fonte as $g) if (is_array($g)) $tudo[$g['cod']][] = $g;
    }
    return $mem = ['cods' => $tudo, 'completo' => $completo, 'progresso' => implode(' · ', $prog)];
}

/* ---------------- contexto (o que é "a mesma venda") ---------------- */

/** todas as versões da capa (para trás e para frente) */
function cf_cod_cadeia(PDO $pdo, ?int $capaId): array
{
    if (!$capaId) return [];
    $ids = [$capaId => true]; $fila = [$capaId];
    $ant = $pdo->prepare('SELECT capa_anterior_id FROM cf_capas WHERE id = ?');
    $dep = $pdo->prepare('SELECT id FROM cf_capas WHERE capa_anterior_id = ?');
    while ($fila && count($ids) < 200) {
        $x = array_shift($fila);
        $ant->execute([$x]); $a = (int)$ant->fetchColumn();
        if ($a && !isset($ids[$a])) { $ids[$a] = true; $fila[] = $a; }
        $dep->execute([$x]); foreach ($dep->fetchAll(PDO::FETCH_COLUMN) as $d) { $d = (int)$d; if (!isset($ids[$d])) { $ids[$d] = true; $fila[] = $d; } }
    }
    return array_keys($ids);
}

function cf_cod_lib_ler(mixed $j): ?array { $l = is_array($j) ? $j : json_decode((string)$j, true); return is_array($l) && !empty($l['cod']) ? $l : null; }

/** contexto de uma capa já no portal: a cadeia dela, a venda dona (se veio do formulário) e as liberações já dadas */
function cf_cod_ctx_capa(PDO $pdo, array $capa): array
{
    $cadeia = cf_cod_cadeia($pdo, (int)$capa['id']);
    $cp = json_decode((string)($capa['compradores'] ?? ''), true) ?: [];
    $ctx = ['tipo' => 'capa', 'id' => (int)$capa['id'], 'capas' => $cadeia, 'venda' => 0, 'processo' => 0, 'clientes' => array_values(array_filter(array_merge([(string)($capa['cliente'] ?? '')], array_column($cp, 'nome')))),
            'docs' => array_values(array_filter(array_map(fn($c) => preg_replace('/\D+/', '', (string)($c['cpf'] ?? '')), $cp))), 'libs' => []];
    if ($l = cf_cod_lib_ler($capa['cod_liberacao'] ?? null)) $ctx['libs'][] = $l;
    try {
        $q = $pdo->prepare('SELECT * FROM cv_vendas WHERE capa_id IN (' . implode(',', array_map('intval', $cadeia)) . ') AND status <> \'cancelada\' LIMIT 1'); $q->execute();
        if ($v = $q->fetch()) { $ctx['venda'] = (int)$v['id']; if ($l = cf_cod_lib_ler($v['cod_liberacao'] ?? null)) $ctx['libs'][] = $l; }
    } catch (Throwable $e) {}
    return $ctx;
}

/** contexto de uma venda do formulário ($id 0 = ainda não gravada) */
function cf_cod_ctx_venda(PDO $pdo, int $id, array $nomes = []): array
{
    $ctx = ['tipo' => 'venda', 'id' => $id, 'capas' => [], 'venda' => $id, 'processo' => 0, 'clientes' => $nomes, 'libs' => []];
    if ($id) {
        $q = $pdo->prepare('SELECT * FROM cv_vendas WHERE id = ?'); $q->execute([$id]);
        if ($v = $q->fetch()) {
            $ctx['capas'] = cf_cod_cadeia($pdo, $v['capa_id'] ? (int)$v['capa_id'] : null);
            if ($l = cf_cod_lib_ler($v['cod_liberacao'] ?? null)) $ctx['libs'][] = $l;
            $q = $pdo->prepare('SELECT nome, documento FROM cv_compradores WHERE venda_id = ?'); $q->execute([$id]); $cs = $q->fetchAll();
            if (!$nomes) $ctx['clientes'] = array_column($cs, 'nome');
            $ctx['docs'] = array_values(array_filter(array_map(fn($d) => preg_replace('/\D+/', '', (string)$d), array_column($cs, 'documento'))));
        }
    }
    return $ctx;
}

/** contexto de um processo de venda */
function cf_cod_ctx_processo(PDO $pdo, int $id, ?array $dados = null): array
{
    $ctx = ['tipo' => 'processo', 'id' => $id, 'capas' => [], 'venda' => 0, 'processo' => $id, 'clientes' => [], 'libs' => []];
    try {
        $q = $pdo->prepare('SELECT nome FROM pv_compradores WHERE processo_id = ?'); $q->execute([$id]); $ctx['clientes'] = $q->fetchAll(PDO::FETCH_COLUMN);
        if ($dados === null) { $q = $pdo->prepare('SELECT dados FROM pv_processos WHERE id = ?'); $q->execute([$id]); $dados = json_decode((string)$q->fetchColumn(), true) ?: []; }
        if ($l = cf_cod_lib_ler($dados['cod_liberacao'] ?? null)) $ctx['libs'][] = $l;
    } catch (Throwable $e) {}
    return $ctx;
}

/** mesmo cliente? (um nome em comum, grafia parecida vale). Sem nome dos dois lados: não dá para afirmar → false */
function cf_cod_mesmo_cliente(array $a, array $b): bool
{
    require_once __DIR__ . '/_importar.php';
    $a = array_filter(array_map('strval', $a), fn($x) => trim($x) !== ''); $b = array_filter(array_map('strval', $b), fn($x) => trim($x) !== '');
    if (!$a || !$b) return false;
    foreach ($a as $x) foreach ($b as $y) if (cf_mesmo_cliente($x, $y)) return true;
    return false;
}

/* ---------------- onde o COD já está ---------------- */

/**
 * @return array{cod:string, usos: list<array{chaves:string[], tipo:string, titulo:string, detalhe:string, link:string}>, omie_completo:bool, omie_progresso:string}
 */
function cf_cod_usos(PDO $pdo, string $cod, array $ctx, bool $comOmie = true, float $orcamento = 3.0): array
{
    $cod = cf_cod_norm($cod);
    $out = ['cod' => $cod, 'usos' => [], 'omie_completo' => true, 'omie_progresso' => ''];
    if ($cod === '') return $out;
    $doProc = ($ctx['tipo'] ?? '') === 'processo';
    $ctxCapas = array_flip(array_map('intval', $ctx['capas'] ?? []));
    $variantes = array_values(array_unique([$cod, str_pad($cod, 4, '0', STR_PAD_LEFT)]));
    $in = implode(',', array_fill(0, count($variantes), '?'));

    // vendas do formulário (a venda do contexto e a dona das capas do contexto não contam)
    $vendasCapas = [];
    try {
        $q = $pdo->prepare("SELECT id, unidade, construtora, status, capa_id FROM cv_vendas WHERE cod_imovel IN ($in) AND status <> 'cancelada'"); $q->execute($variantes);
        $nm = $pdo->prepare('SELECT nome FROM cv_compradores WHERE venda_id = ? ORDER BY ordem');
        foreach ($q->fetchAll() as $v) {
            $cad = cf_cod_cadeia($pdo, $v['capa_id'] ? (int)$v['capa_id'] : null);
            foreach ($cad as $c) $vendasCapas[$c] = (int)$v['id'];
            if ((int)$v['id'] === (int)($ctx['venda'] ?? 0) || array_intersect_key(array_flip($cad), $ctxCapas)) continue;
            $nm->execute([(int)$v['id']]); $nomes = $nm->fetchAll(PDO::FETCH_COLUMN);
            if ($doProc && cf_cod_mesmo_cliente($nomes, $ctx['clientes'] ?? [])) continue;
            $out['usos'][] = ['chaves' => ['venda:' . (int)$v['id']], 'tipo' => 'venda', 'titulo' => 'Venda #' . (int)$v['id'] . ' no formulário de vendas',
                              'detalhe' => implode(' e ', $nomes) . ($v['construtora'] ? ' × ' . $v['construtora'] : '') . ($v['unidade'] ? ' · unidade ' . $v['unidade'] : ''), 'link' => '/capa-financeira/vendas/editar.php?id=' . (int)$v['id']];
        }
    } catch (Throwable $e) {}

    // capas (em revisão ou confirmadas) fora da cadeia do contexto
    $capasListadas = []; $jaNaCadeia = [];
    $q = $pdo->prepare("SELECT id, versao, cliente, construtora, unidade, status FROM cf_capas WHERE cod IN ($in) AND status IN ('revisao','confirmada') ORDER BY id DESC"); $q->execute($variantes);
    foreach ($q->fetchAll() as $c) {
        $id = (int)$c['id'];
        if (isset($ctxCapas[$id])) continue;
        $capasListadas[$id] = true;
        if (isset($vendasCapas[$id]) && ((int)$vendasCapas[$id] === (int)($ctx['venda'] ?? 0))) continue;
        if (isset($vendasCapas[$id])) continue;   // capa gerada por uma venda do formulário: a venda já está na lista
        if ($doProc && cf_cod_mesmo_cliente([(string)$c['cliente']], $ctx['clientes'] ?? [])) continue;
        // versões da mesma capa (as duas ainda em revisão/confirmada): um item só, o da versão mais nova
        if (isset($jaNaCadeia[$id])) { $out['usos'][$jaNaCadeia[$id]]['chaves'][] = 'capa:' . $id; continue; }
        foreach (cf_cod_cadeia($pdo, $id) as $x) $jaNaCadeia[$x] = count($out['usos']);
        $out['usos'][] = ['chaves' => ['capa:' . $id], 'tipo' => 'capa', 'titulo' => 'Capa #' . $id . ($c['versao'] > 1 ? ' (versão ' . (int)$c['versao'] . ')' : '') . ' — ' . ($c['status'] === 'revisao' ? 'em revisão' : 'confirmada'),
                          'detalhe' => trim((string)$c['cliente'] . ($c['construtora'] ? ' × ' . $c['construtora'] : '') . ($c['unidade'] ? ' · ' . $c['unidade'] : '')), 'link' => '/capa-financeira/revisar.php?id=' . $id];
    }

    // processos de venda (COD definitivo)
    try {
        $nm = $pdo->prepare('SELECT nome FROM pv_compradores WHERE processo_id = ? ORDER BY ordem');
        foreach ($pdo->query("SELECT id, obra, unidade, status, dados FROM pv_processos WHERE status NOT IN ('cancelado','recusado')") as $p) {
            if ((int)$p['id'] === (int)($ctx['processo'] ?? 0)) continue;
            $d = json_decode((string)$p['dados'], true) ?: [];
            if (cf_cod_norm($d['R']['cod'] ?? '') !== $cod) continue;
            $nm->execute([(int)$p['id']]); $nomes = $nm->fetchAll(PDO::FETCH_COLUMN);
            if (!$doProc && cf_cod_mesmo_cliente($nomes, $ctx['clientes'] ?? [])) continue;   // o processo desta mesma venda
            $out['usos'][] = ['chaves' => ['proc:' . (int)$p['id']], 'tipo' => 'processo', 'titulo' => 'Processo de venda #' . (int)$p['id'] . ' (' . $p['status'] . ')',
                              'detalhe' => implode(' e ', $nomes) . ($p['obra'] ? ' · ' . $p['obra'] : '') . ($p['unidade'] ? ' · ' . $p['unidade'] : ''), 'link' => '/processo-venda/processo.php?id=' . (int)$p['id']];
        }
    } catch (Throwable $e) {}

    // Omie
    if ($comOmie && OmieApi::contas()) {
        $ix = cf_cod_omie_indice(false, $orcamento);
        $out['omie_completo'] = $ix['completo']; $out['omie_progresso'] = $ix['progresso'];
        $tits = $ix['cods'][$cod] ?? [];
        if ($tits) {
            // títulos que são de capas do portal: os da cadeia do contexto não contam; os de outra capa listada já aparecem como a capa
            $cis = array_values(array_unique(array_filter(array_column($tits, 'ci'))));
            $dono = [];
            if ($cis) { $q = $pdo->prepare('SELECT codigo_integracao, capa_id FROM cf_lancamentos WHERE codigo_integracao IN (' . implode(',', array_fill(0, count($cis), '?')) . ')'); $q->execute($cis); foreach ($q->fetchAll() as $r) $dono[$r['codigo_integracao']][] = (int)$r['capa_id']; }
            $ids = array_column($tits, 'id'); $donoId = [];
            if ($ids) { $q = $pdo->prepare('SELECT omie_id, capa_id FROM cf_lancamentos WHERE omie_id IN (' . implode(',', array_map('intval', $ids)) . ')'); $q->execute(); foreach ($q->fetchAll() as $r) $donoId[(int)$r['omie_id']][] = (int)$r['capa_id']; }
            $grupos = [];
            foreach ($tits as $t) {
                $capas = array_merge($dono[$t['ci']] ?? [], $donoId[(int)$t['id']] ?? []);
                if ($capas && array_intersect_key(array_flip($capas), $ctxCapas)) continue;                 // é desta venda
                if ($capas && array_intersect_key(array_flip($capas), $capasListadas)) continue;            // aparece como a capa
                if ($capas && array_filter($capas, fn($c) => isset($vendasCapas[$c]) && $vendasCapas[$c] === (int)($ctx['venda'] ?? 0))) continue;
                // título do MESMO cliente (pelo nome na observação ou, a receber, pelo CPF de quem paga): é desta venda — lançado à mão antes
                // da capa, p.ex. Não trava capa/venda que já está no portal nem o processo (a duplicidade título a título é barrada na exportação).
                // Só trava quem ainda não está no portal (arquivo novo, venda nova sem capa): a venda já existe no Omie.
                $docsCtx = array_map(fn($d) => preg_replace('/\D+/', '', (string)$d), $ctx['docs'] ?? []);
                $mesmo = ($t['cl'] !== '' && cf_cod_mesmo_cliente([$t['cl']], $ctx['clientes'] ?? [])) || ($t['n'] === 'R' && $t['doc'] !== '' && in_array(preg_replace('/\D+/', '', $t['doc']), $docsCtx, true));
                if ($mesmo && ($doProc || $ctxCapas)) continue;
                $k = $t['e'] . '|' . ($t['cl'] !== '' ? mb_strtoupper($t['cl']) : $t['doc']);
                $g = &$grupos[$k];
                $g ??= ['e' => $t['e'], 'quem' => $t['cl'] !== '' ? $t['cl'] : ($t['doc'] ?: 'sem CPF/CNPJ'), 'n' => 0, 'v' => 0.0, 'manual' => 0, 'cis' => [], 'chaves' => [], 'R' => 0, 'P' => 0, 'd' => []];
                $g['n']++; $g['v'] += $t['v']; if ($t['m']) $g['manual']++; if ($t['ci'] !== '') $g['cis'][] = $t['ci']; $g['chaves'][] = 'omie:' . $t['e'] . ':' . $t['id'];
                $g[$t['n'] === 'P' ? 'P' : 'R']++; $g['d'][] = $t['d'];
                unset($g);
            }
            $nomesEmp = array_map(fn($c) => $c['nome'], OmieApi::contas());
            foreach ($grupos as $g) {
                $partes = []; if ($g['R']) $partes[] = $g['R'] . ' a receber'; if ($g['P']) $partes[] = $g['P'] . ' a pagar';
                $out['usos'][] = ['chaves' => $g['chaves'], 'tipo' => 'omie', 'titulo' => 'Omie ' . ($nomesEmp[$g['e']] ?? strtoupper($g['e'])) . ': ' . $g['n'] . ' título(s) — ' . implode(', ', $partes),
                                  'detalhe' => $g['quem'] . ' · total R$ ' . number_format($g['v'], 2, ',', '.') . ($g['cis'] ? ' · ' . implode(', ', array_slice(array_unique($g['cis']), 0, 3)) . (count(array_unique($g['cis'])) > 3 ? '…' : '') : '')
                                               . ($g['manual'] ? ' · ' . $g['manual'] . ' lançado(s) à mão com "COD ' . $cod . '" na observação' : ''), 'link' => ''];
            }
        }
    }
    return $out;
}

/* ---------------- liberação (só admin) ---------------- */

function cf_cod_chaves(array $usos): array { $k = []; foreach ($usos as $u) foreach ($u['chaves'] as $c) $k[] = $c; return array_values(array_unique($k)); }

/** a liberação cobre o COD e todos os usos de agora? */
function cf_cod_liberado(string $cod, array $usos, array $libs): bool
{
    if (!$usos) return true;
    $falta = cf_cod_chaves($usos);
    foreach ($libs as $l) if (cf_cod_norm($l['cod'] ?? '') === cf_cod_norm($cod)) $falta = array_diff($falta, (array)($l['chaves'] ?? []));
    return !$falta;
}

function cf_cod_segredo(): string
{
    $s = (string)cf_config('cod_segredo', '');
    if (strlen($s) < 32) { $s = bin2hex(random_bytes(32)); cf_config_set('cod_segredo', $s); }
    return $s;
}
/** liberação dada agora por um admin → token assinado (a tela manda junto ao gravar; vale 6 h) */
function cf_cod_token(array $lib): string
{
    $j = base64_encode(json_encode($lib, JSON_UNESCAPED_UNICODE));
    return $j . '.' . hash_hmac('sha256', $j, cf_cod_segredo());
}
function cf_cod_token_ler(mixed $tok): ?array
{
    if (!is_string($tok) || !str_contains($tok, '.')) return null;
    [$j, $h] = explode('.', $tok, 2);
    if (!hash_equals(hash_hmac('sha256', $j, cf_cod_segredo()), $h)) return null;
    $l = json_decode((string)base64_decode($j), true);
    if (!is_array($l) || empty($l['cod']) || (time() - (int)($l['ts'] ?? 0)) > 6 * 3600) return null;
    return $l;
}

/**
 * Confere o COD no contexto. Devolve null se pode seguir (sem uso, ou liberado), ou o bloqueio
 * {cod, usos, admin, msg, omie_completo, omie_progresso} para a tela mostrar o modal.
 * $token: liberação recém-dada por um admin (vira $libNova, para quem chama gravar na capa/venda/processo).
 */
function cf_cod_conferir(PDO $pdo, string $cod, array $ctx, mixed $token = null, ?array &$libNova = null, bool $comOmie = true, float $orcamento = 3.0): ?array
{
    $libNova = null;
    $r = cf_cod_usos($pdo, $cod, $ctx, $comOmie, $orcamento);
    if (!$r['usos']) return null;
    $libs = $ctx['libs'] ?? [];
    if ($t = cf_cod_token_ler($token)) { $libs[] = $t; }
    if (cf_cod_liberado($r['cod'], $r['usos'], $libs)) {
        if ($t && cf_cod_norm($t['cod']) === $r['cod']) $libNova = $t;
        return null;
    }
    return ['cod' => $r['cod'], 'usos' => $r['usos'], 'admin' => is_admin(), 'omie_completo' => $r['omie_completo'], 'omie_progresso' => $r['omie_progresso'],
            'msg' => 'O COD ' . $r['cod'] . ' já está em uso (' . count($r['usos']) . ' lugar(es)) — confira o código. Só um administrador do portal pode liberar seguir assim.'];
}

/** colunas da liberação (cria se faltar — o mesmo que a migração faz) */
function cf_cod_colunas(PDO $pdo): void
{
    static $ok = false; if ($ok) return;
    foreach (['cf_capas' => 'capa_flags_ok', 'cv_vendas' => 'cod_imovel'] as $t => $depois) {
        try {
            $q = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'cod_liberacao'"); $q->execute([$t]);
            if (!(int)$q->fetchColumn()) $pdo->exec("ALTER TABLE $t ADD COLUMN cod_liberacao TEXT NULL AFTER $depois");
        } catch (Throwable $e) {}
    }
    $ok = true;
}
function cf_cod_gravar_lib(PDO $pdo, string $tabela, int $id, ?array $lib): void
{
    if (!$lib || !$id || !in_array($tabela, ['cf_capas', 'cv_vendas'], true)) return;
    cf_cod_colunas($pdo);
    $pdo->prepare("UPDATE $tabela SET cod_liberacao = ? WHERE id = ?")->execute([json_encode($lib, JSON_UNESCAPED_UNICODE), $id]);
}

/** capa no portal travada pelo COD? (pendência da confirmação e barreira da exportação). null = ok */
function cf_cod_bloqueio_capa(PDO $pdo, array $capa, bool $comOmie = true): ?array
{
    if (cf_cod_norm($capa['cod'] ?? '') === '') return null;
    return cf_cod_conferir($pdo, (string)$capa['cod'], cf_cod_ctx_capa($pdo, $capa), null, $lixo, $comOmie);
}

/**
 * Capa que ainda vai ser importada (arquivo): com quem ela ficaria e se o COD está livre.
 * Mesmo COD + mesmo cliente de uma capa enviada pela capa financeira = nova versão dela (não trava).
 * @return array{bloqueio: ?array, anterior: ?int, separada: bool, lib: ?array}
 */
function cf_cod_importacao(PDO $pdo, array $capaUp, mixed $token = null): array
{
    $cod = cf_cod_norm($capaUp['cod'] ?? '');
    if ($cod === '') return ['bloqueio' => null, 'anterior' => null, 'separada' => false, 'lib' => null];
    $q = $pdo->prepare("SELECT * FROM cf_capas WHERE cod = ? AND status IN ('revisao','confirmada') ORDER BY versao DESC, id DESC LIMIT 1"); $q->execute([(string)$capaUp['cod']]);
    $ant = $q->fetch() ?: null; $anterior = null;
    if ($ant && cf_cod_mesmo_cliente([(string)$ant['cliente']], [(string)($capaUp['cliente'] ?? '')])) {
        $ctx = cf_cod_ctx_capa($pdo, $ant);
        if (!$ctx['venda']) $anterior = (int)$ant['id'];   // capa de venda do formulário não vira versão de planilha: trava
    }
    $cpUp = (array)($capaUp['compradores'] ?? []);
    $ctx = $anterior ? cf_cod_ctx_capa($pdo, $ant) : ['tipo' => 'arquivo', 'id' => 0, 'capas' => [], 'venda' => 0, 'processo' => 0, 'clientes' => array_values(array_filter(array_merge([(string)($capaUp['cliente'] ?? '')], array_column($cpUp, 'nome')))),
                                                     'docs' => array_values(array_filter(array_map(fn($c) => preg_replace('/\D+/', '', (string)($c['cpf'] ?? '')), $cpUp))), 'libs' => []];
    $bloq = cf_cod_conferir($pdo, $cod, $ctx, $token, $lib);
    return ['bloqueio' => $bloq, 'anterior' => $anterior, 'separada' => !$anterior && $ant !== null, 'lib' => $lib];
}
