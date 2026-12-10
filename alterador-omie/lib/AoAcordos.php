<?php
/* =====================================================================
   AoAcordos — acordos de desconto combinados com cada corretor (termos de
   autorização de descontos), para a ferramenta Descontos lembrar o que foi
   combinado e sugerir o desconto de cada relatório.

   Um acordo pertence a uma PESSOA (chave = CNPJ do corretor: o do cadastro
   PJ ou a chave Pix do cadastro PF quando ela é esse CNPJ; senão o CPF). Um
   corretor pode ter vários acordos (ex.: Fossile: 30% das contas, parcela
   mensal do empréstimo e parcela mensal da geladeira).

   Regras:
   - fixo: valor por desconto (última parcela pode ter valor próprio);
   - pct: % do valor bruto das contas a pagar do relatório, até o teto;
   - frequência: no máximo 1 desconto por semana ou por mês;
   - nunca passa do saldo do acordo;
   - "não no mesmo relatório que" (exclusivo_com): no relatório/semana em que
     o outro acordo é descontado, este não é (o outro tem prioridade).

   Quanto já foi pago = pago_inicial (conferido até data_base, no cadastro)
   + lançamentos vinculados ao acordo (ao_acordo_lanc): descontos feitos pela
   ferramenta com o acordo marcado, ou baixas do histórico vinculadas — à mão
   ou automaticamente (observação fala em acordo/negociação e o corretor tem
   um acordo só; ou o valor é exatamente a parcela fixa de um dos acordos).
   ===================================================================== */
declare(strict_types=1);

final class AoAcordos
{
    public static function tabela(PDO $pdo): void
    {
        static $ok = false; if ($ok) return;
        $pdo->exec("CREATE TABLE IF NOT EXISTS ao_acordos (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            empresa VARCHAR(20) NOT NULL,
            chave VARCHAR(20) NOT NULL,                    -- pessoa: CNPJ que liga PF/PJ no Omie (ou código do cadastro)
            corretor VARCHAR(200) NOT NULL,
            titulo VARCHAR(200) NOT NULL,                  -- o que está sendo pago (ex.: Adiantamentos de campanha)
            regra VARCHAR(5) NOT NULL,                     -- fixo | pct
            valor DECIMAL(12,2) NULL, valor_ultima DECIMAL(12,2) NULL,
            pct DECIMAL(6,2) NULL, teto DECIMAL(12,2) NULL,
            freq VARCHAR(6) NOT NULL DEFAULT 'semana',     -- semana | mes
            parcelas INT NULL,
            saldo_total DECIMAL(12,2) NOT NULL,
            inicio DATE NOT NULL,
            exclusivo_com INT UNSIGNED NULL,
            obs_modelo VARCHAR(255) NOT NULL DEFAULT '',
            pago_inicial DECIMAL(12,2) NOT NULL DEFAULT 0,
            data_base DATE NOT NULL,
            notas TEXT NULL,
            termo_arquivo VARCHAR(120) NULL, termo_nome VARCHAR(200) NULL,
            ativo TINYINT(1) NOT NULL DEFAULT 1,
            criado_em DATETIME NOT NULL, atualizado_em DATETIME NOT NULL,
            KEY ix_aco_chave (chave)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS ao_acordo_lanc (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            acordo_id INT UNSIGNED NOT NULL,
            empresa VARCHAR(20) NOT NULL,
            baixa_id BIGINT UNSIGNED NULL,                 -- baixa do histórico (vínculo)
            desconto_id INT UNSIGNED NULL,                 -- desconto feito pela ferramenta
            valor DECIMAL(12,2) NOT NULL,
            data DATE NOT NULL,
            origem VARCHAR(10) NOT NULL,                   -- ferramenta | manual | auto
            criado_em DATETIME NOT NULL,
            UNIQUE KEY uq_acl (acordo_id, empresa, baixa_id), KEY ix_acl_desc (desconto_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $ok = true;
    }

    /** código do cadastro → chave da pessoa (CNPJ que liga PF/PJ) */
    public static function chaves(string $emp): array
    {
        static $m = [];
        if (isset($m[$emp])) return $m[$emp];
        $out = [];
        // pessoa = o CNPJ do corretor: o do próprio cadastro (PJ) ou a chave Pix do PF quando ela é o CNPJ da PJ dele; senão o CPF; senão o código
        try { foreach (AoCache::cadastros($emp) as $id => $c) {
            $pix = preg_replace('/\D/', '', (string)($c['chave'] ?? '')); $doc = preg_replace('/\D/', '', (string)($c['doc'] ?? ''));
            $out[(string)$id] = strlen($doc) === 14 ? $doc : (strlen($pix) === 14 && preg_match('/^[\d.\/ -]+$/', trim((string)$c['chave'])) ? $pix : ($doc !== '' ? $doc : (string)$id));
        } } catch (Throwable $e) {}
        return $m[$emp] = $out;
    }
    public static function chaveDe(string $emp, string $forn): string { return self::chaves($emp)[$forn] ?? $forn; }

    /** semana (seg) ou mês de uma data — a "janela" da frequência */
    private static function periodo(string $iso, string $freq): string
    {
        $t = strtotime($iso);
        return $freq === 'mes' ? date('Y-m', $t) : date('Y-m-d', strtotime('monday this week', $t));
    }

    /** todos os acordos com situação (pago, saldo, parcelas, último, feito no período de $ref) */
    public static function lista(?string $ref = null, ?string $emp = null): array
    {
        $pdo = db(); self::tabela($pdo); AoHistorico::tabela($pdo);
        $w = $emp ? ' WHERE empresa = ' . $pdo->quote($emp) : '';
        $acs = $pdo->query('SELECT * FROM ao_acordos' . $w . ' ORDER BY ativo DESC, corretor, id')->fetchAll();
        if (!$acs) return [];
        $lanc = [];
        foreach ($pdo->query('SELECT l.*, h.forn_nome, h.doc, h.obs FROM ao_acordo_lanc l LEFT JOIN ao_desc_hist h ON h.empresa = l.empresa AND h.baixa_id = l.baixa_id ORDER BY l.data, l.id')->fetchAll() as $l)
            $lanc[(int)$l['acordo_id']][] = $l;
        $ref = $ref ?: date('Y-m-d');
        $out = [];
        foreach ($acs as $a) {
            $id = (int)$a['id']; $ls = $lanc[$id] ?? [];
            $pago = (float)$a['pago_inicial'] + array_sum(array_map(fn($l) => (float)$l['valor'], $ls));
            $saldo = max(0, round((float)$a['saldo_total'] - $pago, 2));
            // parcelas: nos fixos, pelo valor pago; nos %, pela quantidade de períodos com desconto
            $nParc = $a['regra'] === 'fixo' && (float)$a['valor'] > 0 ? (int)floor(($pago + 0.01) / (float)$a['valor'])
                : count(array_unique(array_map(fn($l) => self::periodo($l['data'], $a['freq']), $ls)));
            $per = self::periodo($ref, $a['freq']);
            $noPer = array_values(array_filter($ls, fn($l) => self::periodo($l['data'], $a['freq']) === $per));
            $ult = $ls ? end($ls) : null;
            $out[] = [
                'id' => $id, 'empresa' => $a['empresa'], 'chave' => $a['chave'], 'corretor' => $a['corretor'], 'titulo' => $a['titulo'], 'regra' => $a['regra'],
                'valor' => $a['valor'] !== null ? (float)$a['valor'] : null, 'valor_ultima' => $a['valor_ultima'] !== null ? (float)$a['valor_ultima'] : null,
                'pct' => $a['pct'] !== null ? (float)$a['pct'] : null, 'teto' => $a['teto'] !== null ? (float)$a['teto'] : null,
                'freq' => $a['freq'], 'parcelas' => $a['parcelas'] !== null ? (int)$a['parcelas'] : null, 'saldo_total' => (float)$a['saldo_total'],
                'inicio' => $a['inicio'], 'exclusivo_com' => $a['exclusivo_com'] ? (int)$a['exclusivo_com'] : null, 'obs_modelo' => $a['obs_modelo'],
                'pago_inicial' => (float)$a['pago_inicial'], 'data_base' => $a['data_base'], 'notas' => (string)$a['notas'],
                'termo' => $a['termo_arquivo'] ? $a['termo_nome'] : null, 'ativo' => (bool)$a['ativo'],
                'pago' => round($pago, 2), 'saldo' => $saldo, 'parcelas_feitas' => $nParc,
                'ultimo' => $ult ? ['data' => $ult['data'], 'valor' => (float)$ult['valor']] : null,
                'feito_periodo' => round(array_sum(array_map(fn($l) => (float)$l['valor'], $noPer)), 2),
                'lanc' => array_map(fn($l) => ['id' => (int)$l['id'], 'data' => $l['data'], 'valor' => (float)$l['valor'], 'origem' => $l['origem'], 'doc' => (string)($l['doc'] ?? ''), 'obs' => (string)($l['obs'] ?? '')], $ls),
            ];
        }
        return $out;
    }

    /**
     * Sugestão de desconto de cada acordo ativo de uma pessoa para o relatório da data $ref (Y-m-d),
     * com base = valor bruto das contas a pagar do relatório. Devolve [acordo_id => [valor, motivo]].
     */
    public static function sugerir(array $acordos, string $ref, float $base, ?float $disponivel = null): array
    {
        $por = []; foreach ($acordos as $a) $por[$a['id']] = $a;
        $out = [];
        foreach ($acordos as $a) {
            if (!$a['ativo']) continue;
            $m = ''; $v = 0.0;
            if ($a['saldo'] <= 0.004) $m = 'acordo quitado';
            elseif ($ref < $a['inicio']) $m = 'começa em ' . date('d/m/Y', strtotime($a['inicio']));
            elseif ($a['feito_periodo'] > 0) $m = 'já descontado ' . ($a['freq'] === 'mes' ? 'neste mês' : 'nesta semana') . ' (' . number_format($a['feito_periodo'], 2, ',', '.') . ')';
            elseif (!empty($a['prox']) && $a['prox']['iso'] > $ref) $m = 'próxima parcela vence em ' . $a['prox']['venc'];
            else {
                // o acordo "exclusivo_com" tem prioridade no relatório: se ele está pendente agora ou já foi feito nesta semana, este fica para outro relatório
                $o = $a['exclusivo_com'] ? ($por[$a['exclusivo_com']] ?? null) : null;
                if ($o && $o['ativo'] && $o['saldo'] > 0.004 && $ref >= $o['inicio']) {
                    $oPend = $o['feito_periodo'] <= 0;
                    $oNaSemana = array_filter($o['lanc'], fn($l) => self::periodo($l['data'], 'semana') === self::periodo($ref, 'semana'));
                    if ($oPend || $oNaSemana) $m = 'neste relatório vai o desconto de "' . $o['titulo'] . '"';
                }
                if ($m === '') {
                    if ($a['regra'] === 'pct') {
                        if ($base <= 0) $m = 'sem valor a receber no relatório';
                        else { $v = round($base * (float)$a['pct'] / 100, 2); if ($a['teto']) $v = min($v, (float)$a['teto']); }
                    } else {
                        $v = (float)$a['valor'];
                        if ($a['parcelas'] && $a['valor_ultima'] && $a['parcelas_feitas'] >= $a['parcelas'] - 1) $v = (float)$a['valor_ultima'];
                    }
                    $v = min($v, $a['saldo']);
                }
            }
            $out[$a['id']] = ['valor' => round(max(0, $v), 2), 'motivo' => $m];
        }
        // acordos cumulativos podem somar mais que o relatório: o total sugerido não passa do que ainda está em aberto no relatório
        $lim = $disponivel ?? $base;
        if ($lim > 0) {
            $tot = array_sum(array_column($out, 'valor'));
            if ($tot > $lim + 0.004) foreach ($out as &$s) if ($s['valor'] > 0) { $s['valor'] = round($s['valor'] * $lim / $tot, 2); $s['motivo'] = 'reduzido: o relatório não cobre todos os descontos'; }
        }
        return $out;
    }

    /**
     * Acordos de parcela fixa que já estão parcelados no contas a receber (títulos em aberto da pessoa com o mesmo valor da parcela):
     * marca em cada acordo a próxima parcela ('prox': id, vencimento, nº de vencidas até a data do relatório), para a sugestão
     * respeitar o vencimento. $rs = títulos a receber em aberto [id, forn, valor, venc(dd/mm/aaaa), doc].
     */
    public static function marcarParcelas(array $acordos, array $rs, string $emp, string $ref): array
    {
        $iso = fn($d) => preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', (string)$d, $m) ? "$m[3]-$m[2]-$m[1]" : '';
        foreach ($acordos as &$a) {
            $a['prox'] = null;
            if ($a['regra'] !== 'fixo' || !$a['valor']) continue;
            $ps = array_values(array_filter($rs, fn($r) => self::chaveDe($emp, (string)$r['forn']) === $a['chave'] && abs((float)$r['valor'] - (float)$a['valor']) < 0.01 && $iso($r['venc']) !== ''));
            if (!$ps) continue;
            usort($ps, fn($x, $y) => strcmp($iso($x['venc']), $iso($y['venc'])));
            $venc = count(array_filter($ps, fn($r) => $iso($r['venc']) <= $ref));
            $a['prox'] = ['id' => (string)$ps[0]['id'], 'venc' => (string)$ps[0]['venc'], 'iso' => $iso($ps[0]['venc']), 'doc' => (string)($ps[0]['doc'] ?? ''), 'vencidas' => $venc, 'abertas' => count($ps)];
        }
        unset($a);
        return $acordos;
    }

    /** observação sugerida para a baixa, a partir do modelo do acordo */
    public static function obs(array $a, float $v): string
    {
        $pagoDepois = $a['pago'] + $v;
        $tpl = $a['obs_modelo'] !== '' ? $a['obs_modelo'] : 'Desconto referente ao acordo ({titulo}) - completando {pago} de {total}.';
        $parc = $a['regra'] === 'fixo' && $a['parcelas'] ? ($a['parcelas_feitas'] + 1) . '/' . $a['parcelas'] : '';
        return AoDesconto::textoOmie(strtr($tpl, ['{titulo}' => $a['titulo'], '{valor}' => 'R$ ' . number_format($v, 2, ',', '.'), '{pago}' => 'R$ ' . number_format($pagoDepois, 2, ',', '.'),
            '{total}' => 'R$ ' . number_format($a['saldo_total'], 2, ',', '.'), '{parcela}' => $parc, '{saldo}' => 'R$ ' . number_format(max(0, $a['saldo_total'] - $pagoDepois), 2, ',', '.')]));
    }

    /** relatórios (contas a pagar em aberto com previsão na data) de todas as pessoas com acordo ativo → agenda do dia */
    public static function agenda(string $emp, string $refIso): array
    {
        $acs = array_values(array_filter(self::lista($refIso, $emp), fn($a) => $a['ativo']));
        if (!$acs) return [];
        $chaves = self::chaves($emp);
        $base = []; $cad = []; $disp = [];
        $pag = 1; $d = date('d/m/Y', strtotime($refIso));
        do {
            $r = OmieApi::call($emp, 'financas/pesquisartitulos/', 'PesquisarLancamentos', ['nPagina' => $pag, 'nRegPorPagina' => 500, 'cNatureza' => 'P', 'dDtPrevDe' => $d, 'dDtPrevAte' => $d]);
            foreach ($r['titulosEncontrados'] ?? [] as $t) {
                $h = $t['cabecTitulo'] ?? [];
                if (($t['resumo']['cLiquidado'] ?? 'N') === 'S' || stripos((string)($h['cStatus'] ?? ''), 'CANCEL') !== false) continue;   // só o que ainda está em aberto
                $f = (string)($h['nCodCliente'] ?? ''); $k = $chaves[$f] ?? $f;
                $base[$k] = ($base[$k] ?? 0) + (float)($h['nValorTitulo'] ?? 0);
                $disp[$k] = ($disp[$k] ?? 0) + (float)($t['resumo']['nValAberto'] ?? $h['nValorTitulo'] ?? 0);
                $cad[$k][$f] = ($cad[$k][$f] ?? 0) + (float)($h['nValorTitulo'] ?? 0);
            }
            $tot = (int)($r['nTotPaginas'] ?? 1); $pag++;
        } while ($pag <= $tot);
        // parcelas já lançadas no contas a receber (cache do Alterador — pode estar algumas horas atrasado)
        $rs = [];
        foreach ((AoCache::titulos($emp, 'R')['itens'] ?? []) as $t) if (empty($t['pago']) && stripos((string)($t['status'] ?? ''), 'CANCEL') === false)
            $rs[] = ['id' => $t['id'], 'forn' => $t['forn'], 'valor' => $t['valor'], 'venc' => $t['venc'], 'doc' => $t['doc']];
        $acs = self::marcarParcelas($acs, $rs, $emp, $refIso);
        $porChave = []; foreach ($acs as $a) $porChave[$a['chave']][] = $a;
        $nomes = []; try { foreach (AoCache::cadastros($emp) as $id => $c) $nomes[(string)$id] = $c['nome']; } catch (Throwable $e) {}
        $out = [];
        foreach ($porChave as $k => $lista) {
            $b = round($base[$k] ?? 0, 2);
            $sug = self::sugerir($lista, $refIso, $b, round($disp[$k] ?? $b, 2));
            arsort($cad[$k]); $forn = $cad[$k] ? (string)array_key_first($cad[$k]) : '';
            $out[] = ['chave' => $k, 'corretor' => $lista[0]['corretor'], 'base' => $b, 'forn' => $forn, 'forn_nome' => $nomes[$forn] ?? '',
                'acordos' => array_map(fn($a) => ['id' => $a['id'], 'titulo' => $a['titulo'], 'saldo' => $a['saldo'], 'prox' => $a['prox'] ?? null, 'sugestao' => $sug[$a['id']]['valor'] ?? 0, 'motivo' => $sug[$a['id']]['motivo'] ?? ''], $lista),
                'total' => round(array_sum(array_map(fn($s) => $s['valor'], $sug)), 2)];
        }
        usort($out, fn($x, $y) => [$y['total'] > 0, $y['base']] <=> [$x['total'] > 0, $x['base']]);
        return $out;
    }

    /** vínculo automático das baixas do histórico (desconto de dívida feito direto no Omie depois do cadastro do acordo) */
    public static function autoVincular(string $emp): int
    {
        $pdo = db(); self::tabela($pdo); AoHistorico::tabela($pdo);
        $acs = array_values(array_filter(self::lista(null, $emp), fn($a) => $a['ativo']));
        if (!$acs) return 0;
        $porChave = []; foreach ($acs as $a) $porChave[$a['chave']][] = $a;
        $chaves = self::chaves($emp);
        $q = $pdo->prepare("SELECT h.* FROM ao_desc_hist h WHERE h.empresa = ? AND h.desconto_id IS NULL AND COALESCE(h.classe_manual, h.classe) IN ('divida','misto')
            AND NOT EXISTS (SELECT 1 FROM ao_acordo_lanc l WHERE l.empresa = h.empresa AND l.baixa_id = h.baixa_id) ORDER BY h.data");
        $q->execute([$emp]);
        $ins = $pdo->prepare("INSERT IGNORE INTO ao_acordo_lanc (acordo_id, empresa, baixa_id, valor, data, origem, criado_em) VALUES (?,?,?,?,?,'auto',NOW())");
        $n = 0;
        foreach ($q->fetchAll() as $h) {
            $k = $chaves[(string)$h['forn_id']] ?? (string)$h['forn_id'];
            $lista = array_values(array_filter($porChave[$k] ?? [], fn($a) => $h['data'] > $a['data_base'] && $h['data'] >= $a['inicio']));
            if (!$lista) continue;
            $v = (float)$h['desconto'] - (float)($h['classe_manual'] ? ($h['classe_manual'] === 'misto' ? $h['juros_manual'] : 0) : $h['juros']);
            $fala = (bool)preg_match('/acordo|negocia|renegocia/iu', (string)$h['obs']);
            $alvo = null;
            foreach ($lista as $a) if ($a['regra'] === 'fixo' && abs((float)$a['valor'] - $v) < 0.01) { $alvo = $a; break; }
            if (!$alvo && $fala) {
                $pcts = array_values(array_filter($lista, fn($a) => $a['regra'] === 'pct'));
                if (count($lista) === 1) $alvo = $lista[0]; elseif (count($pcts) === 1) $alvo = $pcts[0];
            }
            if (!$alvo) continue;
            $ins->execute([$alvo['id'], $emp, (int)$h['baixa_id'], round($v, 2), $h['data']]); $n += $ins->rowCount();
        }
        return $n;
    }

    /** vínculo manual de uma baixa do histórico a um acordo (acordo 0 = desvincular) */
    public static function vincular(int $histId, int $acordoId, ?float $valor): void
    {
        $pdo = db(); self::tabela($pdo);
        $h = $pdo->prepare('SELECT * FROM ao_desc_hist WHERE id = ?'); $h->execute([$histId]); $h = $h->fetch();
        if (!$h) throw new RuntimeException('baixa não encontrada');
        $pdo->prepare('DELETE FROM ao_acordo_lanc WHERE empresa = ? AND baixa_id = ?')->execute([$h['empresa'], $h['baixa_id']]);
        if (!$acordoId) return;
        $v = $valor !== null && $valor > 0 ? min($valor, (float)$h['desconto']) : (float)$h['desconto'];
        $pdo->prepare("INSERT INTO ao_acordo_lanc (acordo_id, empresa, baixa_id, valor, data, origem, criado_em) VALUES (?,?,?,?,?,'manual',NOW())")
            ->execute([$acordoId, $h['empresa'], $h['baixa_id'], round($v, 2), $h['data']]);
    }

    /** desconto lançado pela ferramenta: grava a parte de cada acordo (baixa_id nulo; liga pelo desconto) */
    public static function registrarDesconto(int $descontoId, string $emp, array $partes): void
    {
        $pdo = db(); self::tabela($pdo);
        $st = $pdo->prepare("INSERT INTO ao_acordo_lanc (acordo_id, empresa, desconto_id, valor, data, origem, criado_em) VALUES (?,?,?,?,CURDATE(),'ferramenta',NOW())");
        foreach ($partes as [$aid, $v]) if ((int)$aid && (float)$v > 0) $st->execute([(int)$aid, $emp, $descontoId, round((float)$v, 2)]);
    }

    public static function salvar(array $d): int
    {
        $pdo = db(); self::tabela($pdo);
        $n = fn($x) => ($x === null || $x === '') ? null : (float)str_replace(',', '.', str_replace('.', '', (string)$x));
        $dt = fn($x) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$x) ? (string)$x : null;
        $regra = ($d['regra'] ?? '') === 'pct' ? 'pct' : 'fixo';
        $f = [
            'empresa' => ao_empresa((string)($d['empresa'] ?? 'vertical')), 'chave' => trim((string)($d['chave'] ?? '')), 'corretor' => trim((string)($d['corretor'] ?? '')),
            'titulo' => trim((string)($d['titulo'] ?? '')), 'regra' => $regra, 'valor' => $n($d['valor'] ?? null), 'valor_ultima' => $n($d['valor_ultima'] ?? null),
            'pct' => $n($d['pct'] ?? null), 'teto' => $n($d['teto'] ?? null), 'freq' => ($d['freq'] ?? '') === 'mes' ? 'mes' : 'semana',
            'parcelas' => (int)($d['parcelas'] ?? 0) ?: null, 'saldo_total' => $n($d['saldo_total'] ?? null), 'inicio' => $dt($d['inicio'] ?? ''),
            'exclusivo_com' => (int)($d['exclusivo_com'] ?? 0) ?: null, 'obs_modelo' => trim((string)($d['obs_modelo'] ?? '')),
            'pago_inicial' => $n($d['pago_inicial'] ?? null) ?? 0.0, 'data_base' => $dt($d['data_base'] ?? '') ?? date('Y-m-d'), 'notas' => trim((string)($d['notas'] ?? '')),
            'ativo' => !isset($d['ativo']) || $d['ativo'] ? 1 : 0,
        ];
        if ($f['chave'] === '' && (int)($d['forn'] ?? 0)) $f['chave'] = self::chaveDe($f['empresa'], (string)(int)$d['forn']);
        if ($f['chave'] === '' || $f['corretor'] === '') throw new RuntimeException('escolha o corretor');
        if ($f['titulo'] === '') throw new RuntimeException('descreva o acordo (ex.: Adiantamentos de campanha)');
        if (!$f['saldo_total'] || $f['saldo_total'] <= 0) throw new RuntimeException('informe o valor total do acordo');
        if (!$f['inicio']) throw new RuntimeException('informe a data de início');
        if ($regra === 'fixo' && (!$f['valor'] || $f['valor'] <= 0)) throw new RuntimeException('informe o valor de cada desconto');
        if ($regra === 'pct' && (!$f['pct'] || $f['pct'] <= 0 || $f['pct'] > 100)) throw new RuntimeException('informe o percentual do relatório');
        $id = (int)($d['id'] ?? 0);
        if ($id) {
            $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($f)));
            $pdo->prepare("UPDATE ao_acordos SET $set, atualizado_em = NOW() WHERE id = ?")->execute([...array_values($f), $id]);
        } else {
            $cols = implode(', ', array_keys($f));
            $pdo->prepare("INSERT INTO ao_acordos ($cols, criado_em, atualizado_em) VALUES (" . implode(',', array_fill(0, count($f), '?')) . ", NOW(), NOW())")->execute(array_values($f));
            $id = (int)$pdo->lastInsertId();
        }
        return $id;
    }

    public static function excluir(int $id): void
    {
        $pdo = db(); self::tabela($pdo);
        $a = $pdo->prepare('SELECT termo_arquivo FROM ao_acordos WHERE id = ?'); $a->execute([$id]); $arq = $a->fetchColumn();
        if ($arq) @unlink(self::dirTermos() . '/' . basename((string)$arq));
        $pdo->prepare('DELETE FROM ao_acordo_lanc WHERE acordo_id = ?')->execute([$id]);
        $pdo->prepare('UPDATE ao_acordos SET exclusivo_com = NULL WHERE exclusivo_com = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM ao_acordos WHERE id = ?')->execute([$id]);
    }

    public static function dirTermos(): string
    {
        $d = AoCache::dir() . '/termos';
        if (!is_dir($d)) @mkdir($d, 0700, true);
        return $d;
    }

    /** guarda o termo assinado (pdf/docx/imagem) fora da web */
    public static function salvarTermo(int $id, array $file): void
    {
        if (($file['error'] ?? 1) !== UPLOAD_ERR_OK) throw new RuntimeException('falha no envio do arquivo');
        if ($file['size'] > 15 * 1024 * 1024) throw new RuntimeException('arquivo maior que 15 MB');
        $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['pdf', 'docx', 'doc', 'jpg', 'jpeg', 'png'], true)) throw new RuntimeException('envie PDF, Word ou imagem');
        $pdo = db(); self::tabela($pdo);
        $a = $pdo->prepare('SELECT termo_arquivo FROM ao_acordos WHERE id = ?'); $a->execute([$id]); $old = $a->fetchColumn();
        if ($old === false) throw new RuntimeException('acordo não encontrado');
        $nome = 'acordo-' . $id . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], self::dirTermos() . '/' . $nome)) throw new RuntimeException('não consegui gravar o arquivo');
        if ($old) @unlink(self::dirTermos() . '/' . basename((string)$old));
        $pdo->prepare('UPDATE ao_acordos SET termo_arquivo = ?, termo_nome = ?, atualizado_em = NOW() WHERE id = ?')->execute([$nome, mb_substr((string)$file['name'], 0, 200), $id]);
    }

    public static function baixarTermo(int $id): void
    {
        $pdo = db(); self::tabela($pdo);
        $a = $pdo->prepare('SELECT termo_arquivo, termo_nome FROM ao_acordos WHERE id = ?'); $a->execute([$id]); $a = $a->fetch();
        $arq = $a ? self::dirTermos() . '/' . basename((string)$a['termo_arquivo']) : '';
        if (!$a || !$a['termo_arquivo'] || !is_file($arq)) { http_response_code(404); exit('termo não encontrado'); }
        $tipos = ['pdf' => 'application/pdf', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'doc' => 'application/msword', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];
        header('Content-Type: ' . ($tipos[strtolower(pathinfo($arq, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
        header('Content-Disposition: inline; filename="' . str_replace('"', '', (string)$a['termo_nome']) . '"');
        header('Content-Length: ' . filesize($arq));
        readfile($arq); exit;
    }
}
