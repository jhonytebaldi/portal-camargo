<?php
/* =====================================================================
   painel-ceo/lib/Dados.php — tudo o que o Painel do CEO lê, num lugar só.
   O painel não grava nada: lê as tabelas dos outros módulos.

   VENDAS = planilha VENDAS CAMARGO (mestre: histórico, VGV, ranking, perfil)
   + capa de venda do portal (detalhe: compradores, comissão, distribuição).
   Cada linha da planilha é casada com a capa do mesmo cliente (nome) perto da
   mesma data; a capa sem linha na planilha entra sozinha. Venda caída/distrato
   sai do VGV (fica em PcDados::caidas()). Sem a planilha ligada, só a capa.
   Capa:
     1. cv_vendas  — formulário da capa (etapas). Entra a venda que saiu do
        rascunho e não foi cancelada. Corretores = linhas CORRETOR do bloco
        de comissão da distribuição (etapa 2).
     2. cf_capas   — capas .xlsx enviadas e CONFIRMADAS que não nasceram do
        formulário (cv_vendas.capa_id). Corretores = lançamentos a pagar com
        função CORRETOR.
     VGV = "valor para cálculo" da capa (contrato − bônus − documentação −
     descontos), o mesmo número que a capa usa para a comissão.
   FINANCEIRO: Omie, ObterResumoFinancas de cada empresa (cache de 10 min).
   PLANO DE AÇÃO: pa_planos/pa_itens, % de tarefas marcadas como feitas.
   Consultas em SQL simples (sem funções do MySQL) e agregação em PHP.
   ===================================================================== */
declare(strict_types=1);

final class PcDados
{
    /** @var array<int, array>|null */
    private static ?array $cacheVendas = null;

    /* ------------------------------------------------------------ vendas */

    /** todas as vendas válidas, normalizadas, mais recentes primeiro */
    public static function todasVendas(): array
    {
        if (self::$cacheVendas !== null) return self::$cacheVendas;
        $out = [];
        $pdo = db();
        $temCv = self::tabela('cv_vendas');
        $capasDoForm = [];
        if ($temCv) {
            $rows = $pdo->query("SELECT * FROM cv_vendas WHERE status <> 'cancelada' AND e1_status <> 'rascunho'")->fetchAll();
            $ids = array_map(fn($r) => (int)$r['id'], $rows);
            $comp = [];
            if ($ids) {
                foreach ($pdo->query('SELECT venda_id, nome, documento, nascimento, ordem FROM cv_compradores WHERE venda_id IN (' . implode(',', $ids) . ') ORDER BY venda_id, ordem, id') as $c)
                    $comp[(int)$c['venda_id']][] = ['nome' => self::nomeBonito((string)$c['nome']), 'doc' => (string)$c['documento'], 'nascimento' => $c['nascimento'] ?: null];
            }
            foreach ($rows as $r) {
                if (!empty($r['capa_id'])) $capasDoForm[(int)$r['capa_id']] = true;
                $out[] = self::daCapaForm($r, $comp[(int)$r['id']] ?? []);
            }
        }
        if (self::tabela('cf_capas')) {
            $rows = $pdo->query("SELECT * FROM cf_capas WHERE status = 'confirmada'")->fetchAll();
            $rows = array_values(array_filter($rows, fn($r) => !isset($capasDoForm[(int)$r['id']])));
            $corr = [];
            if ($rows && self::tabela('cf_lancamentos')) {
                $ids = implode(',', array_map(fn($r) => (int)$r['id'], $rows));
                foreach ($pdo->query("SELECT capa_id, tipo, funcao, funcao_raw, favorecido_hist, valor FROM cf_lancamentos WHERE capa_id IN ($ids)") as $l) {
                    $f = strtoupper((string)($l['funcao'] ?: $l['funcao_raw']));
                    $nome = self::nomeBonito((string)$l['favorecido_hist']);
                    if ($l['tipo'] === 'P' && $nome !== '' && str_contains($f, 'CORRETOR')) $corr[(int)$l['capa_id']][$nome] = true;
                    if ($l['tipo'] === 'P' && $nome !== '' && str_contains($f, 'CAPTA')) $corr[(int)$l['capa_id'] . 'c'][$nome] = true;
                }
            }
            foreach ($rows as $r) $out[] = self::daCapaXlsx($r, array_keys($corr[(int)$r['id']] ?? []), array_keys($corr[(int)$r['id'] . 'c'] ?? []));
        }
        $out = self::juntarPlanilha($out);
        usort($out, fn($a, $b) => [$b['data'] ?? '', $b['id']] <=> [$a['data'] ?? '', $a['id']]);
        return self::$cacheVendas = $out;
    }

    private static array $caidas = [];
    private static array $duplicadas = [];
    /** capas descartadas por serem a mesma venda de uma linha da planilha já casada */
    public static function duplicadas(): array { self::todasVendas(); return self::$duplicadas; }
    /** vendas da planilha marcadas como caídas/distrato (não entram no VGV) */
    public static function caidas(?Periodo $p = null): array
    {
        self::todasVendas();
        return $p ? array_values(array_filter(self::$caidas, fn($v) => $p->contem($v['data']))) : self::$caidas;
    }

    /** planilha (mestre) + capas: casa por cliente e data/VGV, completa a linha com o detalhe da capa */
    private static function juntarPlanilha(array $capas): array
    {
        if (!class_exists('PcPlanilha')) return $capas;
        try { $pl = PcPlanilha::vendas(); } catch (Throwable $e) { return $capas; }
        if (!$pl) return $capas;
        $usadas = [];
        $out = [];
        foreach ($pl as $v) {
            $melhor = null; $nota = 0;
            foreach ($capas as $i => $c) {
                if (isset($usadas[$i])) continue;
                $n = self::parecido($v, $c);
                if ($n > $nota) { $nota = $n; $melhor = $i; }
            }
            if ($melhor !== null) {
                $usadas[$melhor] = true;
                $c = $capas[$melhor];
                $v['origem'] = 'planilha+capa'; $v['capa_id'] = $c['id'];
                foreach (['compradores', 'distribuicao', 'endereco', 'cod', 'etapas', 'empresa', 'comissao', 'comissao_liquida'] as $k) if (!empty($c[$k])) $v[$k] = $c[$k];
                if (!$v['unidade'] && $c['unidade']) $v['unidade'] = $c['unidade'];
                if (!$v['bonus'] && $c['bonus']) $v['bonus'] = $c['bonus'];
                if (!$v['construtora']) $v['construtora'] = $c['construtora'];
                if (!$v['bairro']) $v['bairro'] = $c['bairro'];
                if (!$v['corretores']) $v['corretores'] = $c['corretores'];
                if (!$v['captadores']) $v['captadores'] = $c['captadores'];
                if (!$v['vgv']) $v['vgv'] = $c['vgv'];
                if (!$v['data']) $v['data'] = $c['data'];
                $idade = null;
                foreach ($v['compradores'] as $cp) if (!empty($cp['nascimento'])) { $idade = self::idade($cp['nascimento'], $v['data'] ?? date('Y-m-d')); break; }
                if ($idade !== null && empty($v['perfil']['idade'])) $v['perfil']['idade'] = $idade;
            }
            if (!empty($v['caiu'])) { self::$caidas[] = $v; continue; }
            $out[] = $v;
        }
        // capa que sobrou mas é a mesma venda de uma linha já casada (ex.: a mesma venda tem capa do
        // formulário E capa .xlsx): é duplicata, não entra de novo no VGV. Exige nomes, data (15 dias)
        // e valor (8%) batendo juntos, para não descartar venda de outro cliente com sobrenome comum
        foreach ($capas as $i => $c) {
            if (isset($usadas[$i])) continue;
            $dup = false;
            foreach ($pl as $v) if (self::parecido($v, $c) >= 30) { $dup = true; break; }
            if ($dup) { self::$duplicadas[] = $c; continue; }
            $out[] = $c;
        }
        return $out;
    }

    /** 0 = não é a mesma venda; quanto maior, mais parecida */
    private static function parecido(array $p, array $c): int
    {
        $a = array_values(array_unique(array_filter(explode(' ', self::chave($p['cliente'])), fn($t) => strlen($t) > 2 && !in_array($t, ['dos', 'das'], true))));
        $nomes = $c['compradores'] ? array_map(fn($x) => $x['nome'], $c['compradores']) : [$c['cliente']];
        $b = array_values(array_unique(array_filter(explode(' ', self::chave(implode(' ', $nomes))), fn($t) => strlen($t) > 2 && !in_array($t, ['dos', 'das'], true))));
        if (!$a || !$b) return 0;
        // nomes iguais, ou com uma letra de diferença em nomes longos (Karina × Carina, Petterson × Peterson)
        $comum = 0; $longo = false;
        foreach ($a as $t) foreach ($b as $u) {
            if ($t === $u || (strlen($t) >= 5 && strlen($u) >= 5 && levenshtein($t, $u) <= 1)) { $comum++; if (strlen($t) >= 6) $longo = true; break; }
        }
        $dias = ($p['data'] && $c['data']) ? abs(strtotime($p['data']) - strtotime($c['data'])) / 86400 : null;
        $vgvPerto = $p['vgv'] > 0 && $c['vgv'] > 0 && abs($p['vgv'] - $c['vgv']) / max($p['vgv'], $c['vgv']) < .08;
        if ($comum < 2 && self::mesmoImovel($p, $c, $a, $b, $dias)) return 12;
        if ($comum < 2) {
            // só um nome em comum: aceita se for um sobrenome longo, perto da data e do valor
            if (!($comum === 1 && $longo && $dias !== null && $dias <= 15 && $vgvPerto)) return 0;
        }
        $n = $comum * 10;
        if ($dias !== null) {
            if ($dias > 120) return 0;
            $n += $dias <= 15 ? 5 : ($dias <= 45 ? 3 : 0);
        }
        if ($vgvPerto) $n += 5;
        return $n;
    }

    /**
     * Planilha com o cliente só pelo primeiro nome ou com grafia diferente (ex.: "Fabio" ×
     * "Fabio Luiz Ramos", "Yorrana" × "Yohana"): aceita quando o primeiro nome começa igual, a
     * construtora é a mesma, o VGV bate (1%) e a data fica a até 60 dias (o histórico 2025 só tem o mês)
     */
    private static function mesmoImovel(array $p, array $c, array $a, array $b, ?float $dias): bool
    {
        if ($dias === null || $dias > 60) return false;
        if (!($p['vgv'] > 0 && $c['vgv'] > 0 && abs($p['vgv'] - $c['vgv']) / max($p['vgv'], $c['vgv']) <= .01)) return false;
        if (substr($a[0], 0, 2) !== substr($b[0], 0, 2)) return false;
        $k1 = substr(str_replace(' ', '', self::chave((string)($p['construtora'] ?? ''))), 0, 5);
        $k2 = substr(str_replace(' ', '', self::chave((string)($c['construtora'] ?? ''))), 0, 5);
        return strlen($k1) === 5 && $k1 === $k2;
    }

    public static function vendas(Periodo $p): array
    {
        return array_values(array_filter(self::todasVendas(), fn($v) => $p->contem($v['data'])));
    }

    private static function daCapaForm(array $r, array $compradores): array
    {
        $calc = class_exists('Venda') ? Venda::calc($r) : self::calcSimples($r);
        $e2 = !empty($r['e2_dados']) ? (json_decode((string)$r['e2_dados'], true) ?: []) : [];
        $corretores = []; $captadores = []; $dist = [];
        foreach (($e2['linhas'] ?? []) as $l) {
            $nome = self::nomeBonito((string)($l['nome'] ?? ''));
            if ($nome === '') continue;
            $cargo = strtoupper((string)($l['cargo'] ?? ''));
            if (($l['bloco'] ?? '') === 'comissao' && $cargo === 'CORRETOR') $corretores[$nome] = true;
            if (($l['bloco'] ?? '') === 'comissao' && $cargo === 'CAPTADOR') $captadores[$nome] = true;
            $dist[] = ['bloco' => (string)($l['bloco'] ?? ''), 'cargo' => $cargo, 'nome' => $nome, 'pct' => isset($l['pct']) ? (float)$l['pct'] : null];
        }
        return [
            'id' => 'f' . $r['id'], 'origem' => 'formulario', 'data' => $r['data_venda'] ?: null,
            'empresa' => (string)$r['empresa'], 'status' => (string)$r['status'],
            'etapas' => self::etapas($r),
            'compradores' => $compradores,
            'cliente' => self::juntarNomes(array_column($compradores, 'nome')),
            'construtora' => self::nomeBonito((string)$r['construtora']),
            'bairro' => self::nomeBonito((string)$r['bairro']), 'endereco' => (string)$r['endereco'],
            'unidade' => (string)$r['unidade'], 'cod' => (string)$r['cod_imovel'],
            'status_imovel' => (string)($r['status_imovel'] ?? ''),
            'contrato' => (float)($r['valor_contrato'] ?? 0), 'vgv' => (float)$calc['valor_calculo'],
            'bonus' => (float)($r['valor_bonus'] ?? 0), 'comissao' => (float)$calc['comissao_total'],
            'comissao_liquida' => (float)$calc['valor_final'],
            'corretores' => array_keys($corretores), 'captadores' => array_keys($captadores), 'distribuicao' => $dist,
            'obs' => (string)($r['obs'] ?? ''),
        ];
    }

    private static function daCapaXlsx(array $r, array $corretores, array $captadores): array
    {
        $contrato = (float)($r['valor_contrato'] ?? 0);
        $vgv = $r['vgv'] !== null ? (float)$r['vgv'] : $contrato - (float)($r['valor_bonus'] ?? 0);
        return [
            'id' => 'c' . $r['id'], 'origem' => 'capa', 'data' => $r['data_venda'] ?: null,
            'empresa' => (string)$r['empresa'], 'status' => 'concluida', 'etapas' => null,
            'compradores' => array_map(fn($n) => ['nome' => $n, 'doc' => '', 'nascimento' => null], self::separarNomes((string)$r['cliente'])),
            'cliente' => self::nomeBonito((string)$r['cliente']),
            'construtora' => self::nomeBonito((string)$r['construtora']),
            'bairro' => self::nomeBonito((string)$r['bairro']), 'endereco' => '',
            'unidade' => (string)$r['unidade'], 'cod' => (string)($r['cod'] ?? ''), 'status_imovel' => '',
            'contrato' => $contrato, 'vgv' => $vgv, 'bonus' => (float)($r['valor_bonus'] ?? 0),
            'comissao' => (float)($r['total_receber'] ?? 0), 'comissao_liquida' => null,
            'corretores' => $corretores, 'captadores' => $captadores, 'distribuicao' => [], 'obs' => (string)($r['obs_capa'] ?? ''),
        ];
    }

    private static function calcSimples(array $r): array
    {
        $vc = (float)$r['valor_contrato'] - (float)$r['valor_bonus'] - (float)$r['documentacao'] - (float)$r['descontos'];
        $base = $r['comissao_fixa'] !== null ? (float)$r['comissao_fixa'] : $vc * (float)($r['pct_corretores'] ?? 0.05);
        $fundo = $r['fundo_fixo'] !== null ? (float)$r['fundo_fixo'] : $vc * (float)($r['pct_fundo'] ?? 0.005);
        return ['valor_calculo' => $vc, 'comissao_total' => $base + $fundo, 'valor_final' => $base - $base * (float)($r['pct_nf'] ?? 0.14) - (float)$r['brinde'] - (float)$r['cesta']];
    }

    /** situação da capa em palavras (o que o CEO entende) */
    private static function etapas(array $r): string
    {
        $ok = 0;
        for ($i = 1; $i <= 4; $i++) if (in_array($r["e{$i}_status"] ?? '', ['concluida', 'conferida'], true)) $ok++;
        if (($r['status'] ?? '') === 'concluida' || $ok === 4) return 'Capa concluída';
        return "Capa em andamento ($ok de 4 etapas)";
    }

    /* ------------------------------------------------------------ totais */

    public static function totais(array $vendas): array
    {
        $t = ['n' => count($vendas), 'vgv' => 0.0, 'bonus' => 0.0, 'comissao' => 0.0, 'n_bonus' => 0];
        foreach ($vendas as $v) {
            $t['vgv'] += $v['vgv']; $t['bonus'] += $v['bonus']; $t['comissao'] += $v['comissao'];
            if ($v['bonus'] > 0) $t['n_bonus']++;
        }
        $t['ticket'] = $t['n'] ? $t['vgv'] / $t['n'] : 0.0;
        return $t;
    }

    /** VGV por mês de um ano: [1..12 => vgv] */
    public static function vgvPorMes(int $ano): array
    {
        $m = array_fill(1, 12, 0.0);
        foreach (self::todasVendas() as $v) if ($v['data'] && (int)substr($v['data'], 0, 4) === $ano) $m[(int)substr($v['data'], 5, 2)] += $v['vgv'];
        return $m;
    }

    /** vendas da planilha fora do VGV, separadas: 'andamento' (Proposta, Contrato: ainda podem virar venda)
        e 'caidas' (Caído, Distrato). Status em branco fica fora das duas. */
    public static function foraDoVgv(Periodo $p): array
    {
        $out = ['andamento' => [], 'caidas' => []];
        foreach (self::caidas($p) as $v) {
            $s = self::chave((string)($v['status'] ?? ''));
            if (preg_match('/^(proposta|contrato)/', $s)) $out['andamento'][] = $v;
            elseif (preg_match('/^(caid|distrat)/', $s)) $out['caidas'][] = $v;
        }
        return $out;
    }

    /** soma agrupada: chave → [n, vgv]; $fn devolve a(s) chave(s) de cada venda. Venda dividida conta inteira para cada um e
        o VGV é dividido igualmente entre eles (soma do ranking = VGV total). */
    public static function agrupar(array $vendas, callable $fn): array
    {
        $g = [];
        foreach ($vendas as $v) {
            $ks = (array)$fn($v);
            $ks = array_values(array_filter($ks, fn($k) => $k !== '' && $k !== null));
            if (!$ks) $ks = ['(não informado)'];
            $peso = 1 / count($ks);
            foreach ($ks as $k) {
                $g[$k] ??= ['nome' => $k, 'n' => 0, 'vgv' => 0.0, 'bonus' => 0.0];
                $g[$k]['n']++; $g[$k]['vgv'] += $v['vgv'] * $peso; $g[$k]['bonus'] += $v['bonus'] * $peso;
            }
        }
        uasort($g, fn($a, $b) => [$b['vgv'], $b['n']] <=> [$a['vgv'], $a['n']]);
        return array_values($g);
    }

    /* ------------------------------------------------------------ corretores */

    /** % de tarefas do plano de ação marcadas como feitas, por nome de corretor (chave normalizada), num intervalo */
    public static function planoPorCorretor(string $de, string $ate): array
    {
        if (!self::tabela('pa_planos') || !self::tabela('pa_itens')) return [];
        $st = db()->prepare('SELECT p.corretor_nome, i.feito FROM pa_planos p JOIN pa_itens i ON i.plano_id = p.id WHERE p.data >= ? AND p.data <= ?');
        $st->execute([$de, $ate]);
        $g = [];
        foreach ($st as $r) {
            $k = self::chave((string)$r['corretor_nome']);
            $g[$k] ??= ['total' => 0, 'feitos' => 0];
            $g[$k]['total']++; $g[$k]['feitos'] += (int)$r['feito'];
        }
        foreach ($g as $k => $x) $g[$k]['pct'] = $x['total'] ? $x['feitos'] / $x['total'] : null;
        return $g;
    }

    /** equipe de cada corretor (pelo nome do espelho do GHL) */
    public static function equipes(): array
    {
        if (!self::tabela('teams') || !self::tabela('team_brokers') || !self::tabela('brokers')) return [];
        $out = [];
        foreach (db()->query('SELECT b.nome AS corretor, t.nome AS equipe FROM team_brokers tb JOIN teams t ON t.id = tb.team_id JOIN brokers b ON b.id = tb.broker_id') as $r)
            $out[self::chave((string)$r['corretor'])] = (string)$r['equipe'];
        return $out;
    }

    /** equipe de um nome de venda: casa por nome completo ou pelo primeiro + último nome */
    public static function equipeDe(string $nome, array $equipes): string
    {
        $k = self::chave($nome);
        if (isset($equipes[$k])) return $equipes[$k];
        $p = explode(' ', $k);
        foreach ($equipes as $kk => $eq) {
            $q = explode(' ', $kk);
            if ($p[0] === $q[0] && end($p) === end($q)) return $eq;
        }
        return '';
    }

    /* ------------------------------------------------------------ financeiro (Omie) */

    /** resumo financeiro do dia de cada empresa configurada. [conta => ['nome', 'ok', 'erro', 'dados']] */
    public static function financeiro(): array
    {
        $api = dirname(__DIR__, 2) . '/recibos-omie/lib/OmieApi.php';
        if (!is_file($api)) return [];
        require_once $api;
        if (!OmieApi::disponivel()) return [];
        $dia = date('d/m/Y');
        $out = [];
        foreach (OmieApi::contas() as $id => $c) {
            $cache = self::dirCache() . '/resumo-' . preg_replace('/\W+/', '', $id) . '.json';
            $j = null; $erro = null;
            if (is_file($cache) && time() - filemtime($cache) < 600) $j = json_decode((string)file_get_contents($cache), true);
            if (!is_array($j)) {
                try {
                    $j = OmieApi::call($id, 'financas/resumo/', 'ObterResumoFinancas', ['dDia' => $dia, 'lApenasResumo' => false, 'lExibirCategoria' => true]);
                    @file_put_contents($cache, json_encode($j));
                } catch (Throwable $e) {
                    $erro = $e->getMessage();
                    if (is_file($cache)) $j = json_decode((string)file_get_contents($cache), true);   // mostra o último que deu certo
                }
            }
            $out[$id] = ['nome' => $c['nome'], 'ok' => is_array($j), 'erro' => $erro, 'dados' => is_array($j) ? $j : [], 'em' => is_file($cache) ? filemtime($cache) : null];
        }
        return $out;
    }

    /** números do Omie somados nas empresas */
    public static function finTotais(array $fin): array
    {
        $t = ['saldo' => 0.0, 'pagar' => 0.0, 'pagar_atraso' => 0.0, 'receber' => 0.0, 'receber_atraso' => 0.0, 'ok' => 0];
        foreach ($fin as $f) {
            if (!$f['ok']) continue;
            $d = $f['dados']; $t['ok']++;
            $t['saldo'] += (float)($d['contaCorrente']['vTotal'] ?? 0);
            $t['pagar'] += (float)($d['contaPagar']['vTotal'] ?? 0);
            $t['pagar_atraso'] += (float)($d['contaPagar']['vAtraso'] ?? 0);
            $t['receber'] += (float)($d['contaReceber']['vTotal'] ?? 0);
            $t['receber_atraso'] += (float)($d['contaReceber']['vAtraso'] ?? 0);
        }
        return $t;
    }

    private static function dirCache(): string
    {
        $d = (defined('CF_DATA_DIR') ? CF_DATA_DIR : dirname(__DIR__, 3) . '/capa-dados') . '/painel-ceo';
        if (!is_dir($d)) @mkdir($d, 0750, true);
        if (!is_dir($d) || !is_writable($d)) { $d = sys_get_temp_dir() . '/portal-painel-ceo'; if (!is_dir($d)) @mkdir($d, 0700, true); }
        return $d;
    }

    /* ------------------------------------------------------------ util */

    private static array $tabelas = [];
    public static function tabela(string $t): bool
    {
        if (isset(self::$tabelas[$t])) return self::$tabelas[$t];
        try { db()->query("SELECT 1 FROM $t LIMIT 1"); return self::$tabelas[$t] = true; }
        catch (Throwable $e) { return self::$tabelas[$t] = false; }
    }

    public static function chave(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'í' => 'i', 'î' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c']);
        return trim((string)preg_replace('/[^a-z0-9]+/', ' ', $s));
    }

    /** "JOAO DA SILVA" → "João da Silva" não dá (sem acento de volta); fica "Joao da Silva" só se vier em caixa alta */
    public static function nomeBonito(string $s): string
    {
        $s = trim(preg_replace('/\s+/', ' ', $s));
        if ($s === '' || ($s !== mb_strtoupper($s) && $s !== mb_strtolower($s))) return $s;   // só mexe em TUDO MAIÚSCULO ou tudo minúsculo
        $w = explode(' ', mb_convert_case($s, MB_CASE_TITLE));
        foreach ($w as $i => $x) if ($i > 0 && in_array(mb_strtolower($x), ['da', 'de', 'do', 'das', 'dos', 'e'], true)) $w[$i] = mb_strtolower($x);
        return implode(' ', $w);
    }

    public static function juntarNomes(array $n): string
    {
        $n = array_values(array_filter($n));
        if (count($n) <= 1) return $n[0] ?? '';
        return implode(', ', array_slice($n, 0, -1)) . ' e ' . end($n);
    }

    private static function separarNomes(string $s): array
    {
        $s = self::nomeBonito($s);
        $p = preg_split('/\s+(?:e|E)\s+|\s*[,;\/]\s*/u', $s) ?: [];
        return array_values(array_filter(array_map('trim', $p)));
    }

    public static function idade(?string $nasc, string $na): ?int
    {
        if (!$nasc || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $nasc)) return null;
        $a = (int)substr($na, 0, 4) - (int)substr($nasc, 0, 4);
        if (substr($na, 5) < substr($nasc, 5)) $a--;
        return $a > 15 && $a < 100 ? $a : null;
    }
}
