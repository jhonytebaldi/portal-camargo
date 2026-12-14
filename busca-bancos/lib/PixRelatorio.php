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
        return self::lerMatriz(BbConferencia::lerPlanilha($caminho, $nome), $nome);
    }

    public static function lerMatriz(array $m, string $nome): array
    {
        $topo = implode(' | ', array_map(fn($l) => implode(' | ', array_filter($l, fn($v) => $v !== '')), array_slice($m, 0, 12)));
        if (!preg_match('/EXTRATO PIX|Movimenta..o\s*-\s*(Pagamentos|Recebimentos)/iu', $topo)) throw new RuntimeException($nome . ': não reconheci esta planilha. Aceito do Sicoob o "Extrato conta corrente", o "Extrato Pix" (detalhado) e o relatório de títulos (liquidação e baixa).');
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
    public static function meio(string $t): string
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
        $up = $pdo->prepare("UPDATE bb_lanc SET pix_e2e = ?, pix_nome = ?, pix_info = ?, pix_busca = ?, contraparte = CASE WHEN contraparte = '' OR contraparte REGEXP '^[*0-9]' THEN ? ELSE contraparte END WHERE id = ? AND pix_e2e = ''");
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

/* =====================================================================
   "Extrato conta corrente" do Sicoob (.xlsx, internet banking): todos os lançamentos com as INFORMAÇÕES COMPLEMENTARES
   inteiras (o OFX corta em ~30 letras): nome completo de quem mandou Pix, mensagem, TED, favorecido… Não diz de qual
   conta é: a conta é descoberta comparando dias e valores com o que já foi importado.
   ===================================================================== */
final class BbExtratoSicoob
{
    public static function ehExtrato(array $m): bool
    {
        $topo = BbTexto::norm(implode(' ', array_map(fn($l) => implode(' ', $l), array_slice($m, 0, 4))));
        return str_contains($topo, 'extrato conta corrente') && str_contains($topo, 'historico') && str_contains($topo, 'informacoes complementares');
    }

    /** ['de', 'ate', 'linhas' => [data, doc, historico, compl, valor, ordem], 'saldo_ok' (bool), 'saldo_erros' => [dias], 'max_linhas' (bool)] */
    public static function ler(array $m, string $nome): array
    {
        $cab = null; $col = [];
        foreach ($m as $i => $l) {
            $n = array_map(fn($v) => BbTexto::norm($v), $l);
            if (in_array('data', $n, true) && in_array('historico', $n, true) && in_array('valor', $n, true)) { $cab = $i; $col = array_flip($n); break; }
        }
        if ($cab === null) throw new RuntimeException($nome . ': não achei o cabeçalho DATA · DOCUMENTO · HISTÓRICO · INFORMAÇÕES COMPLEMENTARES · VALOR.');
        $cc = $col['informacoes complementares'] ?? null; $cd = $col['documento'] ?? null;
        $linhas = []; $saldoAnt = null; $diaSoma = []; $saldoDia = []; $ordem = 0;
        foreach (array_slice($m, $cab + 1) as $l) {
            $data = BbConferencia::data((string)($l[$col['data']] ?? ''));
            $v = BbConferencia::valor((string)($l[$col['valor']] ?? ''));
            if (!$data || $v === null) continue;
            $hist = trim((string)($l[$col['historico']] ?? ''));
            $hn = BbTexto::norm($hist);
            if ($hn === 'saldo anterior') { $saldoAnt ??= $v; continue; }
            if (str_starts_with($hn, 'saldo')) { if ($hn === 'saldo do dia') $saldoDia[$data] = $v; continue; }
            $compl = trim(preg_replace("/[ \t]+/", ' ', str_replace("\r", '', (string)($cc !== null ? ($l[$cc] ?? '') : ''))) ?? '');
            $linhas[] = ['data' => $data, 'doc' => trim((string)($cd !== null ? ($l[$cd] ?? '') : '')), 'historico' => $hist, 'compl' => $compl, 'valor' => round($v, 2), 'ordem' => $ordem++];
            $diaSoma[$data] = round(($diaSoma[$data] ?? 0) + $v, 2);
        }
        // confere a corrente de saldos: saldo do dia anterior + lançamentos do dia = saldo do dia
        $erros = []; $s = $saldoAnt;
        ksort($saldoDia);
        foreach ($saldoDia as $d => $sd) { if ($s !== null && abs($s + ($diaSoma[$d] ?? 0) - $sd) > 0.005) $erros[] = $d; $s = $sd; }
        $datas = array_column($linhas, 'data');
        return ['de' => $datas ? min($datas) : null, 'ate' => $datas ? max($datas) : null, 'linhas' => $linhas, 'saldo_erros' => $erros, 'max_linhas' => count($m) >= 1000 && count($m) % 1000 === 0 ? count($m) : 0];
    }

    /** nome de quem pagou / recebeu, quando o complemento traz */
    public static function nome(string $compl): string
    {
        $ls = array_values(array_filter(array_map('trim', explode("\n", $compl)), fn($x) => $x !== ''));
        if (!$ls) return '';
        $ehDoc = fn(string $x) => (bool)preg_match('/^[\d*.\/\s-]{11,}$/', $x);
        if (preg_match('/^(FAV|REM)\.?:\s*(.+)$/iu', $ls[0], $mm)) return trim($mm[2]);
        foreach ($ls as $x) if (preg_match('/^NOME:\s*(.+)$/iu', $x, $mm)) return trim($mm[1]);
        if (preg_match('/^(recebimento pix|pix recebido|pix enviado|pagamento pix|devolu..o pix|estorno pix|transfer.ncia pix)$/iu', $ls[0])) return isset($ls[1]) && !$ehDoc($ls[1]) ? $ls[1] : '';
        if (isset($ls[1]) && $ehDoc($ls[1]) && !$ehDoc($ls[0])) return $ls[0];   // TED: nome, CNPJ, código
        return '';
    }

    /** a conta: a que tem mais lançamentos do mesmo dia e valor */
    public static function conta(PDO $pdo, array $rel): ?array
    {
        if (!$rel['linhas']) return null;
        $st = $pdo->prepare('SELECT conta_id, data, valor FROM bb_lanc WHERE data BETWEEN ? AND ?'); $st->execute([$rel['de'], $rel['ate']]);
        $tem = [];
        foreach ($st as $r) $tem[(int)$r['conta_id']][$r['data'] . '|' . number_format((float)$r['valor'], 2, '.', '')] = 1;
        $melhor = null; $mn = 0;
        foreach ($tem as $cid => $set) {
            $n = 0; foreach ($rel['linhas'] as $l) if (isset($set[$l['data'] . '|' . number_format($l['valor'], 2, '.', '')])) $n++;
            if ($n > $mn) { $mn = $n; $melhor = $cid; }
        }
        if (!$melhor || $mn < max(5, 0.3 * count($rel['linhas']))) return null;
        $st = $pdo->prepare('SELECT * FROM bb_contas WHERE id = ?'); $st->execute([$melhor]);
        return ($st->fetch() ?: null);
    }

    /** casa cada linha com o lançamento do extrato; não grava. Mesmo formato do relatório Pix. */
    public static function casar(PDO $pdo, array $rel): array
    {
        $conta = self::conta($pdo, $rel);
        if (!$conta) throw new RuntimeException('Não descobri de qual conta é este extrato (ele não traz o número da conta): importe antes o OFX dessa conta, pelo menos de alguns dias do mesmo período.');
        $res = ['conta' => $conta, 'pares' => [], 'sem_extrato' => [], 'ja' => 0, 'sem_par' => []];
        $st = $pdo->prepare('SELECT id, data, valor, memo, nome, checknum, contraparte, cc_info FROM bb_lanc WHERE conta_id = ? AND data BETWEEN ? AND ? ORDER BY data, id');
        $st->execute([(int)$conta['id'], $rel['de'], $rel['ate']]);
        $por = [];
        foreach ($st as $l) $por[$l['data'] . '|' . number_format((float)$l['valor'], 2, '.', '')][] = $l;
        $st = $pdo->prepare('SELECT periodo_de, periodo_ate FROM bb_arquivos WHERE conta_id = ?'); $st->execute([(int)$conta['id']]); $cob = $st->fetchAll();
        $coberto = function (string $d) use ($cob) { foreach ($cob as $a) if ($d >= $a['periodo_de'] && $d <= $a['periodo_ate']) return true; return false; };
        $grupos = [];
        foreach ($rel['linhas'] as $r) $grupos[$r['data'] . '|' . number_format($r['valor'], 2, '.', '')][] = $r;
        foreach ($grupos as $k => $rs) {
            $todos = $por[$k] ?? [];
            $ls = array_values(array_filter($todos, fn($l) => $l['cc_info'] === ''));
            $ja = count($todos) - count($ls);
            if ($ja) { $n = min($ja, count($rs)); $res['ja'] += $n; $rs = array_slice($rs, $n); }   // já completados antes
            if (!$rs) continue;
            if (!$ls) { foreach ($rs as $r) { if ($coberto($r['data'])) $res['sem_par'][] = $r; else $res['sem_extrato'][] = $r; } continue; }
            $nota = [];
            foreach ($rs as $i => $r) {
                $hn = BbTexto::norm($r['historico']); $cn = BbTexto::norm($r['compl']); $dd = ltrim(preg_replace('/\D+/', '', $r['doc']), '0');
                foreach ($ls as $j => $l) {
                    $s = 0;
                    $mn = BbTexto::norm($l['memo']);
                    if ($hn !== '' && $mn !== '') $s += $hn === $mn ? 5 : -2;
                    if ($dd !== '' && ltrim(preg_replace('/\D+/', '', $l['checknum']), '0') === $dd) $s += 4;
                    $nn = BbTexto::norm($l['nome']);
                    if (strlen($nn) >= 4 && str_contains($cn, $nn)) $s += 3;
                    $mr = BbPixRelatorio::meio(str_replace("\n", ' ', $r['compl'])); $ml = BbPixRelatorio::meio($l['memo'] . ' ' . $l['nome']);
                    if ($mr !== '' && $ml !== '') $s += $mr === $ml ? 6 : -20;
                    $nota[] = [$s, -abs($i / max(1, count($rs) - 1) - $j / max(1, count($ls) - 1)), $i, $j];
                }
            }
            usort($nota, fn($a, $b) => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
            $uR = []; $uL = [];
            foreach ($nota as [$s, , $i, $j]) {
                if (isset($uR[$i]) || isset($uL[$j]) || $s < 0) continue;
                $uR[$i] = $uL[$j] = 1;
                $l = $ls[$j];
                $res['pares'][] = [(int)$l['id'], $rs[$i], count($rs) === 1 && count($ls) === 1 ? 'unico' : ($s >= 5 ? 'pela_descricao' : 'pela_ordem'), trim($l['memo'] . ' ' . $l['nome']), $l['contraparte']];
            }
            foreach ($rs as $i => $r) if (!isset($uR[$i])) { if ($coberto($r['data'])) $res['sem_par'][] = $r; else $res['sem_extrato'][] = $r; }
        }
        return $res;
    }

    public static function gravar(PDO $pdo, array $pares): int
    {
        $up = $pdo->prepare("UPDATE bb_lanc SET cc_info = ?, cc_nome = ?, cc_busca = ?, contraparte = ? WHERE id = ? AND cc_info = ''");
        $n = 0;
        $pdo->beginTransaction();
        try {
            foreach ($pares as $p) {
                [$id, $r] = $p; $contra = (string)($p[4] ?? '');
                $info = implode(' · ', array_filter(array_map('trim', explode("\n", $r['compl'])), fn($x) => $x !== ''));
                if ($info === '') $info = '(sem informação complementar)';
                $nome = self::nome($r['compl']);
                // o banco cortou o nome no OFX ("KELYN KATAYZE DI"): fica o nome inteiro
                if ($nome !== '' && ($contra === '' || preg_match('/^[*0-9]/', $contra) || (str_starts_with(BbTexto::norm($nome), BbTexto::norm($contra)) && mb_strlen($nome) > mb_strlen($contra)))) $contra = $nome;
                $up->execute([mb_substr($info, 0, 600), mb_substr($nome, 0, 200), mb_substr(BbTexto::norm($r['compl'] . ' ' . $r['doc']), 0, 800), mb_substr($contra, 0, 200), $id]);
                $n += $up->rowCount();
            }
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
        return $n;
    }
}

/* =====================================================================
   "Títulos por Período — Liquidação e baixa" do Sicoob (cobrança, .xlsx): quem pagou cada boleto. No extrato o crédito é só
   "CRÉD.LIQUIDAÇÃO COBRANÇA", sem nome. Cada título liquidado é ligado ao crédito do mesmo valor no dia previsto de crédito
   (ou até 4 dias depois). Os "baixados a pedido do cedente" não geram crédito na conta: só são contados.
   ===================================================================== */
final class BbBoletosSicoob
{
    public static function eh(array $m): bool
    {
        $t = BbTexto::norm(implode(' ', array_map(fn($l) => implode(' ', $l), array_slice($m, 0, 14))));
        return str_contains($t, 'titulos por periodo') && str_contains($t, 'sacado') && str_contains($t, 'nosso numero');
    }

    public static function ler(array $m, string $nome): array
    {
        $conta = ''; $contrato = ''; $col = []; $sec = ''; $linhas = []; $baixas = []; $de = $ate = null;
        foreach ($m as $l) {
            $f = array_values(array_filter($l, fn($v) => $v !== ''));
            if (!$f) continue;
            $n0 = BbTexto::norm($f[0]);
            if ($n0 === 'conta corrente') { $conta = preg_replace('/\D+/', '', $f[1] ?? ''); $i = array_search('Cod. Contrato:', $f, true); if ($i !== false) $contrato = (string)($f[$i + 1] ?? ''); continue; }
            if ($n0 === 'tipo consulta') { foreach ($f as $k => $v) { if (str_starts_with($v, 'Data Inicial')) $de = BbConferencia::data($f[$k + 1] ?? ''); if (str_starts_with($v, 'Data Final')) $ate = BbConferencia::data($f[$k + 1] ?? ''); } continue; }
            if (preg_match('/^\d+\s*-\s*\S/u', $f[0]) && count($f) === 1) { $sec = $f[0]; continue; }
            if ($n0 === 'sacado') { foreach ($l as $k => $v) if ($v !== '') $col[BbTexto::norm($v)] = $k; continue; }
            if (!$col || !isset($col['sacado'])) continue;
            $g = fn(string $k) => trim((string)($l[$col[$k] ?? -1] ?? ''));
            $sac = $g('sacado'); $vc = BbConferencia::valor($g('vlr cobrado')) ?? BbConferencia::valor($g('valor r'));
            if ($sac === '' || $vc === null || $g('nosso numero') === '') continue;
            $r = ['sacado' => $sac, 'nosso' => $g('nosso numero'), 'seu' => $g('seu numero'), 'credito' => BbConferencia::data($g('dt previsao credito')), 'vencimento' => BbConferencia::data($g('vencimento')),
                'liquidacao' => BbConferencia::data($g('dt liquid')), 'valor_titulo' => BbConferencia::valor($g('valor r')) ?? $vc, 'mora' => BbConferencia::valor($g('vlr mora')) ?? 0.0,
                'desconto' => BbConferencia::valor($g('vlr desc')) ?? 0.0, 'valor' => round(abs($vc), 2), 'secao' => $sec];
            $r['data'] = $r['credito'] ?: $r['liquidacao'];
            if (preg_match('/baixa/i', $sec) || !$r['data']) $baixas[] = $r; else $linhas[] = $r;
        }
        if (!$conta) throw new RuntimeException($nome . ': não achei a conta corrente no cabeçalho.');
        $ds = array_column($linhas, 'data');
        return ['conta_digitos' => $conta, 'conta_txt' => $conta, 'contrato' => $contrato, 'de' => $de ?: ($ds ? min($ds) : null), 'ate' => $ate ?: ($ds ? max($ds) : null), 'linhas' => $linhas, 'baixas' => $baixas];
    }

    public static function casar(PDO $pdo, array $rel): array
    {
        $conta = BbPixRelatorio::conta($pdo, $rel['conta_digitos']);
        if (!$conta) throw new RuntimeException('A conta ' . $rel['conta_txt'] . ' do Sicoob ainda não está na Busca Bancos: importe primeiro o OFX dela.');
        $res = ['conta' => $conta, 'pares' => [], 'sem_extrato' => [], 'ja' => 0, 'sem_par' => []];
        if (!$rel['linhas']) return $res;
        $ds = array_column($rel['linhas'], 'data');
        $st = $pdo->prepare("SELECT id, data, valor, memo, nome, contraparte, pix_e2e FROM bb_lanc WHERE conta_id = ? AND valor > 0 AND data BETWEEN ? AND ? ORDER BY data, id");
        $st->execute([(int)$conta['id'], min($ds), date('Y-m-d', strtotime(max($ds) . ' +5 days'))]);
        $livres = []; $ja = [];
        foreach ($st as $l) {
            if ($l['pix_e2e'] !== '') { $ja[$l['pix_e2e']] = 1; continue; }
            if (!preg_match('/cobran|liquida/i', $l['memo'] . ' ' . $l['nome'])) continue;
            $livres[number_format((float)$l['valor'], 2, '.', '')][] = $l;
        }
        $st = $pdo->prepare('SELECT periodo_de, periodo_ate FROM bb_arquivos WHERE conta_id = ?'); $st->execute([(int)$conta['id']]); $cob = $st->fetchAll();
        $coberto = function (string $d) use ($cob) { foreach ($cob as $a) if ($d >= $a['periodo_de'] && $d <= $a['periodo_ate']) return true; return false; };
        $usado = [];
        $rs = $rel['linhas'];
        usort($rs, fn($a, $b) => strcmp($a['data'] . $a['nosso'], $b['data'] . $b['nosso']));
        // primeiro no dia previsto; o que sobrar, até 4 dias depois (fim de semana, feriado, atraso do banco)
        foreach ([[0, 0], [1, 4]] as [$d0, $d1]) {
            $sobra = [];
            foreach ($rs as $r) {
                if (isset($ja[self::id($rel, $r)])) { $res['ja']++; continue; }
                $cand = null; $nIguais = 0;
                foreach ($livres[number_format($r['valor'], 2, '.', '')] ?? [] as $l) {
                    $dd = (strtotime($l['data']) - strtotime($r['data'])) / 86400;
                    if (isset($usado[$l['id']]) || $dd < $d0 || $dd > $d1) continue;
                    if ($cand === null || $l['data'] < $cand['data']) $cand = $l;
                    $nIguais++;
                }
                if (!$cand) { $sobra[] = $r; continue; }
                $usado[$cand['id']] = 1;
                $res['pares'][] = [(int)$cand['id'], $r, $d0 ? 'dia_util' : ($nIguais > 1 ? 'pela_ordem' : 'unico'), trim($cand['memo'] . ' ' . $cand['nome']) . ($cand['data'] !== $r['data'] ? ' (no extrato em ' . BbTexto::dataBr($cand['data']) . ')' : '')];
            }
            $rs = $sobra;
        }
        foreach ($rs as $r) { if ($coberto($r['data'])) $res['sem_par'][] = $r; else $res['sem_extrato'][] = $r; }
        return $res;
    }

    private static function id(array $rel, array $r): string
    {
        return mb_substr('BOL-' . ($rel['contrato'] ?: $rel['conta_digitos']) . '-' . $r['nosso'], 0, 40);
    }

    public static function gravar(PDO $pdo, array $rel, array $pares): int
    {
        $up = $pdo->prepare("UPDATE bb_lanc SET pix_e2e = ?, pix_nome = ?, pix_info = ?, pix_busca = ?, contraparte = CASE WHEN contraparte = '' OR contraparte REGEXP '^[*0-9]' THEN ? ELSE contraparte END WHERE id = ? AND pix_e2e = ''");
        $n = 0;
        $pdo->beginTransaction();
        try {
            foreach ($pares as [$id, $r]) {
                $info = implode(' · ', array_filter(['nosso nº ' . $r['nosso'], $r['seu'] !== '' ? 'seu nº ' . $r['seu'] : null,
                    $r['vencimento'] ? 'venc. ' . BbTexto::dataBr($r['vencimento']) : null, $r['liquidacao'] ? 'pago em ' . BbTexto::dataBr($r['liquidacao']) : null,
                    'título ' . BbTexto::brl((float)$r['valor_titulo']), $r['mora'] > 0 ? 'mora ' . BbTexto::brl((float)$r['mora']) : null, $r['desconto'] > 0 ? 'desconto ' . BbTexto::brl((float)$r['desconto']) : null]));
                $up->execute([self::id($rel, $r), mb_substr($r['sacado'], 0, 200), mb_substr($info, 0, 400), mb_substr(BbTexto::norm($r['sacado'] . ' ' . $r['seu'] . ' ' . $r['nosso'] . ' boleto'), 0, 800), mb_substr($r['sacado'], 0, 200), $id]);
                $n += $up->rowCount();
            }
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
        return $n;
    }
}

/** qualquer relatório .xlsx do Sicoob: descobre o tipo, lê e casa */
final class BbRelatorioSicoob
{
    public static function ler(string $caminho, string $nome): array
    {
        $m = BbConferencia::lerPlanilha($caminho, $nome);
        if (BbExtratoSicoob::ehExtrato($m)) return ['tipo' => 'extrato', 'arquivo' => $nome] + BbExtratoSicoob::ler($m, $nome);
        if (BbBoletosSicoob::eh($m)) return ['tipo' => 'boletos', 'arquivo' => $nome] + BbBoletosSicoob::ler($m, $nome);
        return ['tipo' => 'pix', 'arquivo' => $nome] + BbPixRelatorio::lerMatriz($m, $nome);
    }
    public static function casar(PDO $pdo, array $rel): array
    {
        return match ($rel['tipo']) { 'extrato' => BbExtratoSicoob::casar($pdo, $rel), 'boletos' => BbBoletosSicoob::casar($pdo, $rel), default => BbPixRelatorio::casar($pdo, $rel) };
    }
    public static function gravar(PDO $pdo, array $rel, array $pares): int
    {
        return match ($rel['tipo']) { 'extrato' => BbExtratoSicoob::gravar($pdo, $pares), 'boletos' => BbBoletosSicoob::gravar($pdo, $rel, $pares), default => BbPixRelatorio::gravar($pdo, $pares) };
    }
}
