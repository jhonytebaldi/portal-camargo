<?php
/* =====================================================================
   alterador-omie/lib/AoDesconto.php — desconto semanal de dívida de
   corretor/fornecedor (aba "Descontos" do Alterador Omie).

   Processo (demonstrado pelo Jhony em 08/12/2026), feito pela API:
   1. Contas a pagar do corretor na previsão da semana: para cada título
      escolhido, se não tiver Nº do documento, gera um (ex. 1331-P900) e grava;
      registra uma BAIXA de valor 0 com DESCONTO na conta "Adiantamento ao
      Fornecedor" (tipo AD) e a observação digitada.
      → Não precisa trocar a conta corrente do título (era o que apagava o Pix
        na tela): o LancarPagamento aceita a conta da baixa direto.
   2. Contas a receber da dívida: recebimento PARCIAL do total descontado, na
      conta do próprio título, com "Descontado no relatório <nº doc>.".
   3. Conferência das duas baixas pela PesquisarLancamentos.
   4. "Valor do Pagamento" do Pix (aba Integração Bancária) fica com o valor
      cheio e a API NÃO altera esse campo (só lê: valor_pag). Com ele ZERADO o
      Omie usa o saldo. Vai para a FILA (ao_fila_pix), processada no Chrome do
      Jhony por uma rotina do Claude disparada pelo portal (AoFila).
   Falha do Omie no meio (visto em 23/12/2026, "Broken response from Application Server"):
   leitura é repetida; gravação sem resposta é CONFERIDA no título antes de reenviar
   (pode ter entrado mesmo com erro) — nunca reenvia sem saber. Detalhe técnico de cada
   falha em <dados>/alterador-omie/descontos-falhas.log.
   Desfazer = estornar as baixas (CancelarPagamento/CancelarRecebimento).
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/AoTitulo.php';
require_once __DIR__ . '/AoCache.php';

/** o Omie falhou do lado dele e nada foi gravado */
final class AoInstavel extends RuntimeException {}
/** gravação sem resposta e não deu para confirmar se entrou */
final class AoIncerto extends RuntimeException {}

final class AoDesconto
{
    /* ---------------- falhas passageiras do Omie ---------------- */

    /** esperas (s) antes de cada releitura ao conferir se uma gravação sem resposta entrou (a pesquisa demora a refletir) */
    public static array $esperaConferir = [4, 8, 12];
    public static array $esperaLeitura = [2, 5];

    /** falha do servidor do Omie ou da conexão (não é recusa do pedido): numa gravação, pode ter entrado ou não */
    public static function passageiro(string $msg): bool
    {
        return (bool)preg_match('/SOAP-ENV:Server|SOAP-ERROR|Broken response|Application Server|Omie indispon[ií]vel|resposta inesperada do Omie|Client-1880|sendo executada|sendo processada|j[áa] foi processada/iu', $msg);
    }

    private static function anotar(string $onde, string $msg): void
    {
        @file_put_contents(AoCache::dir() . '/descontos-falhas.log', date('Y-m-d H:i:s') . " | $onde | " . str_replace("\n", ' ', $msg) . "\n", FILE_APPEND | LOCK_EX);
    }

    /** repete uma chamada que pode ser repetida sem risco (leitura, ou gravação que dá no mesmo) quando a falha é passageira */
    private static function insistir(string $onde, callable $f, int $tent = 3): mixed
    {
        for ($n = 1; ; $n++) {
            try { return $f(); }
            catch (RuntimeException $e) {
                if (!self::passageiro($e->getMessage())) throw $e;
                self::anotar("$onde (tentativa $n)", $e->getMessage());
                if ($n >= $tent) throw new AoInstavel('o Omie está instável e não respondeu', 0, $e);
                sleep(self::$esperaLeitura[$n - 1] ?? 5);
            }
        }
    }

    /** baixas que não existiam em $antes e batem com o valor pedido */
    private static function baixasNovas(array $t, array $antes, string $tipo, float $v): array
    {
        return array_values(array_filter($t['baixas'], fn($b) => !in_array($b['id'], $antes, true) && abs(($tipo === 'P' ? $b['desconto'] : $b['valor']) - $v) < 0.01));
    }

    /**
     * Lança uma baixa. Se o Omie falhar sem responder, relê o título: a baixa apareceu → segue com ela;
     * não apareceu → reenvia uma vez; não deu para ler → AoIncerto (não reenvia).
     */
    private static function baixar(string $emp, string $tipo, array $t, float $v, array $ped): int
    {
        [$path, $met] = $tipo === 'R' ? ['financas/contareceber/', 'LancarRecebimento'] : ['financas/contapagar/', 'LancarPagamento'];
        $antes = array_column($t['baixas'], 'id'); $id = (int)$t['id'];
        for ($n = 1; ; $n++) {
            try { return (int)(OmieApi::call($emp, $path, $met, $ped)['codigo_baixa'] ?? 0); }
            catch (RuntimeException $e) {
                if (!self::passageiro($e->getMessage())) throw $e;
                self::anotar("$met título $id (envio $n)", $e->getMessage());
            }
            $lidas = 0;
            foreach (self::$esperaConferir as $s) {
                sleep($s);
                try { $agora = self::ler($emp, $tipo, $id, 1); $lidas++; } catch (Throwable $e) { continue; }
                if ($nv = self::baixasNovas($agora, $antes, $tipo, $v)) { self::anotar("$met título $id", 'a baixa tinha entrado: ' . $nv[0]['id']); return $nv[0]['id']; }
            }
            if ($lidas < 2) throw new AoIncerto('o Omie não respondeu e não consegui confirmar se ' . ($tipo === 'R' ? 'o recebimento' : 'o desconto') . ' em ' . ($t['doc'] ?: 'venc. ' . $t['venc']) . ' entrou');
            OmieApi::esquecerRecusa($emp, $path, $met, $ped);
            if ($n >= 2) throw new AoInstavel('o Omie está instável e não respondeu');
        }
    }

    /** conta "Adiantamento ao Fornecedor" (tipo AD) da empresa */
    public static function contaAdiantamento(string $emp): array
    {
        $cat = AoCache::catalogo($emp);
        $semTipo = false;
        foreach ($cat['cc'] as $id => $c) { if (!array_key_exists('tipo', $c)) $semTipo = true; if (($c['tipo'] ?? '') === 'AD' && $c['ativa']) return ['id' => (int)$id, 'nome' => $c['d']]; }
        if ($semTipo) {   // catálogo antigo (sem o tipo): relê
            $cat = AoCache::catalogo($emp, true);
            foreach ($cat['cc'] as $id => $c) if (($c['tipo'] ?? '') === 'AD' && $c['ativa']) return ['id' => (int)$id, 'nome' => $c['d']];
        }
        foreach ($cat['cc'] as $id => $c) if (preg_match('/adiantamento/iu', $c['d']) && $c['ativa']) return ['id' => (int)$id, 'nome' => $c['d']];
        throw new RuntimeException('não encontrei a conta "Adiantamento ao Fornecedor" (tipo AD) nesta empresa no Omie');
    }

    private static function aberto(array $t): bool
    {
        return !preg_match('/CANCEL|^PAGO$|^RECEBIDO$|LIQUID/i', trim((string)$t['status']));
    }

    /** todos os títulos do cadastro, direto no Omie (a lista em cache pode estar desatualizada) */
    private static function doCadastro(string $emp, string $tipo, int $forn): array
    {
        [$path, $met, $lista] = $tipo === 'R' ? ['financas/contareceber/', 'ListarContasReceber', 'conta_receber_cadastro'] : ['financas/contapagar/', 'ListarContasPagar', 'conta_pagar_cadastro'];
        $out = []; $pag = 1;
        do {
            try { $r = self::insistir($met, fn() => OmieApi::call($emp, $path, $met, ['pagina' => $pag, 'registros_por_pagina' => 100, 'filtrar_cliente' => $forn, 'apenas_importado_api' => 'N', 'exibir_obs' => 'S'], true)); }
            catch (RuntimeException $e) { if (preg_match('/n[ãa]o existem registros|Client-5113/iu', $e->getMessage())) break; throw $e; }
            foreach ($r[$lista] ?? [] as $x) $out[] = AoTitulo::deCadastro($x, $tipo);
            $tot = (int)($r['total_de_paginas'] ?? 1); $pag++;
        } while ($pag <= $tot && $pag < 30);
        return $out;
    }

    /** títulos a pagar (previsão = $data) e a receber em aberto do cadastro — lidos na hora no Omie */
    public static function opcoes(string $emp, int $forn, string $data): array
    {
        $p = []; $r = [];
        foreach (self::doCadastro($emp, 'P', $forn) as $t) {
            if ((int)$t['forn'] !== $forn || !self::aberto($t)) continue;
            if ($data !== '' && $t['prev'] !== $data) continue;
            $p[] = $t;
        }
        foreach (self::doCadastro($emp, 'R', $forn) as $t) {
            if ((int)$t['forn'] !== $forn || !self::aberto($t)) continue;
            $r[] = $t;
        }
        // saldo em aberto de cada título (o cadastro só traz o valor original; com pagamento parcial o que importa é o que falta)
        foreach (['P' => &$p, 'R' => &$r] as $tp => &$lista) {
            if (!$lista) continue;
            try { $sal = self::saldos($emp, $tp, $forn); } catch (Throwable $e) { $sal = []; }
            foreach ($lista as &$t) $t['saldo'] = $sal[(int)$t['id']] ?? $t['valor'];
            unset($t);
            $lista = array_values(array_filter($lista, fn($t) => $t['saldo'] > 0.004));
        }
        unset($lista);
        usort($p, fn($a, $b) => [$b['valor'], $a['id']] <=> [$a['valor'], $b['id']]);
        usort($r, fn($a, $b) => strcmp(implode('', array_reverse(explode('/', $a['venc']))), implode('', array_reverse(explode('/', $b['venc'])))));
        return ['P' => $p, 'R' => $r];
    }

    /** saldo em aberto (nValAberto) dos títulos em aberto de um cadastro: [id => saldo] */
    public static function saldos(string $emp, string $tipo, int $forn): array
    {
        $out = []; $pag = 1;
        do {
            $r = self::insistir('saldos', fn() => OmieApi::call($emp, 'financas/pesquisartitulos/', 'PesquisarLancamentos', ['nPagina' => $pag, 'nRegPorPagina' => 200, 'cNatureza' => $tipo, 'nCodCliente' => $forn, 'cStatus' => 'EMABERTO'], true));
            foreach ($r['titulosEncontrados'] ?? [] as $x) $out[(int)(($x['cabecTitulo'] ?? [])['nCodTitulo'] ?? 0)] = round((float)($x['resumo']['nValAberto'] ?? 0), 2);
            $tot = (int)($r['nTotPaginas'] ?? 1); $pag++;
        } while ($pag <= $tot);
        return $out;
    }

    /** lê um título pela PesquisarLancamentos (traz saldo, valor pago e as baixas) */
    public static function ler(string $emp, string $tipo, int $id, int $tent = 3): array
    {
        // tamanho de página diferente a cada leitura do mesmo título: consulta igual em menos de 60 s devolveria a resposta antiga
        static $usados = [];
        $r = self::insistir("ler título $tipo $id", function () use ($emp, $tipo, $id, &$usados) {
            do { $n = random_int(5, 99); } while (isset($usados[$id][$n]) && count($usados[$id]) < 90);
            $usados[$id][$n] = true;
            return OmieApi::call($emp, 'financas/pesquisartitulos/', 'PesquisarLancamentos', ['nPagina' => 1, 'nRegPorPagina' => $n, 'cNatureza' => $tipo, 'nCodTitulo' => $id], true);
        }, $tent);
        foreach ($r['titulosEncontrados'] ?? [] as $x) if ((int)(($x['cabecTitulo'] ?? [])['nCodTitulo'] ?? 0) === $id) {
            $t = AoTitulo::dePesquisa($x);
            $t['saldo'] = round((float)($x['resumo']['nValAberto'] ?? $t['valor']), 2);
            $t['baixas'] = array_map(fn($l) => ['id' => (int)$l['nCodLanc'], 'valor' => (float)$l['nValLanc'], 'desconto' => (float)$l['nDesconto'], 'cc' => (int)$l['nCodCC'], 'data' => (string)($l['dDtLanc'] ?? ''), 'obs' => (string)($l['cObsLanc'] ?? '')], $x['lancamentos'] ?? []);
            return $t;
        }
        throw new RuntimeException("título $id não encontrado no Omie (excluído?)");
    }

    /** Nº do documento para título sem número: "<código do imóvel/capa>-P9xx" (código tirado da observação) ou "DESC-xxxxxx" */
    public static function gerarDoc(string $emp, array $t, array $jaUsados = []): string
    {
        $base = '';
        if (preg_match('/\bC[ÓO]D(?:IGO)?\.?\s*[:\-]?\s*(\d{3,6})\b/iu', (string)$t['obs'], $m)) $base = $m[1];
        if ($base === '') return 'DESC-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
        $usados = [];
        foreach ($jaUsados as $d) if (preg_match('/^' . $base . '-P(\d{3})$/', (string)$d, $mm)) $usados[(int)$mm[1]] = true;
        foreach (AoCache::titulos($emp, 'P')['itens'] ?? [] as $x) if (preg_match('/^' . $base . '-P(\d{3})$/', (string)$x['doc'], $mm)) $usados[(int)$mm[1]] = true;
        for ($n = 901; $n < 1000; $n++) if (!isset($usados[$n])) return sprintf('%s-P%03d', $base, $n);
        return 'DESC-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
    }

    /**
     * Executa um desconto. $itens = [[id do título a pagar, valor], ...]; $rid = título a receber.
     * Grava o andamento em ao_descontos a cada passo (o que já foi feito fica registrado mesmo se algo falhar).
     * @return array{id:int, ok:bool, msg:string, aviso?:string}
     */
    /** o Omie grava a observação da baixa em Latin-1: travessão, aspas curvas e reticências viram "¿¿¿" — troca pelos equivalentes simples */
    public static function textoOmie(string $t): string
    {
        $t = strtr($t, ['—' => '-', '–' => '-', '‒' => '-', '―' => '-', '“' => '"', '”' => '"', '„' => '"', '‘' => "'", '’' => "'", '…' => '...', "\u{00A0}" => ' ', '•' => '-', '✓' => 'ok', '→' => '->', '×' => 'x']);
        // qualquer outro caractere fora do Latin-1 sai (acentos comuns ficam)
        return preg_replace('/[^\x{0000}-\x{00FF}]/u', '', $t);
    }

    /** coluna r_itens (vários recebimentos por desconto, 10/12/2026) — criada na primeira vez que precisar */
    private static function colunaRItens(PDO $pdo): void
    {
        static $ok = false; if ($ok) return;
        $tem = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ao_descontos' AND COLUMN_NAME = 'r_itens'")->fetchColumn();
        if (!$tem) $pdo->exec("ALTER TABLE ao_descontos ADD COLUMN r_itens TEXT NULL AFTER r_baixa");
        $ok = true;
    }

    /**
     * $rs = contas a receber que recebem o valor: [[id, valor], ...] (a soma tem de ser o total do desconto) — ou só o id
     * (recebe tudo numa conta). Cada uma ganha um recebimento parcial na sua própria conta corrente.
     */
    public static function executar(PDO $pdo, array $u, string $emp, int $forn, string $fornNome, string $data, array $itens, int|array $rs, string $obsDesc, string $obsRecTpl): array
    {
        self::colunaRItens($pdo);
        $obsDesc = self::textoOmie($obsDesc); $obsRecTpl = self::textoOmie($obsRecTpl);
        $hoje = date('d/m/Y');
        $total = round(array_sum(array_map(fn($x) => (float)$x[1], $itens)), 2);
        if ($total <= 0) throw new RuntimeException('informe o valor do desconto');
        if (is_int($rs)) $rs = [[$rs, $total]];
        $rs = array_values(array_filter(array_map(fn($x) => [(int)$x[0], round((float)$x[1], 2)], $rs), fn($x) => $x[0] && $x[1] > 0));
        if (!$rs) throw new RuntimeException('escolha a conta a receber que recebe o valor');
        if (abs(array_sum(array_column($rs, 1)) - $total) > 0.009) throw new RuntimeException('o valor recebido nas contas a receber (' . AoTitulo::mostrar('valor', array_sum(array_column($rs, 1))) . ') tem de ser igual ao desconto (' . AoTitulo::mostrar('valor', $total) . ')');
        $rid = $rs[0][0];
        $ad = self::insistir('conta de adiantamento', fn() => self::contaAdiantamento($emp));
        $pdo->prepare('INSERT INTO ao_descontos (empresa, forn, forn_nome, data_prev, valor, obs_desc, r_id, p_itens, status, criado_por) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$emp, $forn, mb_substr($fornNome, 0, 200), $data, $total, $obsDesc, $rid, '[]', 'executando', $u['id']]);
        $did = (int)$pdo->lastInsertId();
        $feitos = []; $recs = []; $log = function (string $status, string $msg, ?int $rb = null) use ($pdo, $did, &$feitos, &$recs) {
            $pdo->prepare('UPDATE ao_descontos SET p_itens = ?, r_itens = ?, status = ?, msg = ?, r_baixa = COALESCE(?, r_baixa) WHERE id = ?')
                ->execute([json_encode($feitos, JSON_UNESCAPED_UNICODE), json_encode($recs, JSON_UNESCAPED_UNICODE), $status, $msg, $rb, $did]);
        };
        try {
            // 0) relê tudo antes de mexer (saldos de verdade, não do cache)
            $rts = [];
            foreach ($rs as [$xid, $xv]) {
                $r = self::ler($emp, 'R', $xid);
                if ((int)$r['forn'] !== $forn) throw new RuntimeException('a conta a receber ' . ($r['doc'] ?: 'venc. ' . $r['venc']) . ' é de outro cadastro');
                if ($r['saldo'] + 0.004 < $xv) throw new RuntimeException('a conta a receber ' . ($r['doc'] ?: 'venc. ' . $r['venc']) . ' tem só ' . AoTitulo::mostrar('valor', $r['saldo']) . ' em aberto (recebendo ' . AoTitulo::mostrar('valor', $xv) . ')');
                $rts[] = [$r, $xv];
            }
            $ps = [];
            foreach ($itens as [$pid, $v]) {
                $t = self::ler($emp, 'P', (int)$pid);
                if ((int)$t['forn'] !== $forn) throw new RuntimeException("o título a pagar {$t['doc']} é de outro cadastro");
                if (AoTitulo::cancelado($t)) throw new RuntimeException("o título a pagar {$t['doc']} está cancelado");
                if ($t['saldo'] + 0.004 < (float)$v) throw new RuntimeException('o título a pagar ' . ($t['doc'] ?: $pid) . ' tem só ' . AoTitulo::mostrar('valor', $t['saldo']) . ' em aberto');
                // mesma baixa de hoje já no título (ex.: tentativa anterior que falhou no meio): não lança em dobro
                $limpo = fn(string $s) => preg_replace('/[^a-z0-9]+/', '', strtolower($s));
                foreach ($t['baixas'] as $b) if (($b['data'] ?? '') === $hoje && abs($b['desconto'] - (float)$v) < 0.01 && $limpo($b['obs']) === $limpo($obsDesc))
                    throw new RuntimeException('este mesmo desconto já está lançado hoje no título ' . ($t['doc'] ?: $pid) . '. Se a tentativa anterior parou no meio, estorne essa baixa (em "Descontos lançados" ou no Omie) antes de lançar de novo');
                $ps[] = [$t, round((float)$v, 2)];
            }
            // 1) contas a pagar: nº do documento (se faltar) + baixa de desconto na conta de adiantamento
            foreach ($ps as [$t, $v]) {
                $doc = trim((string)$t['doc']); $gerado = false;
                if ($doc === '') {
                    $doc = self::gerarDoc($emp, $t, array_column($feitos, 'doc')); $gerado = true;
                    $pd = ['codigo_lancamento_omie' => (int)$t['id'], 'numero_documento' => $doc];   // repetir grava o mesmo número: sem risco
                    self::insistir('nº do documento', function () use ($emp, $pd) { OmieApi::esquecerRecusa($emp, 'financas/contapagar/', 'AlterarContaPagar', $pd); return OmieApi::call($emp, 'financas/contapagar/', 'AlterarContaPagar', $pd); });
                    $t['doc'] = $doc;
                }
                $b = self::baixar($emp, 'P', $t, $v, ['codigo_lancamento' => (int)$t['id'], 'codigo_conta_corrente' => $ad['id'],
                    'valor' => 0, 'desconto' => $v, 'juros' => 0, 'multa' => 0, 'data' => $hoje, 'observacao' => $obsDesc]);
                $feitos[] = ['id' => (int)$t['id'], 'doc' => $doc, 'doc_gerado' => $gerado, 'valor' => $v, 'baixa' => $b, 'saldo' => round($t['saldo'] - $v, 2)];
                $log('executando', 'desconto lançado em ' . $doc);
            }
            // 2) contas a receber: recebimento parcial na conta do próprio título
            $docs = array_column($feitos, 'doc');
            $obsRec = str_replace('{doc}', count($docs) > 1 ? implode(', ', array_slice($docs, 0, -1)) . ' e ' . end($docs) : $docs[0], $obsRecTpl);
            $pdo->prepare('UPDATE ao_descontos SET obs_rec = ? WHERE id = ?')->execute([$obsRec, $did]);
            foreach ($rts as [$r, $xv]) {
                $rb = self::baixar($emp, 'R', $r, $xv, ['codigo_lancamento' => (int)$r['id'], 'codigo_conta_corrente' => (int)$r['cc'] ?: $ad['id'],
                    'valor' => $xv, 'desconto' => 0, 'juros' => 0, 'multa' => 0, 'data' => $hoje, 'observacao' => $obsRec]);
                $recs[] = ['id' => (int)$r['id'], 'doc' => (string)$r['doc'], 'venc' => (string)$r['venc'], 'valor' => $xv, 'baixa' => $rb, 'quitou' => $r['saldo'] - $xv <= 0.004];
                $log('executando', 'recebimento lançado', count($recs) === 1 ? $rb : null);
            }
        } catch (Throwable $e) {
            $msg = preg_replace('/^Omie:\s*(ERROR:\s*)?/u', '', $e->getMessage());
            self::anotar("desconto $did parou", get_class($e) . ': ' . $e->getMessage());
            $feito = implode(', ', [...array_map(fn($f) => 'desconto em ' . $f['doc'], $feitos), ...array_map(fn($x) => 'recebimento em ' . ($x['doc'] ?: 'venc. ' . $x['venc']), $recs)]);
            if ($e instanceof AoIncerto) $msg .= '. Confira esse título no Omie antes de lançar de novo' . ($feito ? ". Já lançado: $feito" : '');
            elseif ($feito) $msg = "parou no meio — $msg. Já lançado: $feito. Use \"Desfazer\" em \"Descontos lançados\" para estornar e depois lance de novo";
            else $msg .= $e instanceof AoInstavel ? '. Nada foi lançado — pode tentar de novo em alguns minutos' : '. Nada foi lançado agora';
            $log($feitos ? 'parcial' : 'erro', $msg);
            return ['id' => $did, 'ok' => false, 'msg' => $msg];
        }
        // 3) conferência das baixas (a Pesquisa pode levar alguns segundos para refletir)
        sleep(3);
        $avisos = []; $antesP = $antesR = [];
        foreach ($ps as [$t]) $antesP[(int)$t['id']] = array_column($t['baixas'], 'id');
        foreach ($rts as [$r]) $antesR[(int)$r['id']] = array_column($r['baixas'], 'id');
        foreach ($feitos as &$f) {
            try { $t = self::ler($emp, 'P', $f['id']); $f['conferido'] = (bool)array_filter($t['baixas'], fn($b) => $b['id'] === $f['baixa'] && abs($b['desconto'] - $f['valor']) < 0.01); $f['saldo'] = $t['saldo'];
                if (count(self::baixasNovas($t, $antesP[$f['id']] ?? [], 'P', $f['valor'])) > 1) $avisos[] = "ATENÇÃO: o desconto em {$f['doc']} aparece em dobro no Omie"; }
            catch (Throwable $e) { $f['conferido'] = null; }
            if ($f['conferido'] === false) $avisos[] = "desconto em {$f['doc']} ainda não aparece no Omie";
        }
        unset($f);
        foreach ($recs as $x) {
            try { $r2 = self::ler($emp, 'R', $x['id']); if (!array_filter($r2['baixas'], fn($b) => $b['id'] === $x['baixa'])) $avisos[] = 'recebimento em ' . ($x['doc'] ?: 'venc. ' . $x['venc']) . ' ainda não aparece no Omie';
                if (count(self::baixasNovas($r2, $antesR[$x['id']] ?? [], 'R', $x['valor'])) > 1) $avisos[] = 'ATENÇÃO: o recebimento em ' . ($x['doc'] ?: 'venc. ' . $x['venc']) . ' aparece em dobro no Omie'; }
            catch (Throwable $e) { $avisos[] = 'não consegui conferir o recebimento agora'; }
        }
        // 4) "Valor do Pagamento" do Pix: se não estiver zerado, entra na fila do Chrome
        $fila = 0;
        foreach ($feitos as $f) {
            if ($f['saldo'] <= 0.004) continue;   // quitado pelo desconto: nada a pagar, não precisa zerar
            try { $c = OmieApi::call($emp, 'financas/contapagar/', 'ConsultarContaPagar', ['codigo_lancamento_omie' => $f['id']], true); $vp = (float)($c['valor_pag'] ?? 0); }
            catch (Throwable $e) { $vp = -1; }
            if ($vp !== 0.0) { AoFila::incluir($pdo, $emp, $did, $f['id'], $f['doc'], $fornNome, $vp, $f['saldo']); $fila++; }
        }
        $log($avisos ? 'aviso' : 'ok', ($avisos ? implode('; ', $avisos) . ' — confira mais tarde. ' : 'Desconto e recebimento lançados e conferidos. ') . ($fila ? "$fila título(s) na fila para zerar o Valor do Pagamento do Pix." : ''));
        if ($fila) AoFila::disparar($pdo);
        try { AoHistorico::registrarDaFerramenta($did, $emp, (string)$forn, $fornNome, $feitos); } catch (Throwable $e) { /* entra na próxima sincronização */ }
        return ['id' => $did, 'ok' => true, 'msg' => '', 'aviso' => implode('; ', $avisos)];
    }

    /** estorna as baixas de um desconto */
    public static function desfazer(PDO $pdo, int $did): string
    {
        $d = $pdo->query('SELECT * FROM ao_descontos WHERE id = ' . $did)->fetch();
        if (!$d) throw new RuntimeException('desconto não encontrado');
        if ($d['status'] === 'desfeito') return 'já estava desfeito';
        $emp = (string)$d['empresa']; $erros = [];
        $rbs = array_values(array_filter(array_map(fn($x) => (int)($x['baixa'] ?? 0), json_decode((string)($d['r_itens'] ?? ''), true) ?: [])));
        if (!$rbs && (int)$d['r_baixa']) $rbs = [(int)$d['r_baixa']];
        foreach ($rbs as $rb) {
            try { OmieApi::call($emp, 'financas/contareceber/', 'CancelarRecebimento', ['codigo_baixa' => $rb]); }
            catch (Throwable $e) { $erros[] = 'recebimento: ' . $e->getMessage(); }
        }
        foreach (json_decode((string)$d['p_itens'], true) ?: [] as $f) if ((int)$f['baixa']) {
            try { OmieApi::call($emp, 'financas/contapagar/', 'CancelarPagamento', ['codigo_baixa' => (int)$f['baixa']]); }
            catch (Throwable $e) { $erros[] = $f['doc'] . ': ' . $e->getMessage(); }
        }
        $pdo->prepare("UPDATE ao_fila_pix SET status = 'cancelado', msg = 'desconto desfeito' WHERE desconto_id = ? AND status = 'pendente'")->execute([$did]);
        if (!$erros) { try { AoHistorico::tabela($pdo); $pdo->prepare('DELETE FROM ao_desc_hist WHERE desconto_id = ?')->execute([$did]); } catch (Throwable $e) {} }
        if (!$erros) { try { AoAcordos::tabela($pdo); $pdo->prepare('DELETE FROM ao_acordo_lanc WHERE desconto_id = ?')->execute([$did]); } catch (Throwable $e) {} }
        $pdo->prepare('UPDATE ao_descontos SET status = ?, msg = ? WHERE id = ?')->execute([$erros ? 'erro' : 'desfeito', $erros ? 'estorno incompleto: ' . implode('; ', $erros) : 'baixas estornadas (o Nº do documento gerado continua no título)', $did]);
        return $erros ? 'estorno incompleto: ' . implode('; ', $erros) : 'baixas estornadas';
    }
}

/* =====================================================================
   AoFila — fila "zerar o Valor do Pagamento do Pix", processada no Chrome
   do Jhony por uma rotina do Claude (API trigger) que o portal dispara.
   Config opcional em config.php: AO_ROTINA_URL e AO_ROTINA_TOKEN (URL e token
   do "API trigger" da rotina em claude.ai/code/routines).
   ===================================================================== */
final class AoFila
{
    public const INTERVALO_DISPARO = 120;   // não dispara a rotina 2x em menos de 2 min (cada disparo abre uma sessão nova)

    public static function incluir(PDO $pdo, string $emp, int $did, int $pid, string $doc, string $forn, float $vp, float $saldo): void
    {
        $pdo->prepare("UPDATE ao_fila_pix SET status = 'substituido' WHERE p_id = ? AND status = 'pendente'")->execute([$pid]);
        $pdo->prepare('INSERT INTO ao_fila_pix (empresa, desconto_id, p_id, doc, forn_nome, valor_pag_antes, saldo) VALUES (?,?,?,?,?,?,?)')
            ->execute([$emp, $did, $pid, $doc, mb_substr($forn, 0, 200), $vp, $saldo]);
    }

    /** confere um item pela API: valor_pag zerado (ou título já quitado/cancelado) = resolvido */
    public static function conferir(PDO $pdo, array $it): array
    {
        try { $c = OmieApi::call((string)$it['empresa'], 'financas/contapagar/', 'ConsultarContaPagar', ['codigo_lancamento_omie' => (int)$it['p_id']], true); }
        catch (Throwable $e) {
            if (preg_match('/n[ãa]o cadastrad|Client-105|Client-103/iu', $e->getMessage())) { self::marcar($pdo, (int)$it['id'], 'cancelado', 'título não existe mais no Omie'); return ['status' => 'cancelado']; }
            return ['status' => 'pendente', 'msg' => 'não consegui conferir agora: ' . $e->getMessage()];
        }
        $vp = (float)($c['valor_pag'] ?? 0); $st = (string)($c['status_titulo'] ?? '');
        if ($vp == 0.0) { self::marcar($pdo, (int)$it['id'], 'ok', 'Valor do Pagamento zerado — o Omie usa o saldo'); return ['status' => 'ok']; }
        if (preg_match('/^PAGO$|LIQUID|CANCEL/i', $st)) { self::marcar($pdo, (int)$it['id'], 'cancelado', "título $st — não precisa mais"); return ['status' => 'cancelado']; }
        $pdo->prepare('UPDATE ao_fila_pix SET tentativas = tentativas + 1, msg = ? WHERE id = ?')->execute(['ainda com R$ ' . number_format($vp, 2, ',', '.') . ' no Valor do Pagamento', $it['id']]);
        return ['status' => 'pendente', 'valor_pag' => $vp];
    }

    public static function marcar(PDO $pdo, int $id, string $status, string $msg): void
    {
        $pdo->prepare('UPDATE ao_fila_pix SET status = ?, msg = ?, feito_em = IF(? IN (\'ok\',\'cancelado\'), NOW(), feito_em) WHERE id = ?')->execute([$status, $msg, $status, $id]);
    }

    private static function estadoArq(): string { return AoCache::dir() . '/rotina-disparo.json'; }
    public static function estado(): array { return json_decode((string)@file_get_contents(self::estadoArq()), true) ?: []; }

    /** URL e token da rotina: constantes no config.php OU arquivo salvo pelo admin na tela (fora da pasta pública) */
    private static function cfgArq(): string { return AoCache::dir() . '/rotina-config.json'; }
    public static function cfg(): array
    {
        if (defined('AO_ROTINA_URL') && defined('AO_ROTINA_TOKEN') && AO_ROTINA_URL && AO_ROTINA_TOKEN) return ['url' => AO_ROTINA_URL, 'token' => AO_ROTINA_TOKEN, 'origem' => 'config.php'];
        $j = json_decode((string)@file_get_contents(self::cfgArq()), true) ?: [];
        return ['url' => (string)($j['url'] ?? ''), 'token' => (string)($j['token'] ?? ''), 'origem' => 'tela'];
    }
    public static function salvarCfg(string $url, string $token): void
    {
        if (!preg_match('#^https://api\.anthropic\.com/v1/claude_code/routines/[A-Za-z0-9_]+/fire$#', $url)) throw new RuntimeException('URL inválida (esperado https://api.anthropic.com/v1/claude_code/routines/<id>/fire)');
        $atual = self::cfg();
        if ($token === '') $token = $atual['token'];   // só trocar a URL
        if (!preg_match('/^sk-ant-[A-Za-z0-9_\-]{20,}$/', $token)) throw new RuntimeException('token inválido (começa com sk-ant-)');
        $f = self::cfgArq();
        file_put_contents($f, json_encode(['url' => $url, 'token' => $token, 'quando' => time()]));
        @chmod($f, 0600);
    }
    public static function configurada(): bool { $c = self::cfg(); return $c['url'] !== '' && $c['token'] !== ''; }
    public static function resumoCfg(): array { $c = self::cfg(); return ['configurada' => $c['url'] !== '' && $c['token'] !== '', 'url' => $c['url'], 'token_fim' => $c['token'] ? substr($c['token'], -4) : '', 'origem' => $c['origem']]; }

    /** dispara a rotina do Claude se houver pendentes e o último disparo tiver mais de 2 min. @return string mensagem */
    public static function disparar(PDO $pdo, bool $forcar = false): string
    {
        // 08/12/2026: desativado. A rotina de nuvem (webhook) não tem acesso ao Chrome do Jhony; a fila é processada pela tarefa
        // agendada "Fila do Pix — execução no Chrome" (seg–sex, de hora em hora, 8h–19h). Apaga o token salvo, se houver.
        if (is_file(self::cfgArq())) @unlink(self::cfgArq());
        return 'a fila é processada pela tarefa agendada no Chrome do Jhony (seg–sex, de hora em hora, 8h–19h)';
        if (!self::configurada()) return 'rotina não configurada (cole a URL e o token na aba Descontos)';
        $n = (int)$pdo->query("SELECT COUNT(*) FROM ao_fila_pix WHERE status = 'pendente'")->fetchColumn();
        if (!$n) return 'fila vazia';
        $e = self::estado();
        if (!$forcar && time() - (int)($e['quando'] ?? 0) < self::INTERVALO_DISPARO) return 'rotina disparada há menos de 2 min — ela processa a fila inteira';
        $cfg = self::cfg();
        $ch = curl_init($cfg['url']);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $cfg['token'], 'anthropic-version: 2023-06-01', 'anthropic-beta: experimental-cc-routine-2026-04-01', 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['text' => "Fila do Alterador Omie: $n título(s) para zerar o Valor do Pagamento do Pix."])]);
        $resp = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
        $j = json_decode($resp, true) ?: [];
        $ok = $code >= 200 && $code < 300;
        @file_put_contents(self::estadoArq(), json_encode(['quando' => time(), 'ok' => $ok, 'http' => $code, 'sessao' => $j['claude_code_session_url'] ?? '', 'erro' => $ok ? '' : ($err ?: mb_substr($resp, 0, 300))], JSON_UNESCAPED_UNICODE));
        return $ok ? 'rotina disparada' : "falha ao disparar a rotina (HTTP $code)";
    }
}
