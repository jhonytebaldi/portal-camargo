<?php
/* =====================================================================
   busca-bancos/lib/Busca.php — cobertura dos extratos e a busca unificada.
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/Importador.php';

final class BbCobertura
{
    /** contas com dados básicos, indexadas por id */
    public static function contas(PDO $pdo): array
    {
        $out = [];
        foreach ($pdo->query('SELECT c.*, (SELECT COUNT(*) FROM bb_lanc l WHERE l.conta_id = c.id) AS n_lanc FROM bb_contas c ORDER BY c.empresa, c.banco, c.apelido') as $c) $out[(int)$c['id']] = $c;
        return $out;
    }

    /** períodos cobertos por conta, já unidos: [conta_id => [[de, ate], ...]] */
    public static function intervalos(PDO $pdo): array
    {
        $out = [];
        foreach ($pdo->query('SELECT conta_id, periodo_de, periodo_ate FROM bb_arquivos ORDER BY conta_id, periodo_de, periodo_ate') as $a) {
            if ($a['periodo_ate'] < $a['periodo_de']) continue;   // gerado no 1º dia do período: não cobre nada ainda
            $cid = (int)$a['conta_id']; $n = count($out[$cid] ?? []);
            if ($n && $a['periodo_de'] <= date('Y-m-d', strtotime($out[$cid][$n - 1][1] . ' +1 day'))) $out[$cid][$n - 1][1] = max($out[$cid][$n - 1][1], $a['periodo_ate']);
            else $out[$cid][] = [$a['periodo_de'], $a['periodo_ate']];
        }
        return $out;
    }

    /** trechos de [de, ate] que NÃO estão cobertos */
    public static function buracos(array $intervalos, string $de, string $ate): array
    {
        $faltas = []; $cur = $de;
        foreach ($intervalos as [$a, $b]) {
            if ($b < $cur) continue;
            if ($a > $ate) break;
            if ($a > $cur) $faltas[] = [$cur, date('Y-m-d', strtotime($a . ' -1 day'))];
            $cur = date('Y-m-d', strtotime($b . ' +1 day'));
            if ($cur > $ate) break;
        }
        if ($cur <= $ate) $faltas[] = [$cur, $ate];
        return $faltas;
    }

    /** avisos de falta de dados para o período pedido: [['conta'=>…, 'faltas'=>[[de,ate]], 'tudo'=>bool]] */
    public static function avisos(PDO $pdo, array $contas, ?string $de, ?string $ate): array
    {
        $int = self::intervalos($pdo); $out = []; $hoje = date('Y-m-d', strtotime('-1 day'));   // hoje ainda não fechou em nenhum banco
        foreach ($contas as $cid => $c) {
            $i = $int[$cid] ?? [];
            if (!$i) { $out[] = ['conta' => $c, 'faltas' => [], 'tudo' => true]; continue; }
            $d = $de ?: $i[0][0]; $a = min($ate ?: $hoje, $hoje);
            if ($d > $a) continue;
            $f = self::buracos($i, $d, $a);
            if ($f) $out[] = ['conta' => $c, 'faltas' => $f, 'tudo' => count($f) === 1 && $f[0][0] === $d && $f[0][1] === $a];
        }
        return $out;
    }

    /** grade conta × mês: ['meses'=>['2026-01',…], 'linhas'=>[conta_id=>[mes=>['st'=>cheio|parcial|falta|fora, 'n'=>int, 'dias'=>txt]]]] */
    public static function grade(PDO $pdo, array $contas): array
    {
        $int = self::intervalos($pdo);
        if (!$int) return ['meses' => [], 'linhas' => []];
        $min = min(array_map(fn($i) => $i[0][0], $int)); $hoje = date('Y-m-d', strtotime('-1 day'));
        $meses = []; for ($m = substr($min, 0, 7); $m <= substr($hoje, 0, 7); $m = date('Y-m', strtotime($m . '-01 +1 month'))) $meses[] = $m;
        $n = [];
        foreach ($pdo->query("SELECT conta_id, DATE_FORMAT(data, '%Y-%m') m, COUNT(*) n FROM bb_lanc GROUP BY conta_id, m") as $r) $n[(int)$r['conta_id']][$r['m']] = (int)$r['n'];
        $linhas = [];
        foreach ($contas as $cid => $c) {
            $i = $int[$cid] ?? []; $ini = $i ? $i[0][0] : null; $fim = $i ? end($i)[1] : null;
            foreach ($meses as $m) {
                $a = $m . '-01'; $b = min(date('Y-m-t', strtotime($a)), $hoje);
                $f = $i ? self::buracos($i, $a, $b) : [[$a, $b]];
                $st = !$f ? 'cheio' : ((count($f) === 1 && $f[0][0] === $a && $f[0][1] === $b) ? ($ini !== null && $a > $ini && $b < $fim ? 'falta' : 'fora') : 'parcial');
                $dias = implode(', ', array_map(fn($x) => $x[0] === $x[1] ? substr(BbTexto::dataBr($x[0]), 0, 5) : substr(BbTexto::dataBr($x[0]), 0, 5) . ' a ' . substr(BbTexto::dataBr($x[1]), 0, 5), $f));
                $linhas[$cid][$m] = ['st' => $st, 'n' => $n[$cid][$m] ?? 0, 'dias' => $dias];
            }
        }
        return ['meses' => $meses, 'linhas' => $linhas];
    }

    /**
     * Conferência pelos saldos: saldo final do extrato anterior + lançamentos do intervalo = saldo final deste.
     * Só compara extratos encostados (sem buraco entre eles). [conta_id => [['de','ate','esperado','informado','dif','arquivo'], …]]
     */
    public static function saldos(PDO $pdo): array
    {
        $out = []; $ant = [];
        $soma = $pdo->prepare('SELECT COALESCE(SUM(valor), 0) FROM bb_lanc WHERE conta_id = ? AND data > ? AND data <= ?');
        $q = $pdo->query('SELECT id, conta_id, nome, periodo_de, periodo_ate, saldo_final, COALESCE(saldo_data, periodo_ate) AS ref FROM bb_arquivos WHERE saldo_final IS NOT NULL ORDER BY conta_id, ref, id');
        foreach ($q as $a) {
            $cid = (int)$a['conta_id']; $p = $ant[$cid] ?? null;
            if ($p && $a['ref'] > $p['ref'] && $a['periodo_de'] <= date('Y-m-d', strtotime($p['periodo_ate'] . ' +1 day'))) {
                $soma->execute([$cid, $p['ref'], $a['ref']]);
                $esp = round((float)$p['saldo_final'] + (float)$soma->fetchColumn(), 2);
                $out[$cid][] = ['de' => $p['ref'], 'ate' => $a['ref'], 'esperado' => $esp, 'informado' => (float)$a['saldo_final'], 'dif' => round((float)$a['saldo_final'] - $esp, 2), 'arquivo' => $a['nome']];
            }
            if (!$p || $a['ref'] >= $p['ref']) $ant[$cid] = $a;
        }
        return $out;
    }

    /** o que cada conta informa: % de lançamentos com CPF/CNPJ, com nome e com nº de referência */
    public static function capacidades(PDO $pdo): array
    {
        $out = [];
        foreach ($pdo->query("SELECT conta_id, COUNT(*) n, SUM(doc <> '') d, SUM(contraparte <> '') c, SUM(checknum <> '') r FROM bb_lanc WHERE categoria <> 'tarifa' GROUP BY conta_id") as $r) {
            $n = max(1, (int)$r['n']);
            $out[(int)$r['conta_id']] = ['n' => (int)$r['n'], 'doc' => (int)round(100 * $r['d'] / $n), 'nome' => (int)round(100 * $r['c'] / $n), 'ref' => (int)round(100 * $r['r'] / $n)];
        }
        return $out;
    }
}

final class BbBusca
{
    private const VAZIAS = ['de', 'da', 'do', 'das', 'dos', 'e', 'a', 'o'];
    /** texto pesquisável = o que veio do banco + a anotação feita na ferramenta */
    /** quem pagou / recebeu: o nome que veio do banco e os das planilhas e do Omie */
    private const PESSOA = "CONCAT(l.contraparte, ' ', l.pix_nome, ' ', l.cc_nome, ' ', l.omie_nome)";
    private const PESSOAS = ['l.contraparte', 'l.pix_nome', 'l.cc_nome', 'l.omie_nome'];
    private const TEXTO = "CONCAT(l.busca, ' ', l.nota_busca, ' ', l.omie_busca, ' ', l.pix_busca, ' ', l.cc_busca)";   // + quem pagou o boleto, pelo Omie + relatório Pix do Sicoob

    /**
     * Entende a caixa única: ['valores'=>[float], 'docs'=>[dígitos], 'datas'=>[iso], 'refs'=>[dígitos], 'palavras'=>[norm], 'sinal'=>-1|0|1]
     *   1500 · 1.500,00 · R$1500 → valor      11/14 dígitos válidos → CPF/CNPJ
     *   15/03 · 15/03/2026       → data       5 a 10 dígitos → valor OU nº no texto
     */
    public static function interpretar(string $q, ?int $anoPadrao = null): array
    {
        $r = ['valores' => [], 'cheios' => [], 'soltos' => [], 'docs' => [], 'datas' => [], 'refs' => [], 'palavras' => [], 'sinal' => 0];   // cheios = índices de valores digitados sem centavos
        $q = trim(preg_replace('/r\$\s*/iu', 'R$', $q) ?? '');
        // CPF/CNPJ digitado com pontuação
        $q = preg_replace_callback('/\d{2}\.\d{3}\.\d{3}\/\d{4}-\d{2}|\d{3}\.\d{3}\.\d{3}-\d{2}/', fn($m) => preg_replace('/\D+/', '', $m[0]), $q) ?? $q;
        foreach (preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY) as $t) {
            if (preg_match('/^(\d{1,2})\/(\d{1,2})(?:\/(\d{2,4}))?$/', $t, $m)) {
                $ano = isset($m[3]) ? (int)(strlen($m[3]) === 2 ? '20' . $m[3] : $m[3]) : ($anoPadrao ?? (int)date('Y'));
                if (checkdate((int)$m[2], (int)$m[1], $ano)) { $r['datas'][] = sprintf('%04d-%02d-%02d', $ano, $m[2], $m[1]); continue; }
            }
            $dig = preg_replace('/\D+/', '', $t);
            if ($dig === $t && (strlen($t) === 11 || strlen($t) === 14) && BbTexto::docValido($t)) { $r['docs'][] = $t; continue; }
            if (preg_match('/^([+-])?(R\$)?(-)?(\d{1,3}(?:\.\d{3})+|\d+)(?:,(\d{1,2}))?$/', $t, $m)) {
                $int = str_replace('.', '', $m[4]); $temMoeda = ($m[2] ?? '') !== '' || isset($m[5]) || str_contains($m[4], '.');
                $v = (float)($int . '.' . str_pad($m[5] ?? '0', 2, '0'));
                if (($m[1] ?? '') === '-' || ($m[3] ?? '') === '-') $r['sinal'] = -1; elseif (($m[1] ?? '') === '+') $r['sinal'] = 1;
                if ($temMoeda || strlen($int) <= 4) {
                    if (!isset($m[5])) $r['cheios'][] = count($r['valores']);
                    if (!$temMoeda && ($m[1] ?? '') === '' && ($m[3] ?? '') === '') $r['soltos'][] = count($r['valores']);   // "101" pode ser valor ou nº escrito (apto 101)
                    $r['valores'][] = $v; continue;
                }
                if (strlen($int) <= 10) { $r['refs'][] = $int; continue; }
            }
            if (preg_match('/^\d+\.\d{1,2}$/', $t)) { $r['valores'][] = (float)$t; continue; }
            foreach (explode(' ', BbTexto::norm($t)) as $p) if ($p !== '' && !in_array($p, self::VAZIAS, true) && (strlen($p) > 1 || ctype_digit($p))) $r['palavras'][] = $p;
        }
        $r['palavras'] = array_values(array_unique($r['palavras']));
        return $r;
    }

    /** frase "Entendi: …" para mostrar embaixo da caixa */
    public static function explicar(array $i): array
    {
        if (!empty($i['grupos'])) {
            $p = array_map(fn($g) => implode(' + ', self::explicar($g + ['onde' => $i['onde'] ?? ''])), $i['grupos']);
            return [implode('  OU  ', array_filter($p))];
        }
        $p = [];
        foreach ($i['valores'] as $k => $v) $p[] = (in_array($k, $i['cheios'] ?? [], true) ? 'valor de ' . BbTexto::brl($v) . ' a ' . BbTexto::brl($v + 0.99) : 'valor ' . BbTexto::brl($v))
            . (in_array($k, $i['soltos'] ?? [], true) ? ' (ou "' . (int)$v . '" escrito na descrição ou na anotação)' : '');
        foreach ($i['docs'] as $d) $p[] = (strlen($d) === 11 ? 'CPF ' : 'CNPJ ') . BbTexto::docFmt($d);
        foreach ($i['datas'] as $d) $p[] = 'data ' . BbTexto::dataBr($d);
        foreach ($i['refs'] as $d) $p[] = strlen($d) <= 7 ? 'valor de ' . BbTexto::brl((float)$d) . ' a ' . BbTexto::brl((float)$d + 0.99) . ' (ou nº ' . $d . ')' : 'nº ' . $d . ' (ou valor ' . BbTexto::brl((float)$d) . ')';
        if ($i['palavras']) $p[] = match ($i['onde'] ?? '') { 'quem' => 'quem pagou/recebeu tem "' . implode(' ', $i['palavras']) . '"', 'exato' => 'quem pagou/recebeu é exatamente "' . implode(' ', $i['palavras']) . '"', default => 'texto "' . implode(' ', $i['palavras']) . '"' };
        return $p;
    }

    /**
     * Monta o WHERE. $f: q, de, ate, empresas[], contas[], tipo (E|S|''), vmin, vmax, tolv, told, ocultar_internas, ocultar_anuladas, origem, pendentes, parcial
     * Devolve ['where'=>sql, 'args'=>[], 'ordem'=>sql, 'interp'=>…, 'ocultos'=>[where,args] (o mesmo filtro, só os escondidos)]
     */
    /** condições de UM pedaço da caixa de busca: [where[], args[], ordem extra, args da ordem] */
    private static function parteDaCaixa(array $i, array $f, float $tolv, int $told, string $bruto): array
    {
        $w = []; $a = []; $ordem = ''; $ordemArgs = [];
        foreach ($i['valores'] as $k => $v) {
            $cheio = in_array($k, $i['cheios'] ?? [], true); $solto = in_array($k, $i['soltos'] ?? [], true);
            $w[] = $solto ? "(ABS(l.valor) BETWEEN ? AND ? OR CONCAT(' ', " . self::TEXTO . ", ' ') LIKE ?)" : 'ABS(l.valor) BETWEEN ? AND ?';
            $a[] = $v - $tolv - 0.004; $a[] = $v + ($cheio ? 0.99 : 0) + $tolv + 0.004;
            if ($solto) $a[] = '% ' . (int)$v . ' %';
        }
        foreach ($i['refs'] as $d) { $w[] = '(ABS(l.valor) BETWEEN ? AND ? OR ' . self::TEXTO . ' LIKE ?)'; $a[] = (float)$d - $tolv - 0.004; $a[] = (float)$d + 0.99 + $tolv + 0.004; $a[] = '%' . $d . '%'; }
        foreach ($i['docs'] as $d) {
            // CPF digitado também acha o CPF mascarado do banco (***.031.929-**: os 6 dígitos do meio)
            $masc = strlen($d) === 11 ? '%' . substr($d, 3, 3) . '.' . substr($d, 6, 3) . '-%' : null;
            $w[] = '(l.doc = ? OR l.omie_doc = ? OR ' . self::TEXTO . ' LIKE ?' . ($masc ? ' OR CONCAT(l.memo, \' \', l.nome, \' \', l.cc_info, \' \', l.pix_info) LIKE ?' : '') . ')';
            $a[] = $d; $a[] = $d; $a[] = '%' . $d . '%'; if ($masc) $a[] = $masc;
        }
        foreach ($i['datas'] as $d) { $w[] = 'l.data BETWEEN ? AND ?'; $a[] = date('Y-m-d', strtotime("$d -$told days")); $a[] = date('Y-m-d', strtotime("$d +$told days")); }
        if ($i['palavras'] && empty($f['sem_palavras'])) {
            $onde = $f['onde'] ?? '';
            if ($onde === 'exato') {
                // o nome inteiro, igual (sem diferença de maiúsculas e acentos), em quem pagou/recebeu
                $nome = trim(preg_replace('/\s+/', ' ', implode(' ', array_filter(explode(' ', BbTexto::norm($bruto)), fn($p) => !ctype_digit($p)))) ?? '');
                $w[] = '(' . implode(' OR ', array_map(fn($c) => "REGEXP_REPLACE(TRIM($c), '[[:space:]]+', ' ') = ?", self::PESSOAS)) . ')';
                foreach (self::PESSOAS as $_) $a[] = $nome;
            } else {
                $campo = $onde === 'quem' ? self::PESSOA : self::TEXTO;
                $conds = array_fill(0, count($i['palavras']), $campo . ' LIKE ?'); $likes = array_map(fn($p) => '%' . $p . '%', $i['palavras']);
                if (empty($f['parcial']) || count($conds) === 1) { $w[] = '(' . implode(' AND ', $conds) . ')'; $a = array_merge($a, $likes); }
                else {
                    // correspondência parcial: pelo menos metade das palavras (nomes vêm cortados/mascarados dos bancos)
                    $soma = '(' . implode(' + ', array_map(fn($c) => "($c)", $conds)) . ')';
                    $w[] = $soma . ' >= ' . (int)ceil(count($conds) / 2); $a = array_merge($a, $likes);
                    $ordem = $soma . ' DESC'; $ordemArgs = $likes;
                }
            }
        }
        return [$w, $a, $ordem, $ordemArgs];
    }

    /** "nome A ; nome B" ou "nome A ou nome B": procura um OU outro (cada pedaço com as suas regras) */
    public static function pedacos(string $q): array
    {
        $ps = array_values(array_filter(array_map('trim', preg_split('/\s*;\s*|\s+ou\s+/iu', $q) ?: []), fn($x) => $x !== ''));
        return count($ps) > 1 ? $ps : [$q];
    }

    public static function montar(array $f): array
    {
        $ano = !empty($f['de']) ? (int)substr((string)$f['de'], 0, 4) : null;
        $pedacos = self::pedacos((string)($f['q'] ?? ''));
        $grupos = array_map(fn($q) => self::interpretar($q, $ano), $pedacos);
        // o que foi entendido, somando os pedaços (para avisos e para a frase "Entendi")
        $i = ['valores' => [], 'cheios' => [], 'soltos' => [], 'docs' => [], 'datas' => [], 'refs' => [], 'palavras' => [], 'sinal' => 0];
        foreach ($grupos as $g) { foreach (['docs', 'datas', 'refs', 'palavras'] as $k) $i[$k] = array_merge($i[$k], $g[$k]); if ($g['sinal']) $i['sinal'] = $g['sinal']; }
        if (count($grupos) === 1) $i = $grupos[0]; else $i['grupos'] = $grupos;
        $i['onde'] = $f['onde'] ?? '';
        $w = []; $a = [];
        $tolv = max(0.0, (float)($f['tolv'] ?? 0)); $told = max(0, (int)($f['told'] ?? 0));
        $ordem = 'l.data DESC, l.id DESC';
        $ou = [];
        foreach ($grupos as $gi => $g) {
            [$gw, $ga, $gord, $gordA] = self::parteDaCaixa($g, $f, $tolv, $told, count($grupos) === 1 ? $pedacos[0] : $pedacos[$gi]);
            if (count($grupos) === 1) { $w = $gw; $a = $ga; if ($gord) { $ordem = $gord . ', ' . $ordem; $ordemArgs = $gordA; } }
            elseif ($gw) { $ou[] = '(' . implode(' AND ', $gw) . ')'; $a = array_merge($a, $ga); }
        }
        if ($ou) $w[] = '(' . implode(' OR ', $ou) . ')';
        if ($i['sinal'] < 0) $w[] = 'l.valor < 0'; elseif ($i['sinal'] > 0) $w[] = 'l.valor > 0';
        if (!$i['datas']) {
            if (!empty($f['de'])) { $w[] = 'l.data >= ?'; $a[] = $f['de']; }
            if (!empty($f['ate'])) { $w[] = 'l.data <= ?'; $a[] = $f['ate']; }
        }
        if (!empty($f['contas'])) { $w[] = 'l.conta_id IN (' . implode(',', array_map('intval', (array)$f['contas'])) . ')'; }
        if (!empty($f['empresas'])) { $w[] = 'c.empresa IN (' . implode(',', array_fill(0, count((array)$f['empresas']), '?')) . ')'; $a = array_merge($a, array_values((array)$f['empresas'])); }
        if (($f['tipo'] ?? '') === 'E') $w[] = 'l.valor > 0'; elseif (($f['tipo'] ?? '') === 'S') $w[] = 'l.valor < 0';
        if (($f['vmin'] ?? '') !== '') { $w[] = 'ABS(l.valor) >= ?'; $a[] = (float)$f['vmin']; }
        if (($f['vmax'] ?? '') !== '') { $w[] = 'ABS(l.valor) <= ?'; $a[] = (float)$f['vmax']; }
        if (in_array($f['origem'] ?? '', ['upload', 'drive', 'pdf', 'omie'], true)) { $w[] = 'ar.origem = ?'; $a[] = $f['origem']; }
        if (!empty($f['pendentes'])) $w[] = 'l.conferido = 0';
        $vis = [];
        if (!empty($f['ocultar_internas'])) $vis[] = 'l.interna = 0';   // padrão: mostra tudo (marcação é automática; só some se a pessoa pedir)
        if (!empty($f['ocultar_anuladas'])) $vis[] = 'l.anulada = 0';
        $base = $w ? implode(' AND ', $w) : '1=1';
        return [
            'where' => $base . ($vis ? ' AND ' . implode(' AND ', $vis) : ''), 'args' => $a, 'ordem' => $ordem, 'ordem_args' => $ordemArgs ?? [], 'interp' => $i,
            'ocultos' => $vis ? [$base . ' AND NOT (' . implode(' AND ', $vis) . ')', $a] : null,
        ];
    }

    public const FROM = 'FROM bb_lanc l JOIN bb_contas c ON c.id = l.conta_id JOIN bb_arquivos ar ON ar.id = l.arquivo_id';

    public static function contar(PDO $pdo, string $where, array $args): array
    {
        $st = $pdo->prepare('SELECT COUNT(*) n, COALESCE(SUM(l.conferido), 0) conf, COALESCE(SUM(CASE WHEN l.valor > 0 THEN l.valor END), 0) ent, COALESCE(SUM(CASE WHEN l.valor < 0 THEN l.valor END), 0) sai ' . self::FROM . ' WHERE ' . $where);
        $st->execute($args);
        $r = $st->fetch();
        return ['n' => (int)$r['n'], 'conf' => (int)$r['conf'], 'ent' => (float)$r['ent'], 'sai' => (float)$r['sai']];
    }

    public static function linhas(PDO $pdo, array $m, int $limite, int $pular = 0): array
    {
        $st = $pdo->prepare('SELECT l.*, c.banco, c.apelido, c.empresa, ar.origem, cu.nome AS conferido_nome ' . self::FROM . ' LEFT JOIN users cu ON cu.id = l.conferido_por WHERE ' . $m['where'] . ' ORDER BY ' . $m['ordem'] . ' LIMIT ' . (int)$limite . ' OFFSET ' . (int)$pular);
        $st->execute(array_merge($m['args'], $m['ordem_args']));
        return $st->fetchAll();
    }

    /**
     * "Pode ser a mesma pessoa": lançamentos que NÃO estão no resultado, mas cujo nome parece ser o da mesma pessoa:
     *  - é parte do nome completo de quem a busca achou (MATHEUS FERREIRA ⊂ MATHEUS FELIPE DOS REIS FERREIRA), ou do nome
     *    digitado (pega nome cortado pelo banco: MILENA JAKOPITSC);
     *  - grafia diferente conta como o mesmo nome (Mateus/Matheus, Luis/Luiz, Sousa/Souza, Felipe/Filipe — ver mesmoNome);
     *  - ou tem o mesmo CPF/CNPJ de quem a busca achou.
     * Regra do nome: mesmo primeiro nome; as demais palavras aparecem no nome completo na mesma ordem (inicial vale; a última
     * pode estar cortada); pelo menos 2 nomes de verdade em comum. Devolve as linhas + 'motivo'.
     */
    public static function parecidos(PDO $pdo, array $f, array $m, int $n, int $limite = 200): array
    {
        $pal = $m['interp']['palavras'];
        if (!$pal || $n > 500) return [];
        $tk = fn(string $s) => array_values(array_filter(explode(' ', BbTexto::norm($s)), fn($w) => $w !== '' && !in_array($w, self::VAZIAS, true) && !ctype_digit($w)));
        $refs = []; $docs = []; $ja = [];
        $st = $pdo->prepare("SELECT l.id, CASE WHEN l.contraparte <> '' THEN l.contraparte ELSE l.omie_nome END AS contraparte, CASE WHEN l.doc <> '' THEN l.doc ELSE l.omie_doc END AS doc " . self::FROM . ' WHERE ' . $m['where']); $st->execute($m['args']);
        foreach ($st as $r) {
            $ja[(int)$r['id']] = 1;
            $t = $tk($r['contraparte']);
            // o CPF/CNPJ só vale como referência se a pessoa foi achada pelo NOME (não por uma anotação que a cita)
            if ($r['doc'] !== '' && count(array_intersect($pal, $t)) === count($pal)) $docs[$r['doc']] = $r['contraparte'];
            if (count($t) >= 2 && count(array_intersect($pal, $t)) === count($pal)) $refs[implode(' ', $t)] = [$t, $r['contraparte'], false];
        }
        $dig = array_values(array_filter($pal, fn($w) => strlen($w) > 1 && !ctype_digit($w)));
        if (count($dig) >= 2) $refs[implode(' ', $dig)] ??= [$dig, implode(' ', $dig), true];   // digitado: vale também ao contrário (o digitado é parte do nome do banco)
        $digGrafia = array_values(array_filter($dig, fn($w) => strlen($w) >= 4));   // palavras digitadas que aceitam grafia parecida (Illuminare/Iluminare)
        if (!$refs && !$docs && !$digGrafia) return [];
        // mesmos filtros da busca (período, contas, tipo…), sem as palavras; o nome é comparado aqui em PHP
        $m2 = self::montar(['sem_palavras' => 1] + $f);
        $st = $pdo->prepare("SELECT l.id, CASE WHEN l.contraparte <> '' THEN l.contraparte ELSE l.omie_nome END AS contraparte, l.nome, CASE WHEN l.doc <> '' THEN l.doc ELSE l.omie_doc END AS doc, l.busca, l.nota_busca, l.omie_busca, l.pix_busca, l.cc_busca " . self::FROM . ' WHERE ' . $m2['where'] . ' ORDER BY l.data DESC, l.id DESC LIMIT 50000');
        $st->execute($m2['args']);
        $achou = [];
        foreach ($st as $r) {
            $id = (int)$r['id'];
            if (isset($ja[$id])) continue;
            if ($r['doc'] !== '' && isset($docs[$r['doc']])) { $achou[$id] = 'mesmo CPF/CNPJ de ' . $docs[$r['doc']]; }
            elseif ($digGrafia && ($g = self::grafiaDoDigitado($digGrafia, $pal, $r['busca'] . ' ' . $r['nota_busca'] . ' ' . $r['omie_busca'] . ' ' . $r['pix_busca'] . ' ' . $r['cc_busca'])) !== null) { $achou[$id] = $g; }
            else {
                $t = $tk($r['contraparte'] !== '' ? $r['contraparte'] : $r['nome']);
                if (count($t) < 2) continue;
                foreach ($refs as [$ref, $rotulo, $digitado]) {
                    if ($como = self::parteDoNome($t, $ref)) { $achou[$id] = ($como === 'grafia' ? 'nome com grafia parecida com ' : 'o nome pode ser parte de ') . mb_strtoupper($rotulo); break; }
                    if ($digitado && ($como = self::parteDoNome($ref, $t))) { $achou[$id] = $como === 'grafia' ? 'nome com grafia parecida com o digitado' : 'o nome digitado pode ser parte deste'; break; }
                }
            }
            if (count($achou) >= $limite) break;
        }
        if (!$achou) return [];
        $st = $pdo->prepare('SELECT l.*, c.banco, c.apelido, c.empresa, ar.origem, cu.nome AS conferido_nome ' . self::FROM . ' LEFT JOIN users cu ON cu.id = l.conferido_por WHERE l.id IN ('
            . implode(',', array_map('intval', array_keys($achou))) . ') ORDER BY l.data DESC, l.id DESC');
        $st->execute();
        return array_map(fn($r) => $r + ['motivo' => $achou[(int)$r['id']]], $st->fetchAll());
    }

    /**
     * Todas as palavras digitadas aparecem no texto do lançamento, pelo menos uma só com grafia parecida (Illuminare → Iluminare,
     * Fabio → Fabbio, Tiago → Thiago); palavras curtas (até 3 letras) têm de aparecer iguais. Devolve o motivo ou null.
     */
    public static function grafiaDoDigitado(array $digGrafia, array $pal, string $texto): ?string
    {
        $tokens = array_unique(array_filter(explode(' ', $texto), fn($w) => $w !== '' && !ctype_digit($w)));
        $achadas = [];
        foreach ($pal as $w) {
            if (ctype_digit($w)) continue;
            $ok = false;
            foreach ($tokens as $t) {
                if ($t === $w || str_contains($t, $w)) { $ok = true; break; }
                if (in_array($w, $digGrafia, true) && strlen($t) >= 4 && self::mesmoNome($w, $t) === 2) { $ok = true; $achadas[$w] = $t; break; }
            }
            if (!$ok) return null;
        }
        if (!$achadas) return null;
        return 'grafia parecida: ' . implode(', ', array_map(fn($w, $t) => '"' . $w . '" → "' . $t . '"', array_keys($achadas), $achadas));
    }

    /** forma "simplificada" de um nome para comparar grafias: th→t, ph→f, ct→t, y→i, z→s, k→c, w→v, h mudo fora de ch/lh/nh, letras dobradas */
    public static function chave(string $w): string
    {
        $w = strtr($w, ['ph' => 'f', 'th' => 't', 'ck' => 'c', 'ct' => 't', 'y' => 'i', 'z' => 's', 'k' => 'c', 'w' => 'v']);
        $w = preg_replace('/(?<![cln])h/', '', $w) ?? $w;
        return preg_replace('/(.)\1+/', '$1', $w) ?? $w;
    }
    /** 0 = diferente, 1 = igual, 2 = mesma pessoa com grafia diferente */
    public static function mesmoNome(string $a, string $b): int
    {
        if ($a === $b) return 1;
        $ca = self::chave($a); $cb = self::chave($b);
        if ($ca === $cb) return 2;
        // Felipe/Filipe: uma letra trocada no meio, em nome de 5+ letras (nunca a primeira nem a última: Paulo/Paula, Mariano/Mariana são outros)
        $n = strlen($ca);
        if ($n >= 5 && $n === strlen($cb) && $ca[0] === $cb[0] && $ca[$n - 1] === $cb[$n - 1] && levenshtein($ca, $cb) === 1) return 2;
        return 0;
    }

    /** as palavras de $t são o começo e um pedaço, na ordem, do nome completo $ref. Devolve false, 'igual' ou 'grafia' */
    public static function parteDoNome(array $t, array $ref)
    {
        $g = self::mesmoNome($t[0], $ref[0]);
        if (!$g) return false;
        $grafia = $g === 2; $j = 1; $boas = 1; $ult = count($t) - 1;
        for ($i = 1; $i <= $ult; $i++) {
            $w = $t[$i]; $achou = false;
            for (; $j < count($ref); $j++) {
                $r = $ref[$j];
                if ($x = self::mesmoNome($w, $r)) { $boas++; $achou = true; if ($x === 2) $grafia = true; }
                elseif ($i === $ult && strlen($w) >= 3 && (str_starts_with($r, $w) || str_starts_with(self::chave($r), self::chave($w)))) { $boas++; $achou = true; }   // cortado pelo banco
                elseif (strlen($w) === 1 && $r[0] === $w) $achou = true;                                          // inicial
                elseif ($i === $ult && str_starts_with($r, $w)) $achou = true;                                     // corte bem no começo
                if ($achou) { $j++; break; }
            }
            if (!$achou) return false;
        }
        return $boas >= 2 ? ($grafia ? 'grafia' : 'igual') : false;
    }

    /** marca (ou desmarca) como conferidos TODOS os lançamentos da busca, não só a página aberta. Devolve quantos mudaram. */
    public static function conferirTodos(PDO $pdo, array $m, bool $v, int $usuario): int
    {
        $st = $pdo->prepare('UPDATE bb_lanc l JOIN bb_contas c ON c.id = l.conta_id JOIN bb_arquivos ar ON ar.id = l.arquivo_id
            SET l.conferido = ?, l.conferido_por = ?, l.conferido_em = ? WHERE l.conferido = ? AND (' . $m['where'] . ')');
        $st->execute(array_merge([$v ? 1 : 0, $v ? $usuario : null, $v ? date('Y-m-d H:i:s') : null, $v ? 0 : 1], $m['args']));
        return $st->rowCount();
    }

    /** agrupado por pessoa/empresa (CPF/CNPJ quando existe; senão o nome) */
    public static function agrupar(PDO $pdo, array $m, int $limite = 300): array
    {
        $chave = "CASE WHEN l.doc <> '' THEN l.doc WHEN l.omie_doc <> '' THEN l.omie_doc WHEN l.contraparte <> '' THEN UPPER(l.contraparte) WHEN l.omie_nome <> '' THEN UPPER(l.omie_nome) ELSE '' END";
        $st = $pdo->prepare("SELECT $chave AS chave, MAX(CASE WHEN l.doc <> '' THEN l.doc ELSE l.omie_doc END) doc, MAX(CASE WHEN l.contraparte <> '' THEN l.contraparte ELSE l.omie_nome END) nome, COUNT(*) n,
              COALESCE(SUM(CASE WHEN l.valor > 0 THEN l.valor END), 0) ent, COALESCE(SUM(CASE WHEN l.valor < 0 THEN l.valor END), 0) sai, MIN(l.data) de, MAX(l.data) ate, COUNT(DISTINCT l.conta_id) contas
              " . self::FROM . ' WHERE ' . $m['where'] . " GROUP BY chave ORDER BY (chave = ''), ABS(SUM(l.valor)) DESC LIMIT " . (int)$limite);
        $st->execute($m['args']);
        return $st->fetchAll();
    }
}
