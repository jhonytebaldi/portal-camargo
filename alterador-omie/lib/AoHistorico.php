<?php
/* =====================================================================
   AoHistorico — histórico de TODOS os descontos dados aos corretores no Omie
   (feitos pela ferramenta Descontos ou direto na tela), lido das baixas dos
   títulos a pagar: baixa com nDesconto > 0 (normalmente valor 0 na conta
   "Adiantamento ao Fornecedor").

   Dois tipos (regra do Jhony, 09/12/2026):
   - Juros de adiantamento: título com "[ADIANTADO]" na Nota Fiscal — teve
     comissão adiantada, e a baixa de desconto que é uma % do valor é juros,
     com ou sem texto na observação.
   - Dívida: todo o resto (acordos, empréstimos, cartão, tráfego, notebook…).
   Quando um título [ADIANTADO] tem mais de uma baixa de desconto, uma delas
   geralmente é dívida: decide pela observação de cada baixa; sem pista, a de
   menor % é juros e as outras dívida. Uma baixa cuja observação traz os dois
   ("R$37,15 … adiantamento 2 meses | R$508,71 … quitação") é dividida pelos
   valores R$ de cada parte; sem valores, vira "misto" (a revisar).
   Sem [ADIANTADO] é dívida, salvo observação inequívoca de juros de adiantamento.
   "Desconsiderar" (ignorar): não entra nos totais — automático para baixas
   antes de 01/09/2026 (antes da gestão atual) e escolhido à mão em casos
   como "Recebeu adiantado… (planilha Beier)".
   A classificação automática pode ser corrigida na tela (classe_manual).

   Leitura: PesquisarLancamentos (contas a pagar, pagamento de 01/01/2023 até
   hoje), uma empresa por chamada; baixas que sumiram do Omie (estornadas)
   saem da tabela.
   ===================================================================== */
declare(strict_types=1);

final class AoHistorico
{
    /** observação com cara de juros de adiantamento */
    const RX_JUROS = '/adiantad[oa]\s+de\s+\d{1,2}\/\d{1,2}\/\d{2,4}\s+para|adiantamento\s*(de\s*)?\d+\s*(m[eê]s|meses|dias)|\d+\s*(m[eê]s|meses|dias)\b|\d+(?:[.,]\d+)?\s*%|juros|<\s*30|&lt;\s*\d/iu';
    /** para título SEM [ADIANTADO]: só conta como juros com o texto inequívoco de juros de adiantamento */
    const RX_JUROS_FORTE = '/adiantad[oa]\s+de\s+\d{1,2}\/\d{1,2}\/\d{2,4}\s+para|adiantamento\s*(de\s*)?\d+\s*(m[eê]s|meses|dias)|\d+(?:[.,]\d+)?\s*%[^|]{0,40}adiant|juros/iu';
    /** baixas antes desta data são de antes da gestão atual (set/2026): entram como "desconsiderar" */
    const INICIO = '2026-09-01';
    /** observação com cara de dívida (vale mais que o juros quando não há %) */
    const RX_DIVIDA = '/d[ií]vida|acordo|empr[eé]stimo|parcela|cart[aã]o|tr[aá]fego|fone|notebook|campanha|renegocia|quita|recebeu adiantado|planilha|adiantamento\s*(de\s*)?(r\$\s*)?\d{2,}[.,]\d{2}|adiantamento\s*(dia\s*)?\d{1,2}\/\d{1,2}|adiantamento\s*-\s*\d/iu';

    public static function tabela(PDO $pdo): void
    {
        static $ok = false; if ($ok) return;
        $pdo->exec("CREATE TABLE IF NOT EXISTS ao_desc_hist (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            empresa VARCHAR(20) NOT NULL,
            baixa_id BIGINT UNSIGNED NOT NULL,
            titulo_id BIGINT UNSIGNED NOT NULL,
            doc VARCHAR(40) NOT NULL DEFAULT '',
            nf VARCHAR(40) NOT NULL DEFAULT '',
            forn_id BIGINT UNSIGNED NULL,
            forn_nome VARCHAR(200) NOT NULL DEFAULT '',
            data DATE NOT NULL,
            valor_titulo DECIMAL(12,2) NOT NULL DEFAULT 0,
            desconto DECIMAL(12,2) NOT NULL,
            classe VARCHAR(10) NOT NULL,                  -- juros | divida | misto | ignorar (automática)
            juros DECIMAL(12,2) NOT NULL DEFAULT 0,        -- parte de juros (automática)
            classe_manual VARCHAR(10) NULL,                -- correção feita na tela
            juros_manual DECIMAL(12,2) NULL,
            obs TEXT NULL,
            desconto_id INT UNSIGNED NULL,                 -- lançado pela ferramenta (ao_descontos)
            visto_em DATETIME NOT NULL,
            UNIQUE KEY uq_adh (empresa, baixa_id), KEY ix_adh_data (data), KEY ix_adh_forn (forn_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS ao_adiantados (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            empresa VARCHAR(20) NOT NULL,
            titulo_id BIGINT UNSIGNED NOT NULL,
            doc VARCHAR(40) NOT NULL DEFAULT '',
            nf VARCHAR(40) NOT NULL DEFAULT '',
            forn_nome VARCHAR(200) NOT NULL DEFAULT '',
            valor DECIMAL(12,2) NOT NULL,                 -- valor bruto do título adiantado
            data DATE NOT NULL,                           -- quando foi pago (1ª baixa com valor)
            visto_em DATETIME NOT NULL,
            UNIQUE KEY uq_aad (empresa, titulo_id), KEY ix_aad_data (data)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $ok = true;
    }

    private static function num(string $s): float
    {
        $s = preg_replace('/[^\d.,]/', '', $s);
        if (str_contains($s, ',')) $s = str_replace(['.', ','], ['', '.'], $s);
        return (float)$s;
    }

    /** classifica as baixas de desconto de UM título → [baixa_id => [classe, juros]] */
    public static function classificar(bool $adiantado, float $valorTitulo, array $baixas): array
    {
        $out = [];
        // sem [ADIANTADO]: dívida, a não ser que a observação diga claramente que é juros de adiantamento (critério mais
        // rígido: "%"/"N meses" soltos aparecem em acordos — "30% por relatório" — e não contam aqui)
        $fraco = !$adiantado;
        $semPista = [];
        foreach ($baixas as $b) {
            $obs = html_entity_decode((string)$b['obs'], ENT_QUOTES, 'UTF-8');
            $partes = array_values(array_filter(array_map('trim', preg_split('/\||\n/', $obs)), fn($p) => $p !== ''));
            $tipos = array_map(fn($p) => preg_match($fraco ? self::RX_JUROS_FORTE : self::RX_JUROS, $p) && !preg_match('/d[ií]vida|acordo|empr[eé]stimo|parcela|tr[aá]fego|quita|relat[oó]rio/iu', $p) ? 'j' : (preg_match(self::RX_DIVIDA, $p) ? 'd' : '?'), $partes);
            if ($fraco) $tipos = array_map(fn($t) => $t === '?' ? 'd' : $t, $tipos);
            $temJ = in_array('j', $tipos, true); $temD = in_array('d', $tipos, true);
            if ($temJ && $temD) {
                // as duas coisas na mesma baixa: tenta separar pelos valores "R$ x" de cada parte
                $j = 0.0; $soma = 0.0; $todas = true;
                foreach ($partes as $i => $p) {
                    if (!preg_match('/r\$\s*([\d.]+,\d{2}|[\d]+(?:\.\d{2})?)/iu', $p, $m)) { if ($tipos[$i] !== '?') $todas = false; continue; }
                    $v = self::num($m[1]); $soma += $v; if ($tipos[$i] === 'j') $j += $v;
                }
                // a parte de juros tem valor "R$ x" na própria linha: juros = x, o resto do desconto é dívida (mesmo que a soma das
                // linhas não feche com o desconto — acontece de digitarem diferente). Sem valor: "misto" com juros 0 (a revisar na tela).
                $out[$b['id']] = ['misto', ($todas && $j > 0 && $j < $b['desconto']) ? round($j, 2) : 0.0];
            } elseif ($temJ) $out[$b['id']] = ['juros', $b['desconto']];
            elseif ($temD) $out[$b['id']] = ['divida', 0.0];
            else $semPista[] = $b;
        }
        if ($semPista) {
            // sem pista na observação: se não há outra baixa de juros no título, a de menor % do valor é o juros
            $jaTemJuros = (bool)array_filter($out, fn($x) => $x[0] === 'juros' || ($x[0] === 'misto' && $x[1] > 0));
            usort($semPista, fn($a, $b) => $a['desconto'] <=> $b['desconto']);
            foreach ($semPista as $i => $b) {
                $pct = $valorTitulo > 0 ? $b['desconto'] / $valorTitulo : 1;
                $juros = !$fraco && !$jaTemJuros && $i === 0 && $pct < 0.5;
                $out[$b['id']] = $juros ? ['juros', $b['desconto']] : ['divida', 0.0];
            }
        }
        return $out;
    }

    /** lê do Omie as baixas de desconto de uma empresa e grava; devolve contagens */
    public static function sincronizar(string $emp): array
    {
        $pdo = db(); self::tabela($pdo);
        $inicio = date('Y-m-d H:i:s');
        $nomes = [];
        try { foreach (AoCache::cadastros($emp) as $id => $c) $nomes[$id] = $c['nome']; } catch (Throwable $e) { /* sem nomes: usa o código */ }
        // baixas lançadas pela ferramenta (para ligar ao desconto e não contar em dobro)
        $daFerramenta = [];
        foreach ($pdo->query("SELECT id, p_itens FROM ao_descontos WHERE empresa = " . $pdo->quote($emp))->fetchAll() as $d)
            foreach (json_decode((string)$d['p_itens'], true) ?: [] as $f) if ((int)($f['baixa'] ?? 0)) $daFerramenta[(int)$f['baixa']] = (int)$d['id'];
        $up = $pdo->prepare("INSERT INTO ao_desc_hist (empresa, baixa_id, titulo_id, doc, nf, forn_id, forn_nome, data, valor_titulo, desconto, classe, juros, obs, desconto_id, visto_em)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE titulo_id=VALUES(titulo_id), doc=VALUES(doc), nf=VALUES(nf), forn_id=VALUES(forn_id), forn_nome=VALUES(forn_nome), data=VALUES(data),
              valor_titulo=VALUES(valor_titulo), desconto=VALUES(desconto), classe=VALUES(classe), juros=VALUES(juros), obs=VALUES(obs), desconto_id=VALUES(desconto_id), visto_em=VALUES(visto_em)");
        // 2 leituras: títulos quitados (filtro por data de pagamento) + títulos com pagamento parcial — estes vêm SEM
        // data de pagamento e ficariam de fora (ex.: desconto que não quitou o título). Ler tudo sem filtro dá 37 páginas na Vertical.
        $filtros = [['dDtPagtoDe' => '01/01/2023', 'dDtPagtoAte' => date('d/m/Y', strtotime('+1 day'))], ['cStatus' => 'PAGTO_PARCIAL']];
        $n = 0; $vistos = []; $adVistos = [];
        $adUp = $pdo->prepare("INSERT INTO ao_adiantados (empresa, titulo_id, doc, nf, forn_nome, valor, data, visto_em) VALUES (?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE doc=VALUES(doc), nf=VALUES(nf), forn_nome=VALUES(forn_nome), valor=VALUES(valor), data=VALUES(data), visto_em=VALUES(visto_em)");
        foreach ($filtros as $filtro) { $pag = 1;
        do {
            $r = OmieApi::call($emp, 'financas/pesquisartitulos/', 'PesquisarLancamentos', ['nPagina' => $pag, 'nRegPorPagina' => 500, 'cNatureza' => 'P'] + $filtro);
            $tot = (int)($r['nTotPaginas'] ?? 1);
            foreach ($r['titulosEncontrados'] ?? [] as $t) {
                $h = $t['cabecTitulo'] ?? [];
                $bs = [];
                foreach ($t['lancamentos'] ?? [] as $l) if ((float)($l['nDesconto'] ?? 0) > 0)
                    $bs[] = ['id' => (int)$l['nCodLanc'], 'desconto' => round((float)$l['nDesconto'], 2), 'obs' => (string)($l['cObsLanc'] ?? ''), 'data' => (string)($l['dDtLanc'] ?? '')];
                // títulos adiantados ([ADIANTADO] na NF): valor bruto + data em que foi pago (1ª baixa com valor), para o card "total adiantado"
                if (stripos((string)($h['cNumDocFiscal'] ?? ''), '[ADIANTADO]') !== false && !isset($adVistos[(int)($h['nCodTitulo'] ?? 0)])) {
                    $adVistos[(int)$h['nCodTitulo']] = true;
                    $pg = array_filter(array_map(fn($l) => (float)($l['nValLanc'] ?? 0) > 0 ? DateTime::createFromFormat('d/m/Y', (string)$l['dDtLanc']) : null, $t['lancamentos'] ?? []));
                    usort($pg, fn($a, $b) => $a <=> $b);
                    $dp = $pg[0] ?? (DateTime::createFromFormat('d/m/Y', (string)($h['dDtPagamento'] ?? '')) ?: null);
                    if ($dp) { $fa = (string)($h['nCodCliente'] ?? '');
                        $adUp->execute([$emp, (int)$h['nCodTitulo'], (string)($h['cNumTitulo'] ?? ''), (string)$h['cNumDocFiscal'], $nomes[$fa] ?? ('cadastro ' . $fa), (float)($h['nValorTitulo'] ?? 0), $dp->format('Y-m-d'), $inicio]); }
                }
                if (!$bs) continue;
                $nf = (string)($h['cNumDocFiscal'] ?? '');
                $cls = self::classificar(stripos($nf, '[ADIANTADO]') !== false, (float)($h['nValorTitulo'] ?? 0), $bs);
                $forn = (string)($h['nCodCliente'] ?? '');
                foreach ($bs as $b) {
                    if (isset($vistos[$b['id']])) continue; $vistos[$b['id']] = true;
                    [$classe, $juros] = $cls[$b['id']];
                    if (isset($daFerramenta[$b['id']])) { $classe = 'divida'; $juros = 0.0; }   // a ferramenta só lança desconto de dívida
                    $dt = DateTime::createFromFormat('d/m/Y', $b['data']) ?: new DateTime();
                    if ($dt->format('Y-m-d') < self::INICIO) { $classe = 'ignorar'; $juros = 0.0; }
                    $up->execute([$emp, $b['id'], (int)($h['nCodTitulo'] ?? 0), (string)($h['cNumTitulo'] ?? ''), $nf, $forn !== '' ? (int)$forn : null, $nomes[$forn] ?? ('cadastro ' . $forn),
                        $dt->format('Y-m-d'), (float)($h['nValorTitulo'] ?? 0), $b['desconto'], $classe, $juros, html_entity_decode($b['obs'], ENT_QUOTES, 'UTF-8'), $daFerramenta[$b['id']] ?? null, $inicio]);
                    $n++;
                }
            }
            $pag++;
        } while ($pag <= $tot);
        }
        // baixas que não vieram mais (estornadas ou título excluído)
        $del = $pdo->prepare('DELETE FROM ao_desc_hist WHERE empresa = ? AND visto_em < ?'); $del->execute([$emp, $inicio]);
        $pdo->prepare('DELETE FROM ao_adiantados WHERE empresa = ? AND visto_em < ?')->execute([$emp, $inicio]);
        self::estado($emp, ['em' => date('Y-m-d H:i:s'), 'n' => $n]);
        return ['empresa' => $emp, 'baixas' => $n, 'removidas' => $del->rowCount()];
    }

    /** grava na hora as baixas que a ferramenta acabou de lançar (antes da próxima sincronização) */
    public static function registrarDaFerramenta(int $descontoId, string $emp, string $forn, string $fornNome, array $itens): void
    {
        $pdo = db(); self::tabela($pdo);
        $st = $pdo->prepare("INSERT IGNORE INTO ao_desc_hist (empresa, baixa_id, titulo_id, doc, forn_id, forn_nome, data, desconto, classe, juros, obs, desconto_id, visto_em)
            VALUES (?,?,?,?,?,?,CURDATE(),?,'divida',0,'lançado pela ferramenta Descontos',?,NOW())");
        foreach ($itens as $f) if ((int)($f['baixa'] ?? 0))
            $st->execute([$emp, (int)$f['baixa'], (int)$f['id'], (string)($f['doc'] ?? ''), (int)$forn ?: null, $fornNome, (float)$f['valor'], $descontoId]);
    }

    /** estado da última sincronização por empresa (arquivo no data dir) */
    public static function estado(string $emp = '', ?array $novo = null): array
    {
        $arq = AoCache::dir() . '/desc-hist.json';
        $j = is_file($arq) ? (json_decode((string)file_get_contents($arq), true) ?: []) : [];
        if ($novo !== null && $emp !== '') { $j[$emp] = $novo; @file_put_contents($arq, json_encode($j)); }
        return $j;
    }

    /** lista para a tela (com a classificação efetiva: manual se houver) */
    public static function lista(?string $de = null, ?string $ate = null): array
    {
        $pdo = db(); self::tabela($pdo);
        $w = []; $p = [];
        if ($de) { $w[] = 'data >= ?'; $p[] = $de; }
        if ($ate) { $w[] = 'data <= ?'; $p[] = $ate; }
        $st = $pdo->prepare('SELECT * FROM ao_desc_hist' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY data DESC, id DESC');
        $st->execute($p);
        $emps = ao_empresas();
        return array_map(function ($r) use ($emps) {
            $classe = $r['classe_manual'] ?: $r['classe'];
            $juros = $classe === 'ignorar' ? 0.0 : ($r['classe_manual'] ? ($classe === 'juros' ? (float)$r['desconto'] : ($classe === 'divida' ? 0.0 : (float)$r['juros_manual'])) : (float)$r['juros']);
            return ['id' => (int)$r['id'], 'emp' => $r['empresa'], 'baixa_id' => (string)$r['baixa_id'], 'forn_id' => (string)$r['forn_id'], 'empresa' => $emps[$r['empresa']] ?? $r['empresa'], 'data' => date('d/m/Y', strtotime($r['data'])), 'iso' => $r['data'],
                'doc' => $r['doc'], 'nf' => $r['nf'], 'forn' => $r['forn_nome'], 'valor_titulo' => (float)$r['valor_titulo'], 'desconto' => (float)$r['desconto'],
                'classe' => $classe, 'auto' => $r['classe'], 'manual' => (bool)$r['classe_manual'], 'juros' => round($juros, 2), 'divida' => $classe === 'ignorar' ? 0.0 : round((float)$r['desconto'] - $juros, 2),
                'obs' => (string)$r['obs'], 'ferramenta' => (bool)$r['desconto_id'], 'desconto_id' => (int)$r['desconto_id']];
        }, $st->fetchAll());
    }

    /** títulos adiantados (para o card "total adiantado"), a partir de 01/09/2026 */
    public static function adiantados(): array
    {
        $pdo = db(); self::tabela($pdo);
        $st = $pdo->prepare('SELECT data, valor, forn_nome, doc FROM ao_adiantados WHERE data >= ? ORDER BY data'); $st->execute([self::INICIO]);
        return array_map(fn($r) => ['iso' => $r['data'], 'valor' => (float)$r['valor'], 'forn' => $r['forn_nome'], 'doc' => $r['doc']], $st->fetchAll());
    }

    /** correção manual da classificação de uma baixa (classe '' = volta para a automática) */
    public static function corrigir(int $id, string $classe, ?float $juros): void
    {
        if (!in_array($classe, ['', 'juros', 'divida', 'misto', 'ignorar'], true)) throw new RuntimeException('tipo inválido');
        $pdo = db(); self::tabela($pdo);
        $d = $pdo->prepare('SELECT desconto FROM ao_desc_hist WHERE id = ?'); $d->execute([$id]);
        $tot = $d->fetchColumn(); if ($tot === false) throw new RuntimeException('baixa não encontrada');
        if ($classe === 'misto' && ($juros === null || $juros <= 0 || $juros >= (float)$tot)) throw new RuntimeException('informe quanto do desconto é juros (entre 0 e ' . number_format((float)$tot, 2, ',', '.') . ')');
        $pdo->prepare('UPDATE ao_desc_hist SET classe_manual = ?, juros_manual = ? WHERE id = ?')->execute([$classe ?: null, $classe === 'misto' ? $juros : null, $id]);
    }
}
