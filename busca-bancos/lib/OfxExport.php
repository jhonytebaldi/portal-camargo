<?php
/* =====================================================================
   busca-bancos/lib/OfxExport.php — recria extratos .ofx (um por conta e por mês) a partir dos lançamentos
   já importados, e monta um .zip organizado em ANO / MÊS, com o nome da empresa no arquivo.
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/Busca.php';

final class BbOfxExport
{
    public const MESES = ['01' => 'JANEIRO', '02' => 'FEVEREIRO', '03' => 'MARÇO', '04' => 'ABRIL', '05' => 'MAIO', '06' => 'JUNHO',
        '07' => 'JULHO', '08' => 'AGOSTO', '09' => 'SETEMBRO', '10' => 'OUTUBRO', '11' => 'NOVEMBRO', '12' => 'DEZEMBRO'];
    private const EMP = ['camargo' => 'IMOBILIARIA CAMARGO', 'vertical' => 'VERTICAL', 'mz7' => 'MZ7'];

    /** texto sem acento, só caracteres seguros para nome de arquivo/pasta */
    public static function seguro(string $s): string
    {
        $s = strtr($s, ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','é'=>'e','ê'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ç'=>'c',
            'Á'=>'A','À'=>'A','Â'=>'A','Ã'=>'A','É'=>'E','Ê'=>'E','Í'=>'I','Ó'=>'O','Ô'=>'O','Õ'=>'O','Ú'=>'U','Ç'=>'C','·'=>'-']);
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Za-z0-9 ._()-]+/', ' ', $s) ?? '') ?? '');
    }

    /** escapa texto para dentro de uma tag OFX (SGML) em Windows-1252 */
    private static function txt(string $s, int $max = 255): string
    {
        $s = trim(preg_replace('/\s+/', ' ', $s) ?? '');
        $s = mb_substr($s, 0, $max);
        $s = str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $s);
        $c = @mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
        return $c === false ? $s : $c;
    }

    /** saldo no fim do dia $d, se dá para calcular com certeza a partir de um saldo informado num extrato (sem buraco no meio) */
    private static function saldoEm(PDO $pdo, int $cid, string $d, array $int, array $refs): ?float
    {
        $melhor = null;
        foreach ($refs as $r) {
            [$a, $b] = $r['data'] <= $d ? [$r['data'], $d] : [$d, $r['data']];
            if ($a !== $b && BbCobertura::buracos($int, date('Y-m-d', strtotime($a . ' +1 day')), $b)) continue;
            $dist = abs(strtotime($r['data']) - strtotime($d));
            if ($melhor === null || $dist < $melhor[0]) $melhor = [$dist, $r];
        }
        if ($melhor === null) return null;
        $r = $melhor[1];
        $st = $pdo->prepare('SELECT COALESCE(SUM(valor), 0) FROM bb_lanc WHERE conta_id = ? AND data > ? AND data <= ?');
        if ($r['data'] <= $d) { $st->execute([$cid, $r['data'], $d]); return round($r['saldo'] + (float)$st->fetchColumn(), 2); }
        $st->execute([$cid, $d, $r['data']]); return round($r['saldo'] - (float)$st->fetchColumn(), 2);
    }

    /**
     * Recorte de um OFX ORIGINAL: só o extrato da conta $acct e só os lançamentos entre $de e $ate, com DTSTART/DTEND
     * ajustados. Todo o resto (cabeçalho, textos, FITID…) fica como o banco mandou. O saldo só fica se for desse intervalo.
     */
    public static function recorte(string $bruto, string $acct, string $de, string $ate): ?string
    {
        if (!preg_match_all('/<(CC)?STMTRS>.*?(<\/(CC)?STMTRS>|(?=<\/STMTTRNRS>)|\z)/is', $bruto, $bl, PREG_OFFSET_CAPTURE)) return null;
        $alvo = null;
        foreach ($bl[0] as [$txt, $pos]) if (preg_match('/<ACCTID>\s*([^<\r\n]*)/i', $txt, $m) && preg_replace('/\s+/', '', $m[1]) === preg_replace('/\s+/', '', $acct)) { $alvo = [$txt, $pos]; break; }
        if (!$alvo) return null;
        [$txt, $pos] = $alvo;
        $d = fn(string $x) => preg_match('/(\d{8})/', $x, $m) ? substr($m[1], 0, 4) . '-' . substr($m[1], 4, 2) . '-' . substr($m[1], 6, 2) : '';
        $novo = preg_replace_callback('/<STMTTRN>.*?(?=<STMTTRN>|<\/BANKTRANLIST>)/is', function ($m) use ($d, $de, $ate) {
            $dt = preg_match('/<DTPOSTED>\s*([^<\r\n]*)/i', $m[0], $x) ? $d($x[1]) : '';
            return ($dt >= $de && $dt <= $ate) ? $m[0] : '';
        }, $txt) ?? $txt;
        $novo = preg_replace_callback('/(<DTSTART>\s*)(\d{8})/i', fn($m) => $m[1] . str_replace('-', '', max($de, $d($m[2]))), $novo, 1) ?? $novo;
        $novo = preg_replace_callback('/(<DTEND>\s*)(\d{8})/i', fn($m) => $m[1] . str_replace('-', '', min($ate, $d($m[2]))), $novo, 1) ?? $novo;
        if (preg_match('/<LEDGERBAL>.*?<DTASOF>\s*([^<\r\n]*)/is', $novo, $lb) && ($d($lb[1]) < $de || $d($lb[1]) > $ate))
            $novo = preg_replace('/<LEDGERBAL>.*?(<\/LEDGERBAL>|(?=<\/STMTRS>)|(?=<AVAILBAL>))/is', '', $novo) ?? $novo;
        // tira os outros extratos (outras contas) do mesmo arquivo
        $ini = substr($bruto, 0, $pos); $fim = substr($bruto, $pos + strlen($txt));
        $ini = preg_replace('/<(CC)?STMTRS>.*?<\/(CC)?STMTRS>/is', '', $ini) ?? $ini; $fim = preg_replace('/<(CC)?STMTRS>.*?<\/(CC)?STMTRS>/is', '', $fim) ?? $fim;
        return $ini . $novo . $fim;
    }

    /** um OFX de uma conta num intervalo */
    public static function ofx(array $conta, string $de, string $ate, array $lanc, ?float $saldo, string $saldoData): string
    {
        $dt = fn(string $d) => str_replace('-', '', $d) . '120000[-3:BRT]';
        $bankId = $conta['bank_id'] !== '' ? $conta['bank_id'] : '000';
        $o = "OFXHEADER:100\r\nDATA:OFXSGML\r\nVERSION:102\r\nSECURITY:NONE\r\nENCODING:USASCII\r\nCHARSET:1252\r\nCOMPRESSION:NONE\r\nOLDFILEUID:NONE\r\nNEWFILEUID:NONE\r\n\r\n";
        $o .= "<OFX>\n<SIGNONMSGSRSV1>\n<SONRS>\n<STATUS>\n<CODE>0\n<SEVERITY>INFO\n</STATUS>\n<DTSERVER>" . date('YmdHis') . "[-3:BRT]\n<LANGUAGE>POR\n<FI>\n<ORG>"
            . self::txt(BbOfx::BANCOS[$conta['banco']] ?? 'Banco') . "\n<FID>" . self::txt($bankId) . "\n</FI>\n</SONRS>\n</SIGNONMSGSRSV1>\n";
        $o .= "<BANKMSGSRSV1>\n<STMTTRNRS>\n<TRNUID>1\n<STATUS>\n<CODE>0\n<SEVERITY>INFO\n</STATUS>\n<STMTRS>\n<CURDEF>BRL\n<BANKACCTFROM>\n<BANKID>" . self::txt($bankId)
            . "\n" . ($conta['agencia'] !== '' ? '<BRANCHID>' . self::txt($conta['agencia']) . "\n" : '') . '<ACCTID>' . self::txt($conta['conta']) . "\n<ACCTTYPE>CHECKING\n</BANKACCTFROM>\n";
        $o .= "<BANKTRANLIST>\n<DTSTART>" . $dt($de) . "\n<DTEND>" . $dt($ate) . "\n";
        $usados = [];
        foreach ($lanc as $l) {
            $v = (float)$l['valor'];
            $tipo = strtoupper((string)$l['tipo_ofx']);
            if ($tipo === '' || ($v < 0 && $tipo === 'CREDIT') || ($v > 0 && in_array($tipo, ['DEBIT', 'PAYMENT', 'FEE'], true))) $tipo = $v < 0 ? 'DEBIT' : 'CREDIT';
            $fit = (string)$l['fitid'];
            if ($fit === '' || isset($usados[$fit])) $fit = 'BB' . $l['id'];
            $usados[$fit] = 1;
            $o .= "<STMTTRN>\n<TRNTYPE>" . self::txt($tipo, 20) . "\n<DTPOSTED>" . $dt($l['data']) . "\n<TRNAMT>" . number_format($v, 2, '.', '') . "\n<FITID>" . self::txt($fit, 80) . "\n";
            if ($l['checknum'] !== '') $o .= '<CHECKNUM>' . self::txt($l['checknum'], 40) . "\n";
            if ($l['refnum'] !== '') $o .= '<REFNUM>' . self::txt($l['refnum'], 40) . "\n";
            $o .= '<MEMO>' . self::txt($l['memo'] !== '' ? $l['memo'] : ($l['contraparte'] ?: '-')) . "\n";
            if ($l['nome'] !== '') $o .= '<NAME>' . self::txt($l['nome'], 120) . "\n";
            $o .= "</STMTTRN>\n";
        }
        $o .= "</BANKTRANLIST>\n";
        if ($saldo !== null) $o .= "<LEDGERBAL>\n<BALAMT>" . number_format($saldo, 2, '.', '') . "\n<DTASOF>" . $dt($saldoData) . "\n</LEDGERBAL>\n";
        return $o . "</STMTRS>\n</STMTTRNRS>\n</BANKMSGSRSV1>\n</OFX>\n";
    }

    /** nome do arquivo de uma conta: "VERTICAL - SICOOB 266692-8" */
    public static function nomeConta(array $c): string
    {
        return self::seguro((self::EMP[$c['empresa']] ?? 'EMPRESA NAO INFORMADA') . ' - ' . strtoupper(self::seguro(BbOfx::BANCOS[$c['banco']] ?? 'Banco')) . ' ' . $c['conta']);
    }

    /**
     * O que dá para baixar de uma conta num mês (YYYY-MM), a melhor opção primeiro:
     *  original que cobre tudo o que temos do mês (o mais recente) → originais parciais → original de vários meses (inteiro ou só
     *  as linhas do mês) → recriado pela ferramenta (sempre). Inclui os dias do mês sem extrato.
     */
    public static function opcoesMes(PDO $pdo, int $cid, string $mes): array
    {
        $contas = BbCobertura::contas($pdo); $c = $contas[$cid] ?? null;
        if (!$c || !preg_match('/^\d{4}-\d{2}$/', $mes)) throw new RuntimeException('conta ou mês inválido');
        $a = $mes . '-01'; $b = date('Y-m-t', strtotime($a)); $ontem = date('Y-m-d', strtotime('-1 day'));
        $int = BbCobertura::intervalos($pdo)[$cid] ?? [];
        $cob = []; foreach ($int as [$x, $y]) if ($y >= $a && $x <= $b) $cob[] = [max($x, $a), min($y, $b)];
        $st = $pdo->prepare('SELECT COUNT(*) FROM bb_lanc WHERE conta_id = ? AND data BETWEEN ? AND ?'); $st->execute([$cid, $a, $b]); $nMes = (int)$st->fetchColumn();
        $faltas = $a <= $ontem ? BbCobertura::buracos($int, $a, min($b, $ontem)) : [];
        $st = $pdo->prepare("SELECT a.id, a.nome, a.periodo_de, a.periodo_ate, COALESCE(a.periodo_declarado_ate, a.periodo_ate) decl, a.gerado_em, a.enviado_em, a.origem, b.conteudo
            FROM bb_arquivo_bruto b JOIN bb_arquivos a ON a.id = b.arquivo_id WHERE a.conta_id = ? AND a.formato = 'ofx' AND a.periodo_de <= ? AND GREATEST(a.periodo_ate, COALESCE(a.periodo_declarado_ate, a.periodo_ate)) >= ? ORDER BY COALESCE(a.gerado_em, DATE(a.enviado_em)) DESC, a.id DESC");
        $st->execute([$cid, $b, $a]);
        $base = '/busca-bancos/ofx-mes.php?conta=' . $cid . '&mes=' . $mes;
        $completos = []; $parciais = []; $varios = [];
        foreach ($st as $o) {
            $raw = (string)gzdecode((string)$o['conteudo']); $n = 0;
            try { foreach (BbOfx::ler($raw) as $e) if (preg_replace('/\s+/', '', $e['conta']) === preg_replace('/\s+/', '', $c['conta'])) $n = count(array_filter(array_column($e['lanc'], 'data'), fn($d) => $d >= $a && $d <= $b)); } catch (Throwable $e) {}
            $real = $o['periodo_ate'] < $o['periodo_de'] ? 'nada fechado' : BbTexto::dataBr(max($o['periodo_de'], $a)) . ' a ' . BbTexto::dataBr(min($o['periodo_ate'], $b));
            $quando = $o['gerado_em'] ? 'gerado em ' . BbTexto::dataBr($o['gerado_em']) : 'enviado em ' . date('d/m/Y', strtotime($o['enviado_em']));
            $info = ['arquivo' => (int)$o['id'], 'nome' => $o['nome'], 'n' => $n, 'quando' => $quando];
            $soEste = $o['periodo_de'] >= $a && $o['decl'] <= $b;
            $cobreTudo = $o['periodo_ate'] >= $o['periodo_de'] && $o['periodo_de'] <= ($cob ? $cob[0][0] : $a) && (!$cob || $o['periodo_ate'] >= end($cob)[1]) && $n >= $nMes;
            if (!$soEste) { $varios[] = $info + ['cobre' => $cobreTudo, 'periodo' => BbTexto::dataBr($o['periodo_de']) . ' a ' . BbTexto::dataBr($o['decl'])]; continue; }
            if ($cobreTudo) $completos[] = $info + ['periodo' => $real];
            else $parciais[] = $info + ['periodo' => $real];
        }
        $ops = [];
        foreach ($completos as $i => $o) $ops[] = ['tipo' => 'original', 'rotulo' => 'Original do banco — mês completo' . ($i ? ' (outra versão)' : ''), 'detalhe' => $o['periodo'] . ' · ' . $o['n'] . ' lançamento(s) · ' . $o['quando'] . ' · ' . $o['nome'], 'url' => '/busca-bancos/exportar-ofx.php?original=' . $o['arquivo'], 'arquivo' => $o['arquivo']];
        foreach ($varios as $o) if ($o['cobre']) $ops[] = ['tipo' => 'recorte', 'rotulo' => 'Original do banco, só as linhas deste mês', 'detalhe' => 'tirado de um arquivo de ' . $o['periodo'] . ' · ' . $o['n'] . ' lançamento(s) neste mês · ' . $o['nome'], 'url' => $base . '&tipo=recorte&arquivo=' . $o['arquivo'], 'arquivo' => $o['arquivo']];
        foreach ($parciais as $o) $ops[] = ['tipo' => 'parcial', 'rotulo' => 'Original do banco — só parte do mês', 'detalhe' => $o['periodo'] . ' · ' . $o['n'] . ' lançamento(s) · ' . $o['quando'] . ' · ' . $o['nome'], 'url' => '/busca-bancos/exportar-ofx.php?original=' . $o['arquivo']];
        foreach ($varios as $o) {
            if (!$o['cobre']) $ops[] = ['tipo' => 'recorte', 'rotulo' => 'Original do banco, só as linhas deste mês (parte do mês)', 'detalhe' => 'tirado de um arquivo de ' . $o['periodo'] . ' · ' . $o['n'] . ' lançamento(s) neste mês · ' . $o['nome'], 'url' => $base . '&tipo=recorte&arquivo=' . $o['arquivo']];
            $ops[] = ['tipo' => 'varios', 'rotulo' => 'Original do banco inteiro (vários meses)', 'detalhe' => $o['periodo'] . ' · ' . $o['nome'], 'url' => '/busca-bancos/exportar-ofx.php?original=' . $o['arquivo']];
        }
        if ($nMes || $cob) $ops[] = ['tipo' => 'recriado', 'rotulo' => 'Recriado pela ferramenta', 'detalhe' => 'tudo o que foi importado deste mês (OFX, PDF da Caixa, Omie Cash), sem repetidos · ' . $nMes . ' lançamento(s)', 'url' => $base . '&tipo=recriado'];
        foreach ($ops as $i => &$op) $op['melhor'] = $i === 0; unset($op);
        return ['conta' => $c['apelido'], 'banco' => $c['banco'], 'mes' => $mes, 'n' => $nMes, 'faltas' => array_map(fn($f) => BbTexto::dataBr($f[0]) . ($f[1] !== $f[0] ? ' a ' . BbTexto::dataBr($f[1]) : ''), $faltas), 'opcoes' => $ops];
    }

    /** OFX de uma conta num mês: recriado ($arquivo = null) ou recorte de um original guardado. ['nome', 'conteudo'] */
    public static function arquivoMes(PDO $pdo, int $cid, string $mes, ?int $arquivo = null): array
    {
        $c = BbCobertura::contas($pdo)[$cid] ?? null;
        if (!$c || !preg_match('/^\d{4}-\d{2}$/', $mes)) throw new RuntimeException('conta ou mês inválido');
        $a = $mes . '-01'; $b = date('Y-m-t', strtotime($a)); $nome = self::nomeConta($c) . ' - ' . $mes;
        if ($arquivo) {
            $st = $pdo->prepare('SELECT b.conteudo FROM bb_arquivo_bruto b JOIN bb_arquivos a ON a.id = b.arquivo_id WHERE a.id = ? AND a.conta_id = ?'); $st->execute([$arquivo, $cid]);
            $raw = $st->fetchColumn(); if ($raw === false) throw new RuntimeException('arquivo original não encontrado');
            $r = self::recorte((string)gzdecode((string)$raw), $c['conta'], $a, $b); if ($r === null) throw new RuntimeException('não achei esta conta dentro do arquivo');
            return ['nome' => $nome . ' (original recortado).ofx', 'conteudo' => $r];
        }
        $int = BbCobertura::intervalos($pdo)[$cid] ?? [];
        $cob = []; foreach ($int as [$x, $y]) if ($y >= $a && $x <= $b) $cob[] = [max($x, $a), min($y, $b)];
        $st = $pdo->prepare('SELECT id, data, valor, tipo_ofx, fitid, checknum, refnum, memo, nome, contraparte FROM bb_lanc WHERE conta_id = ? AND data BETWEEN ? AND ? ORDER BY data, id');
        $st->execute([$cid, $a, $b]); $lanc = $st->fetchAll();
        $de = $cob ? $cob[0][0] : ($lanc ? $lanc[0]['data'] : $a); $ate = $cob ? end($cob)[1] : ($lanc ? end($lanc)['data'] : $b);
        if ($lanc) { $de = min($de, $lanc[0]['data']); $ate = max($ate, end($lanc)['data']); }
        $refs = []; $q = $pdo->prepare('SELECT saldo_final, COALESCE(saldo_data, periodo_ate) d FROM bb_arquivos WHERE conta_id = ? AND saldo_final IS NOT NULL'); $q->execute([$cid]);
        foreach ($q as $r) $refs[] = ['saldo' => (float)$r['saldo_final'], 'data' => $r['d']];
        $saldo = $refs ? self::saldoEm($pdo, $cid, $ate, $int, $refs) : null;
        return ['nome' => $nome . ' (recriado).ofx', 'conteudo' => self::ofx($c, $de, $ate, $lanc, $saldo, $ate)];
    }

    /**
     * Só os arquivos ORIGINAIS guardados, sem nenhuma mudança: ANO/MM - MÊS/EMPRESA - BANCO CONTA.ofx pelo período que o
     * próprio arquivo declara. Arquivo que cobre mais de um mês vai para ANO/VARIOS MESES com o período no nome.
     * Arquivos idênticos entram uma vez só; dois diferentes da mesma conta e mês ganham (2), (3)…
     */
    public static function zipOriginais(PDO $pdo, string $destino, ?array $soEmpresas = null): array
    {
        $z = new ZipArchive();
        if ($z->open($destino, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('não foi possível criar o .zip');
        $raiz = 'EXTRATOS OFX ORIGINAIS - BUSCA BANCOS';
        $contas = BbCobertura::contas($pdo);
        $q = $pdo->query("SELECT a.id, a.conta_id, a.nome, a.periodo_de, COALESCE(a.periodo_declarado_ate, a.periodo_ate) AS ate, a.enviado_em, b.conteudo
            FROM bb_arquivo_bruto b JOIN bb_arquivos a ON a.id = b.arquivo_id WHERE a.formato = 'ofx' ORDER BY a.periodo_de, a.id");
        $vistos = []; $usados = []; $lista = []; $n = 0;
        foreach ($q as $r) {
            $c = $contas[(int)$r['conta_id']] ?? null; if (!$c) continue;
            if ($soEmpresas && !in_array($c['empresa'], $soEmpresas, true)) continue;
            $raw = (string)gzdecode((string)$r['conteudo']); $h = sha1($raw) . $r['conta_id'];
            if (isset($vistos[$h])) continue; $vistos[$h] = 1;
            $emp = self::EMP[$c['empresa']] ?? 'EMPRESA NAO INFORMADA';
            $base = self::seguro($emp . ' - ' . strtoupper(self::seguro(BbOfx::BANCOS[$c['banco']] ?? 'Banco')) . ' ' . $c['conta']);
            $de = $r['periodo_de']; $ate = $r['ate'];
            if (substr($de, 0, 7) === substr($ate, 0, 7)) $pasta = substr($de, 0, 4) . '/' . substr($de, 5, 2) . ' - ' . self::seguro(self::MESES[substr($de, 5, 2)]);
            else { $pasta = substr($de, 0, 4) . '/VARIOS MESES'; $base .= ' (' . date('d-m-Y', strtotime($de)) . ' a ' . date('d-m-Y', strtotime($ate)) . ')'; }
            $caminho = $raiz . '/' . $pasta . '/' . $base; $k = 1;
            while (isset($usados[$caminho . ($k > 1 ? " ($k)" : '') . '.ofx'])) $k++;
            $final = $caminho . ($k > 1 ? " ($k)" : '') . '.ofx'; $usados[$final] = 1;
            $z->addFromString($final, $raw); $n++;
            $lista[] = substr($final, strlen($raiz) + 1) . '  <=  ' . $r['nome'] . ' (enviado em ' . date('d/m/Y H:i', strtotime($r['enviado_em'])) . ')';
        }
        $txt = "Arquivos .ofx ORIGINAIS enviados à Busca Bancos (portal.imobcamargo.com.br), sem nenhuma mudança. Gerado em " . date('d/m/Y H:i') . ".\r\n"
            . "Organizados pelo período que cada arquivo diz cobrir. Quem cobre mais de um mês está em ANO/VARIOS MESES.\r\n"
            . "Arquivos repetidos (mesmo conteúdo) entram uma vez só. Meses sem original não aparecem aqui — use \"Baixar completo\" para tê-los recriados.\r\n\r\n"
            . "Total: $n arquivo(s).\r\n\r\nNOME AQUI  <=  NOME DO ARQUIVO ENVIADO:\r\n" . implode("\r\n", $lista) . "\r\n";
        $z->addFromString($raiz . '/LEIA-ME.txt', $txt);
        $z->close();
        return ['arquivos' => $n];
    }

    /**
     * Monta o .zip em $destino. Estrutura: EXTRATOS OFX/ANO/MM - MÊS/EMPRESA - BANCO CONTA.ofx (+ LEIA-ME.txt).
     * Só entram meses com extrato importado (coberto) ou com lançamento. Devolve ['arquivos' => n, 'lanc' => n].
     */
    public static function zip(PDO $pdo, string $destino, ?array $soEmpresas = null, ?int $soConta = null, ?string $soMes = null): array
    {
        $z = new ZipArchive();
        if ($z->open($destino, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('não foi possível criar o .zip');
        $raiz = 'EXTRATOS OFX - BUSCA BANCOS';
        $contas = BbCobertura::contas($pdo); $ints = BbCobertura::intervalos($pdo);
        $refsPor = [];
        foreach ($pdo->query('SELECT conta_id, saldo_final, COALESCE(saldo_data, periodo_ate) d FROM bb_arquivos WHERE saldo_final IS NOT NULL') as $r) $refsPor[(int)$r['conta_id']][] = ['saldo' => (float)$r['saldo_final'], 'data' => $r['d']];
        $st = $pdo->prepare('SELECT id, data, valor, tipo_ofx, fitid, checknum, refnum, memo, nome, contraparte FROM bb_lanc WHERE conta_id = ? AND data BETWEEN ? AND ? ORDER BY data, id');
        // originais guardados, por conta
        $orig = [];
        foreach ($pdo->query('SELECT a.id, a.conta_id, a.nome, a.periodo_de, a.periodo_ate, a.gerado_em FROM bb_arquivo_bruto b JOIN bb_arquivos a ON a.id = b.arquivo_id WHERE a.formato = \'ofx\' ORDER BY a.id') as $r) $orig[(int)$r['conta_id']][] = $r;
        $bruto = function (int $aid) use ($pdo): string { static $c = []; if (!isset($c[$aid])) { $q = $pdo->prepare('SELECT conteudo FROM bb_arquivo_bruto WHERE arquivo_id = ?'); $q->execute([$aid]); $c[$aid] = (string)gzdecode((string)$q->fetchColumn()); } return $c[$aid]; };
        $lidos = function (int $aid, string $acct) use ($bruto): array { static $c = []; if (!isset($c[$aid . $acct])) { $c[$aid . $acct] = []; try { foreach (BbOfx::ler($bruto($aid)) as $e) if (preg_replace('/\s+/', '', $e['conta']) === preg_replace('/\s+/', '', $acct)) $c[$aid . $acct] = array_column($e['lanc'], 'data'); } catch (Throwable $e) {} } return $c[$aid . $acct]; };
        $nOrig = 0; $nRec = 0; $nRecorte = 0;
        $nArq = 0; $nLanc = 0; $leia = []; $fontes = []; $ontem = date('Y-m-d', strtotime('-1 day'));
        foreach ($contas as $cid => $c) {
            if ($soEmpresas && !in_array($c['empresa'], $soEmpresas, true)) continue;
            if ($soConta && $cid !== $soConta) continue;
            $int = $ints[$cid] ?? [];
            $mm = $pdo->prepare('SELECT MIN(data), MAX(data) FROM bb_lanc WHERE conta_id = ?'); $mm->execute([$cid]); [$lMin, $lMax] = $mm->fetch(PDO::FETCH_NUM);
            $ini = min(array_filter([$int ? $int[0][0] : null, $lMin])); $fim = max(array_filter([$int ? end($int)[1] : null, $lMax]));
            if (!$ini) continue;
            $emp = self::EMP[$c['empresa']] ?? 'EMPRESA NAO INFORMADA';
            $nomeArq = self::seguro($emp . ' - ' . strtoupper(self::seguro(BbOfx::BANCOS[$c['banco']] ?? 'Banco')) . ' ' . $c['conta']) . '.ofx';
            for ($m = substr($ini, 0, 7); $m <= substr($fim, 0, 7); $m = date('Y-m', strtotime($m . '-01 +1 month'))) {
                if ($soMes && $m !== $soMes) continue;
                $a = $m . '-01'; $b = date('Y-m-t', strtotime($a));
                $st->execute([$cid, $a, $b]); $lanc = $st->fetchAll();
                // parte do mês coberta por extrato (o arquivo diz de quando a quando vai)
                $cob = []; foreach ($int as [$x, $y]) if ($y >= $a && $x <= $b) $cob[] = [max($x, $a), min($y, $b)];
                if (!$lanc && !$cob) continue;
                $de = $cob ? $cob[0][0] : $lanc[0]['data']; $ate = $cob ? end($cob)[1] : end($lanc)['data'];
                if ($lanc) { $de = min($de, $lanc[0]['data']); $ate = max($ate, end($lanc)['data']); }
                $pasta = $raiz . '/' . substr($m, 0, 4) . '/' . substr($m, 5) . ' - ' . self::seguro(self::MESES[substr($m, 5)]);
                // 1º: um original guardado que cubra a parte coberta deste mês e tenha todos os lançamentos dele
                $usar = null;
                foreach ($orig[$cid] ?? [] as $o) {
                    // precisa cobrir a parte coberta deste mês (o dia do download, parcial, não conta) e ter todos os lançamentos (conferido abaixo)
                    if ($o['periodo_ate'] < $o['periodo_de'] || $o['periodo_de'] > max($a, $cob ? $cob[0][0] : $a) || ($cob && $o['periodo_ate'] < end($cob)[1])) continue;
                    $n = count(array_filter($lidos((int)$o['id'], $c['conta']), fn($x) => $x >= $a && $x <= $b));
                    if ($n < count($lanc)) continue;   // o original tem menos que a ferramenta: não serve
                    if ($usar === null || $n > $usar[1] || ($n === $usar[1] && (string)$o['gerado_em'] > (string)$usar[0]['gerado_em'])) $usar = [$o, $n];
                }
                if ($usar) {
                    $o = $usar[0]; $raw = $bruto((int)$o['id']);
                    $inteiro = $o['periodo_de'] >= $a && $o['periodo_ate'] <= $b && substr_count(strtoupper($raw), 'STMTRS>') <= 2;
                    $conteudo = $inteiro ? $raw : self::recorte($raw, $c['conta'], $a, $b);
                    if ($conteudo !== null) {
                        $z->addFromString($pasta . '/' . $nomeArq, $conteudo);
                        $inteiro ? $nOrig++ : $nRecorte++;
                        $fontes[] = substr($m, 0, 4) . '/' . substr($m, 5) . ' · ' . $nomeArq . ': ' . ($inteiro ? 'ORIGINAL do banco' : 'recorte do mês tirado do original') . ' (' . $o['nome'] . ')';
                        $nArq++; $nLanc += count($lanc);
                        goto faltas;
                    }
                }
                $saldo = isset($refsPor[$cid]) ? self::saldoEm($pdo, $cid, $ate, $int, $refsPor[$cid]) : null;
                $z->addFromString($pasta . '/' . $nomeArq, self::ofx($c, $de, $ate, $lanc, $saldo, $ate));
                $fontes[] = substr($m, 0, 4) . '/' . substr($m, 5) . ' · ' . $nomeArq . ': recriado pela ferramenta';
                $nArq++; $nLanc += count($lanc); $nRec++;
                faltas:
                $faltas = BbCobertura::buracos($int, $a, min($b, $ontem));
                if ($faltas && $a <= $ontem) $leia[] = substr($m, 0, 4) . '/' . substr($m, 5) . ' · ' . $emp . ' · ' . (BbOfx::BANCOS[$c['banco']] ?? '') . ' ' . $c['conta'] . ': sem extrato em '
                    . implode(', ', array_map(fn($f) => BbTexto::dataBr($f[0]) . ($f[1] !== $f[0] ? ' a ' . BbTexto::dataBr($f[1]) : ''), $faltas));
            }
        }
        $txt = "Extratos da Busca Bancos (portal.imobcamargo.com.br), gerados em " . date('d/m/Y H:i') . ".\r\n\r\n"
            . "Um arquivo .ofx por conta e por mês, nas pastas ANO / MÊS, com o nome da empresa. De onde vem cada um:\r\n"
            . "- ORIGINAL do banco: o arquivo enviado à ferramenta, sem nenhuma mudança (quando ele é só daquele mês e tem tudo).\r\n"
            . "- recorte do original: o arquivo do banco cobria vários meses; aqui ficam só as linhas deste mês, como o banco mandou.\r\n"
            . "- recriado pela ferramenta: montado com os lançamentos importados (OFX, PDF da Caixa, Omie Cash pela API), sem repetidos.\r\n"
            . "  Nos recriados, DTSTART/DTEND = parte do mês coberta por extrato; o saldo só vai quando dá para calcular com certeza.\r\n\r\n"
            . "Total: $nArq arquivo(s) ($nOrig original(is), $nRecorte recorte(s), $nRec recriado(s)), $nLanc lançamento(s).\r\n\r\n"
            . ($leia ? "MESES INCOMPLETOS (dias sem extrato importado):\r\n" . implode("\r\n", $leia) . "\r\n" : "Nenhum mês incompleto.\r\n");
        $txt .= "\r\nDE ONDE VEIO CADA ARQUIVO:\r\n" . implode("\r\n", $fontes) . "\r\n";
        $z->addFromString($raiz . '/LEIA-ME.txt', $txt);
        $z->close();
        return ['arquivos' => $nArq, 'lanc' => $nLanc, 'originais' => $nOrig, 'recortes' => $nRecorte, 'recriados' => $nRec];
    }
}
