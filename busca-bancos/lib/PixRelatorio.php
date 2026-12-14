<?php
/* =====================================================================
   busca-bancos/lib/PixRelatorio.php — "Extrato Pix" do Sicoob (Relatório Pix detalhado, .xlsx, exportado no app/internet
   banking). O OFX do Sicoob traz só "PIX EMITIDO OUTRA IF" + CPF mascarado + 3 letras da descrição; o relatório traz o
   nome de quem recebeu (ou pagou), a chave, a instituição, a descrição inteira e o ID da transação. Aqui cada linha do
   relatório é casada com o lançamento do extrato (mesma conta, dia e valor; empate desfeito pelo CPF/CNPJ mascarado,
   pelas letras da descrição e pela ordem do dia) e essas informações passam a aparecer e a ser pesquisáveis.
   Nada do que veio do banco é alterado: o texto extra fica em colunas próprias (pix_*).
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/Conferencia.php';

final class BbPixRelatorio
{
    /**
     * Lê um relatório. Devolve ['conta_digitos', 'conta_txt', 'de', 'ate', 'sinal' (-1 pagamentos, 1 recebimentos), 'linhas' => [...]]
     * Cada linha: quando (Y-m-d H:i:s), data, e2e, historico, nome, chave, instituicao, descricao, txid, valor (com sinal)
     */
    public static function ler(string $caminho, string $nome): array
    {
        $m = BbConferencia::lerPlanilha($caminho, $nome);
        $topo = implode(' | ', array_map(fn($l) => implode(' | ', array_filter($l, fn($v) => $v !== '')), array_slice($m, 0, 12)));
        if (!preg_match('/EXTRATO PIX|Movimenta..o\s*-\s*(Pagamentos|Recebimentos)/iu', $topo)) throw new RuntimeException($nome . ': não parece o relatório "Extrato Pix" do Sicoob.');
        if (!preg_match('/Conta Corrente:\s*([\d.\-]+)/u', $topo, $c)) throw new RuntimeException($nome . ': não achei o número da conta no cabeçalho.');
        $sinal = preg_match('/Recebimento/iu', (preg_match('/Tipo de movimenta..o:\s*([^|]+)/iu', $topo, $t) ? $t[1] : $topo)) ? 1 : -1;
        $de = $ate = null;
        if (preg_match('/Per.odo:\s*(\d{2})\/(\d{2})\/(\d{4})\s*at.\s*(\d{2})\/(\d{2})\/(\d{4})/u', $topo, $p)) { $de = "$p[3]-$p[2]-$p[1]"; $ate = "$p[6]-$p[5]-$p[4]"; }
        $cab = null; $col = [];
        foreach ($m as $i => $l) {
            if ($cab === null) {
                if (preg_grep('/^Data\/Hora/iu', $l) && preg_grep('/^Valor$/iu', $l)) {
                    $cab = $i;
                    foreach ($l as $k => $v) {
                        $n = BbTexto::norm($v);
                        $col[match (true) {
                            str_starts_with($n, 'data') => 'quando', str_starts_with($n, 'id transa') => 'e2e', str_starts_with($n, 'historico') => 'historico',
                            str_starts_with($n, 'chave') => 'chave', in_array($n, ['destinatario', 'pagador', 'remetente', 'favorecido', 'nome'], true) => 'nome',
                            str_starts_with($n, 'institui') => 'instituicao', str_starts_with($n, 'descri') => 'descricao', str_contains($n, 'txid') || str_starts_with($n, 'identificador') => 'txid',
                            $n === 'valor' => 'valor', default => 'x' . $k,
                        }] = $k;
                    }
                }
                continue;
            }
            $q = $l[$col['quando']] ?? '';
            if (!preg_match('/^(\d{2})\/(\d{2})\/(\d{4})(?:\s+(\d{2}:\d{2}(?::\d{2})?))?/', $q, $d)) continue;   // "Resumo", totais…
            $v = BbConferencia::valor((string)($l[$col['valor']] ?? ''));
            if ($v === null || $v == 0) continue;
            $g = fn(string $k) => trim(preg_replace('/\s+/u', ' ', (string)($l[$col[$k] ?? -1] ?? '')) ?? '');
            $linhas[] = ['quando' => "$d[3]-$d[2]-$d[1] " . ($d[4] ?? '00:00:00'), 'data' => "$d[3]-$d[2]-$d[1]", 'e2e' => $g('e2e'), 'historico' => $g('historico'),
                'nome' => $g('nome'), 'chave' => $g('chave'), 'instituicao' => $g('instituicao'), 'descricao' => $g('descricao') === '-' ? '' : $g('descricao'),
                'txid' => $g('txid') === '-' ? '' : $g('txid'), 'valor' => round($sinal * abs($v), 2)];
        }
        if ($cab === null) throw new RuntimeException($nome . ': não achei a tabela (cabeçalho "Data/Hora Movimento … Valor").');
        $linhas ??= [];
        usort($linhas, fn($a, $b) => strcmp($a['quando'], $b['quando']));
        if (!$de && $linhas) { $de = $linhas[0]['data']; $ate = end($linhas)['data']; }
        return ['conta_digitos' => preg_replace('/\D+/', '', $c[1]), 'conta_txt' => $c[1], 'de' => $de, 'ate' => $ate, 'sinal' => $sinal, 'linhas' => $linhas];
    }

    /** a conta do Sicoob com esse número */
    public static function conta(PDO $pdo, string $digitos): ?array
    {
        foreach ($pdo->query("SELECT * FROM bb_contas WHERE banco = 'sicoob'") as $c)
            if (ltrim(preg_replace('/\D+/', '', $c['conta']), '0') === ltrim($digitos, '0')) return $c;
        return null;
    }

    /** 6 dígitos do meio do CPF/CNPJ (o que sobra depois da máscara do banco) */
    private static function meio(string $t): string
    {
        if (preg_match('/\*{3}\.?(\d{3})\.?(\d{3})-/', $t, $m)) return $m[1] . $m[2];                       // CPF ***.031.929-**
        if (preg_match('/\*{2}\.?(\d{3})\.?(\d{3})\/\d{4}/', $t, $m)) return $m[1] . $m[2];                  // CNPJ **.927.826/0001-**
        if (preg_match('/(?<!\d)\d{2}\.?(\d{3})\.?(\d{3})\/?\d{4}-?\d{2}(?!\d)/', $t, $m)) return $m[1] . $m[2];   // CNPJ inteiro
        if (preg_match('/(?<!\d)\d{3}\.?(\d{3})\.?(\d{3})-?\d{2}(?!\d)/', $t, $m)) return $m[1] . $m[2];       // CPF inteiro
        return '';
    }

    /** a chave sem o tipo: "CPF ***.031.929-**" → tipo CPF */
    private static function tipoChave(string $chave): string
    {
        return preg_match('/^(CPF|CNPJ|E-?mail|Telefone|Celular|Chave aleat.ria)/iu', $chave, $m) ? $m[1] : '';
    }

    /**
     * Casa as linhas do relatório com os lançamentos da conta. Não grava nada.
     * Devolve ['conta', 'pares' => [[lanc_id, linha, certeza 'unico'|'pelo_doc'|'pela_ordem']], 'sem_extrato' => [linha], 'ja' => n, 'sem_par' => [linha]]
     */
    public static function casar(PDO $pdo, array $rel): array
    {
        $conta = self::conta($pdo, $rel['conta_digitos']);
        if (!$conta) throw new RuntimeException('A conta ' . $rel['conta_txt'] . ' do Sicoob ainda não está na Busca Bancos: importe primeiro o OFX dela.');
        $res = ['conta' => $conta, 'pares' => [], 'sem_extrato' => [], 'ja' => 0, 'sem_par' => []];
        if (!$rel['linhas']) return $res;
        $dias = array_unique(array_column($rel['linhas'], 'data'));
        // lançamentos da conta nesses dias, na ordem do arquivo
        $st = $pdo->prepare('SELECT id, data, valor, memo, nome, doc, pix_e2e FROM bb_lanc WHERE conta_id = ? AND data BETWEEN ? AND ? ORDER BY data, id');
        $st->execute([(int)$conta['id'], min($dias), date('Y-m-d', strtotime(max($dias) . ' +5 days'))]);   // Pix de sábado, domingo e feriado entra no extrato no dia útil seguinte
        $porDiaValor = []; $e2eJa = []; $porValor = [];
        foreach ($st as $l) {
            if ($l['pix_e2e'] === '' && (float)$l['valor'] * $rel['sinal'] > 0 && preg_match('/pix/i', $l['memo'] . ' ' . $l['nome'])) $porValor[number_format((float)$l['valor'], 2, '.', '')][] = $l;
            if ($l['pix_e2e'] !== '') $e2eJa[$l['pix_e2e']] = (int)$l['id'];
            $porDiaValor[$l['data'] . '|' . number_format((float)$l['valor'], 2, '.', '')][] = $l;
        }
        // cobertura: dia sem extrato nenhum importado → não dá para casar (avisa à parte)
        $st = $pdo->prepare('SELECT periodo_de, periodo_ate FROM bb_arquivos WHERE conta_id = ?'); $st->execute([(int)$conta['id']]); $cob = $st->fetchAll();
        $coberto = function (string $d) use ($cob) { foreach ($cob as $a) if ($d >= $a['periodo_de'] && $d <= $a['periodo_ate']) return true; return false; };

        $grupos = [];
        foreach ($rel['linhas'] as $r) {
            if ($r['e2e'] !== '' && isset($e2eJa[$r['e2e']])) { $res['ja']++; continue; }
            $grupos[$r['data'] . '|' . number_format($r['valor'], 2, '.', '')][] = $r;
        }
        // pontua cada combinação relatório × extrato: CPF/CNPJ (os 6 dígitos que o banco não mascara) e as 3 letras da descrição
        $pontua = function (array $r, array $l): array {
            $s = 0; $pista = false;
            $mr = preg_match('/^(CPF|CNPJ)/i', self::tipoChave($r['chave'])) ? self::meio($r['chave']) : '';
            $ml = self::meio($l['memo'] . ' ' . $l['nome'] . ' ' . ($l['doc'] !== '' ? BbTexto::docFmt($l['doc']) : ''));
            if ($mr !== '' && $ml !== '') { $s += $mr === $ml ? 10 : -20; $pista = true; }
            $d3 = BbTexto::norm(mb_substr(trim($r['descricao']), 0, 3));
            if ($d3 !== '' && in_array($d3, explode(' ', BbTexto::norm($l['memo'] . ' ' . $l['nome'])), true)) $s += 3;
            return [$s, $pista];
        };
        // escolhe os pares de um grupo: maior pontuação, depois dia mais próximo, depois a mesma ordem do dia
        $escolhe = function (array $rs, array $ls, string $padrao) use ($pontua, &$res, &$usados) {
            $nota = [];
            foreach ($rs as $i => $r) foreach ($ls as $j => $l) {
                [$s] = $pontua($r, $l);
                $dias = (strtotime($l['data']) - strtotime($r['data'])) / 86400;
                if ($padrao === 'dia_util' && ($dias < 1 || $dias > 4)) continue;
                $nota[] = [$s, -$dias, -abs($i / max(1, count($rs) - 1) - $j / max(1, count($ls) - 1)), $i, $j];
            }
            usort($nota, fn($a, $b) => [$b[0], $b[1], $b[2]] <=> [$a[0], $a[1], $a[2]]);
            $usouR = []; $usouL = [];
            foreach ($nota as [$s, , , $i, $j]) {
                if (isset($usouR[$i]) || isset($usouL[$j]) || $s < 0) continue;
                $usouR[$i] = $usouL[$j] = 1; $usados[(int)$ls[$j]['id']] = 1;
                $como = count($rs) === 1 && count($ls) === 1 ? $padrao : ($s >= 10 ? 'pelo_doc' : ($s > 0 ? 'pela_descricao' : 'pela_ordem'));
                if ($padrao === 'dia_util' ) $como = 'dia_util';
                $res['pares'][] = [(int)$ls[$j]['id'], $rs[$i], $como, trim($ls[$j]['memo'] . ' ' . $ls[$j]['nome']) . ($ls[$j]['data'] !== $rs[$i]['data'] ? ' (no extrato em ' . BbTexto::dataBr($ls[$j]['data']) . ')' : '')];
            }
            return array_values(array_diff_key($rs, $usouR));
        };
        $usados = []; $sobra = [];
        foreach ($grupos as $k => $rs) {
            $ls = array_values(array_filter($porDiaValor[$k] ?? [], fn($l) => $l['pix_e2e'] === ''));
            if (!$ls) { array_push($sobra, ...$rs); continue; }
            array_push($sobra, ...$escolhe($rs, $ls, 'unico'));
        }
        // o que sobrou: procura nos dias seguintes (fim de semana e feriado), só lançamentos de Pix ainda livres
        $porV = [];
        foreach ($sobra as $r) $porV[number_format($r['valor'], 2, '.', '')][] = $r;
        foreach ($porV as $v => $rs) {
            usort($rs, fn($a, $b) => strcmp($a['quando'], $b['quando']));
            $ls = array_values(array_filter($porValor[$v] ?? [], function ($l) use ($rs, $usados) {
                if (isset($usados[(int)$l['id']])) return false;
                foreach ($rs as $r) { $d = (strtotime($l['data']) - strtotime($r['data'])) / 86400; if ($d >= 1 && $d <= 4) return true; }
                return false;
            }));
            $resto = $ls ? $escolhe($rs, $ls, 'dia_util') : $rs;
            foreach ($resto as $r) { if ($coberto($r['data'])) $res['sem_par'][] = $r; else $res['sem_extrato'][] = $r; }
        }
        return $res;
    }

    /** grava as informações do relatório nos lançamentos casados; devolve quantos */
    public static function gravar(PDO $pdo, array $pares): int
    {
        $up = $pdo->prepare("UPDATE bb_lanc SET pix_e2e = ?, pix_nome = ?, pix_info = ?, pix_busca = ?, contraparte = CASE WHEN contraparte = '' THEN ? ELSE contraparte END WHERE id = ? AND pix_e2e = ''");
        $n = 0;
        $pdo->beginTransaction();
        try {
            foreach ($pares as [$id, $r]) {
                $hist = trim(preg_replace('/^Pagamento\s+|^Recebimento\s+/iu', '', $r['historico']) ?? '');
                $info = implode(' · ', array_filter([$r['descricao'] !== '' ? $r['descricao'] : null, $r['chave'] !== '' ? 'chave ' . $r['chave'] : null,
                    $r['instituicao'] !== '' ? $r['instituicao'] : null, $hist !== '' ? $hist : null, 'às ' . substr($r['quando'], 11, 5)]));
                $busca = BbTexto::norm($r['nome'] . ' ' . $r['descricao'] . ' ' . $r['chave'] . ' ' . $r['instituicao'] . ' ' . $r['txid'] . ' ' . $r['e2e']);
                $up->execute([mb_substr($r['e2e'] !== '' ? $r['e2e'] : 'sem-id-' . substr(sha1(json_encode($r)), 0, 32), 0, 40), mb_substr($r['nome'], 0, 200), mb_substr($info, 0, 400), mb_substr($busca, 0, 800), mb_substr($r['nome'], 0, 200), $id]);
                $n += $up->rowCount();
            }
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
        return $n;
    }
}
