<?php
/* =====================================================================
   capa-financeira/lib/OmieEnvio.php — envio dos lançamentos confirmados
   direto para o Omie pela API (alternativa à planilha de importação).

   - catalogo():  cadastros da empresa no Omie (contas correntes, categorias,
                  departamentos, projetos) com cache em cf_config (6 h).
   - conferir():  monta o pedido (IncluirContaPagar/Receber) e lista erros
                  (bloqueiam a linha) e avisos — espelha as recusas que a
                  importação por planilha faria, antes de enviar.
   - enviar():    inclui o título, confere de volta (Consultar) e grava o
                  log em cf_envios_omie.
   - excluir():   consulta o status; se já baixado não exclui; senão
                  ExcluirContaPagar/Receber e log.
   Chave de tudo: codigo_lancamento_integracao = nosso código (1375-P001).
   ===================================================================== */
declare(strict_types=1);

/** o orçamento de tempo acabou no meio de uma lista grande; a próxima requisição continua de onde parou */
class OmieContinuar extends RuntimeException {}

final class OmieEnvio
{
    public const CACHE_SEG = 6 * 3600;

    /* ---------------- catálogo (cadastros do Omie) ---------------- */

    /** @return array{contas: array<string,int>, categorias: array<string,array>, departamentos: array<string,string>, projetos: array<string,int>, quando: int} */
    public static function catalogo(string $empresa, bool $forcar = false): array
    {
        $chave = 'omie_catalogo_' . $empresa;
        $c = cf_config($chave, null);
        if (!$forcar && is_array($c) && (time() - (int)($c['quando'] ?? 0)) < self::CACHE_SEG) return $c;
        $cat = ['contas' => [], 'contas_info' => [], 'categorias' => [], 'departamentos' => [], 'projetos' => [], 'quando' => time()];
        foreach (self::paginar($empresa, 'geral/contacorrente/', 'ListarContasCorrentes', 'ListarContasCorrentes') as $x) {
            $cat['contas'][CapaParser::key((string)$x['descricao'])] = (int)$x['nCodCC'];
            $cat['contas_info'][(int)$x['nCodCC']] = ['nome' => $x['descricao'], 'banco' => (string)($x['codigo_banco'] ?? ''), 'tipo' => (string)($x['tipo'] ?? '')];
        }
        foreach (self::paginar($empresa, 'geral/categorias/', 'ListarCategorias', 'categoria_cadastro') as $x) {
            $cat['categorias'][(string)$x['codigo']] = ['descricao' => $x['descricao'], 'lancavel' => ($x['totalizadora'] ?? 'N') !== 'S' && ($x['conta_inativa'] ?? 'N') !== 'S' && ($x['nao_exibir'] ?? 'N') !== 'S',
                                                        'despesa' => ($x['conta_despesa'] ?? '') === 'S', 'receita' => ($x['conta_receita'] ?? '') === 'S'];
        }
        foreach (self::paginar($empresa, 'geral/departamentos/', 'ListarDepartamentos', 'departamentos') as $x) {
            if (($x['inativo'] ?? 'N') === 'S') continue;
            $cat['departamentos'][CapaParser::key((string)$x['descricao'])] = (string)$x['codigo'];
        }
        try {
            foreach (self::paginar($empresa, 'geral/projetos/', 'ListarProjetos', 'cadastro') as $x) {
                if (($x['inativo'] ?? 'N') === 'S') continue;
                $cat['projetos'][CapaParser::key((string)$x['nome'])] = (int)$x['codigo'];
            }
        } catch (Throwable $e) { /* empresa sem projetos */ }
        cf_config_set($chave, $cat);
        return $cat;
    }

    /** lançada quando o orçamento de tempo da requisição acabou no meio de uma lista grande: o progresso fica salvo e a próxima requisição continua */
    public static ?float $prazo = null;   // microtime limite desta requisição (null = sem limite)
    private static function paginar(string $empresa, string $path, string $metodo, string $lista, int $porPagina = 100, bool $fresco = false, array $filtro = [], ?string $parcial = null): array
    {
        // o Omie devolve no máximo 100 por página (pede 500, vêm 100): contas a pagar da Vertical = 24 páginas ≈ 35 s.
        // Com $parcial, o progresso fica num arquivo e a leitura pode ser retomada na requisição seguinte (ver OmieContinuar).
        $out = []; $pag = 1; $fp = $parcial ? self::cacheArq($parcial) : null;
        if ($fp && is_file($fp) && (time() - filemtime($fp)) < 900) { $j = json_decode((string)file_get_contents($fp), true); if (is_array($j) && ($j['filtro'] ?? null) === $filtro) { $out = $j['out']; $pag = (int)$j['pag']; } }
        do {
            try { $r = OmieApi::call($empresa, $path, $metodo, ['pagina' => $pag, 'registros_por_pagina' => $porPagina] + $filtro, $fresco); }
            // lista vazia vem como erro "Não existem registros" (5113). Já "Dados do WebService não foram encontrados" (1013) é o serviço
            // do Omie fora do ar (visto em 06/10/2026 no contapagar das 3 empresas ao mesmo tempo) — não é lista vazia, é indisponibilidade.
            catch (RuntimeException $e) { if (preg_match('/n[ãa]o existem registros|Client-5113/iu', $e->getMessage())) break; throw $e; }
            foreach ($r[$lista] ?? [] as $x) $out[] = $x;
            $tot = (int)($r['total_de_paginas'] ?? 1); $pag++;
            if ($pag <= $tot && $fp && self::$prazo !== null && microtime(true) > self::$prazo) {
                @file_put_contents($fp, json_encode(['pag' => $pag, 'filtro' => $filtro, 'out' => $out], JSON_UNESCAPED_UNICODE));
                throw new OmieContinuar("lista $metodo: página " . ($pag - 1) . " de $tot lida — continua na próxima requisição");
            }
        } while ($pag <= $tot && $pag < 200);
        if ($fp && is_file($fp)) @unlink($fp);
        return $out;
    }

    /* ---------------- listas em cache (consultas que NUNCA erram) ----------------
       Regra do Omie: a 10ª requisição consecutiva com erro no mesmo IP+AppKey+Método bloqueia por 30 min — e "erro" inclui
       "Lançamento não cadastrado" / "Não existem registros". Por isso NÃO se consulta título a título nem cliente a cliente:
       carrega-se a lista inteira (sempre sucesso), guarda em cache curto e confere localmente. */
    public const LISTA_CACHE_SEG = 7 * 86400;   // leitura COMPLETA só a cada 7 dias; no meio, atualização incremental (só o que entrou/mudou desde a última) — ver atualizar()
    public const ATUALIZA_SEG = 60;            // não pede atualização incremental mais de uma vez por minuto (REDUNDANT)

    private static function cacheArq(string $nome): string
    {
        $d = (defined('CF_DATA_DIR') ? CF_DATA_DIR : dirname(__DIR__, 3) . '/capa-dados') . '/omie-cache';
        if (!is_dir($d)) @mkdir($d, 0750, true);
        if (!is_dir($d) || !is_writable($d)) { $d = sys_get_temp_dir() . '/portal-omie-cache'; if (!is_dir($d)) @mkdir($d, 0700, true); }
        return $d . '/' . $nome . '.json';
    }
    private static function listaCache(string $nome, callable $carrega, bool $forcar = false): array
    {
        static $mem = [];   // mesma requisição: não decodifica o JSON de novo a cada consulta
        $f = self::cacheArq($nome);
        if (!$forcar && isset($mem[$nome]) && is_file($f) && filemtime($f) === $mem[$nome][0]) return $mem[$nome][1];
        // arquivo do formato antigo (sem _completa) conta como vencido: é lido por inteiro uma vez e daí em diante só incrementalmente
        if (!$forcar && is_file($f) && (time() - filemtime($f)) < self::LISTA_CACHE_SEG) { $j = json_decode((string)file_get_contents($f), true); if (is_array($j) && isset($j['_completa']) && (time() - (int)$j['_completa']) < self::LISTA_CACHE_SEG) { $mem[$nome] = [filemtime($f), $j]; return $j; } }
        $lista = $carrega();
        $lista['_dia'] = date('d/m/Y'); $lista['_completa'] = time();
        @file_put_contents($f, json_encode($lista, JSON_UNESCAPED_UNICODE));
        clearstatcache(true, $f);
        $mem[$nome] = [@filemtime($f), $lista];
        return $lista;
    }
    /** títulos da empresa/tipo indexados pelo código de integração (só os nossos: 1234-P001) */
    public static function titulos(string $empresa, string $tipo, bool $forcar = false): array
    {
        $nome = "titulos-$empresa-$tipo";
        if ($forcar && is_file(self::cacheArq($nome))) return self::atualizarTitulos($empresa, $tipo);   // "forçar" = incremental (a completa leva ~35 s)
        return self::listaCache($nome, function () use ($empresa, $tipo) {
            $out = ['por_codigo' => [], 'por_forn' => []];
            foreach (self::paginar($empresa, self::path($tipo), 'Listar' . ($tipo === 'P' ? 'ContasPagar' : 'ContasReceber'), 'conta_' . ($tipo === 'P' ? 'pagar' : 'receber') . '_cadastro', 100, false, [], "parcial-titulos-$empresa-$tipo") as $t) self::indexarTitulo($out, $t);
            return $out;
        }, $forcar);
    }
    private static function tituloReg(array $t): array
    {
        return ['omie_id' => (int)($t['codigo_lancamento_omie'] ?? 0), 'forn' => (int)($t['codigo_cliente_fornecedor'] ?? 0), 'valor' => (float)($t['valor_documento'] ?? 0),
                'venc' => (string)($t['data_vencimento'] ?? ''), 'status' => (string)($t['status_titulo'] ?? ''), 'pago' => self::baixado($t) ? (float)($t['valor_documento'] ?? 0) : 0.0, 'doc' => (string)($t['numero_documento'] ?? '')];
    }
    private static function indexarTitulo(array &$out, array $t): void
    {
        $ci = (string)($t['codigo_lancamento_integracao'] ?? ''); $reg = self::tituloReg($t);
        if ($ci !== '') $out['por_codigo'][$ci] = $reg;
        // por fornecedor: substitui se o mesmo título já estava (atualização incremental)
        $l = &$out['por_forn'][$reg['forn']]; $l = array_values(array_filter($l ?? [], fn($x) => (int)$x['omie_id'] !== $reg['omie_id'])); $l[] = $reg + ['codigo' => $ci]; unset($l);
    }
    /** atualização incremental da lista de títulos: só o que foi registrado desde a última leitura (com 3 dias de folga). Poucas páginas, segundos. */
    public static function atualizarTitulos(string $empresa, string $tipo): array
    {
        $nome = "titulos-$empresa-$tipo"; $f = self::cacheArq($nome);
        if (!is_file($f) || (time() - (int)(json_decode((string)file_get_contents($f), true)['_completa'] ?? 0)) > self::LISTA_CACHE_SEG) return self::titulos($empresa, $tipo);
        $j = json_decode((string)file_get_contents($f), true); if (!is_array($j)) return self::titulos($empresa, $tipo);
        if ((time() - filemtime($f)) < self::ATUALIZA_SEG) return $j;
        $de = DateTimeImmutable::createFromFormat('d/m/Y', (string)($j['_dia'] ?? '')) ?: new DateTimeImmutable('-7 days');
        $filtro = ['filtrar_por_data_de' => $de->modify('-3 days')->format('d/m/Y'), 'filtrar_por_data_ate' => (new DateTimeImmutable('+1 day'))->format('d/m/Y')];
        foreach (self::paginar($empresa, self::path($tipo), 'Listar' . ($tipo === 'P' ? 'ContasPagar' : 'ContasReceber'), 'conta_' . ($tipo === 'P' ? 'pagar' : 'receber') . '_cadastro', 100, true, $filtro, "parcial-$nome") as $t) self::indexarTitulo($j, $t);
        $j['_dia'] = date('d/m/Y');
        @file_put_contents($f, json_encode($j, JSON_UNESCAPED_UNICODE)); clearstatcache(true, $f);
        return $j;
    }
    /** cadastros de clientes/fornecedores da empresa: por documento (só dígitos) e por nome (key) */
    public static function cadastros(string $empresa, bool $forcar = false): array
    {
        $nome = "cadastros-$empresa";
        if ($forcar && is_file(self::cacheArq($nome))) return self::atualizarCadastros($empresa);   // "forçar" = incremental (a completa leva ~12 s)
        return self::listaCache($nome, function () use ($empresa) {
            $out = ['por_doc' => [], 'por_nome' => []];
            foreach (self::paginar($empresa, 'geral/clientes/', 'ListarClientes', 'clientes_cadastro', 100, false, [], "parcial-cadastros-$empresa") as $c) self::indexarCadastro($out, $c);
            return $out;
        }, $forcar);
    }
    private static function indexarCadastro(array &$out, array $c): void
    {
        $reg = ['codigo_cliente_omie' => (int)$c['codigo_cliente_omie'], 'razao_social' => (string)($c['razao_social'] ?? ''), 'nome_fantasia' => (string)($c['nome_fantasia'] ?? ''),
                'cnpj_cpf' => (string)($c['cnpj_cpf'] ?? ''), 'inativo' => (string)($c['inativo'] ?? 'N'), 'dadosBancarios' => ['cChavePix' => (string)($c['dadosBancarios']['cChavePix'] ?? '')]];
        // atualização: tira a versão anterior do mesmo cadastro (nome/documento podem ter mudado)
        $id = $reg['codigo_cliente_omie'];
        foreach (['por_doc', 'por_nome'] as $ix) foreach ($out[$ix] as $k => $lst) { $n = array_values(array_filter($lst, fn($x) => (int)$x['codigo_cliente_omie'] !== $id)); if ($n) $out[$ix][$k] = $n; else unset($out[$ix][$k]); }
        $dig = preg_replace('/\D+/', '', $reg['cnpj_cpf']);
        if ($dig !== '') $out['por_doc'][$dig][] = $reg;
        foreach (array_unique(array_filter([CapaParser::key($reg['razao_social']), CapaParser::key($reg['nome_fantasia'])])) as $k) $out['por_nome'][$k][] = $reg;
    }
    /** atualização incremental dos cadastros: só os incluídos/alterados desde a última leitura (com 3 dias de folga) */
    public static function atualizarCadastros(string $empresa): array
    {
        $nome = "cadastros-$empresa"; $f = self::cacheArq($nome);
        if (!is_file($f) || (time() - (int)(json_decode((string)file_get_contents($f), true)['_completa'] ?? 0)) > self::LISTA_CACHE_SEG) return self::cadastros($empresa);
        $j = json_decode((string)file_get_contents($f), true); if (!is_array($j)) return self::cadastros($empresa);
        if ((time() - filemtime($f)) < self::ATUALIZA_SEG) return $j;
        $de = DateTimeImmutable::createFromFormat('d/m/Y', (string)($j['_dia'] ?? '')) ?: new DateTimeImmutable('-7 days');
        $filtro = ['filtrar_por_data_de' => $de->modify('-3 days')->format('d/m/Y'), 'filtrar_por_data_ate' => (new DateTimeImmutable('+1 day'))->format('d/m/Y')];
        foreach (self::paginar($empresa, 'geral/clientes/', 'ListarClientes', 'clientes_cadastro', 100, true, $filtro, "parcial-$nome") as $c) self::indexarCadastro($j, $c);
        $j['_dia'] = date('d/m/Y');
        @file_put_contents($f, json_encode($j, JSON_UNESCAPED_UNICODE)); clearstatcache(true, $f);
        return $j;
    }
    /** depois de incluir/excluir um título: atualiza o cache local sem nova chamada */
    public static function lembrarTitulo(string $empresa, string $tipo, string $codigo, ?array $t): void
    {
        $f = self::cacheArq("titulos-$empresa-$tipo"); if (!is_file($f)) return;
        $j = json_decode((string)file_get_contents($f), true); if (!is_array($j)) return;
        if ($t === null) unset($j['por_codigo'][$codigo]);
        else $j['por_codigo'][$codigo] = ['omie_id' => (int)($t['codigo_lancamento_omie'] ?? 0), 'forn' => (int)($t['codigo_cliente_fornecedor'] ?? 0), 'valor' => (float)($t['valor_documento'] ?? 0), 'venc' => (string)($t['data_vencimento'] ?? ''), 'status' => (string)($t['status_titulo'] ?? ''), 'pago' => 0.0, 'doc' => (string)($t['numero_documento'] ?? '')];
        @file_put_contents($f, json_encode($j, JSON_UNESCAPED_UNICODE)); @touch($f, filemtime($f));
    }

    /* ---------------- fornecedor / cliente ---------------- */

    /**
     * Localiza o cadastro no Omie: por CPF/CNPJ (exato) e, se não achar, pelo nome (razão social exata; senão a lista).
     * @return array{status: 'ok'|'so_nome'|'varios'|'nao', cadastro: ?array, msg: string}
     */
    public static function localizarCadastro(string $empresa, string $doc, string $nome, bool $jaAtualizou = false): array
    {
        static $cache = []; static $atualizou = [];
        $dig = preg_replace('/\D+/', '', $doc); if (preg_match('/^0+$/', $dig)) $dig = '';   // "000.000.000-00" não é documento (bate com o "Cliente Consumidor" do Omie)
        $k = $empresa . '|' . $dig . '|' . CapaParser::key($nome);
        if (isset($cache[$k])) return $cache[$k];
        $r = self::localizarNaLista($empresa, $dig, $doc, $nome);
        // não achou? a lista em cache pode ser de antes de o usuário cadastrar no Omie: recarrega a lista UMA vez por requisição
        // (só se o cache tem ≥60 s — repetir a mesma chamada antes disso dá REDUNDANT) e procura de novo
        if (in_array($r['status'], ['nao', 'so_nome'], true) && !$jaAtualizou && empty($atualizou[$empresa])) {
            $f = self::cacheArq("cadastros-$empresa");
            if (!is_file($f) || (time() - filemtime($f)) >= 60) {
                $atualizou[$empresa] = true;
                try { self::cadastros($empresa, true); $cache = []; $r = self::localizarNaLista($empresa, $dig, $doc, $nome); }
                catch (Throwable $e) { $r['msg'] .= ' (não consegui atualizar a lista de cadastros agora: ' . $e->getMessage() . ')'; }
            } else $r['msg'] .= ' — lista de cadastros atualizada há ' . (time() - filemtime($f)) . ' s; se acabou de cadastrar, confira de novo em 1 min';
        }
        return $cache[$k] = $r;
    }

    private static function localizarNaLista(string $empresa, string $dig, string $doc, string $nome): array
    {
        $cad = self::cadastros($empresa); $achou = null;
        if (in_array(strlen($dig), [11, 14], true)) {
            $achou = $cad['por_doc'][$dig][0] ?? null;
            if ($achou) return ['status' => 'ok', 'cadastro' => $achou, 'msg' => 'cadastrado no Omie: ' . ($achou['razao_social'] ?? '') . ' (cód. ' . $achou['codigo_cliente_omie'] . ')'];
        }
        $lista = [];
        if ($nome !== '') {
            $kn = CapaParser::key($nome);
            $lista = $cad['por_nome'][$kn] ?? [];
            if (!$lista) { // parcial: nome contido na razão social (ex.: "MAYKON WYLLYAN" × "MAYKON WYLLYAN DE SOUZA")
                foreach ($cad['por_nome'] as $kk => $regs) if ($kn !== '' && (str_contains($kk, $kn) || str_contains($kn, $kk))) foreach ($regs as $rg) $lista[$rg['codigo_cliente_omie']] = $rg;
                $lista = array_values($lista);
            }
        }
        if (count($lista) === 1) {
            $c = $lista[0]; $cd = (string)($c['cnpj_cpf'] ?? '');
            $r = $dig !== ''
                ? ['status' => 'so_nome', 'cadastro' => $c, 'msg' => "CPF/CNPJ $doc não está no Omie, mas existe cadastro com esse nome: {$c['razao_social']} (cód. {$c['codigo_cliente_omie']}" . ($cd ? ", doc. $cd" : ', sem documento') . ') — confira/corrija o documento no cadastro do Omie']
                : ['status' => 'ok', 'cadastro' => $c, 'msg' => "cadastrado no Omie: {$c['razao_social']} (cód. {$c['codigo_cliente_omie']}" . ($cd ? ", doc. $cd" : ', sem documento') . ')'];
        } elseif (count($lista) > 1) $r = ['status' => 'varios', 'cadastro' => null, 'msg' => count($lista) . ' cadastros com esse nome no Omie — informe o CPF/CNPJ para não dar ambiguidade'];
        else $r = ['status' => 'nao', 'cadastro' => null, 'msg' => 'NÃO encontrado no Omie' . ($dig !== '' ? " (nem pelo documento $doc nem pelo nome \"$nome\")" : " (pelo nome \"$nome\")") . ' — cadastre antes de enviar'];
        return $r;
    }

    /** cadastros parecidos com o termo (nome por palavras, ou documento), a partir da lista em cache — sem consulta que "erra" */
    public static function buscarCadastros(string $empresa, string $termo, int $max = 12): array
    {
        $cad = self::cadastros($empresa); $dig = preg_replace('/\D+/', '', $termo);
        if (in_array(strlen($dig), [11, 14], true) && !empty($cad['por_doc'][$dig])) return array_slice($cad['por_doc'][$dig], 0, $max);
        $toks = array_values(array_filter(preg_split('/\s+/', CapaParser::key($termo)) ?: [], fn($t) => mb_strlen($t) > 2 && !in_array($t, ['LTDA', 'EPP', 'ME', 'EIRELI', 'DE', 'DA', 'DO', 'DOS', 'DAS', 'E'], true)));
        if (!$toks) return [];
        $pont = []; $regs = [];
        foreach ($cad['por_nome'] as $k => $lista) {
            $n = 0; foreach ($toks as $t) if (str_contains($k, $t)) $n++;
            if ($n === 0) continue;
            foreach ($lista as $r) { $id = (int)$r['codigo_cliente_omie']; if (($pont[$id] ?? 0) < $n) { $pont[$id] = $n; $regs[$id] = $r; } }
        }
        arsort($pont);
        return array_map(fn($id) => $regs[$id] + ['pontos' => $pont[$id], 'de' => count($toks)], array_slice(array_keys($pont), 0, $max));
    }

    /**
     * Cadastra cliente/fornecedor no Omie (IncluirCliente) e já o coloca na lista em cache. Recusa documento inválido ou já cadastrado.
     * @return array{cadastro: array, msg: string}
     */
    public static function incluirCadastro(string $empresa, string $nome, string $doc, string $email, mixed $endereco = null): array
    {
        $nome = trim((string)preg_replace('/\s+/', ' ', $nome)); $dig = preg_replace('/\D+/', '', $doc); $email = trim($email);
        if ($nome === '') throw new RuntimeException('informe o nome do cliente');
        if (mb_strlen($nome) > 60) throw new RuntimeException('o nome tem ' . mb_strlen($nome) . ' caracteres — o Omie aceita até 60; abrevie');
        if (!in_array(strlen($dig), [11, 14], true)) throw new RuntimeException('CPF/CNPJ deve ter 11 ou 14 dígitos (veio com ' . strlen($dig) . ')');
        if (!cf_doc_valido($dig)) throw new RuntimeException('CPF/CNPJ inválido (dígito verificador não confere): ' . cf_fmt_doc($dig));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('e-mail inválido: ' . $email);
        $end = cf_endereco_omie($endereco);   // obrigatório: sem endereço o Omie não emite boleto
        $cad = self::cadastros($empresa);
        if (!empty($cad['por_doc'][$dig])) { $j = $cad['por_doc'][$dig][0]; throw new RuntimeException('já existe cadastro no Omie com esse documento: ' . $j['razao_social'] . ' (cód. ' . $j['codigo_cliente_omie'] . ') — use "escolher existente"'); }
        $ped = ['codigo_cliente_integracao' => 'CV' . $dig, 'razao_social' => $nome, 'nome_fantasia' => $nome, 'cnpj_cpf' => cf_fmt_doc($dig), 'pessoa_fisica' => strlen($dig) === 11 ? 'S' : 'N'];
        if ($email !== '') $ped['email'] = $email;
        $ped += $end;
        $r = OmieApi::call($empresa, 'geral/clientes/', 'IncluirCliente', $ped);
        $id = (int)($r['codigo_cliente_omie'] ?? 0);
        if (!$id) throw new RuntimeException('o Omie não devolveu o código do cadastro: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
        $reg = ['codigo_cliente_omie' => $id, 'razao_social' => $nome, 'nome_fantasia' => $nome, 'cnpj_cpf' => cf_fmt_doc($dig), 'inativo' => 'N', 'dadosBancarios' => ['cChavePix' => '']];
        // mesmo padrão de código de integração da área de vendas (OmieCompradores): CV + documento
        // entra na lista em cache sem nova chamada
        $f = self::cacheArq("cadastros-$empresa");
        if (is_file($f) && is_array($j = json_decode((string)file_get_contents($f), true))) {
            $j['por_doc'][$dig][] = $reg; $j['por_nome'][CapaParser::key($nome)][] = $reg;
            @file_put_contents($f, json_encode($j, JSON_UNESCAPED_UNICODE)); @touch($f, filemtime($f) ?: time());
        }
        return ['cadastro' => $reg, 'msg' => 'cadastrado no Omie: ' . $nome . ' (cód. ' . $id . ', ' . cf_fmt_doc($dig) . ')', 'pedido' => $ped];
    }

    private static function listarClientes(string $empresa, array $filtro): array
    {
        try { $r = OmieApi::call($empresa, 'geral/clientes/', 'ListarClientes', ['pagina' => 1, 'registros_por_pagina' => 50, 'apenas_importado_api' => 'N', 'clientesFiltro' => $filtro]); return $r['clientes_cadastro'] ?? []; }
        catch (RuntimeException $e) { if (preg_match('/n[ãa]o existem registros|Client-5113|n[ãa]o (foi )?(encontrad|localizad)/iu', $e->getMessage())) return []; throw $e; }
    }

    /* ---------------- montagem + conferência ---------------- */

    /**
     * Monta o pedido de inclusão e confere tudo o que a importação recusaria.
     * $m = resultado de Exportacao::montar (mesmas regras de negócio da planilha).
     * @return array{pedido: array, erros: string[], avisos: string[], cadastro: ?array}
     */
    public static function conferir(string $empresa, string $tipo, array $l, array $capa, ?array $p, array $emp, array $m, array $opts, array $cat, string $porQuem): array
    {
        $erros = $m['erros']; $avisos = $m['avisos']; $c = $m['cols'];
        $ped = ['codigo_lancamento_integracao' => (string)($l['codigo_integracao'] ?? '')];

        // fornecedor / cliente → código Omie
        $texto = (string)($c['C']['s'] ?? ''); $cadastro = null;
        if ($texto !== '') {
            $dig = preg_replace('/\D+/', '', $texto);
            $doc = in_array(strlen($dig), [11, 14], true) ? $texto : '';
            $nome = $doc !== '' ? ($tipo === 'P' ? (string)($p['razao_social'] ?: $p['nome'] ?? '') : Exportacao::clientePadrao((string)$capa['cliente'])) : $texto;
            $loc = self::localizarCadastro($empresa, $doc, $nome);
            $cadastro = $loc['cadastro'];
            if ($loc['status'] === 'ok') $ped['codigo_cliente_fornecedor'] = (int)$cadastro['codigo_cliente_omie'];
            elseif ($loc['status'] === 'so_nome') { $ped['codigo_cliente_fornecedor'] = (int)$cadastro['codigo_cliente_omie']; $avisos[] = ($tipo === 'P' ? 'fornecedor: ' : 'cliente: ') . $loc['msg']; }
            else $erros[] = ($tipo === 'P' ? 'fornecedor ' : 'cliente ') . $loc['msg'];
            if ($cadastro && ($cadastro['inativo'] ?? 'N') === 'S') $erros[] = 'cadastro inativo no Omie: ' . $cadastro['razao_social'];
        }

        // categoria: só o código; tem que existir e ser lançável
        // (na planilha a categoria vai pelo nome; na API é pelo código — aceita "2.02.91 Nome", "2.02.91" ou só o nome)
        $catTxt = trim((string)($l['categoria'] ?? ''));
        $cod = preg_match('/^(\d+(?:\.\d+)+)/', $catTxt, $mm) ? $mm[1] : '';
        if ($cod === '' || !isset($cat['categorias'][$cod])) {
            $descKey = CapaParser::key($cod !== '' ? trim(substr($catTxt, strlen($cod))) : $catTxt);
            $achados = array_keys(array_filter($cat['categorias'], fn($x) => CapaParser::key((string)$x['descricao']) === $descKey));
            if (count($achados) === 1) $cod = (string)$achados[0];
            elseif (count($achados) > 1) { $erros[] = "categoria \"$catTxt\" existe " . count($achados) . 'x no Omie (' . implode(', ', $achados) . ') — informe o código em Configurações'; $cod = ''; }
        }
        if ($cod === '') { if (!in_array(substr(end($erros) ?: '', 0, 9), ['categoria'], true)) $erros[] = "categoria \"$catTxt\" não existe no Omie desta empresa (nem pelo código nem pelo nome)"; }
        elseif (!isset($cat['categorias'][$cod])) $erros[] = "categoria $cod não existe no Omie desta empresa";
        elseif (!$cat['categorias'][$cod]['lancavel']) $erros[] = "categoria $cod é totalizadora/inativa no Omie — use uma categoria lançável";
        elseif ($tipo === 'P' && $cat['categorias'][$cod]['receita']) $erros[] = "categoria $cod é de receita — conta a pagar precisa de categoria de despesa";
        elseif ($tipo === 'R' && $cat['categorias'][$cod]['despesa']) $erros[] = "categoria $cod é de despesa — conta a receber precisa de categoria de receita";
        else $ped['codigo_categoria'] = $cod;

        // conta corrente → id
        $conta = trim((string)($c['E']['s'] ?? ''));
        if ($conta !== '') {
            $id = $cat['contas'][CapaParser::key($conta)] ?? null;
            if ($id) $ped['id_conta_corrente'] = $id; else $erros[] = "conta corrente \"$conta\" não existe no Omie desta empresa (existem: " . implode(', ', array_column($cat['contas_info'], 'nome')) . ')';
        }

        // valor e datas
        $valor = round((float)($l['valor'] ?? 0), 2);
        if ($valor <= 0) $erros[] = 'valor zerado ou negativo';
        $ped['valor_documento'] = $valor;
        $prev = (string)($l['data_prevista'] ?? '');
        if ($prev !== '') {
            $ano = (int)substr($prev, 0, 4); $hoje = (int)date('Y');
            if ($ano < 2000 || $ano > $hoje + 3) $erros[] = "vencimento com ano $ano — corrija a data prevista na revisão";
            $ped['data_vencimento'] = self::br($prev); $ped['data_previsao'] = self::br($prev);
        }
        if (!empty($c['I']['d'])) { $ped['data_emissao'] = self::br((string)$c['I']['d']); $ae = (int)substr((string)$c['I']['d'], 0, 4); if ($ae < 2000 || $ae > (int)date('Y') + 1) $erros[] = 'data de emissão com ano fora do razoável'; }
        // data de registro: no contas a pagar o campo chama "data_entrada"; no contas a receber, "data_registro" (o Omie recusa campo fora da estrutura)
        if (!empty($c['J']['d'])) $ped[$tipo === 'P' ? 'data_entrada' : 'data_registro'] = self::br((string)$c['J']['d']);

        // documento / NF / parcela
        $ped['numero_documento'] = mb_substr((string)$c['U']['s'], 0, 20);
        if (!empty($c['Y']['s'])) $ped['numero_documento_fiscal'] = mb_substr((string)$c['Y']['s'], 0, 20);
        if ($tipo === 'R' && !empty($l['parcela']) && !empty($l['total_parcelas'])) $ped['numero_parcela'] = sprintf('%03d/%03d', (int)$l['parcela'], (int)$l['total_parcelas']);
        else $ped['numero_parcela'] = '001/001';

        // projeto
        if (!empty($c['H']['s'])) {
            $pid = $cat['projetos'][CapaParser::key((string)$c['H']['s'])] ?? null;
            if ($pid) $ped['codigo_projeto'] = $pid; else $erros[] = 'projeto "' . $c['H']['s'] . '" não existe no Omie';
        }

        // departamento (rateio 100%)
        $depTxt = trim((string)(($tipo === 'P' ? ($c['AX']['s'] ?? '') : ($c['AP']['s'] ?? ''))));
        if ($depTxt !== '') {
            $dcod = $cat['departamentos'][CapaParser::key($depTxt)] ?? null;
            if ($dcod) $ped['distribuicao'] = [['cCodDep' => $dcod, 'cDesDep' => $depTxt, 'nValDep' => $valor, 'nPerDep' => 100]];
            else $erros[] = "departamento \"$depTxt\" (cadastro da pessoa) não existe no Omie — corrija em Pessoas (existem: " . implode(', ', array_slice(array_map(fn($k) => $k, array_keys($cat['departamentos'])), 0, 8)) . '…)';
        }

        // forma de pagamento (Pix) — só contas a pagar
        $pix = trim((string)($l['chave_pix'] ?? ''));
        if ($tipo === 'P' && $pix !== '' && $cadastro) {
            $modo = (string)cf_config('omie_pix_modo', 'TRA');
            if ($modo === 'TRA') $ped['cnab_integracao_bancaria'] = ['codigo_forma_pagamento' => 'TRA', 'finalidade_transferencia' => '01.3', 'pix_qrcode' => $pix,
                'cpf_cnpj_transferencia' => (string)($cadastro['cnpj_cpf'] ?? ''), 'nome_transferencia' => mb_substr((string)($cadastro['razao_social'] ?? ''), 0, 60)];
            elseif ($modo === 'PIX') $ped['cnab_integracao_bancaria'] = ['codigo_forma_pagamento' => 'PIX', 'pix_qrcode' => $pix];
            $pixCad = trim((string)($cadastro['dadosBancarios']['cChavePix'] ?? ''));
            if ($pixCad === '') $avisos[] = 'fornecedor sem chave Pix no cadastro do Omie (a chave vai no título e na observação)';
            elseif (preg_replace('/\D+/', '', $pixCad) !== preg_replace('/\D+/', '', $pix) && mb_strtolower($pixCad) !== mb_strtolower($pix)) $avisos[] = "chave Pix do cadastro no Omie ($pixCad) é diferente da nossa ($pix)";
        }

        // observação: padrão (cliente e construtora primeiro) + Pix + quem enviou por último
        $obs = (string)($c['S']['s'] ?? '');
        if ($tipo === 'P' && $pix !== '') $obs .= ' | PIX: ' . $pix;
        $obs .= ' | ENVIADO POR: ' . mb_strtoupper(self::semAcento($porQuem)) . ' ' . (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('d/m/Y H:i');
        $ped['observacao'] = ltrim($obs, ' |');

        // já existe no Omie? (mesmo código de integração) e possível duplicidade (mesmo doc + vencimento + valor)
        $existente = null;
        if ($ped['codigo_lancamento_integracao'] !== '' && !$erros) {
            $tit = self::titulos($empresa, $tipo); $ex0 = $tit['por_codigo'][$ped['codigo_lancamento_integracao']] ?? null;
            $ex = $ex0 ? ['codigo_lancamento_omie' => $ex0['omie_id'], 'valor_documento' => $ex0['valor'], 'data_vencimento' => $ex0['venc'], 'status_titulo' => $ex0['status']] : null;
            if ($ex) {
                // o código de integração é nosso: se o título já está lá com o mesmo valor e vencimento, é este lançamento (envio anterior
                // que deu erro de comunicação, p.ex.) → não reenvia, vincula. Se difere, é conflito e bloqueia.
                $bate = abs((float)($ex['valor_documento'] ?? 0) - $valor) < 0.005 && (string)($ex['data_vencimento'] ?? '') === ($ped['data_vencimento'] ?? '');
                if ($bate) { $existente = $ex; $avisos[] = 'já existe no Omie com este código (cód. ' . ($ex['codigo_lancamento_omie'] ?? '?') . ', status ' . ($ex['status_titulo'] ?? '?') . ') — será vinculado, não reenviado'; }
                else $erros[] = 'já existe no Omie um título com este código de integração mas com valor/vencimento DIFERENTES (cód. Omie ' . ($ex['codigo_lancamento_omie'] ?? '?') . ', ' . ($ex['valor_documento'] ?? '?') . ' venc. ' . ($ex['data_vencimento'] ?? '?') . ') — confira no Omie';
            } elseif ($cadastro && $prev !== '') {
                foreach ($tit['por_forn'][(int)$cadastro['codigo_cliente_omie']] ?? [] as $t) {
                    if (abs($t['valor'] - $valor) < 0.005 && $t['venc'] === ($ped['data_vencimento'] ?? '')) { $avisos[] = 'possível duplicidade: já há no Omie um título deste ' . ($tipo === 'P' ? 'fornecedor' : 'cliente') . ' com o mesmo valor e vencimento (cód. ' . $t['omie_id'] . ($t['codigo'] ? ', código ' . $t['codigo'] : ($t['doc'] ? ', doc. ' . $t['doc'] : '')) . ')'; break; }
                }
            }
        }
        return ['pedido' => $ped, 'erros' => array_values(array_unique($erros)), 'avisos' => array_values(array_unique($avisos)), 'cadastro' => $cadastro, 'existente' => $existente];
    }

    /* ---------------- duplicata de título lançado à mão (sem código de integração) ---------------- */

    /** observação de um título do Omie. A listagem não traz esse campo, então consulta o título e guarda em arquivo (por empresa/tipo).
        Para no orçamento de tempo da requisição (OmieContinuar) — a próxima continua do cache. null = título não existe mais. */
    public static function observacao(string $empresa, string $tipo, int $omieId): ?string
    {
        static $mem = [];
        $nome = "obs-$empresa-$tipo"; $f = self::cacheArq($nome);
        if (!isset($mem[$nome])) $mem[$nome] = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
        if (array_key_exists((string)$omieId, $mem[$nome])) return $mem[$nome][(string)$omieId];
        if (self::$prazo !== null && microtime(true) > self::$prazo) throw new OmieContinuar('orçamento de tempo');
        $t = self::consultarPorOmieId($empresa, $tipo, $omieId);
        $obs = $t === null ? null : (string)($t['observacao'] ?? '');
        $mem[$nome][(string)$omieId] = $obs;
        @file_put_contents($f, json_encode($mem[$nome], JSON_UNESCAPED_UNICODE), LOCK_EX);
        return $obs;
    }

    /** títulos SEM código de integração (lançados à mão ou por planilha antiga) do mesmo cadastro e mesmo valor, ainda não ligados a
        nenhuma linha do portal. $usados = [omie_id => true] dos títulos que o portal já conhece. */
    public static function manuaisIguais(string $empresa, string $tipo, int $forn, float $valor, array $usados): array
    {
        $out = [];
        foreach (self::titulos($empresa, $tipo)['por_forn'][$forn] ?? [] as $t) {
            if (($t['codigo'] ?? '') !== '' || abs((float)$t['valor'] - $valor) >= 0.005 || isset($usados[(int)$t['omie_id']]) || stripos((string)$t['status'], 'CANCEL') !== false) continue;
            $out[] = $t;
        }
        return $out;
    }

    /**
     * A linha que vamos enviar já está no Omie, lançada à mão?
     *  - cadastro "exclusivo da venda" (comprador nas contas a receber; construtora/terceiro nas a pagar): mesmo valor + vencimento já é duplicata.
     *  - cadastro que se repete entre vendas ($repetivel: pessoa da equipe; construtora pagando as parcelas): mesmo fornecedor/valor/data é
     *    normal (ajuda de custo etc.), então só vale se a OBSERVAÇÃO do título citar o cliente desta capa. Com vencimento diferente só
     *    olha a observação quando a venda já deu sinal de estar no Omie ($sinal).
     * @param string[] $nomes nomes dos compradores da capa
     * @return array{nivel:string,msg:string,titulos:list<array>}|null  nivel = bloqueio | aviso
     */
    public static function duplicataManual(string $empresa, string $tipo, int $forn, float $valor, string $vencBr, array $nomes, bool $repetivel, bool $sinal, array $usados): ?array
    {
        $cands = self::manuaisIguais($empresa, $tipo, $forn, $valor, $usados);
        if (!$cands) return null;
        $iguais = array_values(array_filter($cands, fn($t) => $t['venc'] === $vencBr));
        $outros = array_values(array_filter($cands, fn($t) => $t['venc'] !== $vencBr));
        $chaves = array_values(array_filter(array_map(fn($n) => CapaParser::key((string)$n), $nomes), fn($k) => strlen($k) >= 8));
        $cita = function (array $t) use ($empresa, $tipo, $chaves): bool {
            if (!$chaves) return false;
            $obs = self::observacao($empresa, $tipo, (int)$t['omie_id']);
            if ($obs === null || $obs === '') return false;
            $k = CapaParser::key($obs);
            foreach ($chaves as $c) if (str_contains($k, $c)) return true;
            return false;
        };
        $fmt = fn(array $t, bool $certo, string $porque) => ['omie_id' => (int)$t['omie_id'], 'venc' => (string)$t['venc'], 'valor' => (float)$t['valor'], 'status' => (string)$t['status'], 'certo' => $certo, 'porque' => $porque];
        $quem = $tipo === 'P' ? 'fornecedor' : 'cliente';
        $achados = [];
        if (!$repetivel) {
            foreach ($iguais as $t) $achados[] = $fmt($t, true, "mesmo $quem, valor e vencimento");
            if ($achados) return ['nivel' => 'bloqueio', 'msg' => 'já existe no Omie, lançado à mão (sem código de integração), um título deste ' . $quem . ' com o mesmo valor e vencimento — enviar criaria duplicata. Vincule ao título existente, ou libere se for outro pagamento', 'titulos' => $achados];
            foreach (array_slice($outros, 0, 4) as $t) if ($cita($t)) $achados[] = $fmt($t, true, 'mesmo ' . $quem . ' e valor, vencimento diferente, e a observação cita o cliente desta capa');
            if ($achados) return ['nivel' => 'bloqueio', 'msg' => 'já existe no Omie, lançado à mão, um título deste ' . $quem . ' com o mesmo valor (vencimento diferente) cuja observação cita o cliente desta capa — enviar criaria duplicata. Vincule ao título existente, ou libere se for outro pagamento', 'titulos' => $achados];
            foreach (array_slice($outros, 0, 4) as $t) $achados[] = $fmt($t, false, "mesmo $quem e valor, vencimento diferente");
            return ['nivel' => 'aviso', 'msg' => 'há no Omie título(s) lançado(s) à mão deste ' . $quem . ' com o mesmo valor e outro vencimento — confira se não é esta parcela remarcada', 'titulos' => $achados];
        }
        foreach (array_slice($iguais, 0, 6) as $t) if ($cita($t)) $achados[] = $fmt($t, true, 'mesmo valor e vencimento, e a observação cita o cliente desta capa');
        if (!$achados && $sinal) foreach (array_slice($outros, 0, 6) as $t) if ($cita($t)) $achados[] = $fmt($t, true, 'mesmo valor, vencimento diferente, e a observação cita o cliente desta capa');
        if ($achados) return ['nivel' => 'bloqueio', 'msg' => 'já existe no Omie, lançado à mão, um título deste ' . $quem . ' com o mesmo valor cuja observação cita o cliente desta capa — enviar criaria duplicata. Vincule ao título existente, ou libere se for outro pagamento', 'titulos' => $achados];
        if ($sinal && $iguais) {
            foreach (array_slice($iguais, 0, 4) as $t) $achados[] = $fmt($t, false, 'mesmo valor e vencimento; a observação não cita o cliente desta capa');
            return ['nivel' => 'aviso', 'msg' => 'esta venda parece já ter sido lançada à mão no Omie (as parcelas a receber estão lá) e há título deste ' . $quem . ' com o mesmo valor e vencimento, mas a observação dele não cita o cliente — confira antes de enviar', 'titulos' => $achados];
        }
        return null;
    }

    /* ---------------- API: incluir / consultar / excluir ---------------- */

    private static function path(string $tipo): string { return $tipo === 'P' ? 'financas/contapagar/' : 'financas/contareceber/'; }
    private static function sufixo(string $tipo): string { return $tipo === 'P' ? 'ContaPagar' : 'ContaReceber'; }

    /** título pelo código de integração, ou null se não existe — via lista em cache (nunca dispara "não cadastrado" no Omie) */
    public static function consultar(string $empresa, string $tipo, string $codigo): ?array
    {
        $t0 = self::titulos($empresa, $tipo)['por_codigo'][$codigo] ?? null;
        if (!$t0) return null;
        return self::consultarPorOmieId($empresa, $tipo, (int)$t0['omie_id']);
    }

    /**
     * Inclui o título. Conta a pagar COM Pix vai em 2 passos (testado em 08/12/2026 na Vertical): inclui SEM o bloco
     * cnab_integracao_bancaria e logo depois aplica o Pix com AlterarContaPagar. Motivo: incluído já com o Pix, o Omie
     * preenche sozinho o "Valor do Pagamento" (aba Integração Bancária, valor_pag) com o valor cheio — e a API não deixa
     * zerar depois (ignora valor_pag no Incluir e no Alterar). Valor fixo cheio = depois de um desconto/baixa parcial o
     * Pix sairia maior que o saldo. Incluído sem Pix ele nasce zerado (= "pagar o saldo", igual à tela), e acrescentar o
     * Pix por alteração mantém zerado.
     * Devolve a resposta do Incluir + '_pix' => ['ok' => bool, 'msg' => string, 'temporario' => bool] quando havia Pix.
     */
    public static function incluir(string $empresa, string $tipo, array $pedido): array
    {
        $cnab = ($tipo === 'P') ? ($pedido['cnab_integracao_bancaria'] ?? null) : null;
        if ($cnab) unset($pedido['cnab_integracao_bancaria']);
        $r = OmieApi::call($empresa, self::path($tipo), 'Incluir' . self::sufixo($tipo), $pedido);
        if ($cnab && (int)($r['codigo_lancamento_omie'] ?? 0) && (string)($r['codigo_status'] ?? '0') === '0')
            $r['_pix'] = self::aplicarPix($empresa, (int)$r['codigo_lancamento_omie'], (int)($pedido['id_conta_corrente'] ?? 0), $cnab);
        OmieApi::esquecer($empresa, self::path($tipo), 'Consultar' . self::sufixo($tipo), ['codigo_lancamento_integracao' => (string)($pedido['codigo_lancamento_integracao'] ?? '')]);
        self::lembrarTitulo($empresa, $tipo, (string)($pedido['codigo_lancamento_integracao'] ?? ''), $pedido + ['codigo_lancamento_omie' => (int)($r['codigo_lancamento_omie'] ?? 0), 'status_titulo' => 'A VENCER']);
        return $r;
    }
    /**
     * Passo 2 do incluir(): acrescenta o Pix num título a pagar já criado (AlterarContaPagar mínimo: chave + conta corrente +
     * bloco Pix — sem a conta corrente o Omie recusa com Client-1164). Uma nova tentativa em 3 s se o erro for temporário
     * (o Omie às vezes responde "registro sendo processado" logo após a inclusão). Não confere por consulta: a resposta "0"
     * do Alterar basta e cada consulta extra dobraria o tempo do envio.
     * @return array{ok:bool, msg:string, temporario:bool}
     */
    public static function aplicarPix(string $empresa, int $omieId, int $contaCorrente, array $cnab): array
    {
        $ped = ['codigo_lancamento_omie' => $omieId, 'cnab_integracao_bancaria' => $cnab];
        if ($contaCorrente) $ped['id_conta_corrente'] = $contaCorrente;
        $ultimo = '';
        for ($tent = 1; $tent <= 2; $tent++) {
            try {
                $r = OmieApi::call($empresa, 'financas/contapagar/', 'AlterarContaPagar', $ped);
                if ((string)($r['codigo_status'] ?? '0') === '0') return ['ok' => true, 'msg' => 'Pix aplicado (Valor do Pagamento fica zerado = paga o saldo)', 'temporario' => false];
                $ultimo = (string)($r['descricao_status'] ?? json_encode($r));
            } catch (Throwable $e) {
                $ultimo = $e->getMessage();
                if (!self::erroTemporario($ultimo) || $tent === 2 || str_contains($ultimo, 'pausa preventiva') || str_contains($ultimo, 'MISUSE')) break;
                sleep(3);
            }
        }
        return ['ok' => false, 'msg' => $ultimo, 'temporario' => self::erroTemporario($ultimo)];
    }
    /** consulta DIRETA no Omie pelo código de integração (sem a lista em cache) — para quando o Omie diz "já cadastrado" e a lista ainda não sabe */
    public static function consultarPorIntegracao(string $empresa, string $tipo, string $codigo): ?array
    {
        try { $t = OmieApi::call($empresa, self::path($tipo), 'Consultar' . self::sufixo($tipo), ['codigo_lancamento_integracao' => $codigo], true); }
        catch (RuntimeException $e) { if (preg_match('/n[ãa]o cadastrado|n[ãa]o (foi )?(encontrad|localizad)|Client-105|Client-103/iu', $e->getMessage())) return null; throw $e; }
        if (!empty($t['codigo_lancamento_omie'])) self::lembrarTitulo($empresa, $tipo, $codigo, $t);
        return $t ?: null;
    }
    /** mesmo título por OUTRO caminho (PesquisarLancamentos por id) — uma requisição diferente de Consultar*, para conferir sem cair no "redundante".
     *  Devolve só os campos no nome do Consultar* (codigo_cliente_fornecedor, valor_documento, data_vencimento, data_previsao, codigo_categoria, id_conta_corrente, numero_documento_fiscal). */
    public static function consultarPorPesquisa(string $empresa, string $tipo, int $omieId): ?array
    {
        $r = OmieApi::call($empresa, 'financas/pesquisartitulos/', 'PesquisarLancamentos', ['nPagina' => 1, 'nRegPorPagina' => 5, 'cNatureza' => $tipo, 'nCodTitulo' => $omieId], true);
        foreach ($r['titulosEncontrados'] ?? [] as $x) { $c = $x['cabecTitulo'] ?? $x; if ((int)($c['nCodTitulo'] ?? 0) !== $omieId) continue;
            return ['codigo_lancamento_omie' => $omieId, 'codigo_cliente_fornecedor' => (int)($c['nCodCliente'] ?? 0), 'valor_documento' => (float)($c['nValorTitulo'] ?? 0), 'data_vencimento' => (string)($c['dDtVenc'] ?? ''),
                    'data_previsao' => (string)($c['dDtPrevisao'] ?? ''), 'codigo_categoria' => (string)($c['cCodCateg'] ?? ''), 'id_conta_corrente' => (int)($c['nCodCC'] ?? 0), 'numero_documento_fiscal' => (string)($c['cNumDocFiscal'] ?? ''), 'status_titulo' => (string)($c['cStatus'] ?? ''), '_fonte' => 'pesquisa']; }
        return null;
    }
    /** conferência depois de incluir: consulta pelo código Omie (chamada diferente da pré-checagem, não cai no "consumo redundante") */
    public static function consultarPorOmieId(string $empresa, string $tipo, int $omieId): ?array
    {
        try { return OmieApi::call($empresa, self::path($tipo), 'Consultar' . self::sufixo($tipo), ['codigo_lancamento_omie' => $omieId]); }
        catch (RuntimeException $e) { if (preg_match('/n[ãa]o cadastrado|n[ãa]o (foi )?(encontrad|localizad)|Client-105|Client-103/iu', $e->getMessage())) return null; throw $e; }
    }
    /** título com baixa (total ou parcial)? Pela SITUAÇÃO: o campo valor_pag do Omie NÃO é "valor já pago" — vem igual ao valor do
     *  documento em muitos títulos em aberto (e vazio em outros); conferido em 17/11/2026 na Vertical (ListarContasPagar/ConsultarContaPagar). */
    public static function baixado(array $t): bool { return (bool)preg_match('/PAG|RECEB|LIQ/i', (string)($t['status_titulo'] ?? '')); }
    public static function erroTemporario(string $msg): bool { return (bool)preg_match('/REDUNDANT|MISUSE|Client-6\]|Client-1880|sendo executada|sendo processada|j[áa] foi processada|bloqueada temporariamente|indispon[ií]vel|timed out|timeout|Client-1013|pausa preventiva/iu', $msg); }

    /** Exclui se ainda não foi baixado. @return array{ok: bool, msg: string} */
    public static function excluir(string $empresa, string $tipo, string $codigo): array
    {
        $tit = self::titulos($empresa, $tipo); $t0 = $tit['por_codigo'][$codigo] ?? null;
        $t = $t0 ? self::consultarPorOmieId($empresa, $tipo, (int)$t0['omie_id']) : null;   // consulta por id só quando sabemos que existe (não gera erro)
        if (!$t) { self::lembrarTitulo($empresa, $tipo, $codigo, null); return ['ok' => true, 'msg' => 'já não existia no Omie']; }
        $st = (string)($t['status_titulo'] ?? ''); $pago = self::baixado($t) ? (float)($t['valor_documento'] ?? 0) : 0.0;
        if ($pago > 0 || in_array(strtoupper($st), ['PAGO', 'RECEBIDO', 'LIQUIDADO', 'PAGO PARC', 'RECEBIDO PARC'], true) || preg_match('/PAG|RECEB|LIQ/i', $st))
            return ['ok' => false, 'msg' => "não excluído: o título já tem baixa no Omie (status $st, pago " . number_format($pago, 2, ',', '.') . ') — trate manualmente'];
        $chave = $tipo === 'P' ? ['codigo_lancamento_integracao' => $codigo] : ['codigo_lancamento_integracao' => $codigo];
        OmieApi::call($empresa, self::path($tipo), 'Excluir' . self::sufixo($tipo), $chave);
        OmieApi::esquecer($empresa, self::path($tipo), 'Consultar' . self::sufixo($tipo), ['codigo_lancamento_integracao' => $codigo]);
        self::lembrarTitulo($empresa, $tipo, $codigo, null);
        return ['ok' => true, 'msg' => 'excluído no Omie (status era ' . $st . ')'];
    }

    /**
     * Aplica num título já enviado o que mudou na capa depois da exportação (cliente/fornecedor, valor, vencimento,
     * categoria, conta corrente, NF). Manda só os campos diferentes e confere consultando de volta.
     * @param array $alvo pedido de inclusão montado agora (OmieEnvio::conferir)
     * @return array{status:'alterado'|'ja_ok'|'manual'|'erro', msg:string, antes:?array, depois:?array}
     */
    public static function aplicarAlteracao(string $empresa, string $tipo, string $codigo, ?int $omieId, array $alvo): array
    {
        $t0 = self::titulos($empresa, $tipo)['por_codigo'][$codigo] ?? null;
        $id = $omieId ?: (int)($t0['omie_id'] ?? 0);
        $t = $id ? self::consultarPorOmieId($empresa, $tipo, $id) : self::consultarPorIntegracao($empresa, $tipo, $codigo);
        if (!$t) return ['status' => 'erro', 'msg' => 'título não existe no Omie com este código — se foi excluído por lá, use "Forçar reenvio"', 'antes' => null, 'depois' => null];
        $st = (string)($t['status_titulo'] ?? '');
        if (self::baixado($t)) return ['status' => 'manual', 'msg' => "título já tem baixa no Omie (status $st) — o Omie não deixa alterar; ajuste manualmente", 'antes' => null, 'depois' => null];
        if (preg_match('/CANCEL/i', $st)) return ['status' => 'manual', 'msg' => 'título cancelado no Omie — ajuste manualmente', 'antes' => null, 'depois' => null];
        $campos = ['codigo_cliente_fornecedor', 'valor_documento', 'data_vencimento', 'data_previsao', 'codigo_categoria', 'id_conta_corrente', 'numero_documento_fiscal'];
        $igual = fn($a, $b) => is_numeric($a) && is_numeric($b) ? abs((float)$a - (float)$b) < 0.005 : trim((string)$a) === trim((string)$b);
        $mud = [];
        foreach ($campos as $k) if (array_key_exists($k, $alvo) && !$igual($alvo[$k], $t[$k] ?? '')) $mud[$k] = $alvo[$k];
        if (!$mud) return ['status' => 'ja_ok', 'msg' => 'o título no Omie já está igual à capa', 'antes' => $t, 'depois' => $t];
        if (isset($mud['valor_documento']) && !empty($alvo['distribuicao'])) $mud['distribuicao'] = $alvo['distribuicao'];   // rateio acompanha o valor
        $ped = ['codigo_lancamento_omie' => (int)$t['codigo_lancamento_omie']] + $mud;
        OmieApi::call($empresa, self::path($tipo), 'Alterar' . self::sufixo($tipo), $ped);
        // conferência de volta. Duas regras do Omie se combinam aqui: ele leva alguns segundos para refletir a alteração, e repetir uma
        // requisição IDÊNTICA em menos de ~60 s dá "Consumo redundante" (bloqueia). Por isso cada tentativa usa uma consulta DIFERENTE da
        // anterior (por código de integração, depois PesquisarLancamentos por id) e um erro temporário na conferência não vira "não alterou".
        $omieId = (int)$t['codigo_lancamento_omie']; $v = null; $falhou = []; $inconclusiva = '';
        $tentativas = [
            [2, fn() => self::consultarPorIntegracao($empresa, $tipo, $codigo)],
            [6, fn() => self::consultarPorPesquisa($empresa, $tipo, $omieId)],
        ];
        foreach ($tentativas as [$esp, $fn]) {
            sleep($esp);
            try { $r = $fn(); } catch (Throwable $e) { if (self::erroTemporario($e->getMessage())) { $inconclusiva = $e->getMessage(); continue; } throw $e; }
            if (!$r) continue;
            $v = $r; $falhou = [];
            foreach ($mud as $k => $x) if ($k !== 'distribuicao' && !$igual($x, $v[$k] ?? '')) $falhou[] = $k . ' (ficou ' . json_encode($v[$k] ?? null, JSON_UNESCAPED_UNICODE) . ')';
            if (!$falhou) break;
        }
        OmieApi::esquecer($empresa, self::path($tipo), 'Consultar' . self::sufixo($tipo), ['codigo_lancamento_omie' => $omieId]);   // a próxima leitura por id vem do Omie
        if (!$v && $inconclusiva) { self::lembrarTitulo($empresa, $tipo, $codigo, $mud + $t); return ['status' => 'alterado', 'msg' => 'alteração aceita pelo Omie; não consegui conferir de volta agora (' . $inconclusiva . ') — confira no Omie mais tarde', 'antes' => $t, 'depois' => null]; }
        if (!$v) return ['status' => 'erro', 'msg' => 'o Omie aceitou a alteração mas a consulta de volta não achou o título — confira no Omie', 'antes' => $t, 'depois' => null];
        $outros = [];   // nada além do pedido pode ter mudado (só comparável quando a conferência veio do mesmo Consultar*)
        if (($v['_fonte'] ?? '') !== 'pesquisa') foreach ($campos as $k) if (!isset($mud[$k]) && !$igual($t[$k] ?? '', $v[$k] ?? '')) $outros[] = $k;
        self::lembrarTitulo($empresa, $tipo, $codigo, $v);
        // o Omie aceitou o pedido (codigo_status 0): se depois de 15 s a consulta ainda não reflete, é atraso do Omie, não recusa —
        // conta como alterado, com aviso para conferir mais tarde (a lista local fica com o valor pedido)
        if ($falhou) { self::lembrarTitulo($empresa, $tipo, $codigo, $mud + $v); return ['status' => 'alterado', 'msg' => 'alteração aceita pelo Omie; a consulta de volta ainda não mostrava a mudança em ' . implode(', ', $falhou) . ' depois de 15 s (atraso do Omie) — confira no Omie mais tarde', 'antes' => $t, 'depois' => $v]; }
        if ($outros) return ['status' => 'erro', 'msg' => 'alterado, mas outros campos também mudaram na consulta (' . implode(', ', $outros) . ') — confira o título no Omie', 'antes' => $t, 'depois' => $v];
        $rot = ['codigo_cliente_fornecedor' => $tipo === 'P' ? 'fornecedor' : 'cliente', 'valor_documento' => 'valor', 'data_vencimento' => 'vencimento', 'data_previsao' => 'previsão',
                'codigo_categoria' => 'categoria', 'id_conta_corrente' => 'conta corrente', 'numero_documento_fiscal' => 'nota fiscal'];
        return ['status' => 'alterado', 'msg' => 'alterado no Omie e conferido: ' . implode(', ', array_map(fn($k) => $rot[$k], array_keys(array_diff_key($mud, ['distribuicao' => 1])))), 'antes' => $t, 'depois' => $v];
    }

    /**
     * Corrige a forma de pagamento de um título a pagar que ficou como "PIX QR-Code" (importação por planilha)
     * para Transferência Bancária + finalidade "Transferência por chave PIX" (01.3) + chave.
     * @return array{status:'corrigido'|'ja_ok'|'pulado'|'erro', msg:string, antes:?array, depois:?array}
     */
    public static function corrigirPix(string $empresa, string $codigo, string $chave): array
    {
        $t0 = self::titulos($empresa, 'P')['por_codigo'][$codigo] ?? null;
        $t = $t0 ? self::consultarPorOmieId($empresa, 'P', (int)$t0['omie_id']) : null;
        if (!$t) return ['status' => 'erro', 'msg' => 'título não existe no Omie com este código de integração', 'antes' => null, 'depois' => null];
        $cnab = $t['cnab_integracao_bancaria'] ?? [];
        $forma = (string)($cnab['codigo_forma_pagamento'] ?? '');
        if ($forma === 'TRA' && (string)($cnab['finalidade_transferencia'] ?? '') === '01.3') return ['status' => 'ja_ok', 'msg' => 'já está como Transferência por chave PIX', 'antes' => $cnab, 'depois' => $cnab];
        if ($forma !== 'PIX' && $forma !== '') return ['status' => 'pulado', 'msg' => "forma de pagamento é \"$forma\" (não é PIX QR-Code) — não mexi", 'antes' => $cnab, 'depois' => null];
        if (self::baixado($t)) return ['status' => 'pulado', 'msg' => 'título já pago/baixado (status ' . $t['status_titulo'] . ') — não mexi', 'antes' => $cnab, 'depois' => null];
        $chave = trim($chave) !== '' ? trim($chave) : trim((string)($cnab['pix_qrcode'] ?? ''));
        if ($chave === '') return ['status' => 'erro', 'msg' => 'sem chave Pix (nem no portal nem no título)', 'antes' => $cnab, 'depois' => null];
        $cad = null;
        try { $r = OmieApi::call($empresa, 'geral/clientes/', 'ConsultarCliente', ['codigo_cliente_omie' => (int)$t['codigo_cliente_fornecedor']]); $cad = $r; } catch (Throwable $e) {}
        $novo = ['codigo_forma_pagamento' => 'TRA', 'finalidade_transferencia' => '01.3', 'pix_qrcode' => $chave, 'banco_transferencia' => '', 'agencia_transferencia' => '', 'conta_corrente_transferencia' => '',
                 'cpf_cnpj_transferencia' => (string)($cad['cnpj_cpf'] ?? ''), 'nome_transferencia' => mb_substr((string)($cad['razao_social'] ?? ''), 0, 60)];
        $ped = ['codigo_lancamento_omie' => (int)$t['codigo_lancamento_omie'], 'codigo_lancamento_integracao' => $codigo, 'cnab_integracao_bancaria' => $novo];
        // Alterar exige os campos obrigatórios do título: reenvia os que já estão lá
        foreach (['codigo_cliente_fornecedor', 'data_vencimento', 'valor_documento', 'codigo_categoria', 'data_previsao', 'id_conta_corrente', 'data_emissao', 'numero_documento', 'observacao', 'numero_parcela', 'numero_documento_fiscal', 'codigo_projeto'] as $k) if (isset($t[$k]) && $t[$k] !== '' && $t[$k] !== 0) $ped[$k] = $t[$k];
        OmieApi::call($empresa, 'financas/contapagar/', 'AlterarContaPagar', $ped);
        OmieApi::esquecer($empresa, 'financas/contapagar/', 'ConsultarContaPagar', ['codigo_lancamento_integracao' => $codigo]);
        sleep(2);   // o Omie leva um instante para refletir a alteração
        $v = self::consultarPorOmieId($empresa, 'P', (int)$t['codigo_lancamento_omie']); $dep = $v['cnab_integracao_bancaria'] ?? null;
        $ok = ($dep['codigo_forma_pagamento'] ?? '') === 'TRA' && ($dep['finalidade_transferencia'] ?? '') === '01.3';
        return ['status' => $ok ? 'corrigido' : 'erro', 'msg' => $ok ? 'corrigido para Transferência por chave PIX (' . $chave . ')' : 'o Omie aceitou a alteração mas a consulta de volta não mostra a nova forma — confira no Omie', 'antes' => $cnab, 'depois' => $dep];
    }

    /** corrige a Nota Fiscal (numero_documento_fiscal) de um título a pagar já no Omie, mantendo todo o resto (inclusive a forma Pix) */
    public static function corrigirNf(string $empresa, string $codigo, ?int $omieId, string $nf): array
    {
        $t0 = self::titulos($empresa, 'P')['por_codigo'][$codigo] ?? null;
        $id = $omieId ?: (int)($t0['omie_id'] ?? 0);
        $t = $id ? self::consultarPorOmieId($empresa, 'P', $id) : null;
        if (!$t) return ['status' => 'erro', 'msg' => 'título não existe no Omie com este código de integração — se foi excluído por lá, devolva a linha e envie de novo', 'antes' => null, 'depois' => null];
        $atual = (string)($t['numero_documento_fiscal'] ?? '');
        if ($atual === $nf) return ['status' => 'ja_ok', 'msg' => 'Nota Fiscal já está "' . $nf . '"', 'antes' => $atual, 'depois' => $atual];
        if (preg_match('/CANCEL/i', (string)($t['status_titulo'] ?? ''))) return ['status' => 'pulado', 'msg' => 'título cancelado no Omie — não mexi', 'antes' => $atual, 'depois' => null];
        // pedido mínimo: só o id do título e a Nota Fiscal. O Omie mantém todos os outros campos (testado: forma Pix, categoria, datas, observação ficam iguais);
        // reenviar o bloco de forma de pagamento é que dava erro (Client-1035: pix_qrcode obrigatório), porque a consulta não devolve a chave.
        $ped = ['codigo_lancamento_omie' => (int)$t['codigo_lancamento_omie'], 'numero_documento_fiscal' => mb_substr($nf, 0, 20)];
        $antesTudo = $t;
        OmieApi::call($empresa, 'financas/contapagar/', 'AlterarContaPagar', $ped);
        OmieApi::esquecer($empresa, 'financas/contapagar/', 'ConsultarContaPagar', ['codigo_lancamento_omie' => (int)$t['codigo_lancamento_omie']]);
        sleep(2);
        $v = self::consultarPorOmieId($empresa, 'P', (int)$t['codigo_lancamento_omie']); $dep = (string)($v['numero_documento_fiscal'] ?? '');
        $outros = [];   // conferência: nenhum outro campo pode ter mudado
        foreach (array_unique(array_merge(array_keys($antesTudo), array_keys($v ?? []))) as $k) if (!in_array($k, ['numero_documento_fiscal', 'info'], true) && json_encode($antesTudo[$k] ?? null) !== json_encode($v[$k] ?? null)) $outros[] = $k;
        $ok = $dep === mb_substr($nf, 0, 20);
        return ['status' => $ok && !$outros ? 'corrigido' : 'erro', 'msg' => $ok && !$outros ? 'Nota Fiscal "' . ($atual ?: 'vazia') . '" → "' . $nf . '"' : (!$ok ? 'o Omie aceitou a alteração mas a consulta de volta mostra "' . $dep . '" — confira no Omie' : 'a Nota Fiscal mudou, mas outros campos também vieram diferentes na consulta (' . implode(', ', $outros) . ') — confira o título no Omie'), 'antes' => $atual, 'depois' => $dep];
    }

    /* ---------------- util ---------------- */

    public static function br(string $iso): string { return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m) ? "$m[3]/$m[2]/$m[1]" : $iso; }
    private static function semAcento(string $s): string { $t = @iconv('UTF-8', 'ASCII//TRANSLIT', $s); return $t !== false ? preg_replace('/[^A-Za-z0-9 .\-]/', '', $t) : $s; }
}
