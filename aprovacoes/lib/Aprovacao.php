<?php
/* =====================================================================
   aprovacoes/lib/Aprovacao.php — contas a pagar em aprovação no Omie.

   Leitura:  ListarContasPagar com filtrar_pendente_aprovacao = S.
   Decisão:  AprovarPagamento / ReprovarPagamento (só a chave do título).
   A decisão relê o título antes de enviar: se saiu da aprovação ou mudou
   desde o que a pessoa viu na tela, nada é enviado. Depois confere pelo
   status_aprovacao do ConsultarContaPagar.
   Cada consulta usa uma forma diferente porque o Omie recusa a MESMA
   consulta repetida em menos de 60 s (ver recibos-omie/lib/OmieApi.php).
   ===================================================================== */
declare(strict_types=1);

/** erro já explicado: o que aconteceu + o que fazer */
final class ApErro extends RuntimeException {}

final class Aprovacao
{
    private const PATH = 'financas/contapagar/';
    /** segundos em que o Omie ainda pode devolver como pendente um título recém-decidido */
    private const RECENTE = 75;

    /** chamada ao Omie; se ele estiver ocupado com outra do mesmo tipo (Client-1880, passageiro), espera e tenta de novo */
    private static function omie(string $emp, string $path, string $metodo, array $p, bool $fresco = false): array
    {
        for ($i = 1; ; $i++) {
            // uma por vez por empresa e método: duas telas abertas juntas fariam a mesma consulta e o Omie bloquearia
            // a chave por 1 min; na fila, a segunda já encontra a resposta da primeira guardada
            $f = @fopen(self::pasta() . '/ap-fila-' . preg_replace('/\W+/', '', $emp . '-' . $metodo), 'c');
            if ($f) flock($f, LOCK_EX);
            try { return OmieApi::call($emp, $path, $metodo, $p, $fresco); }
            catch (RuntimeException $e) {
                if ($f) { flock($f, LOCK_UN); fclose($f); $f = null; }
                if ($i > 3 || !preg_match('/Client-1880|sendo executada/iu', $e->getMessage())) throw $e;
                sleep($i + 1);
            } finally { if ($f) { flock($f, LOCK_UN); fclose($f); } }
        }
    }

    private static function pasta(): string { return defined('CF_DATA_DIR') && is_dir(CF_DATA_DIR) ? CF_DATA_DIR : sys_get_temp_dir(); }

    /**
     * Tamanho de página + ordem, em rodízio de 164 combinações: duas leituras seguidas da lista nunca são idênticas,
     * então vêm sempre do Omie (a repetida em <60 s viria do cache, com dados velhos). NÃO usar filtro de data para
     * isso: testado em 24/12/2026, filtrar_por_emissao_ate com data distante esconde títulos.
     */
    private static function variacao(): array
    {
        $n = random_int(0, 163);
        if ($f = @fopen(self::pasta() . '/ap-rodizio', 'c+')) {
            if (flock($f, LOCK_EX)) { $n = ((int)stream_get_contents($f) + 1) % 164; ftruncate($f, 0); rewind($f); fwrite($f, (string)$n); fflush($f); flock($f, LOCK_UN); }
            fclose($f);
        }
        return ['registros_por_pagina' => 60 + $n % 41, 'ordenar_por' => intdiv($n, 41) % 2 ? 'CODIGO' : 'DATA_VENCIMENTO', 'ordem_descrescente' => intdiv($n, 82) ? 'S' : 'N'];
    }

    /* ---------------- leitura ---------------- */

    /** títulos pendentes de uma empresa, prontos para a tela */
    public static function pendentes(PDO $pdo, string $emp): array
    {
        $brutos = []; $pag = 1; $var = self::variacao();
        do {
            $r = self::listar($emp, ['pagina' => $pag, 'filtrar_pendente_aprovacao' => 'S', 'exibir_obs' => 'S'] + $var, true);
            foreach ($r['conta_pagar_cadastro'] ?? [] as $x) $brutos[] = $x;
            $tot = (int)($r['total_de_paginas'] ?? 1); $pag++;
        } while ($pag <= $tot && $pag <= 30);
        // esconde o que acabou de ser decidido aqui (o Omie pode levar alguns segundos para tirar da lista)
        $st = $pdo->prepare("SELECT omie_id FROM ap_decisoes WHERE empresa = ? AND status = 'ok' AND quando > NOW() - INTERVAL " . self::RECENTE . ' SECOND');
        $st->execute([$emp]);
        $ja = array_flip(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)));
        $cat = null; $aviso = '';
        try { $cat = AoCache::catalogo($emp); }
        catch (Throwable $e) { $aviso = 'Os nomes de categoria, conta e departamento não carregaram (' . $e->getMessage() . '). Os códigos aparecem no lugar; toque em Atualizar daqui a 1 minuto.'; }
        $forn = self::nomesGuardados($pdo, $emp);
        $out = [];
        foreach ($brutos as $x) {
            $t = self::titulo($emp, $x, $cat);
            if (isset($ja[$t['id']]) || $t['aprovacao'] !== 'PENDENTE') continue;
            $t['fornecedor'] = $forn[(string)$t['forn']] ?? null;
            $out[] = $t;
        }
        self::anteriores($pdo, $emp, $out);
        return ['titulos' => $out, 'aviso' => $aviso];
    }

    /** título que já foi decidido aqui e voltou para aprovação: quem decidiu, motivo e o que mudou desde então */
    private static function anteriores(PDO $pdo, string $emp, array &$ts): void
    {
        foreach (array_chunk(array_keys($ts), 200) as $is) {
            $st = $pdo->prepare("SELECT omie_id, acao, motivo, status, titulo, por_nome, DATE_FORMAT(quando, '%d/%m/%Y') AS dia FROM ap_decisoes
                WHERE empresa = ? AND status <> 'erro' AND omie_id IN (" . implode(',', array_fill(0, count($is), '?')) . ') ORDER BY id');
            $st->execute(array_merge([$emp], array_map(fn($i) => (int)$ts[$i]['id'], $is)));
            $ult = [];
            foreach ($st->fetchAll() as $d) $ult[(string)$d['omie_id']] = $d;
            foreach ($is as $i) {
                if (!$d = $ult[$ts[$i]['id']] ?? null) continue;
                $velho = json_decode((string)$d['titulo'], true);
                $ts[$i]['anterior'] = ['acao' => $d['acao'], 'motivo' => $d['motivo'], 'certa' => $d['status'] === 'ok', 'por' => $d['por_nome'], 'dia' => $d['dia'],
                    'mudou' => is_array($velho) ? self::diferencas(self::titulo($emp, $velho, null), $ts[$i]) : null];
            }
        }
    }

    /** @return string[] o que mudou no título, em palavras */
    private static function diferencas(array $a, array $b): array
    {
        $o = []; $rs = fn(float $v): string => 'R$ ' . number_format($v, 2, ',', '.');
        if (abs($a['valor'] - $b['valor']) > 0.004) $o[] = 'valor, de ' . $rs($a['valor']) . ' para ' . $rs($b['valor']);
        elseif (abs($a['liquido'] - $b['liquido']) > 0.004) $o[] = 'impostos retidos';
        foreach (['venc' => 'vencimento', 'prev' => 'previsão'] as $k => $r) if ($a[$k] !== $b[$k]) $o[] = "$r, de {$a[$k]} para {$b[$k]}";
        foreach (['forn' => 'fornecedor', 'cc' => 'conta de saída', 'nf' => 'nota fiscal', 'obs' => 'observação'] as $k => $r) if ($a[$k] !== $b[$k]) $o[] = $r;
        if (array_column($a['categorias'], 'cod') !== array_column($b['categorias'], 'cod')) $o[] = 'categoria';
        if (json_encode($a['departamentos']) !== json_encode($b['departamentos'])) $o[] = 'departamento';
        $p = fn(array $t): array => array_intersect_key($t['pagamento'], array_flip(['tipo', 'chave', 'barras', 'banco', 'agencia', 'conta', 'titular_doc']));
        if ($p($a) != $p($b)) $o[] = 'forma de pagamento';
        return $o;
    }

    /** lista vazia pode vir como resposta normal ou como erro "não existem registros" */
    private static function listar(string $emp, array $p, bool $fresco): array
    {
        try { return self::omie($emp, self::PATH, 'ListarContasPagar', $p, $fresco); }
        catch (RuntimeException $e) {
            if (preg_match('/n[ãa]o existem registros|Client-5113/iu', $e->getMessage())) return ['conta_pagar_cadastro' => [], 'total_de_paginas' => 0];
            throw $e;
        }
    }

    private static function nomesGuardados(PDO $pdo, string $emp): array
    {
        try {
            $st = $pdo->prepare('SELECT codigo_omie, razao_social, nome_fantasia, cnpj_cpf FROM ro_fornecedores WHERE conta = ?'); $st->execute([$emp]);
            $m = [];
            foreach ($st->fetchAll() as $f) if (trim($f['razao_social'] . $f['nome_fantasia']) !== '') $m[(string)$f['codigo_omie']] = ['nome' => trim($f['razao_social']) ?: $f['nome_fantasia'], 'fantasia' => $f['nome_fantasia'], 'doc' => $f['cnpj_cpf']];
            return $m;
        } catch (Throwable $e) { return []; }
    }

    /** título do Omie → formato da tela */
    public static function titulo(string $emp, array $x, ?array $cat): array
    {
        $s = fn(string $k): string => trim((string)($x[$k] ?? ''));
        $b = $x['cnab_integracao_bancaria'] ?? [];
        $info = $x['info'] ?? [];
        $nome = fn(string $g, string $cod): string => $cod === '' || $cod === '0' ? '' : (string)($cat[$g][$cod]['d'] ?? $cod);
        $cats = [];
        foreach ($x['categorias'] ?? [] as $c) $cats[] = ['nome' => $nome('cat', (string)$c['codigo_categoria']), 'cod' => (string)$c['codigo_categoria'], 'valor' => (float)($c['valor'] ?? 0), 'perc' => (float)($c['percentual'] ?? 0)];
        if (!$cats && $s('codigo_categoria') !== '') $cats[] = ['nome' => $nome('cat', $s('codigo_categoria')), 'cod' => $s('codigo_categoria'), 'valor' => (float)($x['valor_documento'] ?? 0), 'perc' => 100.0];
        $deps = [];
        foreach ($x['distribuicao'] ?? [] as $d) $deps[] = ['nome' => trim((string)($d['cDesDep'] ?? '')) ?: $nome('deps', (string)($d['cCodDep'] ?? '')), 'valor' => (float)($d['nValDep'] ?? 0), 'perc' => (float)($d['nPerDep'] ?? 0)];
        $ret = []; $totRet = 0.0;
        foreach (['iss' => 'ISS', 'ir' => 'IR', 'inss' => 'INSS', 'pis' => 'PIS', 'cofins' => 'COFINS', 'csll' => 'CSLL'] as $k => $rot) {
            $v = (float)($x['valor_' . $k] ?? 0);
            if ($v > 0) { $r = ($x['retem_' . $k] ?? 'N') === 'S'; $ret[] = ['nome' => $rot, 'valor' => $v, 'retido' => $r]; if ($r) $totRet += $v; }
        }
        $t = [
            'emp' => $emp, 'id' => (string)($x['codigo_lancamento_omie'] ?? ''), 'ci' => $s('codigo_lancamento_integracao'), 'forn' => (string)($x['codigo_cliente_fornecedor'] ?? ''),
            'valor' => round((float)($x['valor_documento'] ?? 0), 2), 'retencoes' => $ret, 'liquido' => round((float)($x['valor_documento'] ?? 0) - $totRet, 2),
            'venc' => $s('data_vencimento'), 'prev' => $s('data_previsao'), 'emis' => $s('data_emissao'), 'reg' => $s('data_entrada'), 'situacao' => $s('status_titulo'),
            'categorias' => $cats, 'departamentos' => $deps, 'cc' => $s('id_conta_corrente'), 'conta' => $nome('cc', $s('id_conta_corrente')), 'projeto' => $nome('proj', $s('codigo_projeto')),
            'nf' => $s('numero_documento_fiscal'), 'doc' => $s('numero_documento'), 'parcela' => $s('numero_parcela'), 'obs' => $s('observacao'),
            'pagamento' => self::formaPagamento($b, $s('codigo_barras_ficha_compensacao')),
            'incluido' => trim((string)($info['dInc'] ?? '') . ' ' . substr((string)($info['hInc'] ?? ''), 0, 5)),
            'alterado' => trim((string)($info['dAlt'] ?? '') . ' ' . substr((string)($info['hAlt'] ?? ''), 0, 5)),
            'aprovacao' => $s('status_aprovacao'),
        ];
        $t['marca'] = self::marca($t);
        return $t;
    }

    private static function formaPagamento(array $b, string $barras): array
    {
        $s = fn(string $k): string => trim((string)($b[$k] ?? ''));
        $forma = $s('codigo_forma_pagamento');
        $o = ['tipo' => 'nenhuma', 'rotulo' => 'Forma não informada', 'chave' => '', 'barras' => $s('codigo_barras_boleto') ?: $barras, 'banco' => '', 'agencia' => '', 'conta' => '',
              'titular' => $s('nome_transferencia'), 'titular_doc' => $s('cpf_cnpj_transferencia'), 'juros' => (float)($b['juros_boleto'] ?? 0), 'multa' => (float)($b['multa_boleto'] ?? 0)];
        if ($forma === 'BOL' || ($forma === '' && $o['barras'] !== '')) return ['tipo' => 'boleto', 'rotulo' => 'Boleto'] + $o;
        if ($forma === 'PIX') return ['tipo' => 'pix', 'rotulo' => 'Pix QR Code', 'chave' => $s('pix_qrcode')] + $o;
        if ($forma === 'TRA' && $s('finalidade_transferencia') === '01.3') return ['tipo' => 'pix', 'rotulo' => 'Pix', 'chave' => $s('pix_qrcode')] + $o;
        if ($forma === 'TRA') return ['tipo' => 'transferencia', 'rotulo' => 'Transferência', 'banco' => $s('banco_transferencia'), 'agencia' => $s('agencia_transferencia'), 'conta' => $s('conta_corrente_transferencia')] + $o;
        if ($forma !== '') $o['rotulo'] = $forma;
        return $o;
    }

    /** resumo do que a pessoa viu; se mudar no Omie, a decisão não vale mais */
    private static function marca(array $t): string
    {
        $p = $t['pagamento'];
        return md5(json_encode([$t['id'], $t['forn'], number_format($t['valor'], 2, '.', ''), number_format($t['liquido'], 2, '.', ''), $t['venc'], $t['prev'], $t['obs'], $t['nf'], $t['cc'], array_map(fn($c) => [$c['cod'], $c['valor']], $t['categorias']), array_map(fn($d) => [$d['nome'], $d['valor']], $t['departamentos']),
            $p['tipo'], $p['chave'], $p['barras'], $p['banco'], $p['agencia'], $p['conta'], $p['titular_doc']]));
    }

    /* ---------------- detalhes de um título ---------------- */

    /** fornecedor completo, anexos, histórico com o fornecedor, venda ligada e alertas */
    public static function detalhe(PDO $pdo, string $emp, array $t): array
    {
        $falhas = []; $f = null; $anexos = []; $hist = null;
        try {
            $c = self::omie($emp, 'geral/clientes/', 'ConsultarCliente', ['codigo_cliente_omie' => (int)$t['forn']]);
            $g = fn(string $k): string => trim((string)($c[$k] ?? ''));
            $f = ['nome' => $g('razao_social') ?: $g('nome_fantasia'), 'fantasia' => $g('nome_fantasia'), 'doc' => $g('cnpj_cpf'), 'email' => $g('email'),
                  'fone' => trim($g('telefone1_ddd') . ' ' . $g('telefone1_numero')), 'cidade' => $g('cidade'), 'desde' => (string)($c['info']['dInc'] ?? ''), 'chave' => trim((string)($c['dadosBancarios']['cChavePix'] ?? ''))];
            self::guardarNome($pdo, $emp, (int)$t['forn'], $c);
        } catch (Throwable $e) { $falhas[] = 'cadastro do fornecedor: ' . $e->getMessage(); }
        try {
            $r = self::omie($emp, 'geral/anexo/', 'ListarAnexo', ['nPagina' => 1, 'nRegPorPagina' => 50, 'nId' => (int)$t['id'], 'cTabela' => 'conta-pagar']);
            foreach ($r['listaAnexos'] ?? [] as $a) $anexos[] = ['id' => (string)$a['nIdAnexo'], 'nome' => (string)$a['cNomeArquivo'], 'em' => (string)($a['info']['dInc'] ?? '')];
        } catch (Throwable $e) { $falhas[] = 'anexos: ' . $e->getMessage(); }
        try { $hist = self::historico($emp, $t); } catch (Throwable $e) { $falhas[] = 'histórico do fornecedor: ' . $e->getMessage(); }
        return ['fornecedor' => $f, 'anexos' => $anexos, 'historico' => $hist, 'venda' => self::venda($pdo, $t), 'alertas' => self::alertas($t, $f, $hist), 'falhas' => $falhas];
    }

    private static function guardarNome(PDO $pdo, string $emp, int $cod, array $c): void
    {
        try {
            $pdo->prepare('INSERT INTO ro_fornecedores (conta, codigo_omie, razao_social, nome_fantasia, cnpj_cpf) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE razao_social = VALUES(razao_social), nome_fantasia = VALUES(nome_fantasia), cnpj_cpf = VALUES(cnpj_cpf)')
                ->execute([$emp, $cod, mb_substr((string)($c['razao_social'] ?? ''), 0, 160), mb_substr((string)($c['nome_fantasia'] ?? ''), 0, 160), mb_substr((string)($c['cnpj_cpf'] ?? ''), 0, 20)]);
        } catch (Throwable $e) { /* só economiza uma consulta na próxima vez */ }
    }

    private static function data(string $br): ?DateTimeImmutable { return DateTimeImmutable::createFromFormat('!d/m/Y', $br) ?: null; }

    /** outros títulos do mesmo fornecedor: últimos pagos, em aberto e possíveis repetidos */
    private static function historico(string $emp, array $t): array
    {
        $itens = []; $pag = 1; $limite = new DateTimeImmutable('-180 days');
        do {
            $r = self::listar($emp, ['pagina' => $pag, 'registros_por_pagina' => 100, 'filtrar_cliente' => (int)$t['forn'], 'ordenar_por' => 'DATA_VENCIMENTO', 'ordem_descrescente' => 'S', 'exibir_obs' => 'S'], false);
            $ult = null;
            foreach ($r['conta_pagar_cadastro'] ?? [] as $x) {
                $ult = self::data((string)($x['data_vencimento'] ?? ''));
                if ((string)$x['codigo_lancamento_omie'] === $t['id'] || str_contains((string)($x['status_titulo'] ?? ''), 'CANCEL')) continue;
                $itens[] = ['id' => (string)$x['codigo_lancamento_omie'], 'valor' => (float)$x['valor_documento'], 'venc' => (string)$x['data_vencimento'], 'situacao' => (string)($x['status_titulo'] ?? ''),
                            'nf' => trim((string)($x['numero_documento_fiscal'] ?? '')), 'parcela' => (string)($x['numero_parcela'] ?? ''), 'obs' => mb_substr(trim((string)($x['observacao'] ?? '')), 0, 160)];
            }
            $tot = (int)($r['total_de_paginas'] ?? 1); $pag++;
        } while ($pag <= $tot && $pag <= 4 && $ult && $ult > $limite);
        $venc = self::data($t['venc']); $rep = []; $pagos = []; $abertos = 0; $valorAberto = 0.0;
        foreach ($itens as $i) {
            $pago = str_starts_with($i['situacao'], 'PAG');
            if ($pago) { if (count($pagos) < 5) $pagos[] = $i; } else { $abertos++; $valorAberto += $i['valor']; }
            $d = self::data($i['venc']);
            $perto = $venc && $d && abs((int)$venc->diff($d)->format('%r%a')) <= 15;
            $mesmaNf = $t['nf'] !== '' && $i['nf'] === $t['nf'] && $i['parcela'] === $t['parcela'];
            if (abs($i['valor'] - $t['valor']) < 0.005 && ($perto || $mesmaNf) && count($rep) < 5) $rep[] = $i;
        }
        return ['pagos' => $pagos, 'abertos' => $abertos, 'valor_aberto' => round($valorAberto, 2), 'repetidos' => $rep, 'primeiro' => !$pagos];
    }

    /** venda que deu origem ao título (Capa Financeira) */
    private static function venda(PDO $pdo, array $t): ?array
    {
        $campos = 'c.cod, c.cliente, c.construtora, c.bairro, c.unidade, c.data_venda, c.vgv';
        try {
            $st = $pdo->prepare("SELECT $campos, l.funcao, l.funcao_raw FROM cf_envios_omie e JOIN cf_lancamentos l ON l.id = e.lancamento_id JOIN cf_capas c ON c.id = l.capa_id
                                 WHERE e.empresa = ? AND e.omie_id = ? AND e.tipo = 'P' AND e.acao = 'incluir' AND e.status = 'ok' ORDER BY e.id DESC LIMIT 1");
            $st->execute([$t['emp'], $t['id']]);
            if ($v = $st->fetch()) return self::vendaTela($v, (string)($v['funcao'] ?: $v['funcao_raw']));
            // importado por planilha: pelo código da venda, só quando ele aponta para uma única venda
            if (!preg_match('/^(\d{2,6})-P\d+$/', $t['ci'] ?: $t['doc'], $m)) return null;
            $st = $pdo->prepare("SELECT $campos FROM cf_capas c WHERE c.cod = ? AND c.status = 'confirmada' ORDER BY c.id DESC"); $st->execute([$m[1]]);
            $vs = $st->fetchAll();
            return $vs && count(array_unique(array_column($vs, 'cliente'))) === 1 ? self::vendaTela($vs[0], '') : null;
        } catch (Throwable $e) { return null; }
    }
    private static function vendaTela(array $v, string $funcao): array
    {
        return ['cod' => (string)$v['cod'], 'cliente' => (string)$v['cliente'], 'construtora' => (string)$v['construtora'], 'imovel' => trim($v['unidade'] . ($v['bairro'] ? ' · ' . $v['bairro'] : ''), ' ·'),
                'data' => $v['data_venda'] ? OmieApi::br((string)$v['data_venda']) : '', 'vgv' => $v['vgv'] !== null ? (float)$v['vgv'] : null, 'funcao' => $funcao];
    }

    private static function alertas(array $t, ?array $f, ?array $h): array
    {
        $a = []; $p = $t['pagamento']; $dig = fn(string $s): string => preg_replace('/\D+/', '', $s) ?? '';
        if ($h) foreach ($h['repetidos'] as $r) $a[] = 'Possível pagamento repetido: outro título deste fornecedor com o mesmo valor, vencimento ' . $r['venc'] . ', situação ' . mb_strtolower($r['situacao']) . '.';
        if ($f && in_array($p['tipo'], ['pix', 'transferencia'], true) && $dig($p['titular_doc']) !== '' && $dig($f['doc']) !== '' && $dig($p['titular_doc']) !== $dig($f['doc']))
            $a[] = 'O dinheiro vai para outro titular: ' . ($p['titular'] ?: 'sem nome') . ' (' . $p['titular_doc'] . '), diferente do fornecedor.';
        if (preg_match('/^(PAG|CANCEL)/', $t['situacao'])) $a[] = 'Atenção: no Omie este título já consta como ' . mb_strtolower($t['situacao']) . '.';
        if ($h && $h['primeiro']) $a[] = 'Nenhum pagamento anterior encontrado para este fornecedor.';
        return $a;
    }

    /** link temporário do Omie para abrir um anexo */
    public static function linkAnexo(string $emp, int $id, int $anexo): string
    {
        $r = self::omie($emp, 'geral/anexo/', 'ObterAnexo', ['nId' => $id, 'cTabela' => 'conta-pagar', 'nIdAnexo' => $anexo]);
        $l = html_entity_decode((string)($r['cLinkDownload'] ?? '')); $host = (string)parse_url($l, PHP_URL_HOST);
        if (!str_starts_with($l, 'https://') || !($host === 'omie.com.br' || str_ends_with($host, '.omie.com.br'))) throw new ApErro('O Omie não devolveu o link deste anexo. Abra o título no Omie para ver o arquivo.');
        return $l;
    }

    /* ---------------- decisão ---------------- */

    /** @return array{status: string, msg: string} */
    public static function decidir(PDO $pdo, array $u, string $emp, int $id, string $acao, string $motivo, string $marca): array
    {
        if (!in_array($acao, ['aprovar', 'reprovar'], true)) throw new ApErro('Ação desconhecida. Recarregue a página e tente de novo.');
        $motivo = trim($motivo);
        if ($acao === 'reprovar' && mb_strlen($motivo) < 3) throw new ApErro('Escreva o motivo da reprovação para o financeiro saber o que corrigir.');
        try { $pdo->exec('SET SESSION wait_timeout = 600'); } catch (Throwable $e) {}   // o Omie pode demorar mais que o limite do banco
        $trava = "ap-$emp-$id";
        $st = $pdo->prepare('SELECT GET_LOCK(?, 0)'); $st->execute([$trava]);
        if ((int)$st->fetchColumn() !== 1) throw new ApErro('Este título já está sendo decidido em outra tela. Aguarde alguns segundos e atualize a lista.');
        try {
            $st = $pdo->prepare("SELECT acao, por_nome FROM ap_decisoes WHERE empresa = ? AND omie_id = ? AND status = 'ok' AND quando > NOW() - INTERVAL " . self::RECENTE . ' SECOND ORDER BY id DESC LIMIT 1');
            $st->execute([$emp, $id]);
            if ($r = $st->fetch()) throw new ApErro('Este título acabou de ser ' . ($r['acao'] === 'aprovar' ? 'aprovado' : 'reprovado') . ' por ' . $r['por_nome'] . '. Nada foi enviado agora. Atualize a lista.');
            try { $x = self::reler($emp, $id); }
            catch (RuntimeException $e) { throw new ApErro('Não consegui conferir este título no Omie antes de decidir (' . self::limpo($e->getMessage()) . '). Nada foi enviado. Aguarde 1 minuto e tente de novo.'); }
            $t = $x ? self::titulo($emp, $x, null) : null;
            if (!$t || $t['aprovacao'] !== 'PENDENTE') throw new ApErro('Este título não está mais em aprovação no Omie: alguém já decidiu ou a solicitação foi cancelada. Nada foi enviado. Atualize a lista.');
            if (!hash_equals($t['marca'], $marca)) throw new ApErro('Este título foi alterado no Omie depois que você abriu a lista. Nada foi enviado. Atualize a lista e confira os dados novos antes de decidir.');
            $nome = self::nomesGuardados($pdo, $emp)[$t['forn']]['nome'] ?? '';
            if ($nome === '') try { $c = self::omie($emp, 'geral/clientes/', 'ConsultarCliente', ['codigo_cliente_omie' => (int)$t['forn']]); $nome = trim((string)($c['razao_social'] ?? '')); } catch (Throwable $e) {}
            $pdo->prepare('INSERT INTO ap_decisoes (empresa, omie_id, acao, motivo, fornecedor, valor, vencimento, titulo, por, por_nome) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$emp, $id, $acao, mb_substr($motivo, 0, 500), mb_substr($nome, 0, 200), $t['valor'], $t['venc'], json_encode($x, JSON_UNESCAPED_UNICODE), $u['id'], $u['nome']]);
            $did = (int)$pdo->lastInsertId();
            $erro = '';
            try {
                $r = self::omie($emp, self::PATH, $acao === 'aprovar' ? 'AprovarPagamento' : 'ReprovarPagamento', ['codigo_lancamento_omie' => $id]);
                if ((string)($r['codigo_status'] ?? '0') !== '0') $erro = (string)($r['descricao_status'] ?? 'recusado sem explicação');
            } catch (Throwable $e) { $erro = self::limpo($e->getMessage()); }
            // confere sempre: numa queda de conexão o Omie pode ter gravado mesmo sem responder
            $quer = $acao === 'aprovar' ? 'APROVADO' : 'REPROVADO'; $ficou = ''; $c = []; usleep(1200000);
            try { $c = self::omie($emp, self::PATH, 'ConsultarContaPagar', ['codigo_lancamento_omie' => $id], true); $ficou = trim((string)($c['status_aprovacao'] ?? '')); } catch (Throwable $e) {}
            $feito = $acao === 'aprovar' ? 'aprovado' : 'reprovado';
            // aceito pelo Omie, mas o status não é o esperado: vale se o título saiu mesmo da lista de pendentes
            // (o Omie.CASH pode não usar o status APROVADO) e se não ficou com a decisão contrária
            $contra = $acao === 'aprovar' ? 'REPROVADO' : 'APROVADO';
            if ($ficou !== $quer && $ficou !== $contra && $erro === '') try { if (self::reler($emp, $id) === null) $ficou = $quer; } catch (Throwable $e) {}
            if ($ficou === $quer) $res = ['status' => 'ok', 'msg' => $acao === 'reprovar' ? 'Reprovado no Omie.' : (self::pago($c) ? 'Aprovado. O Omie já mostra este título como pago.' : 'Aprovado. ' . self::faltaPagar($emp, $c))];
            elseif ($erro !== '' && $ficou === 'PENDENTE') $res = ['status' => 'erro', 'msg' => 'O Omie não gravou a decisão: ' . $erro . '. O título continua em aprovação; tente de novo em 5 minutos ou decida pela tela do Omie.'];
            elseif ($erro === '') $res = ['status' => 'sem_confirmacao', 'msg' => "O Omie aceitou a decisão, mas a conferência ainda não mostrou o título como $feito. Confira no Omie em 1 minuto."];
            else $res = ['status' => 'sem_confirmacao', 'msg' => 'Não deu para saber se o Omie gravou a decisão (' . $erro . '). Confira este título no Omie antes de decidir de novo.'];
            // a decisão já está no Omie: uma falha do banco aqui não pode virar mensagem de erro na tela
            try { $pdo->prepare('UPDATE ap_decisoes SET status = ?, msg = ? WHERE id = ?')->execute([$res['status'], $res['msg'], $did]); } catch (Throwable $e) { error_log('aprovacoes: decisão ' . $did . ' sem registro final: ' . $e->getMessage()); }
            return $res;
        } finally { try { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$trava]); } catch (Throwable $e) {} }
    }

    private static function limpo(string $m): string { return trim((string)preg_replace(['/^Omie: (ERROR: )?/', '/\s*\[SOAP-ENV:[^\]]*\]/', '/\.$/'], '', $m)); }

    /* ---------------- depois de aprovado ---------------- */

    private static function pago(array $x): bool { return trim((string)($x['status_titulo'] ?? '')) === 'PAGO'; }

    private static function faltaPagar(string $emp, array $x): string
    {
        $conta = '';
        try { $cc = (string)($x['id_conta_corrente'] ?? ''); $conta = (string)(AoCache::catalogo($emp)['cc'][$cc]['d'] ?? ''); } catch (Throwable $e) {}
        return preg_match('/omie\W*cash/i', $conta) ? 'Falta pagar no Omie com o código.' : 'Falta pagar e registrar o pagamento no Omie.';
    }

    /** aprovados pelo portal que ainda não têm desfecho (a última decisão de cada título) */
    public static function acompanhar(PDO $pdo): array
    {
        return $pdo->query("SELECT d.id, d.empresa, d.fornecedor FROM ap_decisoes d
            JOIN (SELECT MAX(id) AS id FROM ap_decisoes WHERE status IN ('ok','sem_confirmacao') OR (status = 'enviando' AND quando < NOW() - INTERVAL 5 MINUTE) GROUP BY empresa, omie_id) u ON u.id = d.id
            WHERE d.acao = 'aprovar' AND d.desfecho = '' ORDER BY d.id LIMIT 300")->fetchAll();
    }

    /** situação atual de um aprovado: null = não falta mais pagar */
    public static function situacao(PDO $pdo, int $did): ?array
    {
        $st = $pdo->prepare("SELECT *, DATE_FORMAT(quando, '%d/%m/%Y %H:%i') AS em, (quando < NOW() - INTERVAL 3 MINUTE) AS antiga, (quando > NOW() - INTERVAL " . self::RECENTE . " SECOND) AS recente FROM ap_decisoes WHERE id = ? AND acao = 'aprovar'"); $st->execute([$did]);
        $d = $st->fetch();
        if (!$d) throw new ApErro('Esta aprovação não foi encontrada no portal. Recarregue a página.');
        $fim = function (string $v) use ($pdo, $did) { $pdo->prepare('UPDATE ap_decisoes SET desfecho = ? WHERE id = ?')->execute([$v, $did]); return null; };
        $emp = (string)$d['empresa'];
        if ($d['recente'] && $d['status'] !== 'ok') return null;
        // acabou de ser conferido na decisão: consultar de novo em menos de 1 min o Omie recusa
        if ($d['recente']) $x = ['status_aprovacao' => 'APROVADO'] + (json_decode((string)$d['titulo'], true) ?: []);
        else try { $x = self::omie($emp, self::PATH, 'ConsultarContaPagar', ['codigo_lancamento_omie' => (int)$d['omie_id']], true); }
        catch (RuntimeException $e) {
            if (preg_match('/n[ãa]o cadastrad|Client-10[35]\b/iu', $e->getMessage())) return $fim('excluido');   // não consulta de novo um título que não existe
            throw $e;
        }
        if (self::pago($x)) return $fim('pago');
        if (str_contains((string)($x['status_titulo'] ?? ''), 'CANCEL')) return $fim('cancelado');
        // só sai da lista com um status que contradiz a aprovação; qualquer outro sem pagamento continua aparecendo
        // (nos primeiros minutos o Omie ainda pode mostrar o status antigo: não mostra, mas também não encerra)
        if (in_array(trim((string)($x['status_aprovacao'] ?? '')), ['REPROVADO', 'PENDENTE'], true)) return $d['antiga'] ? $fim('saiu') : null;
        $cat = null; try { $cat = AoCache::catalogo($emp); } catch (Throwable $e) {}
        $t = self::titulo($emp, $x, $cat);
        return ['fornecedor' => $d['fornecedor'], 'por' => $d['por_nome'], 'em' => $d['em'], 'falta' => self::faltaPagar($emp, $x)] + $t;
    }

    /** título lido agora, entre os pendentes (ver variacao) */
    private static function reler(string $emp, int $id): ?array
    {
        $var = self::variacao(); $pag = 1;
        do {
            $r = self::listar($emp, ['pagina' => $pag, 'filtrar_pendente_aprovacao' => 'S', 'exibir_obs' => 'S'] + $var, true);
            foreach ($r['conta_pagar_cadastro'] ?? [] as $x) if ((int)$x['codigo_lancamento_omie'] === $id) return $x;
            $tot = (int)($r['total_de_paginas'] ?? 1); $pag++;
        } while ($pag <= $tot && $pag <= 40);
        return null;
    }
}
