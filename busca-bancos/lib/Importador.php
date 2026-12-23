<?php
/* =====================================================================
   busca-bancos/lib/Importador.php — grava um extrato no banco de dados
   sem duplicar, e marca tarifas anuladas e transferências internas.

   Impressão digital de um lançamento = conta + data + valor + descrição +
   nome + "ordem entre iguais". Não usa o FITID: o do Sicoob é inventado
   (data+valor+sequência) e pode mudar a cada exportação. A "ordem entre
   iguais" deixa passar 2 Pix legítimos do mesmo valor/pessoa no mesmo dia.
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/Ofx.php';

final class BbImportador
{
    public const EMPRESAS = ['camargo' => 'Imobiliária Camargo', 'vertical' => 'Vertical', 'mz7' => 'MZ7'];
    /** trechos (normalizados) que indicam "é a própria empresa do outro lado" — editável em Contas */
    public const PROPRIOS_PADRAO = ['mesma tit', 'michael bruno da', 'imobiliaria camargo', 'camargo gestao', 'vertical gestao', 'mz7'];

    public static function config(PDO $pdo, string $chave, mixed $padrao = null): mixed
    {
        $st = $pdo->prepare('SELECT valor FROM bb_config WHERE chave = ?'); $st->execute([$chave]);
        $v = $st->fetchColumn();
        return $v === false ? $padrao : (json_decode((string)$v, true) ?? $padrao);
    }
    public static function configSet(PDO $pdo, string $chave, mixed $valor): void
    {
        $pdo->prepare('INSERT INTO bb_config (chave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)')->execute([$chave, json_encode($valor, JSON_UNESCAPED_UNICODE)]);
    }

    /** empresa sugerida pelo caminho da pasta do Drive (IMOBILIARIA/…, VERTICAL/…, MZ7/…) */
    public static function empresaDoCaminho(?string $caminho): string
    {
        $n = BbTexto::norm((string)$caminho);
        if (preg_match('/\bmz7\b/', $n)) return 'mz7';
        if (preg_match('/\bvertical\b/', $n)) return 'vertical';
        if (preg_match('/\b(imobiliaria|imobliaria|camargo)\b/', $n)) return 'camargo';
        return '';
    }

    /**
     * Importa o conteúdo de um OFX. $meta: nome, origem (upload|drive), drive_id, drive_caminho, usuario, empresa (sugestão).
     * Devolve uma lista (um item por conta dentro do arquivo):
     * ['status'=>'ok'|'repetido', 'conta'=>linha bb_contas, 'conta_nova'=>bool, 'novos','dup','total','de','ate','avisos'=>[]]
     */
    public static function importarOfx(PDO $pdo, string $bruto, array $meta = []): array
    {
        $res = []; $t0 = microtime(true); $inicio = date('Y-m-d H:i:s');
        try {
            foreach (BbOfx::ler($bruto) as $ext) $res[] = self::gravar($pdo, $ext, sha1($bruto), $meta + ['formato' => 'ofx']);
        } catch (Throwable $e) {
            self::registrarEnvio($pdo, $meta, sha1($bruto), $inicio, $t0, null, $e instanceof RuntimeException ? $e->getMessage() : 'erro interno: ' . $e->getMessage());
            throw $e;
        }
        foreach ($res as $r) {
            self::registrarEnvio($pdo, $meta, sha1($bruto), $inicio, $t0, $r, null);
            if (in_array($r['status'] ?? '', ['ok', 'repetido'], true) && !empty($r['arquivo_id'])) {   // repetido também: guarda o original de arquivo antigo
                try { $pdo->prepare('INSERT IGNORE INTO bb_arquivo_bruto (arquivo_id, conteudo) VALUES (?, ?)')->execute([(int)$r['arquivo_id'], gzencode($bruto, 6)]); }
                catch (Throwable $e) { error_log('busca-bancos bruto: ' . $e->getMessage()); }
            }
        }
        return $res;
    }

    /** registro de TODA tentativa de importação (inclusive arquivo repetido e erro), para auditoria */
    public static function registrarEnvio(PDO $pdo, array $meta, string $sha1, string $inicio, float $t0, ?array $r, ?string $erro): void
    {
        try {
            $pdo->prepare('INSERT INTO bb_envios (inicio, segundos, usuario, origem, nome, sha1, conta_id, arquivo_id, status, novos, dup, erro) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$inicio, round(microtime(true) - $t0, 2), $meta['usuario'] ?? null, (string)($meta['origem'] ?? 'upload'),
                    mb_substr((string)($meta['nome'] ?? ''), 0, 200), $sha1, $r ? (int)$r['conta']['id'] : null, $r['arquivo_id'] ?? null,
                    $r ? $r['status'] : 'erro', $r['novos'] ?? 0, $r['dup'] ?? 0, $erro !== null ? mb_substr($erro, 0, 300) : null]);
        } catch (Throwable $e) { error_log('busca-bancos envio: ' . $e->getMessage()); }
    }

    /** $ext no formato de BbOfx::ler (também usado para extratos convertidos de PDF) */
    public static function gravar(PDO $pdo, array $ext, string $sha1, array $meta): array
    {
        $avisos = [];
        $sugestao = (string)($meta['empresa'] ?? '') ?: self::empresaDoCaminho($meta['drive_caminho'] ?? null);
        $contaNum = preg_replace('/\s+/', '', $ext['conta']);
        $st = $pdo->prepare('SELECT * FROM bb_contas WHERE bank_id = ? AND conta = ?'); $st->execute([$ext['bank_id'], $contaNum]);
        $conta = $st->fetch(); $nova = false;
        if (!$conta) {
            $apelido = (BbOfx::BANCOS[$ext['banco']] ?? 'Banco') . ' · ' . ($ext['agencia'] !== '' ? $ext['agencia'] . ' / ' : '') . $contaNum;
            $pdo->prepare('INSERT INTO bb_contas (banco, bank_id, agencia, conta, empresa, apelido) VALUES (?,?,?,?,?,?)')
                ->execute([$ext['banco'], $ext['bank_id'], $ext['agencia'], $contaNum, $sugestao, mb_substr($apelido, 0, 80)]);
            $st->execute([$ext['bank_id'], $contaNum]); $conta = $st->fetch(); $nova = true;
            if ($sugestao === '') $avisos[] = 'Conta nova: informe de qual empresa ela é em "Contas".';
        } elseif ($sugestao !== '' && $conta['empresa'] !== '' && $conta['empresa'] !== $sugestao) {
            $avisos[] = 'Atenção: o arquivo está na pasta da ' . (self::EMPRESAS[$sugestao] ?? $sugestao) . ', mas esta conta está cadastrada como ' . (self::EMPRESAS[$conta['empresa']] ?? $conta['empresa']) . '.';
        } elseif ($sugestao !== '' && $conta['empresa'] === '') {
            $pdo->prepare('UPDATE bb_contas SET empresa = ? WHERE id = ?')->execute([$sugestao, $conta['id']]); $conta['empresa'] = $sugestao;
        }
        $cid = (int)$conta['id'];
        // o Inter informa o saldo do dia em que o arquivo foi baixado, não o do fim do período: esse saldo não serve para conferir
        if ($ext['saldo'] !== null && $ext['saldo_data'] !== null && $ext['saldo_data'] > date('Y-m-d', strtotime($ext['ate'] . ' +1 day'))) { $ext['saldo'] = null; $ext['saldo_data'] = null; }
        // nenhum arquivo cobre um dia que ainda não acabou quando ele chegou aqui (o banco pode ter declarado o mês inteiro)
        $ext['ate_declarado'] = $ext['ate_declarado'] ?? $ext['ate'];
        $ontem = date('Y-m-d', strtotime('-1 day'));
        if ($ext['ate'] > $ontem) $ext['ate'] = $ontem;
        $avisoCorte = null;
        if ($ext['ate'] < $ext['ate_declarado']) {
            $ini = max($ext['de'], date('Y-m-d', strtotime($ext['ate'] . ' +1 day')));
            $avisoCorte = 'O arquivo diz cobrir até ' . BbTexto::dataBr($ext['ate_declarado']) . ', mas foi gerado antes disso'
                . (!empty($ext['gerado']) ? ' (em ' . BbTexto::dataBr($ext['gerado']) . ')' : '') . ': de ' . BbTexto::dataBr($ini) . ' a '
                . BbTexto::dataBr($ext['ate_declarado']) . ' NÃO está coberto por ele. Baixe de novo o extrato desse trecho depois que ele fechar.';
        }
        $dtsL = array_column($ext['lanc'], 'data');
        $base = ['conta' => $conta, 'conta_nova' => $nova, 'de' => $ext['de'], 'ate' => $ext['ate'], 'ate_declarado' => $ext['ate_declarado'], 'ultimo' => $dtsL ? max($dtsL) : null, 'total' => count($ext['lanc'])];

        $st = $pdo->prepare('SELECT a.id, a.enviado_em, a.origem, us.nome AS por FROM bb_arquivos a LEFT JOIN users us ON us.id = a.enviado_por WHERE a.conta_id = ? AND a.sha1 = ?'); $st->execute([$cid, $sha1]);
        $ant = $st->fetch();
        if ($rid = (int)($ant['id'] ?? 0)) {
            // o mesmo arquivo de novo: aproveita para acertar a cobertura dele com a regra atual (data de geração)
            $pdo->prepare('UPDATE bb_arquivos SET periodo_ate = LEAST(?, DATE_SUB(DATE(enviado_em), INTERVAL 1 DAY)), periodo_declarado_ate = ?, gerado_em = ? WHERE id = ?')
                ->execute([$ext['ate'], $ext['ate_declarado'], $ext['gerado'] ?? null, $rid]);
            $quando = date('d/m/Y \à\s H:i', strtotime($ant['enviado_em'])) . ($ant['por'] ? ' por ' . $ant['por'] : ($ant['origem'] === 'drive' ? ' pela pasta do Drive' : ''));
            return $base + ['status' => 'repetido', 'novos' => 0, 'dup' => count($ext['lanc']), 'arquivo_id' => $rid,
                'avisos' => ['Este mesmo arquivo já tinha sido importado em ' . $quando . ' — os lançamentos dele já estão na busca; nada mudou.']];
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO bb_arquivos (conta_id, sha1, nome, origem, formato, drive_id, drive_caminho, periodo_de, periodo_ate, periodo_declarado_ate, gerado_em, saldo_final, saldo_data, n_total, enviado_por, enviado_em) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$cid, $sha1, mb_substr((string)($meta['nome'] ?? ''), 0, 200), (string)($meta['origem'] ?? 'upload'), (string)($meta['formato'] ?? 'ofx'),
                    $meta['drive_id'] ?? null, isset($meta['drive_caminho']) ? mb_substr((string)$meta['drive_caminho'], 0, 300) : null,
                    $ext['de'], $ext['ate'], $ext['ate_declarado'], $ext['gerado'] ?? null, $ext['saldo'], $ext['saldo_data'], count($ext['lanc']), $meta['usuario'] ?? null, date('Y-m-d H:i:s')]);
            $aid = (int)$pdo->lastInsertId();

            $st = $pdo->prepare('SELECT fp FROM bb_lanc WHERE conta_id = ? AND data BETWEEN ? AND ?'); $dts = array_column($ext['lanc'], 'data');   // o período coberto pode terminar antes do último lançamento (dia parcial)
            $st->execute([$cid, min([$ext['de'], ...$dts]), max([$ext['ate'], ...$dts])]);
            $existe = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
            // o mesmo lançamento vindo por outro caminho (ex.: Omie Cash pela API e o .ofx recriado dele): mesmo código da transação, dia e valor
            $st = $pdo->prepare("SELECT CONCAT(fitid, '|', data, '|', valor) FROM bb_lanc WHERE conta_id = ? AND data BETWEEN ? AND ? AND fitid <> ''");
            $st->execute([$cid, min([$ext['de'], ...$dts]), max([$ext['ate'], ...$dts])]);
            $existeFit = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
            $fitForte = fn(string $f) => strlen($f) >= 6 && ltrim($f, '0') !== '';
            $ins = $pdo->prepare('INSERT INTO bb_lanc (conta_id, arquivo_id, data, valor, tipo_ofx, categoria, fitid, checknum, refnum, memo, nome, doc, contraparte, busca, fp) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $ordem = []; $novos = 0; $dup = 0;
            foreach ($ext['lanc'] as $l) {
                $memoN = BbTexto::norm($l['memo']); $nomeN = BbTexto::norm($l['nome']);
                $chave = $cid . '|' . $l['data'] . '|' . number_format($l['valor'], 2, '.', '') . '|' . $memoN . '|' . $nomeN;
                $k = $ordem[$chave] = ($ordem[$chave] ?? 0) + 1;
                // quando a origem tem um identificador estável de verdade (ex.: código do lançamento no Omie), ele manda
                $fp = !empty($l['fp_chave']) ? sha1($cid . '|' . $l['fp_chave']) : sha1($chave . '|' . $k);
                if (isset($existe[$fp])) { $dup++; continue; }
                if ($fitForte((string)$l['fitid']) && isset($existeFit[$l['fitid'] . '|' . $l['data'] . '|' . number_format($l['valor'], 2, '.', '')])) { $dup++; continue; }
                $dd = preg_replace('/\D+/', '', (string)($l['doc'] ?? ''));
                $doc = BbTexto::docValido($dd) ? [$dd, (string)$l['doc']] : BbTexto::acharDoc($l['memo'] . ' ' . $l['nome']);
                $contra = BbTexto::contraparte($l['memo'], $l['nome'], $doc);
                // nº de documento/referência que é só ruído: "0", "Pix" (Sicoob), o próprio FITID (Sicredi) ou o código do banco (Inter manda 077 em tudo)
                $ruido = fn(string $v) => $v === '' || ltrim($v, '0') === '' || BbTexto::norm($v) === 'pix' || $v === $l['fitid'] || ltrim($v, '0') === ltrim((string)$ext['bank_id'], '0');
                $check = $ruido($l['checknum']) ? '' : $l['checknum'];
                $ref = $ruido($l['refnum']) ? '' : $l['refnum'];
                $busca = trim($memoN . ' ' . $nomeN . ' ' . ($doc[0] ?? '') . ' ' . $check . ' ' . ($ref !== $check ? $ref : ''));
                $ins->execute([$cid, $aid, $l['data'], $l['valor'], mb_substr($l['tipo'], 0, 20), BbTexto::categoria($l['tipo'], $memoN . ' ' . $nomeN),
                    mb_substr($l['fitid'], 0, 80), mb_substr($check, 0, 40), mb_substr($ref, 0, 40), mb_substr($l['memo'], 0, 400), mb_substr($l['nome'], 0, 200),
                    $doc[0] ?? '', mb_substr($contra, 0, 200), mb_substr($busca, 0, 800), $fp]);
                $existe[$fp] = 1; $novos++;
            }
            $pdo->prepare('UPDATE bb_arquivos SET n_novos = ?, n_dup = ? WHERE id = ?')->execute([$novos, $dup, $aid]);
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }

        $fimL = max([$ext['ate'], ...array_column($ext['lanc'], 'data')]);
        if ($novos) { self::marcarAnuladas($pdo, $cid, $ext['de'], $fimL); self::marcarInternas($pdo, $ext['de'], $fimL); }
        if ($avisoCorte) $avisos[] = $avisoCorte;
        if (!$ext['lanc']) $avisos[] = 'O extrato veio sem nenhum lançamento no período (o período conta como coberto).';
        return $base + ['status' => 'ok', 'novos' => $novos, 'dup' => $dup, 'avisos' => $avisos, 'arquivo_id' => $aid];
    }

    /**
     * Extrato da Caixa lido do PDF pelo navegador (assets/pdf-caixa.js). Confere tudo de novo aqui: datas, valores e,
     * principalmente, se saldo anterior ± cada lançamento = saldo impresso em cada linha. Só grava se fechar.
     */
    public static function importarCaixaPdf(PDO $pdo, array $e, array $meta = []): array
    {
        $dt = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : null;
        $de = $dt($e['de'] ?? null); $ate = $dt($e['ate'] ?? null);
        $conta = preg_replace('/[^\d.\-]/', '', (string)($e['conta'] ?? '')); $ag = preg_replace('/\D+/', '', (string)($e['agencia'] ?? ''));
        if (!$de || !$ate || $de > $ate || strlen(preg_replace('/\D+/', '', $conta)) < 6 || !is_numeric($e['saldo_anterior'] ?? null) || !is_array($e['lanc'] ?? null)) throw new RuntimeException('dados do extrato incompletos (conta, período ou saldo anterior)');
        // leitura de imagem pode trocar um dígito da conta: se já existe uma conta da Caixa quase igual, é quase certo que é ela
        $dig = preg_replace('/\D+/', '', $conta);
        foreach ($pdo->query("SELECT conta, apelido FROM bb_contas WHERE banco = 'caixa'") as $c) {
            $d2 = preg_replace('/\D+/', '', $c['conta']);
            if ($c['conta'] !== $conta && ($d2 === $dig || levenshtein($d2, $dig) <= 2)) throw new RuntimeException('a conta lida no PDF (' . $conta . ') é quase igual à conta já cadastrada "' . $c['apelido'] . '" (' . $c['conta'] . '): a leitura deve ter trocado um dígito. Não importei');
        }
        $s = round((float)$e['saldo_anterior'], 2); $lanc = []; $min = date('Y-m-d', strtotime("$de -2 days")); $max = date('Y-m-d', strtotime("$ate +2 days"));
        foreach ($e['lanc'] as $l) {
            $d = $dt($l['data'] ?? null); $v = round((float)($l['valor'] ?? 0), 2); $sl = round((float)($l['saldo'] ?? 0), 2);
            if (!$d || $d < $min || $d > $max || abs($v) < 0.005) throw new RuntimeException('lançamento com data ou valor inválido');
            if (abs($s + $v - $sl) > 0.005) throw new RuntimeException('a conta não fecha em ' . BbTexto::dataBr($d) . ' (' . mb_substr((string)($l['memo'] ?? ''), 0, 40) . '): algum valor foi lido errado. Não importei');
            $s = $sl;
            $lanc[] = ['data' => max($de, min($ate, $d)), 'valor' => $v, 'tipo' => $v > 0 ? 'CREDIT' : 'DEBIT', 'fitid' => mb_substr((string)($l['quando'] ?? ''), 0, 40), 'checknum' => preg_replace('/\D+/', '', (string)($l['checknum'] ?? '')),
                'refnum' => '', 'memo' => trim((string)($l['memo'] ?? '')), 'nome' => trim((string)($l['nome'] ?? '')), 'doc' => (string)($l['doc'] ?? '')];
        }
        $ext = ['bank_id' => '104', 'org' => 'CAIXA ECONOMICA FEDERAL', 'agencia' => $ag, 'conta' => $conta, 'banco' => 'caixa', 'de' => $de, 'ate' => $ate, 'saldo' => $s, 'saldo_data' => $ate, 'lanc' => $lanc];
        return self::gravar($pdo, $ext, sha1(json_encode($ext)), $meta + ['formato' => 'pdf', 'origem' => 'pdf', 'empresa' => self::empresaDoCaminho((string)($e['cliente'] ?? ''))]);
    }

    /** tarifa + "desconto na taxa", pix + "estorno": mesmo dia, mesma conta, mesmo valor com sinal trocado */
    public static function marcarAnuladas(PDO $pdo, int $contaId, string $de, string $ate): int
    {
        $st = $pdo->prepare("SELECT id, data, valor, busca FROM bb_lanc WHERE conta_id = ? AND data BETWEEN ? AND ? AND par_id IS NULL AND sem_par = 0 ORDER BY data, id");
        $st->execute([$contaId, $de, $ate]);
        $rows = $st->fetchAll(); $usado = []; $n = 0;
        $upd = $pdo->prepare('UPDATE bb_lanc SET anulada = 1, par_id = ? WHERE id = ?');
        foreach ($rows as $c) {
            if ((float)$c['valor'] <= 0 || !preg_match('/^(desconto n[ao] (taxa|tarifa)|estorno)/', $c['busca'])) continue;
            $melhor = null;
            foreach ($rows as $d) {
                if (isset($usado[$d['id']]) || $d['data'] !== $c['data'] || abs((float)$d['valor'] + (float)$c['valor']) > 0.004) continue;
                if ($melhor === null || abs($d['id'] - $c['id']) < abs($melhor['id'] - $c['id'])) $melhor = $d;
            }
            if (!$melhor) continue;
            $usado[$melhor['id']] = $usado[$c['id']] = 1;
            $upd->execute([$melhor['id'], $c['id']]); $upd->execute([$c['id'], $melhor['id']]); $n++;
        }
        return $n;
    }

    /** CNPJs das três empresas: CPF/CNPJ diferente destes no lançamento = é de terceiro, nunca transferência interna */
    public const DOCS_PROPRIOS = ['28987418000153', '41679475000133', '60575171000170'];
    /** razões sociais completas: o Sicoob corta o nome ("IMOBILIARIA CAMA"), então um nome cortado que é começo de uma delas também vale */
    public const NOMES_PROPRIOS = ['imobiliaria camargo', 'michael bruno da cruz camargo gestao administrativa', 'mz7 empreendimentos imobiliarios'];

    /** 'proprio' (o lançamento mostra que o outro lado é uma conta das empresas), 'terceiro' (mostra que é outra pessoa/empresa) ou '' (não diz) */
    public static function indicioProprio(array $r, array $proprios): string
    {
        $doc = (string)($r['doc'] ?? '');
        if ($doc !== '') return in_array($doc, self::DOCS_PROPRIOS, true) ? 'proprio' : 'terceiro';
        $b = ' ' . (string)$r['busca'] . ' ';
        foreach ($proprios as $p) if ($p !== '' && str_contains($b, ' ' . $p)) return 'proprio';
        $cp = BbTexto::norm((string)($r['contraparte'] ?? ''));
        if (strlen($cp) >= 10) foreach (self::NOMES_PROPRIOS as $n) if (str_starts_with($n, $cp)) return 'proprio';
        return $cp !== '' ? 'terceiro' : '';
    }

    /**
     * Transferência entre contas próprias. Só marca quando é inequívoco:
     *  - mesmo valor exato, saída numa conta e entrada em OUTRA conta, entrada de 1 dia antes até 3 dias depois;
     *  - OS DOIS LADOS mostram que a outra ponta é uma das empresas (nome, CNPJ próprio ou "mesma titularidade");
     *    lado com CPF/CNPJ ou nome de terceiro nunca entra;
     *  - um único par possível na menor distância de dias (empate = não marca);
     *  - lançamentos que alguém já marcou como "não é transferência interna" (sem_par = 1) ficam de fora.
     * (Até 11/11/2026 bastava um dos lados ter o nome próprio: uma saída para a Vertical casava com a entrada de um
     *  cliente do mesmo valor no mesmo dia — caso Olavo Beck Duart, Sicoob 07/07/2026.)
     */
    public static function marcarInternas(PDO $pdo, string $de, string $ate): int
    {
        $proprios = array_values(array_filter(array_map([BbTexto::class, 'norm'], (array)self::config($pdo, 'proprios', self::PROPRIOS_PADRAO))));
        $ini = date('Y-m-d', strtotime($de . ' -4 days')); $fim = date('Y-m-d', strtotime($ate . ' +4 days'));
        $st = $pdo->prepare("SELECT id, conta_id, data, valor, busca, doc, contraparte FROM bb_lanc WHERE data BETWEEN ? AND ? AND par_id IS NULL AND sem_par = 0 AND categoria <> 'tarifa' ORDER BY data, id");
        $st->execute([$ini, $fim]);
        $porValor = [];
        foreach ($st->fetchAll() as $r) { $r['ind'] = self::indicioProprio($r, $proprios); if ($r['ind'] === 'proprio') $porValor[number_format(abs((float)$r['valor']), 2, '.', '')][] = $r; }
        $upd = $pdo->prepare('UPDATE bb_lanc SET interna = 1, par_id = ? WHERE id = ?'); $n = 0;
        foreach ($porValor as $grupo) {
            if (count($grupo) < 2) continue;
            // todos os pares possíveis, do mais próximo ao mais distante
            $pares = [];
            foreach ($grupo as $d) {
                if ((float)$d['valor'] >= 0) continue;
                foreach ($grupo as $c) {
                    if ((float)$c['valor'] <= 0 || $c['conta_id'] === $d['conta_id']) continue;
                    $dist = (int)round((strtotime($c['data']) - strtotime($d['data'])) / 86400);
                    if ($dist < -1 || $dist > 3) continue;
                    $pares[] = [abs($dist), $d['id'], $c['id']];
                }
            }
            usort($pares, fn($x, $y) => $x[0] <=> $y[0] ?: $x[1] <=> $y[1]);
            $usado = [];
            foreach ($pares as [$dist, $di, $ci]) {
                if (isset($usado[$di]) || isset($usado[$ci])) continue;
                // ambiguidade: outro par livre, com a mesma distância, disputando a saída ou a entrada → não marca nenhum dos dois
                $rivais = array_filter($pares, fn($p) => $p[0] === $dist && ($p[1] === $di) !== ($p[2] === $ci) && ($p[1] === $di || $p[2] === $ci) && !isset($usado[$p[1]]) && !isset($usado[$p[2]]));
                if ($rivais) { $usado[$di] = $usado[$ci] = 1; foreach ($rivais as $p) $usado[$p[1]] = $usado[$p[2]] = 1; continue; }
                $usado[$di] = $usado[$ci] = 1;
                $upd->execute([$ci, $di]); $upd->execute([$di, $ci]); $n++;
            }
        }
        return $n;
    }

    /** refaz as marcações de transferência interna (depois de mudar a lista de nomes próprios) */
    public static function refazerInternas(PDO $pdo): int
    {
        $pdo->exec('UPDATE bb_lanc SET interna = 0, par_id = NULL WHERE interna = 1');   // as anuladas (tarifa/estorno) não mudam
        $r = $pdo->query('SELECT MIN(data) a, MAX(data) b FROM bb_lanc')->fetch();
        return $r && $r['a'] ? self::marcarInternas($pdo, $r['a'], $r['b']) : 0;
    }
}
