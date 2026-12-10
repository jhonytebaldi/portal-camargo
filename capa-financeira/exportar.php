<?php
/* =====================================================================
   capa-financeira/exportar.php — gera as planilhas de importação do Omie
   (Contas a Pagar / Contas a Receber) a partir dos lançamentos confirmados
   e ainda não exportados. Também: download das exportações anteriores,
   desfazer uma exportação (se a importação no Omie falhou) e a lista de
   alterações feitas depois de exportar (ajuste manual no Omie).
   GET  ?empresa=&tipo=P|R            tela
   GET  ?baixar=ID                    download do .xlsx gerado
   POST JSON acao: editar | gerar | desfazer | ajustado | verificar_clientes
                   | conferir_api | enviar_api | desfazer_linha | atualizar_catalogo
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
require_once __DIR__ . '/lib/OmieXlsx.php';
require_once __DIR__ . '/lib/Exportacao.php';
require_once __DIR__ . '/../recibos-omie/lib/OmieApi.php';
require_once __DIR__ . '/lib/OmieEnvio.php';

$u = require_tool('capa-financeira');
$pdo = db();
$empresas = array_column(cf_config('empresas', []), null, 'id');
$modelos = ['P' => __DIR__ . '/modelos/Modelo_Omie_Contas_Pagar_v1_1_5.xlsx', 'R' => __DIR__ . '/modelos/Modelo_Omie_Contas_Receber_v1_0_6.xlsx'];

/* ---------- download ---------- */
if (isset($_GET['baixar'])) {
    $st = $pdo->prepare('SELECT * FROM cf_exportacoes WHERE id = ?'); $st->execute([(int)$_GET['baixar']]);
    $e = $st->fetch();
    if (!$e || !is_file($e['arquivo_path'])) { http_response_code(404); exit('arquivo não encontrado'); }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $e['arquivo_nome'] . '"');
    header('Content-Length: ' . filesize($e['arquivo_path']));
    readfile($e['arquivo_path']); exit;
}

/** lançamentos confirmados (não exportados) da empresa/tipo, com capa e pessoa */
function cf_exp_candidatas(PDO $pdo, string $empresa, string $tipo, ?array $ids = null): array
{
    $sql = "SELECT l.*, c.cod AS capa_cod, c.cliente AS capa_cliente, c.construtora AS capa_construtora, c.bairro AS capa_bairro, c.unidade AS capa_unidade,
                   c.data_venda AS capa_data_venda, c.empresa AS capa_empresa, c.versao AS capa_versao, c.compradores AS capa_compradores, c.obs_final AS capa_obs_final
            FROM cf_lancamentos l JOIN cf_capas c ON c.id = l.capa_id
            WHERE l.status = 'confirmado' AND c.status = 'confirmada' AND c.empresa = ? AND l.tipo = ?";
    $args = [$empresa, $tipo];
    if ($ids !== null) { if (!$ids) return []; $sql .= ' AND l.id IN (' . implode(',', array_map('intval', $ids)) . ')'; }
    $sql .= ' ORDER BY c.cod, l.linha_xlsx';
    $st = $pdo->prepare($sql); $st->execute($args);
    return $st->fetchAll();
}
function cf_exp_capa(array $l): array
{
    return ['cod' => $l['capa_cod'], 'cliente' => $l['capa_cliente'], 'construtora' => $l['capa_construtora'], 'bairro' => $l['capa_bairro'],
            'unidade' => $l['capa_unidade'], 'data_venda' => $l['capa_data_venda'], 'compradores' => $l['capa_compradores'] ?? null, 'obs_final' => $l['capa_obs_final'] ?? null];
}

/**
 * Confere no Omie (API) se os clientes das contas a receber existem: por CPF/CNPJ e, se não achar, pelo nome.
 * $clientes = ['texto da coluna Cliente' => 'nome do comprador (para busca por nome)']
 * Devolve [texto => ['status' => 'ok'|'so_nome'|'varios'|'nao'|'erro', 'msg' => ...]]
 */
function cf_exp_conferir_clientes(string $empresa, array $clientes): array
{
    // usa a lista de cadastros em cache (uma chamada que sempre dá certo) — nunca uma consulta por CPF que "erra" quando não existe
    $out = [];
    foreach ($clientes as $txt => $nome) {
        $txt = (string)$txt; $dig = preg_replace('/\D+/', '', $txt); $porDoc = in_array(strlen($dig), [11, 14], true);
        try { $out[$txt] = OmieEnvio::localizarCadastro($empresa, $porDoc ? $txt : '', $porDoc ? (string)$nome : $txt); unset($out[$txt]['cadastro']); }
        catch (Throwable $e) { $out[$txt] = ['status' => 'erro', 'msg' => 'não deu para conferir: ' . $e->getMessage()]; }
    }
    return $out;
}

/** monta a linha (regras da planilha) e confere para a API; devolve [montada, conferida] */
function cf_exp_conferir_api(PDO $pdo, string $empresa, string $tipo, array $l, array $pessoas, array $emp, array $opts, array $cat, string $porQuem): array
{
    $p = $l['pessoa_id'] ? ($pessoas[(int)$l['pessoa_id']] ?? null) : null;
    $m = Exportacao::montar($l, cf_exp_capa($l), $p, $emp, $opts);
    $r = OmieEnvio::conferir($empresa, $tipo, $l, cf_exp_capa($l), $p, $emp, $m, $opts, $cat, $porQuem);
    // COD da capa já usado em outra venda (capa/venda/processo/Omie) sem liberação de administrador: não envia (última barreira)
    if (($l['status'] ?? '') === 'confirmado' && !empty($l['capa_id'])) {
        static $codBloq = [];
        $cid = (int)$l['capa_id'];
        if (!array_key_exists($cid, $codBloq)) {
            require_once __DIR__ . '/_cod.php';
            $q = $pdo->prepare('SELECT * FROM cf_capas WHERE id = ?'); $q->execute([$cid]); $cr = $q->fetch();
            try { $codBloq[$cid] = $cr ? cf_cod_bloqueio_capa($pdo, $cr) : null; } catch (Throwable $e) { $codBloq[$cid] = null; }
        }
        if ($b = $codBloq[$cid]) $r['erros'][] = 'COD ' . $b['cod'] . ' desta capa já está em uso em outra venda (' . implode('; ', array_map(fn($x) => $x['titulo'], array_slice($b['usos'], 0, 2))) . ') — abra a capa #' . $cid . ': corrija o COD ou um administrador libera';
    }
    // linha ainda não enviada: já está no Omie lançada à mão (sem o nosso código)? — processos antigos
    $r['dup'] = null;
    $forn = (int)($r['pedido']['codigo_cliente_fornecedor'] ?? 0);
    if (($l['status'] ?? '') === 'confirmado' && !$r['erros'] && empty($r['existente']) && $forn && !str_contains((string)($l['flags'] ?? ''), 'DUP_MANUAL_LIBERADA')) {
        $capa = cf_exp_capa($l);
        $cp = is_string($capa['compradores'] ?? null) ? (json_decode((string)$capa['compradores'], true) ?: []) : (array)($capa['compradores'] ?? []);
        $nomes = array_column($cp, 'nome') ?: (preg_split('/\s+E\s+|\s*,\s*|\s*\/\s*/u', (string)$capa['cliente']) ?: []);
        $repetivel = $tipo === 'P' ? (($p['tipo'] ?? 'equipe') !== 'terceiro') : (strlen(preg_replace('/\D+/', '', (string)($r['cadastro']['cnpj_cpf'] ?? ''))) === 14);
        $venc = (string)($r['pedido']['data_vencimento'] ?? '');
        $usados = cf_exp_omie_usados($pdo);
        $d = OmieEnvio::duplicataManual($empresa, $tipo, $forn, (float)$l['valor'], $venc, $nomes, $repetivel, $repetivel ? cf_exp_sinal_capa($pdo, $empresa, $l, $usados) : false, $usados);
        if ($d) { $r['dup'] = $d; if ($d['nivel'] === 'bloqueio') $r['erros'][] = $d['msg']; else $r['avisos'][] = $d['msg']; }
    }
    return $r;
}
/** títulos do Omie que o portal já conhece (ligados a alguma linha): não contam como "lançados à mão" */
function cf_exp_omie_usados(PDO $pdo, bool $recarregar = false): array
{
    static $u = null;
    if ($u === null || $recarregar) $u = array_fill_keys(array_map('intval', $pdo->query('SELECT omie_id FROM cf_lancamentos WHERE omie_id IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN)), true);
    return $u;
}
/** a venda desta linha já dá sinal de estar no Omie? = o comprador tem conta a receber lançada à mão com o valor de alguma parcela da capa */
function cf_exp_sinal_capa(PDO $pdo, string $empresa, array $l, array $usados): bool
{
    static $cache = [];
    $cid = (int)$l['capa_id'];
    if (isset($cache[$cid])) return $cache[$cid];
    $capa = cf_exp_capa($l);
    try {
        $doc = Exportacao::cpfPrimeiroComprador($capa);
        $loc = OmieEnvio::localizarCadastro($empresa, $doc, Exportacao::clientePadrao((string)$capa['cliente']), true);
        if (!in_array($loc['status'], ['ok', 'so_nome'], true)) return $cache[$cid] = false;
        $st = $pdo->prepare("SELECT DISTINCT valor FROM cf_lancamentos WHERE capa_id = ? AND tipo = 'R' AND status IN ('confirmado','exportado')"); $st->execute([$cid]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $v) if (OmieEnvio::manuaisIguais($empresa, 'R', (int)$loc['cadastro']['codigo_cliente_omie'], (float)$v, $usados)) return $cache[$cid] = true;
    } catch (OmieContinuar $e) { throw $e; } catch (Throwable $e) { /* sem sinal: segue só com a regra do vencimento igual */ }
    return $cache[$cid] = false;
}
function cf_exp_log_envio(PDO $pdo, ?int $expId, array $l, string $empresa, string $tipo, string $acao, string $status, ?int $omieId, ?array $pedido, ?array $resposta, ?string $msg, int $por, bool $verificado = false): void
{
    $pdo->prepare('INSERT INTO cf_envios_omie (exportacao_id, lancamento_id, empresa, tipo, codigo_integracao, acao, status, omie_id, pedido, resposta, mensagem, verificado, por) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$expId, (int)$l['id'], $empresa, $tipo, (string)$l['codigo_integracao'], $acao, $status, $omieId,
                   $pedido !== null ? json_encode($pedido, JSON_UNESCAPED_UNICODE) : null, $resposta !== null ? json_encode($resposta, JSON_UNESCAPED_UNICODE) : null, $msg, $verificado ? 1 : 0, $por]);
}
/** registra o passo 2 do envio (Pix aplicado por alteração — ver OmieEnvio::incluir) e avisa se falhou. Erro temporário/anti-abuso
 *  interrompe o lote ($parou): seguir incluindo criaria mais títulos sem Pix. O título já criado fica exportado; o Pix que faltou se
 *  aplica pelo botão "corrigir forma Pix" do envio (processa só as linhas sem alteração ok). */
function cf_exp_pix_resultado(PDO $pdo, int $expId, array $l, string $empresa, int $omieId, array $pedido, array $pix, int $por, array &$avisos, ?string &$parou, array &$semPix = []): void
{
    $cod = (string)$l['codigo_integracao'];
    cf_exp_log_envio($pdo, $expId, $l, $empresa, 'P', 'alterar', $pix['ok'] ? 'ok' : 'erro', $omieId, ['codigo_lancamento_omie' => $omieId, 'cnab_integracao_bancaria' => $pedido['cnab_integracao_bancaria'] ?? null], null, 'Pix: ' . $pix['msg'], $por, $pix['ok']);
    if ($pix['ok']) return;
    $avisos[] = "$cod: título criado no Omie (cód. $omieId), mas o Pix NÃO entrou (" . $pix['msg'] . ') — use "⇄ corrigir forma Pix" neste envio';
    // conta corrente não habilitada no Omie para pagar por transferência/Pix (Client-1199/1166): é configuração da conta, não do título —
    // as próximas linhas com Pix nessa conta não são incluídas (ficariam todas sem Pix) até a conta ser habilitada ou trocada
    if (preg_match('/Client-11(99|66)|configurada para transmitir pagamentos/i', $pix['msg']) && (int)($pedido['id_conta_corrente'] ?? 0)) {
        $banco = preg_match('/ao banco\s+(.+?)\s+-\s*tag/iu', $pix['msg'], $m) ? trim($m[1]) : 'esta conta';
        $semPix[(int)$pedido['id_conta_corrente']] = $banco;
    }
    if (!$parou && ($pix['temporario'] ?? false)) $parou = 'o Omie recusou aplicar o Pix por instabilidade/anti-abuso (' . $pix['msg'] . ')';
}
/** exclui no Omie o título de uma linha exportada pela API e devolve a linha para 'confirmado'. @return array{ok:bool,msg:string} */
function cf_exp_desfazer_linha(PDO $pdo, array $l, string $empresa, int $por): array
{
    $tipo = $l['tipo'] === 'R' ? 'R' : 'P';
    try { $r = OmieEnvio::excluir($empresa, $tipo, (string)$l['codigo_integracao']); }
    catch (Throwable $e) { $r = ['ok' => false, 'msg' => 'erro ao excluir no Omie: ' . $e->getMessage()]; }
    cf_exp_log_envio($pdo, $l['exportacao_id'] ? (int)$l['exportacao_id'] : null, $l, $empresa, $tipo, 'excluir', $r['ok'] ? 'ok' : 'recusado', $l['omie_id'] ? (int)$l['omie_id'] : null, null, null, $r['msg'], $por);
    if ($r['ok']) $pdo->prepare("UPDATE cf_lancamentos SET status = 'confirmado', exportacao_id = NULL, omie_id = NULL, omie_erro = NULL, alteracao_pos_exportacao = 0 WHERE id = ?")->execute([(int)$l['id']]);
    return $r;
}

/* ---------- ações JSON ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $_POST['csrf'] = $in['csrf'] ?? ''; csrf_check();
    $falha = function (string $m, int $c = 400): never { http_response_code($c); exit(json_encode(['ok' => false, 'erro' => $m], JSON_UNESCAPED_UNICODE)); };
    $acao = (string)($in['acao'] ?? '');
    @set_time_limit(110);
    // orçamento de tempo por requisição: a Hostinger corta requisições longas, então cada bloco processa o que couber em ~20 s
    // e devolve os ids que sobraram em "restantes" (o navegador manda de novo). Assim o tamanho do bloco deixa de importar.
    $t0 = microtime(true); $orcamento = fn(float $seg = 20.0) => (microtime(true) - $t0) > $seg;
    OmieEnvio::$prazo = $t0 + 20.0;   // listas grandes do Omie também param no orçamento e continuam na requisição seguinte
    try {
        if ($acao === 'editar') {
            $id = (int)($in['id'] ?? 0); $campo = (string)($in['campo'] ?? ''); $valor = trim((string)($in['valor'] ?? ''));
            $st = $pdo->prepare("SELECT * FROM cf_lancamentos WHERE id = ? AND status = 'confirmado'"); $st->execute([$id]);
            if (!($l = $st->fetch())) $falha('linha não está confirmada/pendente de exportação');
            if ($campo === 'chave_pix') {
                $a = Pix::analisar($valor);
                if (!$a['valido']) $falha('chave Pix inválida: ' . $a['erro']);
                $valor = (string)($a['valor'] ?? '');
            } elseif (!in_array($campo, ['conta_corrente', 'cliente_omie', 'nota_fiscal'], true)) $falha('campo inválido');
            $pdo->prepare("UPDATE cf_lancamentos SET $campo = ? WHERE id = ?")->execute([$valor !== '' ? mb_substr($valor, 0, 60) : null, $id]);
            if ($campo === 'conta_corrente' && !empty($in['aplicar_todas'])) {
                // mesma conta em todas as linhas confirmadas do mesmo tipo/empresa ainda sem conta
                $pdo->prepare("UPDATE cf_lancamentos l JOIN cf_capas c ON c.id = l.capa_id SET l.conta_corrente = ?
                               WHERE l.status = 'confirmado' AND l.tipo = ? AND c.empresa = ? AND (l.conta_corrente IS NULL OR l.conta_corrente = '')")
                    ->execute([$valor ?: null, $l['tipo'], (string)$in['empresa']]);
            }
            exit(json_encode(['ok' => true, 'valor' => $valor]));
        }
        if ($acao === 'admin_linha') {
            // só admin: altera valor/vencimento ou exclui um título ainda não enviado (ex.: erro na planilha que trava a linha)
            if (!is_admin($u)) $falha('Só administradores podem alterar ou excluir um título nesta tela. Peça a um administrador ou corrija a capa e envie a versão nova.', 403);
            $st = $pdo->prepare("SELECT l.*, c.empresa AS capa_empresa FROM cf_lancamentos l JOIN cf_capas c ON c.id = l.capa_id WHERE l.id = ? AND l.status = 'confirmado'");
            $st->execute([(int)($in['id'] ?? 0)]);
            if (!($l = $st->fetch())) $falha('A linha não está mais pendente de exportação (já foi enviada, removida ou substituída) — recarregue a página.');
            $op = (string)($in['op'] ?? ''); $quem = (string)($u['nome'] ?? $u['login'] ?? 'admin'); $quando = date('d/m/Y H:i');
            $flags = json_decode((string)$l['flags'], true) ?: [];
            if ($op === 'excluir') {
                $motivo = mb_substr(trim((string)($in['motivo'] ?? '')), 0, 120);
                $flags[] = 'AJUSTE_ADMIN (excluído na exportação por ' . $quem . ' em ' . $quando . ($motivo !== '' ? ': ' . $motivo : '') . ')';
                $pdo->prepare("UPDATE cf_lancamentos SET status = 'removido', flags = ? WHERE id = ?")->execute([json_encode($flags, JSON_UNESCAPED_UNICODE), (int)$l['id']]);
                exit(json_encode(['ok' => true, 'msg' => 'Título ' . $l['codigo_integracao'] . ' excluído — ele sai da fila e fica marcado como removido na capa. Se a planilha for reenviada com a mesma linha, ela volta como linha nova para revisão.'], JSON_UNESCAPED_UNICODE));
            }
            if ($op !== 'alterar') $falha('operação inválida');
            $mud = []; $sets = []; $vals = [];
            $rawV = trim((string)($in['valor'] ?? ''));
            if ($rawV !== '') {
                $n = str_replace(['R$', ' '], '', $rawV);
                if (str_contains($n, ',')) $n = str_replace('.', '', $n); $n = str_replace(',', '.', $n);
                if (!is_numeric($n)) $falha('Valor inválido: "' . $rawV . '". Use o formato 1.234,56.');
                $v = round((float)$n, 2);
                if ($v <= 0) $falha('O valor precisa ser maior que zero (o Omie não aceita título zerado ou negativo). Se o lançamento não deve existir, use "excluir".');
                if (abs($v - (float)$l['valor']) >= 0.005) { $sets[] = 'valor = ?'; $vals[] = number_format($v, 2, '.', ''); $mud[] = 'valor ' . cf_brl($l['valor']) . ' → ' . cf_brl($v); }
            }
            $rawD = trim((string)($in['data_prevista'] ?? ''));
            if ($rawD !== '') {
                $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $rawD) ?: DateTimeImmutable::createFromFormat('!d/m/Y', $rawD);
                if (!$dt || (int)$dt->format('Y') < 2000 || (int)$dt->format('Y') > 2100) $falha('Vencimento inválido: "' . $rawD . '". Use dd/mm/aaaa.');
                $d = $dt->format('Y-m-d');
                if ($d !== (string)$l['data_prevista']) { $sets[] = 'data_prevista = ?'; $vals[] = $d; $mud[] = 'vencimento ' . cf_data_br($l['data_prevista']) . ' → ' . cf_data_br($d); }
            }
            if (!$sets) exit(json_encode(['ok' => true, 'msg' => 'Nada mudou: o valor e o vencimento informados são os que já estavam.', 'nada' => true], JSON_UNESCAPED_UNICODE));
            $flags[] = 'AJUSTE_ADMIN (' . implode(', ', $mud) . ' — por ' . $quem . ' em ' . $quando . ')';
            $sets[] = 'flags = ?'; $vals[] = json_encode($flags, JSON_UNESCAPED_UNICODE); $vals[] = (int)$l['id'];
            $pdo->prepare('UPDATE cf_lancamentos SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
            exit(json_encode(['ok' => true, 'msg' => 'Título ' . $l['codigo_integracao'] . ' alterado (' . implode(', ', $mud) . '). O ajuste fica registrado na linha da capa.'], JSON_UNESCAPED_UNICODE));
        }
        if ($acao === 'conta_padrao') {
            $empresa = (string)($in['empresa'] ?? ''); $tipo = ($in['tipo'] ?? 'P') === 'R' ? 'R' : 'P';
            if (!isset($empresas[$empresa])) $falha('empresa inválida');
            $valor = mb_substr(trim((string)($in['valor'] ?? '')), 0, 40);
            $emp = cf_config('empresas', []);
            foreach ($emp as &$e) if ($e['id'] === $empresa) $e[$tipo === 'P' ? 'conta_padrao_cp' : 'conta_padrao'] = $valor;
            unset($e);
            cf_config_set('empresas', $emp);
            exit(json_encode(['ok' => true, 'valor' => $valor]));
        }
        if ($acao === 'verificar_clientes') {
            $empresa = (string)($in['empresa'] ?? ''); $tipo = (string)($in['tipo'] ?? 'R');
            if (!isset($empresas[$empresa])) $falha('empresa inválida');
            if ($tipo !== 'R') $falha('só para contas a receber');
            if (!OmieApi::disponivel() || !isset(OmieApi::contas()[$empresa])) $falha('API do Omie não configurada para esta empresa');
            $ids = array_values(array_unique(array_map('intval', (array)($in['ids'] ?? []))));
            $pessoas = cf_pessoas(false); $clientes = []; $porLinha = [];
            foreach (cf_exp_candidatas($pdo, $empresa, $tipo, $ids ?: null) as $l) {
                $capa = cf_exp_capa($l);
                $m = Exportacao::montar($l, $capa, null, $empresas[$empresa], ['data_registro' => date('Y-m-d'), 'emissao' => 'venda']);
                $txt = $m['cols']['C']['s'] ?? ''; if ($txt === '') continue;
                $clientes[$txt] = Exportacao::clientePadrao((string)$capa['cliente']); $porLinha[(int)$l['id']] = $txt;
            }
            $res = cf_exp_conferir_clientes($empresa, $clientes);
            exit(json_encode(['ok' => true, 'clientes' => $res, 'linhas' => $porLinha], JSON_UNESCAPED_UNICODE));
        }
        if ($acao === 'atualizar_catalogo') {
            $empresa = (string)($in['empresa'] ?? ''); if (!isset($empresas[$empresa])) $falha('empresa inválida');
            if (!OmieApi::disponivel() || !isset(OmieApi::contas()[$empresa])) $falha('API do Omie não configurada para esta empresa');
            $cat = OmieEnvio::catalogo($empresa, true);
            try { OmieEnvio::cadastros($empresa, true); } catch (Throwable $e) {}   // clientes/fornecedores recém-cadastrados no Omie
            exit(json_encode(['ok' => true, 'contas' => count($cat['contas']), 'categorias' => count($cat['categorias']), 'departamentos' => count($cat['departamentos']), 'projetos' => count($cat['projetos'])]));
        }
        if ($acao === 'preparar_api') {
            // aquece as listas (categorias/contas, cadastros, títulos) numa requisição só, antes de conferir/enviar — assim os blocos não param para recarregá-las
            $empresa = (string)($in['empresa'] ?? ''); $tipo = (string)($in['tipo'] ?? 'P');
            if (!isset($empresas[$empresa]) || !in_array($tipo, ['P', 'R'], true)) $falha('empresa/tipo inválidos — recarregue a página e tente de novo');
            if (!OmieApi::disponivel() || !isset(OmieApi::contas()[$empresa])) $falha('API do Omie não configurada para esta empresa');
            if (($resta = OmieApi::bloqueadoPor($empresa)) > 0) $falha('A API do Omie está bloqueada temporariamente (anti-abuso). Aguarde ' . ceil($resta / 60) . ' min.');
            $feito = [];
            try { OmieEnvio::catalogo($empresa); $feito[] = 'catálogo'; OmieEnvio::atualizarCadastros($empresa); $feito[] = 'cadastros'; OmieEnvio::atualizarTitulos($empresa, $tipo); $feito[] = 'títulos'; }
            catch (OmieContinuar $e) { exit(json_encode(['ok' => true, 'continuar' => true, 'etapa' => $e->getMessage(), 'seg' => round(microtime(true) - $t0, 1)], JSON_UNESCAPED_UNICODE)); }
            catch (Throwable $e) { $falha('Não consegui ler os cadastros do Omie (' . implode(', ', $feito) . ' ok): ' . $e->getMessage() . '. Se for indisponibilidade do Omie, tente em alguns minutos.'); }
            exit(json_encode(['ok' => true, 'continuar' => false, 'seg' => round(microtime(true) - $t0, 1)]));
        }
        if ($acao === 'conferir_api' || $acao === 'enviar_api') {
            $empresa = (string)($in['empresa'] ?? ''); $tipo = (string)($in['tipo'] ?? 'P');
            if (!isset($empresas[$empresa]) || !in_array($tipo, ['P', 'R'], true)) $falha('empresa/tipo inválidos — recarregue a página e tente de novo');
            if (!OmieApi::disponivel() || !isset(OmieApi::contas()[$empresa])) $falha('API do Omie não configurada para esta empresa — as chaves (app_key/app_secret) ficam no arquivo omie.php da configuração do portal; confira se existe uma entrada para "' . $empresa . '"');
            if (($resta = OmieApi::bloqueadoPor($empresa)) > 0) $falha('A API do Omie está bloqueada temporariamente para esta empresa (anti-abuso do Omie, por chamadas repetidas). Aguarde ' . ceil($resta / 60) . ' min e tente de novo — não adianta insistir antes, só prolonga o bloqueio.');
            $ids = array_values(array_unique(array_map('intval', (array)($in['ids'] ?? []))));
            if ($acao === 'enviar_api' && !$ids) $falha('nenhuma linha selecionada — marque as linhas na tabela antes de enviar');
            try { $catTeste = OmieEnvio::catalogo($empresa); } catch (Throwable $e) { $falha('Não consegui ler os cadastros do Omie (contas, categorias, departamentos): ' . $e->getMessage() . '. Se for indisponibilidade do Omie, tente em alguns minutos.'); }
            $reg = (string)($in['data_registro'] ?? date('Y-m-d')); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $reg)) $reg = date('Y-m-d');
            $opts = ['data_registro' => $reg, 'emissao' => in_array($in['emissao'] ?? '', ['venda', 'registro', 'prevista'], true) ? $in['emissao'] : 'venda'];
            $pessoas = cf_pessoas(false); $cat = OmieEnvio::catalogo($empresa);
            $linhas = cf_exp_candidatas($pdo, $empresa, $tipo, $ids ?: null);
            if ($acao === 'enviar_api' && count($linhas) !== count($ids)) $falha('alguma linha selecionada já foi exportada ou não está confirmada — recarregue a página');
            $porQuem = (string)($u['nome'] ?? $u['login'] ?? 'portal');
            if ($acao === 'conferir_api') {
                $res = []; $restantes = [];
                foreach ($linhas as $l) {
                    if ($orcamento()) { $restantes[] = (int)$l['id']; continue; }
                    try { $r = cf_exp_conferir_api($pdo, $empresa, $tipo, $l, $pessoas, $empresas[$empresa], $opts, $cat, $porQuem); }
                    catch (OmieContinuar $e) { $restantes[] = (int)$l['id']; continue; }   // lista grande no meio do caminho: esta e as próximas voltam no próximo bloco
                    $res[(int)$l['id']] = ['erros' => $r['erros'], 'avisos' => $r['avisos'], 'fornecedor' => $r['pedido']['codigo_cliente_fornecedor'] ?? null, 'existente' => !empty($r['existente']), 'dup' => $r['dup'] ?? null, 'capa' => (string)$l['capa_cod'], 'codigo' => (string)$l['codigo_integracao']];
                    // conferiu sem erro: o erro do último envio (ex. "cliente não encontrado") já não vale — limpa para não ficar aparecendo
                    if (!$r['erros'] && !empty($l['omie_erro'])) $pdo->prepare('UPDATE cf_lancamentos SET omie_erro = NULL WHERE id = ?')->execute([(int)$l['id']]);
                }
                exit(json_encode(['ok' => true, 'linhas' => $res, 'restantes' => $restantes], JSON_UNESCAPED_UNICODE));
            }
            // enviar: linha a linha; cada uma independente (o Omie não tem transação entre títulos)
            // o navegador envia em blocos de 5 (evita o 504 da Hostinger); os blocos seguintes reaproveitam o mesmo registro de envio
            $expId = (int)($in['exportacao_id'] ?? 0);
            if ($expId) { $st = $pdo->prepare("SELECT id FROM cf_exportacoes WHERE id = ? AND empresa = ? AND tipo = ? AND modo = 'api' AND status = 'gerada'"); $st->execute([$expId, $empresa, $tipo]); if (!$st->fetch()) $expId = 0; }
            if (!$expId) {
                $pdo->prepare("INSERT INTO cf_exportacoes (tipo, empresa, modo, arquivo_nome, arquivo_path, n_linhas, total, data_registro, avisos, gerado_por) VALUES (?,?,'api','(envio pela API)','',0,0,?,'[]',?)")
                    ->execute([$tipo, $empresa, $reg, $u['id']]);
                $expId = (int)$pdo->lastInsertId();
            }
            $enviadas = []; $falhas = []; $avisos = []; $total = 0.0; $parou = null; $restantes = []; $semPix = [];
            foreach ($linhas as $l) {
                $cod = (string)$l['codigo_integracao'];
                if (!$parou && $orcamento()) { $restantes[] = (int)$l['id']; continue; }   // sobra para o próximo bloco (não é falha)
                if ($parou) { $falhas[] = ['id' => (int)$l['id'], 'codigo' => $cod, 'msg' => 'não tentado: ' . $parou]; continue; }
                try { $r = cf_exp_conferir_api($pdo, $empresa, $tipo, $l, $pessoas, $empresas[$empresa], $opts, $cat, $porQuem); }
                catch (OmieContinuar $e) { $restantes[] = (int)$l['id']; continue; }   // lista grande no meio do caminho: volta no próximo bloco
                catch (Throwable $e) {
                    // erro de comunicação/anti-abuso na conferência: para o lote (insistir só piora o bloqueio)
                    $parou = 'API do Omie indisponível — ' . $e->getMessage();
                    $falhas[] = ['id' => (int)$l['id'], 'codigo' => $cod, 'msg' => 'não tentado: ' . $parou]; continue;
                }
                foreach ($r['avisos'] as $a) $avisos[] = "$cod: $a";
                if (!$r['erros'] && !empty($r['existente'])) {
                    // já estava no Omie com nosso código (envio anterior que falhou na resposta): vincula em vez de reenviar —
                    // antes confirma que ainda existe (a lista pode ter dias; se foi excluído à mão no Omie, segue para incluir)
                    $omieId = (int)$r['existente']['codigo_lancamento_omie'];
                    try { $ainda = OmieEnvio::consultarPorOmieId($empresa, $tipo, $omieId); } catch (Throwable $e) { $ainda = $r['existente']; }
                    if (!$ainda) { OmieEnvio::lembrarTitulo($empresa, $tipo, $cod, null); $r['existente'] = null; }
                    // envio anterior cortado entre a inclusão e o Pix (incluir() faz em 2 passos): título lá, sem forma de pagamento → aplica o Pix agora
                    elseif ($tipo === 'P' && !empty($r['pedido']['cnab_integracao_bancaria']) && is_array($ainda) && isset($ainda['cnab_integracao_bancaria'])
                            && (string)($ainda['cnab_integracao_bancaria']['codigo_forma_pagamento'] ?? '') === '' && !OmieEnvio::baixado($ainda)) {
                        $pr = OmieEnvio::aplicarPix($empresa, $omieId, (int)($r['pedido']['id_conta_corrente'] ?? 0), $r['pedido']['cnab_integracao_bancaria']);
                        cf_exp_pix_resultado($pdo, $expId, $l, $empresa, $omieId, $r['pedido'], $pr, (int)$u['id'], $avisos, $parou, $semPix);
                    }
                }
                if (!$r['erros'] && !empty($r['existente'])) {
                    $omieId = (int)$r['existente']['codigo_lancamento_omie'];
                    $pdo->prepare("UPDATE cf_lancamentos SET status = 'exportado', exportacao_id = ?, omie_id = ?, omie_erro = NULL, alteracao_pos_exportacao = 0 WHERE id = ?")->execute([$expId, $omieId, (int)$l['id']]);
                    cf_exp_log_envio($pdo, $expId, $l, $empresa, $tipo, 'incluir', 'ok', $omieId, $r['pedido'], $r['existente'], 'já existia no Omie com este código — vinculado sem reenviar', (int)$u['id'], true);
                    $enviadas[] = ['id' => (int)$l['id'], 'codigo' => $cod, 'omie_id' => $omieId, 'vinculado' => true]; $total += (float)$l['valor']; continue;
                }
                if ($r['erros']) {
                    $msg = implode(' | ', $r['erros']);
                    $pdo->prepare('UPDATE cf_lancamentos SET omie_erro = ? WHERE id = ?')->execute([$msg, (int)$l['id']]);
                    cf_exp_log_envio($pdo, null, $l, $empresa, $tipo, 'incluir', 'recusado', null, $r['pedido'], null, $msg, (int)$u['id']);
                    $falhas[] = ['id' => (int)$l['id'], 'codigo' => $cod, 'msg' => $msg]; continue;
                }
                $ccL = (int)($r['pedido']['id_conta_corrente'] ?? 0);
                if ($tipo === 'P' && !empty($r['pedido']['cnab_integracao_bancaria']) && isset($semPix[$ccL])) {
                    $msg = "não enviado: a conta corrente {$semPix[$ccL]} não está habilitada no Omie para pagar por Pix/transferência (o título ficaria sem Pix). Habilite a conta no Omie ou troque a conta corrente destas linhas e envie de novo";
                    $pdo->prepare('UPDATE cf_lancamentos SET omie_erro = ? WHERE id = ?')->execute([$msg, (int)$l['id']]);
                    $falhas[] = ['id' => (int)$l['id'], 'codigo' => $cod, 'msg' => $msg]; continue;
                }
                try {
                    $resp = OmieEnvio::incluir($empresa, $tipo, $r['pedido']);
                    $omieId = (int)($resp['codigo_lancamento_omie'] ?? 0);
                    if (($resp['codigo_status'] ?? '0') !== '0' || !$omieId) throw new RuntimeException('Omie respondeu: ' . ($resp['descricao_status'] ?? json_encode($resp)));
                    // a resposta do Incluir já traz codigo_status "0" + o código Omie: é a confirmação (a consulta extra por título foi retirada — dobrava o tempo do envio)
                    $okVer = true;
                    $pdo->prepare("UPDATE cf_lancamentos SET status = 'exportado', exportacao_id = ?, omie_id = ?, omie_erro = NULL, alteracao_pos_exportacao = 0 WHERE id = ?")->execute([$expId, $omieId, (int)$l['id']]);
                    cf_exp_log_envio($pdo, $expId, $l, $empresa, $tipo, 'incluir', 'ok', $omieId, $r['pedido'], $resp, $okVer ? null : 'incluído, mas a consulta de conferência não bateu', (int)$u['id'], $okVer);
                    if (!$okVer) $avisos[] = "$cod: incluído (cód. $omieId), mas a consulta de conferência não bateu — confira no Omie";
                    $enviadas[] = ['id' => (int)$l['id'], 'codigo' => $cod, 'omie_id' => $omieId]; $total += (float)$l['valor'];
                    if (isset($resp['_pix'])) cf_exp_pix_resultado($pdo, $expId, $l, $empresa, $omieId, $r['pedido'], $resp['_pix'], (int)$u['id'], $avisos, $parou, $semPix);
                } catch (Throwable $e) {
                    $msg = 'erro no envio: ' . $e->getMessage();
                    if (OmieEnvio::erroTemporario($e->getMessage())) $parou = $e->getMessage();   // anti-abuso/indisponível: não insiste nas próximas
                    elseif (preg_match('/n[ãa]o faz parte da estrutura|Client-5001|Tag \[/iu', $e->getMessage())) {
                        // o Omie recusou um CAMPO do pedido: é bug da ferramenta, não da capa — as outras linhas falhariam igual e cada repetição conta como abuso
                        $msg .= ' — isto é um defeito no envio da ferramenta (campo fora da estrutura da API), não um problema da capa; avise para corrigir';
                        $parou = 'o Omie recusou um campo do pedido (defeito da ferramenta, não da capa) — envio interrompido para não bloquear a API; avise para corrigir';
                    }
                    // se o Omie chegou a criar, não deixar órfão: tenta localizar pelo código de integração.
                    // "Lançamento já cadastrado" (Client-102) = entrou num envio anterior que a Hostinger cortou antes de gravar aqui → consulta DIRETA (a lista em cache não sabe dele)
                    $jaCad = (bool)preg_match('/j[áa] cadastrado para o C[óo]digo de Integra|Client-102/iu', $e->getMessage());
                    try { $ex = $parou ? null : ($jaCad ? OmieEnvio::consultarPorIntegracao($empresa, $tipo, $cod) : OmieEnvio::consultar($empresa, $tipo, $cod)); } catch (Throwable $e2) { $ex = null; }
                    if ($ex && !empty($ex['codigo_lancamento_omie']) && abs((float)($ex['valor_documento'] ?? 0) - (float)$l['valor']) > 0.005) {
                        $msg = 'já existe no Omie um título com o código ' . $cod . ' mas com valor diferente (cód. Omie ' . $ex['codigo_lancamento_omie'] . ', R$ ' . number_format((float)$ex['valor_documento'], 2, ',', '.') . ' × R$ ' . number_format((float)$l['valor'], 2, ',', '.') . ') — confira no Omie; se for outro título, exclua-o ou mude o código'; $ex = null;
                    }
                    if ($ex && !empty($ex['codigo_lancamento_omie'])) {
                        $omieId = (int)$ex['codigo_lancamento_omie'];
                        $pdo->prepare("UPDATE cf_lancamentos SET status = 'exportado', exportacao_id = ?, omie_id = ?, omie_erro = NULL WHERE id = ?")->execute([$expId, $omieId, (int)$l['id']]);
                        cf_exp_log_envio($pdo, $expId, $l, $empresa, $tipo, 'incluir', 'ok', $omieId, $r['pedido'], $ex, 'resposta com erro, mas o título existe no Omie: ' . $e->getMessage(), (int)$u['id'], true);
                        $enviadas[] = ['id' => (int)$l['id'], 'codigo' => $cod, 'omie_id' => $omieId]; $total += (float)$l['valor'];
                        $avisos[] = $jaCad ? "$cod: já tinha entrado no Omie num envio anterior (cód. $omieId) — vinculado sem reenviar" : "$cod: o Omie respondeu erro mas o título foi criado (cód. $omieId)"; continue;
                    }
                    $pdo->prepare('UPDATE cf_lancamentos SET omie_erro = ? WHERE id = ?')->execute([$msg, (int)$l['id']]);
                    cf_exp_log_envio($pdo, null, $l, $empresa, $tipo, 'incluir', 'erro', null, $r['pedido'], null, $msg, (int)$u['id']);
                    $falhas[] = ['id' => (int)$l['id'], 'codigo' => $cod, 'msg' => $msg];
                }
            }
            if ($parou) $avisos[] = 'Envio interrompido: ' . $parou . '. As linhas não tentadas continuam pendentes — aguarde e envie de novo (a conferência antes de enviar vai vincular o que já entrou).';
            $resumo = array_merge(array_map(fn($f) => 'ERRO ' . $f['codigo'] . ': ' . $f['msg'], $falhas), $avisos);
            // acumula no registro do envio (pode ser o 2º, 3º… bloco)
            $st = $pdo->prepare('SELECT n_linhas, total, avisos FROM cf_exportacoes WHERE id = ?'); $st->execute([$expId]); $acum = $st->fetch();
            $avAnt = json_decode((string)($acum['avisos'] ?? '[]'), true) ?: [];
            $nTot = (int)$acum['n_linhas'] + count($enviadas); $vTot = (float)$acum['total'] + $total;
            if ($nTot > 0) $pdo->prepare('UPDATE cf_exportacoes SET n_linhas = ?, total = ?, avisos = ? WHERE id = ?')->execute([$nTot, $vTot, json_encode(array_merge($avAnt, $resumo), JSON_UNESCAPED_UNICODE), $expId]);
            elseif (!empty($in['ultimo'])) { $pdo->prepare('DELETE FROM cf_exportacoes WHERE id = ?')->execute([$expId]); $expId = 0; }
            exit(json_encode(['ok' => true, 'exportacao_id' => $expId ?: null, 'enviadas' => $enviadas, 'falhas' => $falhas, 'avisos' => $avisos, 'total' => $total, 'parou' => $parou, 'restantes' => $restantes], JSON_UNESCAPED_UNICODE));
        }
        if ($acao === 'conferir_exportacao') {
            // planilha importada: confere título a título no Omie pelo código de integração
            $id = (int)($in['id'] ?? 0);
            $st = $pdo->prepare('SELECT * FROM cf_exportacoes WHERE id = ?'); $st->execute([$id]);
            if (!($ex = $st->fetch())) $falha('exportação não encontrada');
            if (!OmieApi::disponivel() || !isset(OmieApi::contas()[$ex['empresa']])) $falha('API do Omie não configurada para esta empresa');
            // em blocos (o servidor da Hostinger corta requisições longas — erro 504): o navegador chama de 8 em 8 linhas
            $offset = max(0, (int)($in['offset'] ?? 0)); $limite = min(20, max(1, (int)($in['limite'] ?? 8)));
            $q = $pdo->prepare("SELECT id, codigo_integracao, valor, data_prevista, status, omie_id FROM cf_lancamentos WHERE exportacao_id = ? ORDER BY codigo_integracao"); $q->execute([$id]);
            $todas = $q->fetchAll(); $total = count($todas);
            $conf = $offset === 0 ? [] : (json_decode((string)$ex['conferencia'], true) ?: []);
            $res = [];
            foreach (array_slice($todas, $offset, $limite) as $l) {
                try {
                    $t = OmieEnvio::consultar((string)$ex['empresa'], $ex['tipo'] === 'R' ? 'R' : 'P', (string)$l['codigo_integracao']);
                    if (!$t) $res[] = ['id' => (int)$l['id'], 'codigo' => $l['codigo_integracao'], 'ok' => false, 'msg' => 'NÃO está no Omie (nenhum título com este código de integração)'];
                    else {
                        $vOmie = (float)$t['valor_documento']; $vNosso = (float)$l['valor']; $dOmie = (string)$t['data_vencimento']; $dNosso = OmieEnvio::br((string)$l['data_prevista']);
                        $dif = [];
                        if (abs($vOmie - $vNosso) >= 0.005) $dif[] = 'valor: portal R$ ' . number_format($vNosso, 2, ',', '.') . ' × Omie R$ ' . number_format($vOmie, 2, ',', '.');
                        if ($dOmie !== $dNosso) $dif[] = "vencimento: portal $dNosso × Omie $dOmie";
                        $bate = !$dif;
                        $res[] = ['id' => (int)$l['id'], 'codigo' => $l['codigo_integracao'], 'ok' => $bate, 'existe' => true, 'omie_id' => (int)$t['codigo_lancamento_omie'],
                                  'msg' => $bate ? 'ok — cód. Omie ' . $t['codigo_lancamento_omie'] . ', R$ ' . number_format($vOmie, 2, ',', '.') . ' venc. ' . $dOmie . ', status ' . ($t['status_titulo'] ?? '')
                                                 : 'está no Omie (cód. ' . $t['codigo_lancamento_omie'] . ', status ' . ($t['status_titulo'] ?? '') . ') mas com dados diferentes do portal — ' . implode('; ', $dif) . '. Se o Omie está certo, vincule; se o portal está certo, ajuste no Omie'];
                        if ($bate && !$l['omie_id']) $pdo->prepare('UPDATE cf_lancamentos SET omie_id = ? WHERE id = ?')->execute([(int)$t['codigo_lancamento_omie'], (int)$l['id']]);
                    }
                } catch (Throwable $e) { $res[] = ['id' => (int)$l['id'], 'codigo' => $l['codigo_integracao'], 'ok' => false, 'erro_api' => true, 'msg' => 'não deu para conferir (API do Omie): ' . $e->getMessage() . ' — tente de novo mais tarde']; }
            }
            foreach ($res as $r) $conf[$r['codigo']] = $r;
            $fim = $offset + $limite >= $total;
            $pdo->prepare('UPDATE cf_exportacoes SET conferencia = ?, conferido_em = ' . ($fim ? 'NOW()' : 'conferido_em') . ' WHERE id = ?')->execute([json_encode(array_values($conf), JSON_UNESCAPED_UNICODE), $id]);
            exit(json_encode(['ok' => true, 'linhas' => $res, 'offset' => $offset, 'total' => $total, 'fim' => $fim, 'conferencia' => array_values($conf)], JSON_UNESCAPED_UNICODE));
        }
        if ($acao === 'corrigir_pix') {
            // títulos a pagar de uma exportação por planilha que ficaram como "PIX QR-Code": corrige N por vez, em ordem, pulando os já tratados
            $id = (int)($in['id'] ?? 0); $qtd = min(20, max(1, (int)($in['qtd'] ?? 5)));
            $st = $pdo->prepare("SELECT * FROM cf_exportacoes WHERE id = ? AND tipo = 'P'"); $st->execute([$id]);
            if (!($ex = $st->fetch())) $falha('exportação não encontrada ou não é de contas a pagar');
            $emp = (string)$ex['empresa'];
            if (!OmieApi::disponivel() || !isset(OmieApi::contas()[$emp])) $falha('API do Omie não configurada para esta empresa — as chaves ficam no omie.php da configuração do portal');
            if (($resta = OmieApi::bloqueadoPor($emp)) > 0) $falha('API do Omie bloqueada temporariamente (anti-abuso). Aguarde ' . ceil($resta / 60) . ' min.');
            // envio pela API: só as linhas que têm chave Pix (as sem Pix não têm o que corrigir e ficariam voltando como erro)
            $soComPix = (($ex['modo'] ?? 'planilha') === 'api') ? " AND COALESCE(l.chave_pix, '') <> ''" : '';
            $q = $pdo->prepare("SELECT l.* FROM cf_lancamentos l WHERE l.exportacao_id = ? AND l.tipo = 'P' AND l.status = 'exportado'" . $soComPix . "
                                AND NOT EXISTS (SELECT 1 FROM cf_envios_omie e WHERE e.lancamento_id = l.id AND e.acao = 'alterar' AND e.status = 'ok') ORDER BY l.codigo_integracao LIMIT " . $qtd); $q->execute([$id]);
            $linhas = $q->fetchAll(); $res = [];
            foreach ($linhas as $l) {
                $cod = (string)$l['codigo_integracao'];
                try { $r = OmieEnvio::corrigirPix($emp, $cod, (string)($l['chave_pix'] ?? '')); }
                catch (Throwable $e) { $r = ['status' => 'erro', 'msg' => 'erro na API do Omie: ' . $e->getMessage() . (OmieEnvio::erroTemporario($e->getMessage()) ? ' — aguarde alguns minutos e tente de novo' : ''), 'antes' => null, 'depois' => null]; }
                $stLog = in_array($r['status'], ['corrigido', 'ja_ok'], true) ? 'ok' : ($r['status'] === 'pulado' ? 'recusado' : 'erro');
                cf_exp_log_envio($pdo, $id, $l, $emp, 'P', 'alterar', $stLog, $l['omie_id'] ? (int)$l['omie_id'] : null, $r['antes'] !== null ? ['cnab_antes' => $r['antes']] : null, $r['depois'] !== null ? ['cnab_depois' => $r['depois']] : null, $r['msg'], (int)$u['id'], $r['status'] === 'corrigido');
                $res[] = ['codigo' => $cod, 'status' => $r['status'], 'msg' => $r['msg']];
                if ($r['status'] === 'erro' && OmieEnvio::erroTemporario($r['msg'])) break;
            }
            $q = $pdo->prepare("SELECT COUNT(*) FROM cf_lancamentos l WHERE l.exportacao_id = ? AND l.tipo = 'P' AND l.status = 'exportado'" . $soComPix . " AND NOT EXISTS (SELECT 1 FROM cf_envios_omie e WHERE e.lancamento_id = l.id AND e.acao = 'alterar' AND e.status = 'ok')"); $q->execute([$id]);
            exit(json_encode(['ok' => true, 'linhas' => $res, 'restam' => (int)$q->fetchColumn()], JSON_UNESCAPED_UNICODE));
        }
        if ($acao === 'puxar_nf') {
            // linhas PENDENTES (confirmadas, não enviadas) sem Nota Fiscal: relê a capa guardada com o leitor atual e preenche a NF.
            // Não toca em linha que já tem NF nem em título já enviado ao Omie.
            $empresa = (string)($in['empresa'] ?? ''); if (!isset($empresas[$empresa])) $falha('empresa inválida');
            $tp = ($in['tipo'] ?? 'R') === 'P' ? 'P' : 'R';
            $q = $pdo->prepare("SELECT l.id, l.capa_id, l.codigo_integracao, l.chave_exata, l.linha_xlsx, c.arquivo_path, c.cod AS capa_cod FROM cf_lancamentos l JOIN cf_capas c ON c.id = l.capa_id
                                WHERE l.status = 'confirmado' AND c.status = 'confirmada' AND c.empresa = ? AND l.tipo = ? AND (l.nota_fiscal IS NULL OR l.nota_fiscal = '') ORDER BY l.codigo_integracao"); $q->execute([$empresa, $tp]);
            $parser = cf_parser(); $capas = []; $feitas = []; $semNf = 0; $probs = [];
            foreach ($q->fetchAll() as $l) {
                $cid = (int)$l['capa_id'];
                if (!isset($capas[$cid])) {
                    try { $capas[$cid] = is_file((string)$l['arquivo_path']) ? $parser->parse((string)$l['arquivo_path']) : ['erro' => 'arquivo da capa não está mais no servidor']; }
                    catch (Throwable $e) { $capas[$cid] = ['erro' => 'não consegui reler a capa: ' . $e->getMessage()]; }
                }
                $r = $capas[$cid];
                if (isset($r['erro'])) { $probs[] = $l['codigo_integracao'] . ': ' . $r['erro']; continue; }
                $tc = $tp === 'P' ? 'PAGAR' : 'RECEBER'; $ach = null;
                foreach ($r['linhas'] as $x) if ($x['tipo'] === $tc && ($x['chave_exata'] ?? '') === $l['chave_exata']) { $ach = $x; break; }
                if (!$ach) foreach ($r['linhas'] as $x) if ($x['tipo'] === $tc && (int)$x['linha_xlsx'] === (int)$l['linha_xlsx']) { $ach = $x; break; }
                if (!$ach) { $probs[] = $l['codigo_integracao'] . ': linha não encontrada na capa guardada'; continue; }
                $nf = (string)($ach['nota_fiscal'] ?? '');
                if ($nf === '') { $semNf++; continue; }
                $pdo->prepare('UPDATE cf_lancamentos SET nota_fiscal = ? WHERE id = ?')->execute([$nf, (int)$l['id']]);
                $feitas[] = $l['codigo_integracao'] . ' → ' . $nf;
            }
            exit(json_encode(['ok' => true, 'feitas' => $feitas, 'sem_nf' => $semNf, 'problemas' => $probs], JSON_UNESCAPED_UNICODE));
        }
        if ($acao === 'conferir_nf') {
            $empresa = (string)($in['empresa'] ?? ''); if (!isset($empresas[$empresa])) $falha('empresa inválida');
            // reprocessa a capa guardada de cada exportação a pagar com o leitor atual e compara a Nota Fiscal com o que foi enviado (sem chamar o Omie)
            $st = $pdo->prepare("SELECT e.id, e.modo, e.gerado_em FROM cf_exportacoes e WHERE e.empresa = ? AND e.tipo = 'P' AND e.status = 'gerada' ORDER BY e.id"); $st->execute([$empresa]);
            $parser = cf_parser(); $out = []; $capas = [];
            foreach ($st->fetchAll() as $ex) {
                $q = $pdo->prepare("SELECT l.id, l.capa_id, l.codigo_integracao, l.nota_fiscal, l.chave_exata, l.chave_estavel, l.linha_xlsx, l.omie_id, l.cf_raw, l.valor, l.data_prevista, l.natureza, c.arquivo_path, c.cod AS capa_cod, c.cliente AS capa_cliente,
                                    (SELECT COUNT(*) FROM cf_envios_omie v WHERE v.lancamento_id = l.id AND v.acao = 'alterar' AND v.status = 'ok' AND v.mensagem LIKE 'Nota Fiscal%') AS nf_corrigida
                                    FROM cf_lancamentos l JOIN cf_capas c ON c.id = l.capa_id WHERE l.exportacao_id = ? AND l.tipo = 'P' AND l.status = 'exportado' ORDER BY l.codigo_integracao"); $q->execute([(int)$ex['id']]);
                foreach ($q->fetchAll() as $l) {
                    $cid = (int)$l['capa_id'];
                    if (!isset($capas[$cid])) {
                        try { $capas[$cid] = is_file((string)$l['arquivo_path']) ? $parser->parse((string)$l['arquivo_path']) : ['erro' => 'arquivo da capa não está mais no servidor']; }
                        catch (Throwable $e) { $capas[$cid] = ['erro' => 'não consegui reler a capa: ' . $e->getMessage()]; }
                    }
                    $r = $capas[$cid]; $nova = null; $obs = null;
                    if (isset($r['erro'])) $obs = $r['erro'];
                    else {
                        $ach = null;
                        foreach ($r['linhas'] as $x) if ($x['tipo'] === 'PAGAR' && ($x['chave_exata'] ?? '') === $l['chave_exata']) { $ach = $x; break; }
                        if (!$ach) foreach ($r['linhas'] as $x) if ($x['tipo'] === 'PAGAR' && (int)$x['linha_xlsx'] === (int)$l['linha_xlsx']) { $ach = $x; break; }
                        if (!$ach) $obs = 'linha não encontrada na capa guardada (a capa mudou depois da exportação)';
                        else { $nova = (string)($ach['nota_fiscal'] ?? ''); foreach ($ach['flags'] as $f) if (str_starts_with($f, 'CONDICAO_') || str_starts_with($f, 'GRAVE:CONDICAO')) $obs = cf_flag_curto($f); }
                    }
                    $atual = (string)($l['nota_fiscal'] ?? '');
                    if ($nova !== null && $nova !== $atual) $out[] = ['exportacao' => (int)$ex['id'], 'modo' => (string)($ex['modo'] ?? 'planilha'), 'quando' => substr((string)$ex['gerado_em'], 0, 10), 'id' => (int)$l['id'], 'codigo' => (string)$l['codigo_integracao'], 'capa' => (string)$l['capa_cod'] . ' ' . mb_substr((string)$l['capa_cliente'], 0, 28),
                        'favorecido' => (string)$l['cf_raw'], 'valor' => (float)$l['valor'], 'data' => (string)$l['data_prevista'], 'nf_atual' => $atual, 'nf_nova' => $nova, 'obs' => $obs, 'corrigida' => (int)$l['nf_corrigida'] > 0, 'omie_id' => (int)$l['omie_id']];
                    elseif ($obs && $nova === null) $out[] = ['exportacao' => (int)$ex['id'], 'modo' => (string)($ex['modo'] ?? 'planilha'), 'quando' => substr((string)$ex['gerado_em'], 0, 10), 'id' => (int)$l['id'], 'codigo' => (string)$l['codigo_integracao'], 'capa' => (string)$l['capa_cod'],
                        'favorecido' => (string)$l['cf_raw'], 'valor' => (float)$l['valor'], 'data' => (string)$l['data_prevista'], 'nf_atual' => $atual, 'nf_nova' => null, 'obs' => $obs, 'corrigida' => false, 'omie_id' => (int)$l['omie_id']];
                }
            }
            exit(json_encode(['ok' => true, 'linhas' => $out, 'exportacoes' => $st->rowCount()], JSON_UNESCAPED_UNICODE));
        }
        if ($acao === 'corrigir_nf') {
            $empresa = (string)($in['empresa'] ?? ''); if (!isset($empresas[$empresa])) $falha('empresa inválida');
            // aplica no Omie a Nota Fiscal relida da capa (lista de ids vinda de conferir_nf), poucos por vez
            if (!OmieApi::disponivel() || !isset(OmieApi::contas()[$empresa])) $falha('API do Omie não configurada para esta empresa — as chaves ficam no omie.php da configuração do portal');
            if (($resta = OmieApi::bloqueadoPor($empresa)) > 0) $falha('API do Omie bloqueada temporariamente (anti-abuso). Aguarde ' . ceil($resta / 60) . ' min.');
            $itens = array_slice((array)($in['itens'] ?? []), 0, 5); $res = [];
            foreach ($itens as $it) {
                $st = $pdo->prepare("SELECT l.*, c.empresa AS emp FROM cf_lancamentos l JOIN cf_capas c ON c.id = l.capa_id WHERE l.id = ? AND l.tipo = 'P' AND l.status = 'exportado'"); $st->execute([(int)($it['id'] ?? 0)]);
                if (!($l = $st->fetch()) || $l['emp'] !== $empresa) { $res[] = ['id' => (int)($it['id'] ?? 0), 'codigo' => '?', 'status' => 'erro', 'msg' => 'linha não encontrada ou não é desta empresa']; continue; }
                $nf = mb_substr(trim((string)($it['nf'] ?? '')), 0, 20); $cod = (string)$l['codigo_integracao'];
                try { $r = OmieEnvio::corrigirNf($empresa, $cod, $l['omie_id'] ? (int)$l['omie_id'] : null, $nf); }
                catch (Throwable $e) { $r = ['status' => 'erro', 'msg' => 'erro na API do Omie: ' . $e->getMessage() . (OmieEnvio::erroTemporario($e->getMessage()) ? ' — aguarde alguns minutos e tente de novo' : ''), 'antes' => null, 'depois' => null]; }
                $stLog = in_array($r['status'], ['corrigido', 'ja_ok'], true) ? 'ok' : ($r['status'] === 'pulado' ? 'recusado' : 'erro');
                cf_exp_log_envio($pdo, (int)$l['exportacao_id'], $l, $empresa, 'P', 'alterar', $stLog, $l['omie_id'] ? (int)$l['omie_id'] : null, ['nf_antes' => $r['antes']], ['nf_depois' => $r['depois']], 'Nota Fiscal: ' . $r['msg'], (int)$u['id'], $r['status'] === 'corrigido');
                if (in_array($r['status'], ['corrigido', 'ja_ok'], true)) $pdo->prepare("UPDATE cf_lancamentos SET nota_fiscal = ? WHERE id = ?")->execute([$nf !== '' ? $nf : null, (int)$l['id']]);
                $res[] = ['id' => (int)$l['id'], 'codigo' => $cod, 'status' => $r['status'], 'msg' => $r['msg']];
                if ($r['status'] === 'erro' && OmieEnvio::erroTemporario($r['msg'])) break;
            }
            exit(json_encode(['ok' => true, 'linhas' => $res], JSON_UNESCAPED_UNICODE));
        }
        if ($acao === 'buscar_cliente') {
            // cadastros parecidos no Omie (lista em cache) para o usuário escolher como cliente/fornecedor da linha
            $empresa = (string)($in['empresa'] ?? ''); if (!isset($empresas[$empresa])) $falha('empresa inválida');
            if (!OmieApi::disponivel() || !isset(OmieApi::contas()[$empresa])) $falha('API do Omie não configurada para esta empresa — as chaves ficam no omie.php da configuração do portal');
            $termo = trim((string)($in['termo'] ?? '')); if ($termo === '') $falha('digite parte do nome ou o CPF/CNPJ para buscar');
            if (!empty($in['atualizar'])) { try { OmieEnvio::cadastros($empresa, true); } catch (Throwable $e) {} }
            $lista = array_map(fn($c) => ['codigo' => (int)$c['codigo_cliente_omie'], 'nome' => (string)$c['razao_social'], 'fantasia' => (string)($c['nome_fantasia'] ?? ''), 'doc' => (string)($c['cnpj_cpf'] ?? ''), 'inativo' => ($c['inativo'] ?? 'N') === 'S', 'pontos' => (int)($c['pontos'] ?? 0), 'de' => (int)($c['de'] ?? 0)], OmieEnvio::buscarCadastros($empresa, $termo));
            exit(json_encode(['ok' => true, 'lista' => $lista], JSON_UNESCAPED_UNICODE));
        }
        if ($acao === 'usar_cliente' || $acao === 'cadastrar_cliente') {
            // define o cliente/fornecedor da linha: um cadastro existente (pelo documento, ou pelo nome exato se não tiver documento) ou um novo, criado agora no Omie
            $empresa = (string)($in['empresa'] ?? ''); if (!isset($empresas[$empresa])) $falha('empresa inválida');
            // ids: a linha clicada e, opcionalmente, as outras linhas do mesmo cliente (ex.: 14 parcelas) — todas têm que estar pendentes e ser da mesma empresa
            $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['ids'] ?? [(int)($in['id'] ?? 0)])))));
            if (!$ids) $falha('nenhuma linha informada');
            $st = $pdo->prepare("SELECT l.*, c.empresa AS emp FROM cf_lancamentos l JOIN cf_capas c ON c.id = l.capa_id WHERE l.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND l.status = 'confirmado'"); $st->execute($ids);
            $linhas = $st->fetchAll();
            if (count($linhas) !== count($ids)) $falha('alguma das linhas não está mais confirmada/pendente de exportação — recarregue a página');
            foreach ($linhas as $x) if ($x['emp'] !== $empresa) $falha('as linhas precisam ser todas da empresa ' . strtoupper($empresa) . ' — recarregue a página');
            $l = $linhas[0];
            if ($acao === 'cadastrar_cliente') {
                if (!OmieApi::disponivel() || !isset(OmieApi::contas()[$empresa])) $falha('API do Omie não configurada para esta empresa');
                if (($resta = OmieApi::bloqueadoPor($empresa)) > 0) $falha('API do Omie bloqueada temporariamente (anti-abuso). Aguarde ' . ceil($resta / 60) . ' min.');
                try { $r = OmieEnvio::incluirCadastro($empresa, (string)($in['nome'] ?? ''), (string)($in['doc'] ?? ''), (string)($in['email'] ?? ''), $in['endereco'] ?? null); }
                catch (Throwable $e) { $falha('não cadastrei no Omie: ' . $e->getMessage() . (OmieEnvio::erroTemporario($e->getMessage()) ? ' — aguarde alguns minutos e tente de novo' : '')); }
                $cad = $r['cadastro'];
                cf_exp_log_envio($pdo, $l['exportacao_id'] ? (int)$l['exportacao_id'] : null, $l, $empresa, $l['tipo'] === 'R' ? 'R' : 'P', 'incluir', 'ok', (int)$cad['codigo_cliente_omie'], $r['pedido'], $cad, 'cliente/fornecedor ' . $r['msg'], (int)$u['id'], true);
                $msg = $r['msg'];
            } else {
                $cod = (int)($in['codigo'] ?? 0); $cad = null;
                foreach (OmieEnvio::cadastros($empresa)['por_nome'] as $lista) foreach ($lista as $c) if ((int)$c['codigo_cliente_omie'] === $cod) { $cad = $c; break 2; }
                if (!$cad) $falha('cadastro não encontrado na lista do Omie — clique em "atualizar lista" e tente de novo');
                $msg = 'cliente definido: ' . $cad['razao_social'] . ' (cód. ' . $cad['codigo_cliente_omie'] . ')';
            }
            // guarda o documento (identifica sem ambiguidade); sem documento, o nome exato do cadastro
            $valor = preg_replace('/\D+/', '', (string)($cad['cnpj_cpf'] ?? '')); if (!in_array(strlen($valor), [11, 14], true)) $valor = mb_substr((string)$cad['razao_social'], 0, 60);
            $up = $pdo->prepare('UPDATE cf_lancamentos SET cliente_omie = ? WHERE id = ?'); foreach ($ids as $i) $up->execute([$valor, $i]);
            if (count($ids) > 1) $msg .= ' — aplicado em ' . count($ids) . ' linhas';
            exit(json_encode(['ok' => true, 'msg' => $msg, 'valor' => $valor, 'nome' => (string)$cad['razao_social'], 'linhas' => count($ids)], JSON_UNESCAPED_UNICODE));
        }
        if ($acao === 'vincular_manual') {
            // a linha já está no Omie, lançada à mão: o portal adota o título existente (não cria nem altera nada no Omie)
            $empresa = (string)($in['empresa'] ?? ''); if (!isset($empresas[$empresa])) $falha('empresa inválida — recarregue a página');
            $id = (int)($in['id'] ?? 0); $omieId = (int)($in['omie_id'] ?? 0);
            $st = $pdo->prepare("SELECT l.* FROM cf_lancamentos l JOIN cf_capas c ON c.id = l.capa_id WHERE l.id = ? AND l.status = 'confirmado' AND c.empresa = ?"); $st->execute([$id, $empresa]);
            if (!($l = $st->fetch()) || !$omieId) $falha('A linha não está mais pendente de envio (ou faltou o título) — recarregue a página e confira de novo.');
            $st = $pdo->prepare('SELECT id, codigo_integracao FROM cf_lancamentos WHERE omie_id = ? AND id <> ? LIMIT 1'); $st->execute([$omieId, $id]);
            if ($o = $st->fetch()) $falha('Este título do Omie (cód. ' . $omieId . ') já está vinculado à linha ' . $o['codigo_integracao'] . '. Confira de novo para o portal procurar outro título.');
            $tipoL = $l['tipo'] === 'R' ? 'R' : 'P';
            try { $t = OmieEnvio::consultarPorOmieId($empresa, $tipoL, $omieId); }
            catch (Throwable $e) { $falha('Não consegui consultar o título no Omie agora: ' . $e->getMessage() . '. Aguarde um minuto e tente de novo — nada foi alterado.'); }
            if (!$t) $falha('O título cód. ' . $omieId . ' não existe mais no Omie (foi excluído?). Confira de novo antes de enviar.');
            if ((string)($t['codigo_lancamento_integracao'] ?? '') !== '') $falha('O título cód. ' . $omieId . ' já tem código de integração (' . $t['codigo_lancamento_integracao'] . ') — pertence a outra linha do portal.');
            if (abs((float)($t['valor_documento'] ?? 0) - (float)$l['valor']) > 0.005) $falha('O valor do título no Omie (R$ ' . number_format((float)$t['valor_documento'], 2, ',', '.') . ') é diferente do da linha (' . cf_brl($l['valor']) . '). Não vinculei: corrija um dos dois primeiro.');
            $pdo->prepare("UPDATE cf_lancamentos SET status = 'exportado', omie_id = ?, omie_erro = NULL, snapshot_exp = ?, alteracao_pos_exportacao = 0 WHERE id = ?")->execute([$omieId, json_encode(cf_retrato($l), JSON_UNESCAPED_UNICODE), $id]);
            cf_exp_log_envio($pdo, null, $l, $empresa, $tipoL, 'incluir', 'ok', $omieId, null, ['data_vencimento' => $t['data_vencimento'] ?? null, 'status_titulo' => $t['status_titulo'] ?? null],
                'vinculado a título já lançado à mão no Omie (venc. ' . ($t['data_vencimento'] ?? '?') . ', ' . ($t['status_titulo'] ?? '?') . ') por ' . ($u['nome'] ?? '') . ' — nada foi criado nem alterado no Omie', (int)$u['id'], true);
            exit(json_encode(['ok' => true, 'msg' => $l['codigo_integracao'] . ' vinculado ao título ' . $omieId . ' do Omie.'], JSON_UNESCAPED_UNICODE));
        }
        if ($acao === 'liberar_dup') {
            // o usuário conferiu: o título parecido do Omie é OUTRO pagamento → esta linha pode ser enviada
            $id = (int)($in['id'] ?? 0);
            $st = $pdo->prepare("SELECT * FROM cf_lancamentos WHERE id = ? AND status = 'confirmado'"); $st->execute([$id]);
            if (!($l = $st->fetch())) $falha('A linha não está mais pendente de envio — recarregue a página.');
            $fl = json_decode((string)$l['flags'], true) ?: [];
            $fl[] = 'DUP_MANUAL_LIBERADA (título parecido no Omie conferido por ' . ($u['nome'] ?? '') . ' em ' . date('d/m/Y H:i') . ': é outro pagamento)';
            $pdo->prepare('UPDATE cf_lancamentos SET flags = ? WHERE id = ?')->execute([json_encode($fl, JSON_UNESCAPED_UNICODE), $id]);
            exit(json_encode(['ok' => true]));
        }
        if ($acao === 'vincular_linha') {
            // título existe no Omie com nosso código mas com valor/vencimento diferentes: o usuário decide que o Omie está certo → só guarda o vínculo
            $id = (int)($in['id'] ?? 0); $omieId = (int)($in['omie_id'] ?? 0);
            if (!$id || !$omieId) $falha('dados incompletos');
            $pdo->prepare("UPDATE cf_lancamentos SET omie_id = ?, omie_erro = NULL WHERE id = ? AND status = 'exportado'")->execute([$omieId, $id]);
            exit(json_encode(['ok' => true]));
        }
        if ($acao === 'devolver_linha') {
            // linha "exportada" por planilha que não chegou no Omie: volta para confirmado para enviar de novo (pela API ou nova planilha)
            $id = (int)($in['id'] ?? 0);
            $st = $pdo->prepare("SELECT * FROM cf_lancamentos WHERE id = ? AND status = 'exportado'"); $st->execute([$id]);
            if (!($l = $st->fetch())) $falha('linha não está como exportada');
            $pdo->prepare("UPDATE cf_lancamentos SET status = 'confirmado', exportacao_id = NULL, omie_id = NULL, omie_erro = ?, alteracao_pos_exportacao = 0 WHERE id = ?")
                ->execute(['devolvida em ' . date('d/m/Y H:i') . ' — não estava no Omie após a importação da planilha', $id]);
            cf_exp_log_envio($pdo, $l['exportacao_id'] ? (int)$l['exportacao_id'] : null, $l, (string)($in['empresa'] ?? ''), $l['tipo'] === 'R' ? 'R' : 'P', 'incluir', 'recusado', null, null, null, 'linha devolvida para confirmado: título não encontrado no Omie após importação da planilha', (int)$u['id']);
            exit(json_encode(['ok' => true]));
        }
        if ($acao === 'forcar_reenvio') {
            // título excluído à mão no Omie: a linha (que no portal continua "exportada") volta para a fila, para ser enviada de novo
            $empresa = (string)($in['empresa'] ?? ''); if (!isset($empresas[$empresa])) $falha('empresa inválida');
            $codigo = strtoupper(trim((string)($in['codigo'] ?? '')));
            if ($codigo === '') $falha('informe o código do título (ex.: 933-R004)');
            $st = $pdo->prepare("SELECT l.* FROM cf_lancamentos l JOIN cf_capas c ON c.id = l.capa_id WHERE l.codigo_integracao = ? AND l.status = 'exportado' AND c.empresa = ? ORDER BY l.id DESC LIMIT 1");
            $st->execute([$codigo, $empresa]);
            if (!($l = $st->fetch())) $falha("não há linha exportada com o código $codigo nesta empresa");
            $tipo = $l['tipo'] === 'R' ? 'R' : 'P';
            if ($apiDisp = (OmieApi::disponivel() && isset(OmieApi::contas()[$empresa]))) {
                try {
                    $t0 = OmieEnvio::titulos($empresa, $tipo)['por_codigo'][$codigo] ?? null;
                    $ainda = $t0 ? OmieEnvio::consultarPorOmieId($empresa, $tipo, (int)$t0['omie_id']) : null;
                } catch (Throwable $e) { $falha('não consegui conferir no Omie agora: ' . $e->getMessage()); }
                if ($ainda) $falha("o título $codigo ainda existe no Omie (status " . ($ainda['status_titulo'] ?? '?') . ') — só force o reenvio de título que foi excluído lá');
                OmieEnvio::lembrarTitulo($empresa, $tipo, $codigo, null);
            }
            $pdo->prepare("UPDATE cf_lancamentos SET status = 'confirmado', exportacao_id = NULL, omie_id = NULL, alteracao_pos_exportacao = 0, omie_erro = ? WHERE id = ?")
                ->execute(['reenvio forçado em ' . date('d/m/Y H:i') . ' por ' . $u['nome'] . ' — título não existe mais no Omie', (int)$l['id']]);
            cf_exp_log_envio($pdo, $l['exportacao_id'] ? (int)$l['exportacao_id'] : null, $l, $empresa, $tipo, 'incluir', 'recusado', null, null, null, 'reenvio forçado: linha voltou para a fila (título excluído no Omie)', (int)$u['id']);
            exit(json_encode(['ok' => true, 'msg' => "$codigo voltou para a fila de envio" . ($apiDisp ? ' (conferido: não existe mais no Omie)' : ' (sem API: não deu para conferir no Omie)')], JSON_UNESCAPED_UNICODE));
        }
        if ($acao === 'desfazer_linha') {
            $empresa = (string)($in['empresa'] ?? ''); if (!isset($empresas[$empresa])) $falha('empresa inválida');
            $st = $pdo->prepare("SELECT l.* FROM cf_lancamentos l JOIN cf_capas c ON c.id = l.capa_id WHERE l.id = ? AND l.status = 'exportado' AND l.omie_id IS NOT NULL AND c.empresa = ?"); $st->execute([(int)($in['id'] ?? 0), $empresa]);
            if (!($l = $st->fetch())) $falha('linha não foi enviada pela API (ou já foi desfeita)');
            $r = cf_exp_desfazer_linha($pdo, $l, $empresa, (int)$u['id']);
            if (!$r['ok']) $falha($r['msg']);
            exit(json_encode(['ok' => true, 'msg' => $r['msg']], JSON_UNESCAPED_UNICODE));
        }
        if ($acao === 'gerar') {
            $empresa = (string)($in['empresa'] ?? ''); $tipo = (string)($in['tipo'] ?? 'P');
            if (!isset($empresas[$empresa]) || !in_array($tipo, ['P', 'R'], true)) $falha('empresa/tipo inválidos');
            $ids = array_values(array_unique(array_map('intval', (array)($in['ids'] ?? []))));
            if (!$ids) $falha('nenhuma linha selecionada');
            $reg = (string)($in['data_registro'] ?? date('Y-m-d'));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $reg)) $reg = date('Y-m-d');
            $opts = ['data_registro' => $reg, 'emissao' => in_array($in['emissao'] ?? '', ['venda', 'registro', 'prevista'], true) ? $in['emissao'] : 'venda'];
            $pessoas = cf_pessoas(false);
            $linhas = cf_exp_candidatas($pdo, $empresa, $tipo, $ids);
            if (count($linhas) !== count($ids)) $falha('alguma linha selecionada já foi exportada ou não está confirmada — recarregue a página');
            $rows = []; $erros = []; $avisos = []; $avisosPor = []; $total = 0.0; $clientes = [];
            foreach ($linhas as $l) {
                $m = Exportacao::montar($l, cf_exp_capa($l), $l['pessoa_id'] ? ($pessoas[(int)$l['pessoa_id']] ?? null) : null, $empresas[$empresa], $opts);
                if ($m['erros']) { $erros[] = $l['codigo_integracao'] . ': ' . implode('; ', $m['erros']); continue; }
                foreach ($m['avisos'] as $a) $avisosPor[$a][] = $l['codigo_integracao'];
                if ($tipo === 'R') $clientes[$m['cols']['C']['s']] = Exportacao::clientePadrao((string)cf_exp_capa($l)['cliente']);
                $rows[] = $m['cols']; $total += (float)$l['valor'];
            }
            if ($erros) $falha('Corrija antes de gerar: ' . implode(' | ', array_slice($erros, 0, 6)));
            // Identidade da importação por planilha: Fornecedor + Categoria + Valor + Vencimento + Parcela + NF. Duas linhas com a mesma
            // identidade (no lote ou contra um título já existente) viram UMA no Omie — a importação "atualiza" em vez de criar. Bloqueia.
            $ident = [];
            foreach ($rows as $i => $r) { $k = implode('|', [CapaParser::key((string)($r['C']['s'] ?? '')), CapaParser::key((string)($r['D']['s'] ?? '')), number_format((float)($r['F']['n'] ?? $linhas[$i]['valor'] ?? 0), 2, '.', ''), (string)($r['K']['d'] ?? ''), (string)($r['V']['n'] ?? ''), CapaParser::key((string)($r['Y']['s'] ?? ''))]); $ident[$k][] = $r['B']['s']; }
            $colisoes = array_filter($ident, fn($c) => count($c) > 1);
            if ($colisoes && empty($in['forcar'])) exit(json_encode(['ok' => false, 'pode_forcar' => true, 'erro' => "Linhas com a MESMA identidade para a importação do Omie (fornecedor + categoria + valor + vencimento + parcela + NF) — o Omie importaria só uma delas:\n- " . implode("\n- ", array_map(fn($c) => implode(' = ', $c), $colisoes)) . "\n\nUse o envio pela API (que identifica pelo código de integração) ou mude vencimento/NF de uma delas."], JSON_UNESCAPED_UNICODE));
            if (OmieApi::disponivel() && isset(OmieApi::contas()[$empresa]) && empty($in['forcar'])) {
                // contra títulos já existentes no Omie (mesmo fornecedor/cliente, valor e vencimento)
                $jaExistem = [];
                foreach ($linhas as $i => $l) {
                    $r = $rows[$i] ?? null; if (!$r) continue;
                    $doc = preg_replace('/\D+/', '', (string)($r['C']['s'] ?? '')); if (!in_array(strlen($doc), [11, 14], true)) continue;
                    try {
                        $pl = OmieApi::call($empresa, 'financas/pesquisartitulos/', 'PesquisarLancamentos', ['nPagina' => 1, 'nRegPorPagina' => 50, 'cNatureza' => $tipo, 'cCPFCNPJCliente' => (string)$r['C']['s'], 'dDtVencDe' => OmieEnvio::br((string)$r['K']['d']), 'dDtVencAte' => OmieEnvio::br((string)$r['K']['d'])]);
                        foreach ($pl['titulosEncontrados'] ?? [] as $t) { $h = $t['cabecTitulo'] ?? $t; if (abs((float)($h['nValorTitulo'] ?? 0) - (float)$l['valor']) < 0.005) { $jaExistem[] = $l['codigo_integracao'] . ' ≈ título ' . ($h['nCodTitulo'] ?? '?') . ' (' . ($h['cCodIntTitulo'] ?: 'sem código') . ')'; break; } }
                    } catch (RuntimeException $e) { /* nenhum título = ok */ }
                }
                if ($jaExistem) exit(json_encode(['ok' => false, 'pode_forcar' => true, 'erro' => "Já existe no Omie um título do mesmo fornecedor/cliente com o mesmo valor e vencimento — a importação por planilha pode ATUALIZAR esse título em vez de criar o novo:\n- " . implode("\n- ", $jaExistem) . "\n\nPrefira o envio pela API, ou gere mesmo assim se tiver certeza."], JSON_UNESCAPED_UNICODE));
            }
            foreach ($avisosPor as $a => $cods) $avisos[] = ucfirst($a) . ' — ' . count($cods) . ' linha(s): ' . implode(', ', array_slice($cods, 0, 12)) . (count($cods) > 12 ? '…' : '');
            if ($tipo === 'R' && $clientes) {
                if (OmieApi::disponivel() && isset(OmieApi::contas()[$empresa])) {
                    // confere na API antes de gerar: cliente que não existe bloqueia (a não ser que o usuário force)
                    $conf = cf_exp_conferir_clientes($empresa, $clientes); $faltam = []; $duvida = [];
                    foreach ($conf as $txt => $r) {
                        if ($r['status'] === 'nao') $faltam[] = "$txt: {$r['msg']}";
                        elseif ($r['status'] !== 'ok') $duvida[] = "$txt: {$r['msg']}";
                    }
                    if ($faltam && empty($in['forcar'])) exit(json_encode(['ok' => false, 'erro' => 'Cliente(s) não encontrado(s) no Omie — cadastre antes de importar, ou gere mesmo assim:' . "\n- " . implode("\n- ", $faltam), 'pode_forcar' => true], JSON_UNESCAPED_UNICODE));
                    foreach (array_merge($faltam, $duvida) as $d) $avisos[] = 'Cliente no Omie — ' . $d;
                } else {
                    $avisos[] = 'Clientes das contas a receber — confira se existem no Omie (API não configurada; senão cadastre com CPF e data de nascimento): ' . implode(', ', array_keys($clientes));
                }
            }

            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO cf_exportacoes (tipo, empresa, arquivo_nome, arquivo_path, n_linhas, total, data_registro, avisos, gerado_por) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$tipo, $empresa, 'tmp', 'tmp', count($rows), $total, $reg, json_encode($avisos, JSON_UNESCAPED_UNICODE), $u['id']]);
            $expId = (int)$pdo->lastInsertId();
            $agora = new DateTimeImmutable();
            $nome = Exportacao::nomeArquivo($tipo, $empresa, $expId, $agora);
            $dir = cf_data_dir() . '/exportacoes/' . $agora->format('Y');
            if (!is_dir($dir)) @mkdir($dir, 0750, true);
            $path = $dir . '/' . $nome;
            OmieXlsx::gerar($modelos[$tipo], $rows, $path);
            $pdo->prepare('UPDATE cf_exportacoes SET arquivo_nome = ?, arquivo_path = ? WHERE id = ?')->execute([$nome, $path, $expId]);
            $pdo->prepare("UPDATE cf_lancamentos SET status = 'exportado', exportacao_id = ?, alteracao_pos_exportacao = 0 WHERE id IN (" . implode(',', $ids) . ") AND status = 'confirmado'")->execute([$expId]);
            $pdo->commit();
            exit(json_encode(['ok' => true, 'exportacao_id' => $expId, 'arquivo' => $nome, 'n' => count($rows), 'total' => $total, 'avisos' => $avisos], JSON_UNESCAPED_UNICODE));
        }
        if ($acao === 'desfazer') {
            $id = (int)($in['id'] ?? 0);
            $st = $pdo->prepare("SELECT * FROM cf_exportacoes WHERE id = ? AND status = 'gerada'"); $st->execute([$id]);
            if (!($ex = $st->fetch())) $falha('exportação não encontrada ou já desfeita');
            if (($ex['modo'] ?? 'planilha') === 'api') {
                // exclui título a título no Omie; o que já tem baixa fica e é reportado
                $q = $pdo->prepare("SELECT * FROM cf_lancamentos WHERE exportacao_id = ? AND status = 'exportado'"); $q->execute([$id]);
                $okN = 0; $recusas = [];
                foreach ($q->fetchAll() as $l) { $r = cf_exp_desfazer_linha($pdo, $l, (string)$ex['empresa'], (int)$u['id']); if ($r['ok']) $okN++; else $recusas[] = $l['codigo_integracao'] . ': ' . $r['msg']; }
                $q = $pdo->prepare("SELECT COUNT(*) FROM cf_lancamentos WHERE exportacao_id = ? AND status = 'exportado'"); $q->execute([$id]); $restam = (int)$q->fetchColumn();
                $av = json_decode((string)$ex['avisos'], true) ?: [];
                foreach ($recusas as $rc) $av[] = 'DESFAZER — ' . $rc;
                $pdo->prepare('UPDATE cf_exportacoes SET status = ?, avisos = ?, n_linhas = ? WHERE id = ?')->execute([$restam ? 'gerada' : 'desfeita', json_encode($av, JSON_UNESCAPED_UNICODE), $restam, $id]);
                exit(json_encode(['ok' => true, 'excluidos' => $okN, 'recusas' => $recusas], JSON_UNESCAPED_UNICODE));
            }
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE cf_lancamentos SET status = 'confirmado', exportacao_id = NULL WHERE exportacao_id = ? AND status = 'exportado'")->execute([$id]);
            $pdo->prepare("UPDATE cf_exportacoes SET status = 'desfeita' WHERE id = ?")->execute([$id]);
            $pdo->commit();
            exit(json_encode(['ok' => true]));
        }
        if ($acao === 'aplicar_alteracao') {   // alteração depois da exportação → aplica no Omie pela API e confere
            $empresa = (string)($in['empresa'] ?? ''); if (!isset($empresas[$empresa])) $falha('empresa inválida — recarregue a página');
            $st = $pdo->prepare("SELECT l.* FROM cf_lancamentos l JOIN cf_capas c ON c.id = l.capa_id WHERE l.id = ? AND c.empresa = ? AND l.alteracao_pos_exportacao = 1 AND l.status IN ('exportado','removido')");
            $st->execute([(int)($in['id'] ?? 0), $empresa]);
            if (!($l = $st->fetch())) $falha('linha não está mais na lista de alterações — recarregue a página');
            if (!OmieApi::disponivel() || !isset(OmieApi::contas()[$empresa])) $falha('API do Omie não configurada para esta empresa');
            if (($resta = OmieApi::bloqueadoPor($empresa)) > 0) $falha('API do Omie bloqueada temporariamente (anti-abuso). Aguarde ' . ceil($resta / 60) . ' min.');
            $tipoL = $l['tipo'] === 'R' ? 'R' : 'P'; $cod = (string)$l['codigo_integracao'];
            $porQuem = (string)($u['nome'] ?? $u['login'] ?? 'portal');
            try {
                if ($l['status'] === 'removido') {
                    $r = OmieEnvio::excluir($empresa, $tipoL, $cod);
                    $res = ['status' => $r['ok'] ? 'alterado' : 'manual', 'msg' => $r['msg']];
                    if ($r['ok']) $pdo->prepare('UPDATE cf_lancamentos SET alteracao_pos_exportacao = 0, omie_id = NULL WHERE id = ?')->execute([(int)$l['id']]);
                    cf_exp_log_envio($pdo, $l['exportacao_id'] ? (int)$l['exportacao_id'] : null, $l, $empresa, $tipoL, 'excluir', $r['ok'] ? 'ok' : 'erro', null, null, null, $r['msg'], (int)$u['id'], $r['ok']);
                    exit(json_encode(['ok' => true] + $res, JSON_UNESCAPED_UNICODE));
                }
                $cat = OmieEnvio::catalogo($empresa);
                $reg = date('Y-m-d');
                $r = cf_exp_conferir_api($pdo, $empresa, $tipoL, $l, cf_pessoas(false), $empresas[$empresa], ['data_registro' => $reg, 'emissao' => 'venda'], $cat, $porQuem);
                $errs = array_values(array_filter($r['erros'], fn($e) => !str_starts_with($e, 'já existe no Omie um título com este código')));
                if ($errs) exit(json_encode(['ok' => true, 'status' => 'erro', 'msg' => 'não dá para aplicar: ' . implode(' · ', $errs)], JSON_UNESCAPED_UNICODE));
                $res = OmieEnvio::aplicarAlteracao($empresa, $tipoL, $cod, $l['omie_id'] ? (int)$l['omie_id'] : null, $r['pedido']);
            } catch (Throwable $e) {
                $res = ['status' => 'erro', 'msg' => 'API do Omie: ' . $e->getMessage() . (OmieEnvio::erroTemporario($e->getMessage()) ? ' (temporário — tente de novo em alguns minutos)' : '')];
            }
            if (in_array($res['status'], ['alterado', 'ja_ok'], true)) {
                $pdo->prepare('UPDATE cf_lancamentos SET alteracao_pos_exportacao = 0, snapshot_exp = ?, omie_erro = NULL, omie_id = COALESCE(omie_id, ?) WHERE id = ?')
                    ->execute([json_encode(cf_retrato($l), JSON_UNESCAPED_UNICODE), isset($res['depois']['codigo_lancamento_omie']) ? (int)$res['depois']['codigo_lancamento_omie'] : null, (int)$l['id']]);
            }
            if ($res['status'] !== 'ja_ok') cf_exp_log_envio($pdo, $l['exportacao_id'] ? (int)$l['exportacao_id'] : null, $l, $empresa, $tipoL, 'alterar', $res['status'] === 'alterado' ? 'ok' : 'erro',
                isset($res['depois']['codigo_lancamento_omie']) ? (int)$res['depois']['codigo_lancamento_omie'] : null, $r['pedido'] ?? null, $res['depois'] ?? null, $res['msg'], (int)$u['id'], $res['status'] === 'alterado');
            exit(json_encode(['ok' => true, 'status' => $res['status'], 'msg' => $res['msg']], JSON_UNESCAPED_UNICODE));
        }
        if ($acao === 'cancelar_alteracao') {
            // desiste da alteração (ex.: título já baixado no Omie): a linha do portal volta a ser como foi exportada
            $st = $pdo->prepare("SELECT * FROM cf_lancamentos WHERE id = ? AND alteracao_pos_exportacao = 1 AND status = 'exportado'"); $st->execute([(int)($in['id'] ?? 0)]);
            if (!($l = $st->fetch())) $falha('linha não está mais na lista de alterações — recarregue a página');
            $snap = json_decode((string)$l['snapshot_exp'], true);
            if (!$snap) $falha('não tenho o retrato de como esta linha foi exportada — use "ajustado à mão"');
            $sets = []; $vals = [];
            foreach (['valor', 'data_prevista', 'categoria', 'nota_fiscal', 'pessoa_id', 'conta_corrente', 'cliente_omie', 'parcela', 'total_parcelas'] as $k) {
                if (!array_key_exists($k, $snap)) continue;
                $sets[] = "$k = ?"; $vals[] = ($snap[$k] === '' && in_array($k, ['categoria', 'nota_fiscal', 'conta_corrente', 'cliente_omie'], true)) ? null : $snap[$k];
            }
            if (($snap['chave_pix'] ?? '') !== '') { $sets[] = 'chave_pix = ?'; $vals[] = $snap['chave_pix']; }
            $vals[] = (int)$l['id'];
            $pdo->prepare('UPDATE cf_lancamentos SET ' . implode(', ', $sets) . ($sets ? ', ' : '') . 'alteracao_pos_exportacao = 0 WHERE id = ?')->execute($vals);
            $emp = (string)($in['empresa'] ?? '');
            cf_exp_log_envio($pdo, $l['exportacao_id'] ? (int)$l['exportacao_id'] : null, $l, $emp, $l['tipo'] === 'R' ? 'R' : 'P', 'alterar', 'recusado', $l['omie_id'] ? (int)$l['omie_id'] : null, null, null,
                'alteração cancelada por ' . ($u['nome'] ?? '') . ': a linha voltou a ser como foi exportada (' . implode(', ', cf_diferencas_exp($snap, $l)) . ')', (int)$u['id']);
            exit(json_encode(['ok' => true, 'msg' => 'alteração cancelada — a linha voltou a ser como está no Omie'], JSON_UNESCAPED_UNICODE));
        }
        if ($acao === 'ajustado') {
            $pdo->prepare('UPDATE cf_lancamentos SET alteracao_pos_exportacao = 0 WHERE id = ?')->execute([(int)($in['id'] ?? 0)]);
            exit(json_encode(['ok' => true]));
        }
        $falha('ação inválida');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $m = $e->getMessage();
        $dica = str_contains($m, 'Omie') ? ' O erro veio do Omie; se for bloqueio/indisponibilidade, aguarde alguns minutos e tente de novo — nada foi perdido, a conferência antes de enviar vincula o que já entrou.'
              : (str_contains($m, 'SQLSTATE') ? ' É um erro do banco de dados do portal — rode a migração em Admin › Migração do banco e tente de novo; se persistir, me avise com esta mensagem.' : ' Se persistir, me avise com esta mensagem.');
        $falha('Falhou: ' . $m . '.' . $dica, 500);
    }
}

/* ---------- tela ---------- */
$empresa = (string)($_GET['empresa'] ?? array_key_first($empresas));
if (!isset($empresas[$empresa])) $empresa = (string)array_key_first($empresas);
$tipo = ($_GET['tipo'] ?? 'P') === 'R' ? 'R' : 'P';
$emp = $empresas[$empresa];
$pessoas = cf_pessoas(false);
$opts = ['data_registro' => date('Y-m-d'), 'emissao' => 'venda'];
$linhas = cf_exp_candidatas($pdo, $empresa, $tipo, null);
// último pedido enviado ao Omie por linha (para diagnóstico quando o envio falha)
$ultPedido = [];
if ($linhas) { $q = $pdo->prepare("SELECT lancamento_id, pedido, mensagem FROM cf_envios_omie WHERE acao = 'incluir' AND lancamento_id IN (" . implode(',', array_map(fn($l) => (int)$l['id'], $linhas)) . ") ORDER BY id"); $q->execute(); foreach ($q->fetchAll() as $r) $ultPedido[(int)$r['lancamento_id']] = $r; }
$contagem = [];
foreach ($pdo->query("SELECT c.empresa, l.tipo, COUNT(*) n FROM cf_lancamentos l JOIN cf_capas c ON c.id = l.capa_id WHERE l.status = 'confirmado' AND c.status = 'confirmada' GROUP BY c.empresa, l.tipo")->fetchAll() as $r) $contagem[$r['empresa']][$r['tipo']] = (int)$r['n'];
$montadas = [];
foreach ($linhas as $l) $montadas[(int)$l['id']] = Exportacao::montar($l, cf_exp_capa($l), $l['pessoa_id'] ? ($pessoas[(int)$l['pessoa_id']] ?? null) : null, $emp, $opts);
$st = $pdo->prepare("SELECT l.*, c.cod AS capa_cod, c.cliente AS capa_cliente, e.arquivo_nome FROM cf_lancamentos l JOIN cf_capas c ON c.id = l.capa_id LEFT JOIN cf_exportacoes e ON e.id = l.exportacao_id
                     WHERE l.alteracao_pos_exportacao = 1 AND l.status IN ('exportado','removido') AND c.empresa = ? ORDER BY l.id DESC LIMIT 100");
$st->execute([$empresa]); $alteradas = $st->fetchAll();
$apiOk = OmieApi::disponivel() && isset(OmieApi::contas()[$empresa]);
$admin = is_admin($u);   // admin pode alterar valor/vencimento ou excluir um título ainda não enviado direto nesta tela
$st = $pdo->prepare("SELECT l.*, c.cod AS capa_cod, c.cliente AS capa_cliente, e.gerado_em FROM cf_lancamentos l JOIN cf_capas c ON c.id = l.capa_id LEFT JOIN cf_exportacoes e ON e.id = l.exportacao_id
                     WHERE l.status = 'exportado' AND l.omie_id IS NOT NULL AND c.empresa = ? AND l.tipo = ? ORDER BY l.id DESC LIMIT 60");
$st->execute([$empresa, $tipo]); $enviadosApi = $st->fetchAll();
$st = $pdo->prepare('SELECT e.*, u.nome AS por FROM cf_exportacoes e LEFT JOIN users u ON u.id = e.gerado_por WHERE e.empresa = ? ORDER BY e.id DESC LIMIT 20');
$st->execute([$empresa]); $historico = $st->fetchAll();

portal_header('Exportar para o Omie', $u);
?>
<meta name="csrf" content="<?= h(csrf_token()) ?>">
<style>main.wrap{max-width:1680px}.exp-adm{margin-top:6px;white-space:nowrap}.exp-adm .cf-x{font-size:12px}</style>
<script src="/capa-financeira/pix.js?v=2"></script>
<div class="cf-rev">
<?php cf_cabecalho('Exportar para o Omie', 'Lançamentos confirmados e ainda não enviados. Envie direto pela API (conferido antes, linha a linha, reversível) ou gere a planilha de importação (modelo oficial).', [['Capa Financeira', '/capa-financeira/'], ['Exportar para o Omie', null]], 'exportar'); ?>

<div class="admin-tabs">
  <?php foreach ($empresas as $id => $e): ?><a class="<?= $id === $empresa ? 'on' : '' ?>" href="?empresa=<?= h($id) ?>&tipo=<?= $tipo ?>"><?= h($e['nome']) ?> <small>(<?= ($contagem[$id]['P'] ?? 0) ?> P / <?= ($contagem[$id]['R'] ?? 0) ?> R)</small></a><?php endforeach; ?>
</div>
<div class="admin-tabs">
  <a class="<?= $tipo === 'P' ? 'on' : '' ?>" href="?empresa=<?= h($empresa) ?>&tipo=P">Contas a pagar (<?= $contagem[$empresa]['P'] ?? 0 ?>)</a>
  <a class="<?= $tipo === 'R' ? 'on' : '' ?>" href="?empresa=<?= h($empresa) ?>&tipo=R">Contas a receber (<?= $contagem[$empresa]['R'] ?? 0 ?>)</a>
</div>

<div id="exp-resultado" style="display:none;margin:0 0 10px;padding:12px 14px;border-radius:8px;font-size:15px;font-weight:600"></div>
<div id="cli-modal" class="cfm-fundo" style="display:none;z-index:900;align-items:flex-start;padding:40px 12px;overflow:auto">
  <div class="cfm-caixa cfm-janela" style="max-height:none">
    <div style="display:flex;justify-content:space-between;align-items:center"><h2 class="cfm-tit" style="text-align:left;margin:0">Cliente no Omie — <span id="cli-cod"></span></h2><button type="button" class="cf-x" id="cli-fechar">✖ fechar</button></div>
    <p class="cf-dica" style="margin:6px 0 10px">Escolha um cadastro já existente no Omie (busca por parte do nome ou pelo CPF/CNPJ) ou cadastre o cliente agora. O escolhido vai para o campo "Cliente (como está no Omie)" da linha: pelo documento, quando o cadastro tem um; senão pelo nome exato.</p>
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><input type="text" id="cli-busca" class="cf-in" style="flex:1;min-width:240px" placeholder="parte do nome ou CPF/CNPJ"><button type="button" class="btn cf-btn-sec" id="cli-buscar">Buscar</button><button type="button" class="cf-x" id="cli-atualizar" title="recarrega a lista de cadastros do Omie (use se acabou de cadastrar por lá)">↻ atualizar lista</button></div>
    <label id="cli-todas-box" style="display:none;margin:8px 0 0;font-size:.93em"><input type="checkbox" id="cli-todas" checked> aplicar também nas outras <b id="cli-todas-n"></b> linha(s) pendentes com o mesmo cliente da capa (<span id="cli-todas-nome"></span>) — ex.: as demais parcelas</label>
    <div id="cli-lista" style="margin:10px 0"></div>
    <details id="cli-novo" style="margin-top:8px"><summary style="cursor:pointer;font-weight:600">＋ Cadastrar cliente novo no Omie</summary>
      <div style="display:grid;grid-template-columns:2fr 1fr;gap:10px;margin-top:8px">
        <label>Nome (até 60 caracteres)<input type="text" id="cli-nome" class="cf-in" maxlength="60" style="width:100%"><small class="cf-raw"><span id="cli-nome-n">0</span>/60</small></label>
        <label>CPF ou CNPJ<input type="text" id="cli-doc" class="cf-in" style="width:100%" placeholder="só números ou com pontuação"></label>
        <label style="grid-column:1/3">E-mail (opcional)<input type="email" id="cli-email" class="cf-in" style="width:100%"></label>
        <div style="grid-column:1/3"><b style="font-size:.93em">Endereço</b> <small class="cf-raw">— obrigatório: o Omie precisa dele para emitir boleto. Digite o CEP: rua, bairro, cidade e UF vêm sozinhos.</small><div id="cli-end"></div></div>
      </div>
      <p><button type="button" class="btn" id="cli-cadastrar">Cadastrar no Omie e usar nesta linha</button> <span class="cf-raw" id="cli-novo-msg"></span></p>
    </details>
  </div>
</div>
<?php if (!$linhas): ?>
  <p class="home-sub">Nada pendente de exportação para <?= h($emp['nome']) ?> (<?= $tipo === 'P' ? 'contas a pagar' : 'contas a receber' ?>). Confirme capas na revisão para elas aparecerem aqui.</p>
<?php else: ?>
<div class="cf-barra">
  <div class="cf-pend ok" style="display:flex;gap:18px;flex-wrap:wrap;align-items:center">
    <label>Data de registro <input type="date" id="exp-reg" class="cf-in" value="<?= date('Y-m-d') ?>"></label>
    <label>Data de emissão =
      <select id="exp-emi" class="cf-in"><option value="venda">data da venda (capa)</option><option value="registro">data de registro</option><option value="prevista">vencimento</option></select></label>
    <label title="conta bancária da empresa no Omie (nome exato), usada em toda linha que não tiver conta própria">Conta corrente padrão (<?= $tipo === 'P' ? 'pagar' : 'receber' ?>) <input type="text" id="exp-conta" class="cf-in" list="contas-omie" maxlength="40" placeholder="ex.: Sicredi" value="<?= h((string)($emp[$tipo === 'P' ? 'conta_padrao_cp' : 'conta_padrao'] ?? '')) ?>" style="width:170px"> <button type="button" class="cf-x" id="btn-conta" title="salvar como padrão desta empresa">salvar</button></label>
    <datalist id="contas-omie"><?php foreach ((array)(cf_config('contas_omie', [])[$empresa] ?? []) as $c): ?><option value="<?= h($c) ?>"></option><?php endforeach; ?></datalist>
    <span class="cf-dica" style="margin:0">Vencimento e Previsão = data prevista da linha. Nº Documento = código de integração. Observações levam cliente, construtora, imóvel, venda, COD, recibo, função e condição.</span>
  </div>
  <div class="cf-acoes" style="flex-wrap:wrap;gap:8px">
    <?php if ($apiOk): ?>
    <button type="button" class="btn cf-btn-sec" id="btn-puxar-nf" title="relê a capa de cada linha pendente que está sem Nota Fiscal e preenche a NF pela condição (coluna G / dicionário). Não mexe em linha que já tem NF nem em título já enviado.">🧾 puxar NF da capa</button>
    <button class="btn cf-btn-sec" id="btn-conferir-api" title="confere na API do Omie tudo o que a importação recusaria: fornecedor/cliente, categoria, conta corrente, departamento, projeto, datas, duplicidade">Conferir para envio</button>
    <button class="btn" id="btn-enviar" title="inclui os títulos direto no Omie pela API (linha a linha; dá pra desfazer)">Enviar pro Omie (API) (<span class="exp-n">0</span>)</button>
    <?php endif; ?>
    <button class="btn <?= $apiOk ? 'cf-btn-sec' : '' ?>" id="btn-gerar">Gerar planilha (<span class="exp-n">0</span> linhas · <span id="exp-total">R$ 0,00</span>)</button>
  </div>
</div>

<?php if ($tipo === 'P'): ?>
<div class="cf-tbl-wrap"><table class="grid cf-tbl" id="tbl-exp">
<thead><tr><th><input type="checkbox" id="exp-todos" checked></th><th>Capa</th><th>Código</th><th>Pessoa → Fornecedor (Omie)</th><th>Categoria</th><th>Conta corrente</th><th>Valor</th><th>Vencimento</th><th>Nota Fiscal</th><th>Chave Pix</th><th>Problemas</th></tr></thead>
<tbody>
<?php foreach ($linhas as $l): $m = $montadas[(int)$l['id']]; $p = $l['pessoa_id'] ? ($pessoas[(int)$l['pessoa_id']] ?? null) : null; $ok = !$m['erros']; ?>
<tr class="cf-row <?= $ok ? '' : 'cf-tem-grave' ?>" data-id="<?= (int)$l['id'] ?>" data-valor="<?= (float)$l['valor'] ?>" data-codigo="<?= h((string)$l['codigo_integracao']) ?>" data-data="<?= h((string)$l['data_prevista']) ?>">
  <td><input type="checkbox" class="exp-sel" <?= $ok ? 'checked' : 'disabled' ?>></td>
  <td><a href="/capa-financeira/revisar.php?id=<?= (int)$l['capa_id'] ?>"><?= h((string)$l['capa_cod']) ?></a><br><small class="cf-raw"><?= h(mb_substr((string)$l['capa_cliente'], 0, 40)) ?></small></td>
  <td><b><?= h((string)$l['codigo_integracao']) ?></b><br><small class="cf-raw">L<?= (int)$l['linha_xlsx'] ?> · <?= h((string)$l['funcao']) ?><?= $l['natureza'] === 'BONUS' ? ' (BONUS)' : '' ?></small></td>
  <td><?= h($p['nome'] ?? '—') ?><br><small class="cf-raw">→ <?= h($m['cols']['C']['s'] ?? '—') ?><?= $p && !empty($p['departamento_omie']) ? ' · dep.: ' . h($p['departamento_omie']) : '' ?></small></td>
  <td><?= h((string)$l['categoria']) ?></td>
  <td><input type="text" class="cf-in exp-edit" data-campo="conta_corrente" list="contas-omie" value="<?= h((string)$l['conta_corrente']) ?>" placeholder="<?= h($m['cols']['E']['s'] ?? 'nome exato no Omie') ?>" maxlength="40" title="vazio = padrão da pessoa/empresa"></td>
  <td class="cf-num"><?= cf_brl($l['valor']) ?></td>
  <td><?= cf_data_br($l['data_prevista']) ?></td>
  <td><input type="text" class="cf-in exp-edit" data-campo="nota_fiscal" value="<?= h((string)$l['nota_fiscal']) ?>" maxlength="20" style="width:130px"></td>
  <td class="cf-pix-cel"><input type="text" class="cf-in cf-pix exp-edit" data-campo="chave_pix" value="<?= h((string)$l['chave_pix']) ?>" autocomplete="off"></td>
  <td class="cf-alertas"><?php foreach ($m['erros'] as $e): ?><div class="cf-flag cf-grave"><?= h($e) ?></div><?php endforeach; foreach ($m['avisos'] as $a): ?><div class="cf-flag cf-leve"><?= h($a) ?></div><?php endforeach; ?><?php if ($l['omie_erro']): ?><div class="cf-flag cf-grave" title="último envio pela API">Omie (último envio): <?= h((string)$l['omie_erro']) ?><?php if (!empty($ultPedido[(int)$l['id']]['pedido'])): ?> <details class="exp-pedido"><summary>ver pedido enviado</summary><pre style="white-space:pre-wrap;font-size:11px;margin:4px 0"><?= h((string)$ultPedido[(int)$l['id']]['pedido']) ?></pre></details><?php endif; ?></div><?php endif; ?><div class="exp-omie"></div><?php if ($admin): ?><div class="exp-adm"><button type="button" class="cf-x exp-adm-alt" title="só admin: corrige valor e/ou vencimento deste título antes de enviar (fica registrado na capa)">✎ alterar</button> <button type="button" class="cf-x exp-adm-exc" title="só admin: tira este título da fila (marca como removido na capa; não mexe no Omie)">🗑 excluir</button></div><?php endif; ?></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php else: ?>
<div class="cf-tbl-wrap"><table class="grid cf-tbl" id="tbl-exp">
<thead><tr><th><input type="checkbox" id="exp-todos" checked></th><th>Capa</th><th>Código</th><th>Cliente (como está no Omie)</th><th>Categoria</th><th>Conta corrente</th><th>Valor</th><th>Parcela</th><th>Vencimento</th><th>Nota Fiscal</th><th>Problemas</th></tr></thead>
<tbody>
<?php foreach ($linhas as $l): $m = $montadas[(int)$l['id']]; $ok = !$m['erros']; ?>
<tr class="cf-row <?= $ok ? '' : 'cf-tem-grave' ?>" data-id="<?= (int)$l['id'] ?>" data-valor="<?= (float)$l['valor'] ?>" data-codigo="<?= h((string)$l['codigo_integracao']) ?>" data-data="<?= h((string)$l['data_prevista']) ?>">
  <td><input type="checkbox" class="exp-sel" <?= $ok ? 'checked' : 'disabled' ?>></td>
  <td><a href="/capa-financeira/revisar.php?id=<?= (int)$l['capa_id'] ?>"><?= h((string)$l['capa_cod']) ?></a><br><small class="cf-raw"><?= h(mb_substr((string)$l['capa_cliente'], 0, 40)) ?></small></td>
  <td><b><?= h((string)$l['codigo_integracao']) ?></b><br><small class="cf-raw">L<?= (int)$l['linha_xlsx'] ?> · <?= h((string)$l['cf_raw']) ?></small></td>
  <td><input type="text" class="cf-in exp-edit" data-campo="cliente_omie" value="<?= h((string)$l['cliente_omie']) ?>" placeholder="<?= h($m['cols']['C']['s'] ?? '') ?>" maxlength="60" title="vazio = CPF do 1º comprador da capa (ou o nome, se a capa não tem CPF)"><?php if ($apiOk): ?><br><button type="button" class="cf-x exp-cli-omie" data-nome="<?= h((string)$l['capa_cliente']) ?>" data-doc="<?= h(Exportacao::cpfPrimeiroComprador(cf_exp_capa($l))) ?>" title="escolher um cadastro existente no Omie ou cadastrar o cliente agora">🔍 escolher / cadastrar no Omie</button><?php endif; ?></td>
  <td><?= h((string)$l['categoria']) ?></td>
  <td><input type="text" class="cf-in exp-edit" data-campo="conta_corrente" list="contas-omie" value="<?= h((string)$l['conta_corrente']) ?>" placeholder="<?= h($m['cols']['E']['s'] ?? 'nome exato no Omie') ?>" maxlength="40"></td>
  <td class="cf-num"><?= cf_brl($l['valor']) ?></td>
  <td><?= $l['parcela'] ? (int)$l['parcela'] . '/' . (int)$l['total_parcelas'] : '—' ?></td>
  <td><?= cf_data_br($l['data_prevista']) ?></td>
  <td><input type="text" class="cf-in exp-edit" data-campo="nota_fiscal" value="<?= h((string)$l['nota_fiscal']) ?>" maxlength="20" style="width:130px"></td>
  <td class="cf-alertas"><?php foreach ($m['erros'] as $e): ?><div class="cf-flag cf-grave"><?= h($e) ?></div><?php endforeach; foreach ($m['avisos'] as $a): ?><div class="cf-flag cf-leve"><?= h($a) ?></div><?php endforeach; ?><?php if ($l['omie_erro']): ?><div class="cf-flag cf-grave" title="último envio pela API">Omie (último envio): <?= h((string)$l['omie_erro']) ?><?php if (!empty($ultPedido[(int)$l['id']]['pedido'])): ?> <details class="exp-pedido"><summary>ver pedido enviado</summary><pre style="white-space:pre-wrap;font-size:11px;margin:4px 0"><?= h((string)$ultPedido[(int)$l['id']]['pedido']) ?></pre></details><?php endif; ?></div><?php endif; ?><div class="exp-omie"></div><?php if ($admin): ?><div class="exp-adm"><button type="button" class="cf-x exp-adm-alt" title="só admin: corrige valor e/ou vencimento deste título antes de enviar (fica registrado na capa)">✎ alterar</button> <button type="button" class="cf-x exp-adm-exc" title="só admin: tira este título da fila (marca como removido na capa; não mexe no Omie)">🗑 excluir</button></div><?php endif; ?></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
<p class="cf-dica">Conta corrente vazia usa a conta da pessoa (Pessoas) ou a padrão da empresa (Configurações). Ao preencher uma conta você pode aplicá-la em todas as linhas sem conta. Linhas com problema (vermelho) não entram até serem corrigidas.</p>
<?php endif; ?>

<?php if ($alteradas): ?>
<h2 class="cf-h2">Alterações depois da exportação <small><?= $apiOk ? 'aplique no Omie pela API (confere depois) ou ajuste à mão' : 'ajustar manualmente no Omie' ?></small></h2>
<?php if ($apiOk): ?><p><button type="button" class="btn" id="exp-aplicar-todas">Aplicar todas no Omie (<?= count($alteradas) ?>)</button></p><?php endif; ?>
<div class="cf-tbl-wrap"><table class="grid cf-tbl">
<thead><tr><th>Código</th><th>Capa</th><th>Favorecido/Cliente</th><th>Valor</th><th>Vencimento</th><th>NF</th><th>Exportado em</th><th>O que fazer no Omie</th><th></th></tr></thead>
<tbody><?php foreach ($alteradas as $a): ?>
<tr data-id="<?= (int)$a['id'] ?>"><td><b><?= h((string)$a['codigo_integracao']) ?></b></td><td><a href="/capa-financeira/revisar.php?id=<?= (int)$a['capa_id'] ?>"><?= h((string)$a['capa_cod']) ?></a> <?= h(mb_substr((string)$a['capa_cliente'], 0, 30)) ?></td>
<td><?= h((string)$a['cf_raw']) ?></td><td class="cf-num"><?= cf_brl($a['valor']) ?></td><td><?= cf_data_br($a['data_prevista']) ?></td><td><?= h((string)$a['nota_fiscal']) ?></td><td><small><?= h((string)$a['arquivo_nome']) ?></small></td>
<td><?php if ($a['status'] === 'removido'): ?><span class="cf-tag cf-grave">excluir o título</span><?php else: $dif = cf_diferencas_exp(json_decode((string)$a['snapshot_exp'], true), $a); echo $dif ? 'alterar: ' . h(implode(', ', $dif)) : 'conferir o título'; endif; ?></td>
<td class="exp-alt-st"><?php if ($apiOk): ?><button type="button" class="btn cf-btn-sec exp-aplicar" style="padding:4px 10px;font-size:13px">Aplicar no Omie</button><br><?php endif; ?><button type="button" class="cf-x exp-ajustado" title="já ajustei este título no Omie">✔ ajustado à mão</button><div class="exp-alt-msg" style="font-size:12px;margin-top:4px"></div></td></tr>
<?php endforeach; ?></tbody></table></div>
<p class="cf-dica">Na importação por planilha o Omie identifica o título por Categoria + Nota Fiscal + Fornecedor + Valor + Parcela + Vencimento — reimportar uma linha alterada criaria um título novo. Pela API o portal altera só o que mudou e consulta o título de volta para confirmar; título já baixado o Omie não deixa alterar (ajuste manual — busque pelo Nº Documento = código de integração).</p>
<?php endif; ?>

<?php if ($enviadosApi): ?>
<h2 class="cf-h2">Enviados pela API <small>últimos <?= count($enviadosApi) ?> · <?= $tipo === 'P' ? 'contas a pagar' : 'contas a receber' ?></small></h2>
<div class="cf-tbl-wrap"><table class="grid cf-tbl">
<thead><tr><th>Código</th><th>Capa</th><th>Favorecido/Cliente</th><th>Valor</th><th>Vencimento</th><th>Cód. Omie</th><th>Enviado em</th><th></th></tr></thead>
<tbody><?php foreach ($enviadosApi as $a): ?>
<tr data-id="<?= (int)$a['id'] ?>"><td><b><?= h((string)$a['codigo_integracao']) ?></b></td><td><a href="/capa-financeira/revisar.php?id=<?= (int)$a['capa_id'] ?>"><?= h((string)$a['capa_cod']) ?></a> <?= h(mb_substr((string)$a['capa_cliente'], 0, 30)) ?></td>
<td><?= h((string)$a['cf_raw']) ?></td><td class="cf-num"><?= cf_brl($a['valor']) ?></td><td><?= cf_data_br($a['data_prevista']) ?></td><td><?= (int)$a['omie_id'] ?></td><td><small><?= h(substr((string)$a['gerado_em'], 0, 16)) ?></small></td>
<td><button type="button" class="cf-x exp-desfazer-linha" title="exclui este título no Omie (se ainda não foi baixado) e devolve a linha para 'confirmado'">↩ excluir do Omie</button></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php endif; ?>

<details class="card" style="margin-top:14px"><summary style="cursor:pointer;font-weight:600">Título excluído à mão no Omie? Forçar reenvio</summary>
  <p class="cf-dica">Linhas que já foram ao Omie ficam marcadas como enviadas e não voltam para a fila (nem quando a capa ganha versão nova). Se alguém excluiu o título direto no Omie, informe o código para ele voltar para a fila e ser enviado de novo. O portal confere antes que o título não existe mais lá.</p>
  <p><input id="exp-forcar-cod" placeholder="ex.: 933-R004" style="padding:7px 9px;border:2px solid var(--line);border-radius:6px;font:inherit"> <button type="button" class="btn cf-btn-sec" id="exp-forcar">forçar reenvio</button></p>
</details>
<script>
document.getElementById('exp-forcar').onclick = async () => {
  const codigo = document.getElementById('exp-forcar-cod').value.trim(); if (!codigo) return;
  if (!(window.CFModal ? await CFModal.pergunta({titulo: 'Forçar o reenvio?', texto: 'O título ' + codigo + ' volta para a fila e será enviado de novo ao Omie.', ok: 'Sim, reenviar'}) : confirm('Forçar o reenvio de ' + codigo + '?'))) return;
  const r = await fetch(location.pathname, {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({acao:'forcar_reenvio', empresa: <?= json_encode($empresa) ?>, codigo, csrf: <?= json_encode(csrf_token()) ?>})});
  let j = null; try { j = await r.json(); } catch (e) {}
  await CFModal.aviso(j && j.ok ? {tipo: 'ok', titulo: 'Reenvio liberado', texto: j.msg} : {tipo: 'erro', texto: j && j.erro ? j.erro : 'erro ' + r.status}); if (j && j.ok) location.reload();
};
</script>

<h2 class="cf-h2">Exportações anteriores <small><?= h($emp['nome']) ?></small></h2>
<?php if ($tipo === 'P' && $historico): ?>
<p><button type="button" class="btn cf-btn-sec" id="btn-conferir-nf" title="relê a capa guardada de cada exportação a pagar com o leitor atual (que agora também lê a condição do bloco 'PAGAMENTO PARA CORRETORES') e lista os títulos cuja Nota Fiscal ficou diferente do que foi enviado. Não altera nada por si só.">🧾 conferir Nota Fiscal das exportações</button></p>
<div id="nf-res"></div>
<?php endif; ?>
<?php if (!$historico): ?><p class="home-sub">Nenhuma ainda.</p><?php else: ?>
<div class="cf-tbl-wrap"><table class="grid cf-tbl">
<thead><tr><th>#</th><th>Quando</th><th>Tipo</th><th>Linhas</th><th>Total</th><th>Arquivo</th><th>Avisos</th><th>Status</th><th></th></tr></thead>
<tbody><?php foreach ($historico as $e): $av = json_decode((string)$e['avisos'], true) ?: []; ?>
<tr data-id="<?= (int)$e['id'] ?>"><td><?= (int)$e['id'] ?></td><td><?= h(substr((string)$e['gerado_em'], 0, 16)) ?><br><small><?= h((string)$e['por']) ?></small></td><td><?= $e['tipo'] === 'P' ? 'Pagar' : 'Receber' ?></td>
<td><?= (int)$e['n_linhas'] ?></td><td class="cf-num"><?= cf_brl($e['total']) ?></td><td><?php if (($e['modo'] ?? 'planilha') === 'api'): ?><span class="cf-tag">API</span><?php else: ?><a href="?baixar=<?= (int)$e['id'] ?>">⬇ <?= h($e['arquivo_nome']) ?></a><?php endif; ?></td>
<td><?php if ($av): ?><details><summary><?= count($av) ?> aviso(s)</summary><ul class="cf-flags"><?php foreach ($av as $x): ?><li><?= h($x) ?></li><?php endforeach; ?></ul></details><?php endif; ?></td>
<td><span class="cf-status cf-st-<?= $e['status'] === 'gerada' ? 'confirmada' : 'descartada' ?>"><?= h($e['status']) ?></span></td>
<td><?php if ($e['status'] === 'gerada' && $e['tipo'] === 'P' && $apiOk): ?><button type="button" class="cf-x exp-corrigir-pix" title="aplica/corrige no Omie a forma de pagamento Pix: títulos importados por planilha que ficaram como 'PIX QR-Code', ou envio pela API em que o Pix não entrou. Muda no Omie para Transferência Bancária + finalidade 'Transferência por chave PIX' + chave (pula os já pagos). Processa poucos por vez.">⇄ corrigir forma Pix</button> <?php endif; ?><?php if ($e['status'] === 'gerada' && ($e['modo'] ?? 'planilha') === 'planilha' && $apiOk): ?><button type="button" class="cf-x exp-conferir-exp" title="confere no Omie, título a título, se a planilha importada criou todos (pelo código de integração)"><?= $e['conferido_em'] ? '✔ conferir de novo' : '✔ conferir no Omie' ?></button><?php if ($e['conferido_em']): ?><div class="exp-conf-quando cf-raw">conferida em <?= h(substr((string)$e['conferido_em'], 0, 16)) ?></div><span class="exp-conf-salva" data-conf="<?= h((string)$e['conferencia']) ?>"></span><?php endif; ?> <?php endif; ?><?php if ($e['status'] === 'gerada'): ?><button type="button" class="cf-x exp-desfazer" data-modo="<?= h((string)($e['modo'] ?? 'planilha')) ?>" title="<?= ($e['modo'] ?? '') === 'api' ? 'exclui os títulos no Omie (os já baixados ficam) e devolve as linhas para confirmado' : 'a importação no Omie falhou: devolve as linhas para confirmado e gera de novo' ?>">↩ desfazer</button><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php endif; ?>

<script>
(function(){
  const csrf = document.querySelector('meta[name=csrf]').content, empresa = <?= json_encode($empresa) ?>, tipo = <?= json_encode($tipo) ?>;
  async function postRaw(body){ body.csrf = csrf; body.empresa = empresa; body.tipo = tipo;
    const r = await fetch('/capa-financeira/exportar.php', {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify(body)});
    try { return await r.json(); } catch(e) { return {ok:false, erro:'erro ' + r.status}; } }
  const HTTP_EXPL = {504:'O servidor demorou demais para responder e a Hostinger cortou a requisição (tempo limite). Costuma acontecer quando há muitas linhas; a operação agora é feita em blocos pequenos — tente de novo. Se voltar a acontecer, me avise dizendo quantas linhas eram.',
    502:'O servidor do portal não respondeu (gateway). Normalmente é momentâneo — aguarde um minuto e tente de novo.', 503:'O portal está indisponível no momento — aguarde um minuto e tente de novo.',
    500:'Erro interno no portal (a mensagem detalhada não veio). Tente de novo; se persistir, me avise com o horário e o que estava fazendo.', 403:'Sua sessão expirou ou a verificação de segurança (CSRF) falhou — recarregue a página e entre de novo.',
    401:'Você não está mais logado — recarregue a página e entre de novo.', 413:'Requisição grande demais para o servidor — selecione menos linhas.'};
  async function post(body){ body.csrf = csrf; body.empresa = empresa; body.tipo = tipo;
    let r; try { r = await fetch('/capa-financeira/exportar.php', {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify(body)}); }
    catch(e) { await aviso('erro', 'Sem conexão com o portal', 'A requisição não chegou ao servidor. Confira sua internet e tente de novo.'); return null; }
    let j = null; try { j = await r.json(); } catch(e) {}
    if (!r.ok || !j || !j.ok) { await aviso('erro', 'Não foi possível concluir', j && j.erro ? j.erro : ('Erro ' + r.status + ': ' + (HTTP_EXPL[r.status] || 'resposta inesperada do servidor. Tente de novo; se persistir, me avise com este código.'))); return null; } return j; }
  // confirmação sim/não no modal do módulo (texto com quebras de linha vira parágrafos; fallback: confirm nativo)
  function pergunta(texto, titulo, ok, tipo) { if (!window.CFModal) return Promise.resolve(confirm(texto)); const esc = CFModal.esc;
    const [cab, ...resto] = String(texto).split('\n\n'); const html = '<p style="margin:0">' + esc(cab) + '</p>' + (resto.length ? '<pre class="cfm-pre">' + esc(resto.join('\n\n')) + '</pre>' : '');
    return CFModal.pergunta({tipo: tipo || 'info', titulo: titulo || 'Confirma?', html, ok: ok || 'Sim, continuar'}); }
  function aviso(tipo, titulo, texto, detalhe) { return window.CFModal ? CFModal.aviso({tipo, titulo, texto, detalhe}) : Promise.resolve(alert(titulo + '\n\n' + texto + (detalhe ? '\n\n' + detalhe : ''))); }
  function renderConferencia(tr, linhas){
    let html = '<div class="cf-flags" style="margin-top:6px">' + linhas.map(l => '<div class="cf-flag ' + (l.ok ? 'cf-ok' : (l.existe ? 'cf-leve' : 'cf-grave')) + '">' + l.codigo + ': ' + l.msg.replace(/</g,'&lt;')
      + (l.ok ? '' : (l.existe ? ' <button type="button" class="cf-x exp-vincular" data-id="' + l.id + '" data-omie="' + l.omie_id + '" title="guarda o vínculo com este título do Omie como está (não altera nada no Omie)">✔ vincular como está no Omie</button>'
                               : (l.erro_api ? '' : ' <button type="button" class="cf-x exp-devolver" data-id="' + l.id + '" title="a linha volta para a fila e pode ser enviada de novo">↩ devolver p/ confirmado</button>'))) + '</div>').join('') + '</div>';
    let cel = tr.querySelector('.exp-conf-res'); if (!cel) { cel = document.createElement('div'); cel.className = 'exp-conf-res'; tr.querySelector('td:nth-child(7)').appendChild(cel); }
    cel.innerHTML = html;
    cel.querySelectorAll('.exp-vincular').forEach(d => d.addEventListener('click', async () => {
      const r = await post({acao:'vincular_linha', id: +d.dataset.id, omie_id: +d.dataset.omie}); if (r) { toast('Vinculado'); d.remove(); }
    }));
    cel.querySelectorAll('.exp-devolver').forEach(d => d.addEventListener('click', async () => {
      if (!await pergunta('Devolver esta linha para "confirmado" para enviar de novo (pela API ou nova planilha)?', 'Devolver a linha?', 'Sim, devolver')) return;
      const r = await post({acao:'devolver_linha', id: +d.dataset.id}); if (r) { toast('Linha devolvida'); d.remove(); }
    }));
  }
  // conferências já feitas (salvas): mostra ao abrir a página
  document.querySelectorAll('.exp-conf-salva').forEach(el => { try { renderConferencia(el.closest('tr'), JSON.parse(el.dataset.conf)); } catch(e) {} });
  // escolher / cadastrar cliente no Omie (linha de contas a receber)
  (function(){
    const modal = document.getElementById('cli-modal'); if (!modal) return;
    let linha = null, iguais = []; const esc = s => String(s ?? '').replace(/</g,'&lt;');
    // ids das linhas a alterar: a clicada + (se marcado) as outras com o mesmo cliente da capa
    const alvos = () => document.getElementById('cli-todas').checked ? [+linha.dataset.id, ...iguais] : [+linha.dataset.id];
    const quantas = () => { const n = alvos().length; return n > 1 ? ' (' + n + ' linhas: esta e mais ' + (n - 1) + ' do mesmo cliente)' : ''; };
    const fmtDoc = d => { d = String(d||'').replace(/\D/g,''); return d.length === 11 ? d.replace(/(\d{3})(\d{3})(\d{3})(\d{2})/,'$1.$2.$3-$4') : d.length === 14 ? d.replace(/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/,'$1.$2.$3/$4-$5') : d; };
    document.querySelectorAll('.exp-cli-omie').forEach(b => b.addEventListener('click', () => {
      linha = b.closest('tr'); document.getElementById('cli-cod').textContent = linha.querySelector('b').textContent;
      iguais = [...document.querySelectorAll('.exp-cli-omie')].filter(o => o !== b && (o.dataset.nome || '') === (b.dataset.nome || '') && (b.dataset.nome || '') !== '').map(o => +o.closest('tr').dataset.id);
      document.getElementById('cli-todas-box').style.display = iguais.length ? 'block' : 'none'; document.getElementById('cli-todas').checked = true;
      document.getElementById('cli-todas-n').textContent = iguais.length; document.getElementById('cli-todas-nome').textContent = (b.dataset.nome || '').slice(0, 50);
      document.getElementById('cli-busca').value = b.dataset.nome || ''; document.getElementById('cli-lista').innerHTML = '';
      document.getElementById('cli-nome').value = (b.dataset.nome || '').slice(0, 60); document.getElementById('cli-nome-n').textContent = document.getElementById('cli-nome').value.length;
      document.getElementById('cli-doc').value = fmtDoc(b.dataset.doc || ''); document.getElementById('cli-email').value = '';
      { const eb = document.getElementById('cli-end'); if (window.CFEndereco) { eb.innerHTML = CFEndereco.html(); CFEndereco.ligar(eb, null); } else eb.innerHTML = '<div class="cf-flag cf-grave">não carregou os campos de endereço — atualize a página (Ctrl+F5)</div>'; } document.getElementById('cli-novo-msg').textContent = ''; document.getElementById('cli-novo').open = false;
      modal.style.display = 'flex'; requestAnimationFrame(() => modal.classList.add('on')); buscar(false);
    }));
    function fecharCli(){ modal.classList.remove('on'); setTimeout(() => modal.style.display = 'none', 180); }
    document.getElementById('cli-fechar').addEventListener('click', fecharCli);
    modal.addEventListener('click', e => { if (e.target === modal) fecharCli(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && modal.style.display === 'flex' && !document.querySelector('.cfm-fundo:not(#cli-modal)')) fecharCli(); });
    document.getElementById('cli-nome').addEventListener('input', e => document.getElementById('cli-nome-n').textContent = e.target.value.length);
    async function buscar(atualizar){
      const termo = document.getElementById('cli-busca').value.trim(); const box = document.getElementById('cli-lista');
      if (!termo) { box.innerHTML = '<div class="cf-flag cf-leve">digite parte do nome ou o CPF/CNPJ</div>'; return; }
      box.innerHTML = '<div class="cf-raw">buscando na lista de cadastros do Omie…</div>';
      const j = await post({acao:'buscar_cliente', termo, atualizar: atualizar ? 1 : 0}); if (!j) { box.innerHTML = ''; return; }
      if (!j.lista.length) { box.innerHTML = '<div class="cf-flag cf-leve">nenhum cadastro parecido no Omie — confira a grafia, clique em "atualizar lista" se acabou de cadastrar por lá, ou cadastre abaixo</div>'; document.getElementById('cli-novo').open = true; return; }
      box.innerHTML = '<table class="grid cf-tbl"><thead><tr><th>Cadastro no Omie</th><th>CPF/CNPJ</th><th>Cód.</th><th></th></tr></thead><tbody>' + j.lista.map(c => '<tr><td>' + esc(c.nome) + (c.fantasia && c.fantasia !== c.nome ? '<br><small class="cf-raw">' + esc(c.fantasia) + '</small>' : '') + (c.inativo ? ' <span class="cf-tag cf-grave">inativo</span>' : '') + (c.de ? '<br><small class="cf-raw">bate ' + c.pontos + ' de ' + c.de + ' palavra(s)</small>' : '') + '</td><td>' + (c.doc ? esc(c.doc) : '<span class="cf-raw">sem documento</span>') + '</td><td>' + c.codigo + '</td><td><button type="button" class="cf-x cli-usar" data-codigo="' + c.codigo + '" data-nome="' + esc(c.nome) + '">usar este</button></td></tr>').join('') + '</tbody></table>';
      box.querySelectorAll('.cli-usar').forEach(u => u.addEventListener('click', async () => {
        if (!await pergunta('Usar "' + u.dataset.nome + '" (cód. ' + u.dataset.codigo + ') como cliente' + (alvos().length > 1 ? ' de ' + alvos().length + ' linhas (esta e mais ' + (alvos().length - 1) + ' do mesmo cliente)?' : ' desta linha?'), 'Usar este cadastro?', 'Sim, usar')) return;
        const pg = window.CFModal ? CFModal.progresso({titulo: 'Definindo o cliente', atraso: 250}).faixa(0, 92) : null;
        const r = await post({acao:'usar_cliente', ids: alvos(), codigo: +u.dataset.codigo}); if (!r) { if (pg) pg.fechar(); return; }
        fecharCli(); if (pg) await pg.resultado({tipo: 'ok', titulo: 'Cliente definido', texto: r.msg}); else toast(r.msg); location.reload();
      }));
    }
    document.getElementById('cli-buscar').addEventListener('click', () => buscar(false));
    document.getElementById('cli-busca').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); buscar(false); } });
    document.getElementById('cli-atualizar').addEventListener('click', () => buscar(true));
    document.getElementById('cli-cadastrar').addEventListener('click', async () => {
      const nome = document.getElementById('cli-nome').value.trim(), doc = document.getElementById('cli-doc').value.trim(), email = document.getElementById('cli-email').value.trim(); const msg = document.getElementById('cli-novo-msg');
      if (!nome) { msg.textContent = 'informe o nome'; return; } if (nome.length > 60) { msg.textContent = 'nome com ' + nome.length + ' caracteres — abrevie até 60'; return; }
      const dig = doc.replace(/\D/g,''); if (dig.length !== 11 && dig.length !== 14) { msg.textContent = 'CPF/CNPJ deve ter 11 ou 14 dígitos'; return; }
      const eb = document.getElementById('cli-end'); if (!window.CFEndereco) { msg.textContent = 'os campos de endereço não carregaram — atualize a página (Ctrl+F5) e tente de novo'; return; }
      const endereco = CFEndereco.ler(eb), faltaEnd = CFEndereco.faltas(endereco, eb);
      if (faltaEnd.length) { msg.textContent = 'Falta no endereço: ' + faltaEnd.join(', ') + '. O Omie precisa do endereço completo para emitir boleto — digite o CEP para preencher a maior parte sozinho.'; return; }
      if (!await pergunta('O cadastro é criado no Omie da ' + empresa.toUpperCase() + ' agora e passa a ser o cliente' + (alvos().length > 1 ? ' de ' + alvos().length + ' linhas' + quantas().replace(/^ \(\d+ linhas: /, ' (') : ' desta linha') + '.\n\nNome: ' + nome + '\nCPF/CNPJ: ' + fmtDoc(dig) + '\nE-mail: ' + (email || '—') + '\nEndereço: ' + endereco.logradouro + ', ' + endereco.numero + (endereco.complemento ? ' - ' + endereco.complemento : '') + ' - ' + endereco.bairro + ' - ' + endereco.cidade + '/' + endereco.uf + ' - CEP ' + endereco.cep, 'Cadastrar cliente novo no Omie?', 'Sim, cadastrar')) return;
      const b = document.getElementById('cli-cadastrar'); b.disabled = true; msg.textContent = 'cadastrando no Omie…';
      const pg = window.CFModal ? CFModal.progresso({titulo: 'Cadastrando no Omie', etapas: ['validando os dados', 'incluindo o cadastro no Omie', 'vinculando às linhas'], tau: 4}).faixa(0, 92) : null;
      const r = await post({acao:'cadastrar_cliente', ids: alvos(), nome, doc: dig, email, endereco}); b.disabled = false;
      if (!r) { if (pg) pg.fechar(); msg.textContent = ''; return; }
      fecharCli(); if (pg) await pg.resultado({tipo: 'ok', titulo: 'Cliente cadastrado', texto: r.msg}); else toast(r.msg); location.reload();
    });
  })();
  function toast(msg){ const t = document.createElement('div'); t.className = 'cf-toast'; t.textContent = msg; document.body.appendChild(t); setTimeout(() => t.remove(), 4000); }
  const brl = v => 'R$ ' + v.toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  function soma(){ let n = 0, t = 0; document.querySelectorAll('.exp-sel:checked').forEach(c => { n++; t += parseFloat(c.closest('tr').dataset.valor) || 0; });
    document.querySelectorAll('.exp-n').forEach(en => en.textContent = n); const et = document.getElementById('exp-total'); if (et) et.textContent = brl(t);
    ['btn-gerar','btn-enviar'].forEach(id => { const b = document.getElementById(id); if (b) b.disabled = n === 0; }); }
  soma();
  document.querySelectorAll('.exp-sel').forEach(c => c.addEventListener('change', soma));
  const todos = document.getElementById('exp-todos');
  if (todos) todos.addEventListener('change', () => { document.querySelectorAll('.exp-sel:not(:disabled)').forEach(c => c.checked = todos.checked); soma(); });
  window.cfPix && window.cfPix.ligarTodos && window.cfPix.ligarTodos();
  document.querySelectorAll('.exp-edit').forEach(el => el.addEventListener('change', async () => {
    const tr = el.closest('tr'); const campo = el.dataset.campo; let valor = el.value;
    if (campo === 'chave_pix') { if (el.value && el.dataset.pixValido !== '1') { toast('Chave Pix inválida — não salvei'); return; } valor = el.dataset.pixValor || ''; }
    const body = {acao:'editar', id: +tr.dataset.id, campo, valor};
    if (campo === 'conta_corrente' && valor) {
      const vazias = [...document.querySelectorAll('.exp-edit[data-campo=conta_corrente]')].filter(o => o !== el && !o.value).length;
      if (vazias && await pergunta('Aplicar a conta "' + valor + '" também nas outras ' + vazias + ' linha(s) sem conta?', 'Aplicar nas outras linhas?', 'Sim, em todas')) body.aplicar_todas = 1;
    }
    const j = await post(body); if (!j) return;
    toast('Salvo — recarregando para reavaliar'); setTimeout(() => location.reload(), 600);
  }));
  // só admin: alterar valor/vencimento ou excluir um título pendente direto daqui (a linha travada por erro na planilha, por exemplo)
  const brData = iso => iso && /^\d{4}-\d{2}-\d{2}$/.test(iso) ? iso.slice(8, 10) + '/' + iso.slice(5, 7) + '/' + iso.slice(0, 4) : (iso || '');
  const admTitulo = tr => '<b>' + CFModal.esc(tr.dataset.codigo) + '</b> · ' + CFModal.esc(tr.querySelector('td:nth-child(2) a').textContent.trim()) + ' · ' + brl(+tr.dataset.valor) + ' · venc. ' + brData(tr.dataset.data);
  document.querySelectorAll('.exp-adm-alt').forEach(b => b.addEventListener('click', async () => {
    const tr = b.closest('tr'); if (!window.CFModal) return;
    const html = '<p style="margin:0 0 10px">' + admTitulo(tr) + '</p><div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;text-align:left"><label>Valor (R$)<input type="text" id="adm-valor" class="cf-in" style="width:100%" value="' + CFModal.esc(brl(+tr.dataset.valor).replace('R$', '').trim()) + '"></label><label>Vencimento<input type="date" id="adm-data" class="cf-in" style="width:100%" value="' + CFModal.esc(tr.dataset.data) + '"></label></div><p class="cf-dica" style="margin:10px 0 0;text-align:left">Só o valor e o vencimento mudam aqui; o resto (favorecido, categoria, NF, Pix) continua editável na linha. O ajuste fica registrado na linha da capa.</p>';
    const p = CFModal.pergunta({tipo: 'info', icone: '✎', titulo: 'Alterar o título (admin)', html, ok: 'Salvar alteração'});
    const iv = document.getElementById('adm-valor'), id = document.getElementById('adm-data'); setTimeout(() => iv && iv.select(), 80);
    if (!await p) return;
    const j = await post({acao: 'admin_linha', op: 'alterar', id: +tr.dataset.id, valor: iv.value, data_prevista: id.value}); if (!j) return;
    if (j.nada) { await aviso('info', 'Nada mudou', j.msg); return; }
    await aviso('ok', 'Título alterado', j.msg + ' A página vai recarregar para reavaliar a linha.'); location.reload();
  }));
  document.querySelectorAll('.exp-adm-exc').forEach(b => b.addEventListener('click', async () => {
    const tr = b.closest('tr'); if (!window.CFModal) return;
    const html = '<p style="margin:0 0 10px">' + admTitulo(tr) + '</p><p style="margin:0 0 8px">O título sai da fila de exportação e fica marcado como <b>removido</b> na capa. Nada é enviado ou apagado no Omie. Se a planilha for reenviada com essa linha, ela volta como linha nova para revisão.</p><label style="display:block;text-align:left">Motivo (opcional, fica registrado)<input type="text" id="adm-motivo" class="cf-in" style="width:100%" maxlength="120" placeholder="ex.: erro na planilha original"></label>';
    const p = CFModal.pergunta({tipo: 'erro', icone: '🗑', titulo: 'Excluir o título (admin)?', html, ok: 'Sim, excluir'});
    const im = document.getElementById('adm-motivo');
    if (!await p) return;
    const j = await post({acao: 'admin_linha', op: 'excluir', id: +tr.dataset.id, motivo: im ? im.value : ''}); if (!j) return;
    await aviso('ok', 'Título excluído', j.msg); location.reload();
  }));
  const bcta = document.getElementById('btn-conta');
  if (bcta) bcta.addEventListener('click', async () => {
    const v = document.getElementById('exp-conta').value.trim();
    const j = await post({acao:'conta_padrao', valor: v}); if (!j) return;
    toast(v ? 'Conta padrão salva — recarregando' : 'Conta padrão removida — recarregando'); setTimeout(() => location.reload(), 600);
  });
  const bconf = document.getElementById('btn-conferir');
  if (bconf) bconf.addEventListener('click', async () => {
    bconf.disabled = true; bconf.textContent = 'Consultando o Omie…';
    const j = await post({acao:'verificar_clientes'});
    bconf.disabled = false; bconf.textContent = 'Conferir clientes no Omie';
    if (!j) return;
    const cls = {ok:'cf-ok', so_nome:'cf-leve', varios:'cf-leve', nao:'cf-grave', erro:'cf-leve'};
    let nOk = 0, nProb = 0;
    document.querySelectorAll('#tbl-exp tr.cf-row').forEach(tr => {
      const txt = j.linhas[tr.dataset.id]; const r = txt ? j.clientes[txt] : null; const box = tr.querySelector('.exp-omie'); if (!box) return;
      if (!r) { box.innerHTML = ''; return; }
      box.innerHTML = '<div class="cf-flag ' + (cls[r.status] || 'cf-leve') + '">Omie: ' + r.msg.replace(/</g, '&lt;') + '</div>';
      r.status === 'ok' ? nOk++ : nProb++;
    });
    toast(nOk + ' linha(s) com cliente cadastrado' + (nProb ? ', ' + nProb + ' com pendência' : ''));
  });
  const bg = document.getElementById('btn-gerar');
  if (bg) bg.addEventListener('click', async () => {
    const ids = [...document.querySelectorAll('.exp-sel:checked')].map(c => +c.closest('tr').dataset.id);
    if (!ids.length) return;
    if (!await pergunta('Gerar a planilha do Omie com ' + ids.length + ' linha(s)? Elas passam a "exportado" (dá pra desfazer se a importação falhar).', 'Gerar a planilha?', 'Sim, gerar')) return;
    bg.disabled = true;
    const body = {acao:'gerar', ids, data_registro: document.getElementById('exp-reg').value, emissao: document.getElementById('exp-emi').value};
    let j = await postRaw(body);
    if (j && !j.ok && j.pode_forcar) { if (await pergunta('Gerar mesmo assim?\n\n' + j.erro, 'Atenção', 'Sim, gerar mesmo assim', 'parcial')) { body.forcar = 1; j = await postRaw(body); } else j = null; }
    if (j && !j.ok) { await aviso('erro', 'Planilha não gerada', j.erro || 'erro'); j = null; }
    if (!j) { bg.disabled = false; return; }
    await aviso(j.avisos && j.avisos.length ? 'parcial' : 'ok', 'Planilha gerada (' + j.n + ' linhas)', j.avisos && j.avisos.length ? 'Com avisos — veja os detalhes. O download começa ao fechar.' : 'O download começa ao fechar.', j.avisos && j.avisos.length ? '- ' + j.avisos.join('\n- ') : '');
    location.href = '/capa-financeira/exportar.php?baixar=' + j.exportacao_id;
    setTimeout(() => location.href = '/capa-financeira/exportar.php?empresa=' + empresa + '&tipo=' + tipo, 1500);
  });
  document.querySelectorAll('.exp-desfazer').forEach(b => b.addEventListener('click', async () => {
    const id = +b.closest('tr').dataset.id; const api = b.dataset.modo === 'api';
    if (!await pergunta(api ? 'Desfazer o envio #' + id + '? Os títulos serão EXCLUÍDOS no Omie (os que já tiverem baixa ficam e são avisados) e as linhas voltam para "confirmado".'
                     : 'Desfazer a exportação #' + id + '? As linhas voltam para "confirmado" e aparecem de novo para exportar. Só faça isso se a planilha NÃO foi importada no Omie.', api ? 'Desfazer o envio?' : 'Desfazer a exportação?', 'Sim, desfazer', 'parcial')) return;
    b.disabled = true; const pg = api && window.CFModal ? CFModal.progresso({titulo: 'Excluindo os títulos no Omie', atraso: 250}).faixa(0, 92) : null;
    const j = await post({acao:'desfazer', id}); if (!j) { if (pg) pg.fechar(); b.disabled = false; return; }
    if (pg) await pg.fim();
    if (api) await aviso(j.recusas.length ? 'parcial' : 'ok', 'Envio desfeito', 'Excluídos no Omie: ' + j.excluidos, j.recusas.length ? 'Não excluídos:\n- ' + j.recusas.join('\n- ') : '');
    else await aviso('ok', 'Exportação desfeita', 'As linhas voltaram para "confirmado".');
    location.reload();
  }));
  document.querySelectorAll('.exp-conferir-exp').forEach(b => b.addEventListener('click', async () => {
    const tr = b.closest('tr'); const id = +tr.dataset.id; b.disabled = true;
    let offset = 0, todas = [], fim = false, total = 0;
    while (!fim) {
      b.textContent = 'conferindo… ' + (total ? offset + '/' + total : '');
      const j = await post({acao:'conferir_exportacao', id, offset, limite: 8});
      if (!j) { b.disabled = false; b.textContent = '✔ conferir no Omie'; return; }
      todas = j.conferencia; total = j.total; fim = j.fim; offset += 8;
      renderConferencia(tr, todas);
    }
    b.disabled = false; b.textContent = '✔ conferir de novo';
    const marca = tr.querySelector('.exp-conf-quando'); const agora = new Date(); const txt = 'conferida em ' + agora.toLocaleDateString('pt-BR') + ' ' + agora.toTimeString().slice(0,5);
    if (marca) marca.textContent = txt; else { const m = document.createElement('div'); m.className = 'exp-conf-quando cf-raw'; m.textContent = txt; b.parentNode.appendChild(m); }
    const falt = todas.filter(l => !l.ok);
    toast(falt.length ? falt.length + ' título(s) faltando/divergente(s) no Omie' : 'Todos os ' + todas.length + ' títulos estão no Omie');
  }));
  const bpx = document.getElementById('btn-puxar-nf');
  if (bpx) bpx.addEventListener('click', async () => {
    bpx.disabled = true; const pg = window.CFModal ? CFModal.progresso({titulo: 'Relendo as capas', atraso: 250}).faixa(0, 92) : null;
    const j = await post({acao:'puxar_nf'}); bpx.disabled = false; if (!j) { if (pg) pg.fechar(); return; }
    const n = j.feitas.length; const det = (n ? 'Preenchidas:\n' + j.feitas.join('\n') : '') + (j.problemas.length ? '\n\nNão conferidas:\n' + j.problemas.join('\n') : '');
    const av = {tipo: n ? (j.problemas.length ? 'parcial' : 'ok') : 'info', titulo: n ? n + ' linha(s) com a Nota Fiscal preenchida' : 'Nada a preencher', texto: (n ? 'A página vai recarregar para mostrar.' : 'Nenhuma linha pendente sem NF que tenha condição na capa.') + (j.sem_nf ? ' ' + j.sem_nf + ' linha(s) continuam sem NF porque a capa não tem condição (coluna G) para elas.' : ''), detalhe: det.trim()};
    if (pg) await pg.resultado(av); else await aviso(av.tipo, av.titulo, av.texto, av.detalhe);
    if (n) location.reload();
  });
  const bnf = document.getElementById('btn-conferir-nf');
  if (bnf) bnf.addEventListener('click', async () => {
    bnf.disabled = true; bnf.textContent = 'relendo as capas…';
    const j = await post({acao:'conferir_nf'}); bnf.disabled = false; bnf.textContent = '🧾 conferir Nota Fiscal das exportações';
    if (!j) return;
    const box = document.getElementById('nf-res'); const esc = s => String(s ?? '').replace(/</g,'&lt;');
    const dif = j.linhas.filter(l => l.nf_nova !== null), prob = j.linhas.filter(l => l.nf_nova === null);
    if (!dif.length && !prob.length) { box.innerHTML = '<div class="cf-flag cf-ok">Conferi ' + j.exportacoes + ' exportação(ões): a Nota Fiscal de todos os títulos enviados bate com a leitura atual da capa.</div>'; return; }
    let html = '<div class="cf-flag cf-leve">' + dif.length + ' título(s) com Nota Fiscal diferente da leitura atual da capa' + (prob.length ? ' · ' + prob.length + ' sem como conferir' : '') + '. Marque os que devem ser corrigidos no Omie (só o campo Nota Fiscal muda; os já pagos também são atualizados, os cancelados são pulados).</div>';
    html += '<div class="cf-tbl-wrap"><table class="grid cf-tbl" id="tbl-nf"><thead><tr><th><input type="checkbox" id="nf-todos" checked></th><th>Exp.</th><th>Código</th><th>Capa</th><th>Favorecido</th><th>Valor</th><th>Data</th><th>NF enviada</th><th>NF pela capa</th><th>Observação</th><th>Resultado</th></tr></thead><tbody>';
    dif.forEach(l => { html += '<tr data-id="' + l.id + '" data-nf="' + esc(l.nf_nova) + '"><td><input type="checkbox" class="nf-sel" ' + (l.corrigida ? '' : 'checked') + '></td><td>#' + l.exportacao + ' <small class="cf-raw">' + l.modo + ' ' + l.quando + '</small></td><td><b>' + esc(l.codigo) + '</b></td><td>' + esc(l.capa) + '</td><td>' + esc(l.favorecido) + '</td><td class="cf-num">' + brl(l.valor) + '</td><td>' + (l.data ? l.data.split('-').reverse().join('/') : '') + '</td><td>' + (l.nf_atual ? esc(l.nf_atual) : '<span class="cf-raw">vazia</span>') + '</td><td><b>' + (l.nf_nova ? esc(l.nf_nova) : '<span class="cf-raw">vazia</span>') + '</b></td><td><small>' + esc(l.obs) + (l.corrigida ? ' <span class="cf-tag">já corrigida antes</span>' : '') + '</small></td><td class="nf-out"></td></tr>'; });
    prob.forEach(l => { html += '<tr class="cf-tem-grave"><td></td><td>#' + l.exportacao + '</td><td><b>' + esc(l.codigo) + '</b></td><td>' + esc(l.capa) + '</td><td>' + esc(l.favorecido) + '</td><td class="cf-num">' + brl(l.valor) + '</td><td></td><td>' + esc(l.nf_atual) + '</td><td>—</td><td><small>' + esc(l.obs) + '</small></td><td></td></tr>'; });
    html += '</tbody></table></div><p><button type="button" class="btn" id="btn-corrigir-nf">Corrigir no Omie os marcados (5 por vez)</button> <span class="cf-raw" id="nf-prog"></span></p>';
    box.innerHTML = html;
    document.getElementById('nf-todos').addEventListener('change', e => document.querySelectorAll('.nf-sel').forEach(c => c.checked = e.target.checked));
    const bc = document.getElementById('btn-corrigir-nf');
    bc.addEventListener('click', async () => {
      const trs = [...document.querySelectorAll('#tbl-nf .nf-sel:checked')].map(c => c.closest('tr'));
      if (!trs.length) { toast('Nenhum título marcado'); return; }
      if (!await pergunta('Alterar a Nota Fiscal de ' + trs.length + ' título(s) no Omie? Cada alteração fica registrada no log de envios e pode ser revista.', 'Corrigir no Omie?', 'Sim, corrigir')) return;
      bc.disabled = true; const cls = {corrigido:'cf-ok', ja_ok:'cf-ok', pulado:'cf-leve', erro:'cf-grave'}; let feitos = 0, parou = false;
      for (let i = 0; i < trs.length && !parou; i += 5) {
        const lote = trs.slice(i, i + 5); document.getElementById('nf-prog').textContent = 'processando ' + Math.min(i + 5, trs.length) + ' de ' + trs.length + '…';
        const r = await post({acao:'corrigir_nf', itens: lote.map(tr => ({id: +tr.dataset.id, nf: tr.dataset.nf}))}); if (!r) { parou = true; break; }
        r.linhas.forEach(x => { const tr = document.querySelector('#tbl-nf tr[data-id="' + x.id + '"]'); if (!tr) return; tr.querySelector('.nf-out').innerHTML = '<div class="cf-flag ' + cls[x.status] + '">' + esc(x.msg) + '</div>'; if (x.status === 'corrigido') feitos++; if (x.status === 'corrigido' || x.status === 'ja_ok') tr.querySelector('.nf-sel').checked = false; if (x.status === 'erro' && /aguarde/.test(x.msg)) parou = true; });
        if (r.linhas.length < lote.length) parou = true;
      }
      document.getElementById('nf-prog').textContent = parou ? 'parei por erro temporário da API — espere alguns minutos e clique de novo (os já corrigidos ficam desmarcados)' : 'concluído';
      bc.disabled = false; toast(feitos + ' título(s) com a Nota Fiscal corrigida');
    });
  });
  document.querySelectorAll('.exp-corrigir-pix').forEach(b => b.addEventListener('click', async () => {
    const tr = b.closest('tr'); const qtd = parseInt(prompt('Quantos títulos corrigir agora (um lote de cada vez; os já corrigidos são pulados)?', '5') || '0', 10); if (!qtd) return;
    b.disabled = true; b.textContent = 'corrigindo…';
    const j = await post({acao:'corrigir_pix', id: +tr.dataset.id, qtd});
    b.disabled = false; b.textContent = '⇄ corrigir forma Pix';
    if (!j) return;
    const cls = {corrigido:'cf-ok', ja_ok:'cf-ok', pulado:'cf-leve', erro:'cf-grave'};
    let cel = tr.querySelector('.exp-pix-res'); if (!cel) { cel = document.createElement('div'); cel.className = 'exp-pix-res cf-flags'; cel.style.marginTop = '6px'; tr.querySelector('td:nth-child(7)').appendChild(cel); }
    cel.innerHTML = j.linhas.map(l => '<div class="cf-flag ' + cls[l.status] + '">' + l.codigo + ': ' + l.msg.replace(/</g,'&lt;') + '</div>').join('') + '<div class="cf-raw">' + (j.restam ? 'faltam ' + j.restam + ' título(s) nesta planilha — clique de novo para o próximo lote' : 'todos os títulos desta planilha já foram tratados') + '</div>';
    toast(j.linhas.filter(l => l.status === 'corrigido').length + ' corrigido(s)');
  }));
  document.querySelectorAll('.exp-desfazer-linha').forEach(b => b.addEventListener('click', async () => {
    const tr = b.closest('tr'); const cod = tr.querySelector('b').textContent;
    if (!await pergunta('Excluir o título ' + cod + ' no Omie e devolver a linha para "confirmado"?', 'Excluir no Omie?', 'Sim, excluir', 'parcial')) return;
    b.disabled = true; const j = await post({acao:'desfazer_linha', id: +tr.dataset.id}); if (!j) { b.disabled = false; return; }
    toast(j.msg); setTimeout(() => location.reload(), 800);
  }));
  function mostraConferencia(linhas){
    let nOk = 0, nErr = 0;
    document.querySelectorAll('#tbl-exp tr.cf-row').forEach(tr => {
      const r = linhas[tr.dataset.id]; const box = tr.querySelector('.exp-omie'); if (!box) return;
      if (!r) { box.innerHTML = ''; return; }
      let html = '';
      r.erros.forEach(e => html += '<div class="cf-flag cf-grave">API: ' + e.replace(/</g, '&lt;') + '</div>');
      r.avisos.forEach(a => html += '<div class="cf-flag cf-leve">API: ' + a.replace(/</g, '&lt;') + '</div>');
      if (!r.erros.length) { html += '<div class="cf-flag cf-ok">API: ' + (r.existente ? 'já está no Omie — ao enviar, só vincula' : 'pronto para enviar') + (r.fornecedor ? ' (fornecedor cód. ' + r.fornecedor + ')' : '') + '</div>'; tr.querySelectorAll('.cf-flag[title="último envio pela API"]').forEach(x => x.remove()); }
      if (r.dup) html += '<div class="exp-dup" style="margin:4px 0;font-size:12.5px">' + r.dup.titulos.map(t => '<div>Omie cód. ' + t.omie_id + ' · venc. ' + t.venc + ' · ' + brl(t.valor) + ' · ' + String(t.status).replace(/</g, '&lt;') + ' <small class="cf-raw">(' + String(t.porque).replace(/</g, '&lt;') + ')</small> <button type="button" class="cf-x exp-dup-vinc" data-omie="' + t.omie_id + '" title="o portal adota este título como o desta linha: ela sai da fila como enviada. Nada é criado nem alterado no Omie.">🔗 vincular</button></div>').join('')
        + '<button type="button" class="cf-x exp-dup-lib" title="o título parecido do Omie é outro pagamento: libera esta linha para envio (fica registrado na linha)">é outro pagamento — liberar envio</button></div>';
      box.innerHTML = html;
      const sel = tr.querySelector('.exp-sel'); if (r.erros.length) { sel.checked = false; nErr++; } else { nOk++; if (r.dup) sel.checked = false; }
    });
    soma(); return {nOk, nErr};
  }
  // duplicata de título lançado à mão: vincular ao existente ou liberar o envio
  async function vincularManual(id, omie) { return await post({acao: 'vincular_manual', id, omie_id: omie}); }
  document.getElementById('tbl-exp') && document.getElementById('tbl-exp').addEventListener('click', async e => {
    const bv = e.target.closest('.exp-dup-vinc'), bl = e.target.closest('.exp-dup-lib'); if (!bv && !bl) return;
    const tr = e.target.closest('tr'), id = +tr.dataset.id;
    if (bv) {
      if (!await pergunta('A linha ' + tr.dataset.codigo + ' passa a apontar para o título cód. ' + bv.dataset.omie + ' que já está no Omie e sai da fila como enviada.\n\nNada é criado nem alterado no Omie.', 'Vincular ao título existente?', 'Sim, vincular')) return;
      bv.disabled = true; const j = await vincularManual(id, +bv.dataset.omie); if (!j) { bv.disabled = false; return; }
      tr.style.opacity = .5; tr.querySelector('.exp-sel').checked = false; tr.querySelector('.exp-sel').disabled = true; tr.querySelector('.exp-omie').innerHTML = '<div class="cf-flag cf-ok">vinculado ao título ' + bv.dataset.omie + ' do Omie</div>'; soma();
    } else {
      if (!await pergunta('Você conferiu no Omie que o título parecido é OUTRO pagamento?\n\nA linha ' + tr.dataset.codigo + ' fica liberada e, ao enviar, cria um título novo no Omie.', 'Liberar o envio desta linha?', 'Sim, é outro pagamento', 'parcial')) return;
      bl.disabled = true; const j = await post({acao: 'liberar_dup', id}); if (!j) { bl.disabled = false; return; }
      tr.querySelector('.exp-omie').innerHTML = '<div class="cf-flag cf-leve">liberada — clique em "Conferir para envio" de novo</div>';
    }
  });
  // depois da conferência: resumo por capa do que já está no Omie lançado à mão, com a opção de vincular tudo de uma vez
  async function resumoDuplicatas(linhas) {
    const certos = Object.entries(linhas).filter(([, r]) => r.dup && r.dup.nivel === 'bloqueio' && r.dup.titulos.length && r.dup.titulos[0].certo);
    const avisos = Object.values(linhas).filter(r => r.dup && r.dup.nivel === 'aviso').length;
    if (!certos.length && !avisos) return;
    const porCapa = {}; certos.forEach(([, r]) => porCapa[r.capa] = (porCapa[r.capa] || 0) + 1);
    const txt = (certos.length ? certos.length + ' linha(s) já estão no Omie, lançadas à mão (sem o código do portal). Enviar criaria duplicata, então ficaram bloqueadas.' : '') + (avisos ? ' ' + avisos + ' linha(s) têm título parecido no Omie e ficaram desmarcadas para você conferir.' : '')
      + (certos.length ? '\n\n' + Object.entries(porCapa).map(([c, n]) => 'capa ' + c + ': ' + n + ' linha(s)').join('\n') : '');
    if (!certos.length) { await aviso('parcial', 'Títulos parecidos no Omie', txt.trim()); return; }
    if (!await pergunta(txt.trim() + '\n\nVincular todas agora? Cada linha passa a apontar para o título que já existe e sai da fila. Nada é criado nem alterado no Omie.', 'Processo já lançado no Omie', 'Vincular as ' + certos.length, 'parcial')) return;
    const pg = CFModal.progresso({titulo: 'Vinculando aos títulos do Omie'}); let ok = 0, usados = new Set();
    for (const [id, r] of certos) {
      const t = r.dup.titulos.find(x => x.certo && !usados.has(x.omie_id)); if (!t) continue;
      pg.pct(100 * ok / certos.length, r.codigo + '…');
      const j = await postRaw({acao: 'vincular_manual', id: +id, omie_id: t.omie_id});
      if (j && j.ok) { ok++; usados.add(t.omie_id); } else if (j && /bloquead|indispon|REDUNDANT|MISUSE/i.test(j.erro || '')) { await pg.resultado({tipo: 'erro', titulo: 'Parou em ' + ok + ' de ' + certos.length, texto: j.erro}); location.reload(); return; }
    }
    await pg.resultado({tipo: ok === certos.length ? 'ok' : 'parcial', titulo: ok + ' de ' + certos.length + ' linha(s) vinculadas', texto: 'A página vai recarregar. As que não vincularam continuam na fila: confira de novo para ver o motivo.'});
    location.reload();
  }
  // aquece as listas do Omie antes de conferir/enviar; uma lista grande (1ª leitura completa) vem em várias requisições ("continuar")
  async function preparar(prog){
    for (let n = 0; n < 12; n++) {
      const p = await post({acao:'preparar_api'}); if (!p) return false;
      if (!p.continuar) return true;
      if (prog) prog.texto('lendo as listas do Omie — ' + p.etapa + '…');
    }
    return true;
  }
  const bca = document.getElementById('btn-conferir-api');
  if (bca) bca.addEventListener('click', async () => {
    bca.disabled = true; bca.textContent = 'Conferindo no Omie…';
    const ids = [...document.querySelectorAll('.exp-sel:checked')].map(c => +c.closest('tr').dataset.id);
    const linhas = {}; const BL = 12;   // o servidor processa o que couber em ~20 s e devolve o resto em "restantes"
    const prog = window.CFModal ? CFModal.progresso({titulo: 'Conferindo ' + ids.length + ' título(s) no Omie'}) : null;
    if (prog) prog.faixa(0, 8, 'lendo cadastros, categorias e títulos do Omie…');
    if (!await preparar(prog)) { if (prog) prog.fechar(); bca.disabled = false; bca.textContent = 'Conferir para envio'; return; }
    let fila = ids.slice(), feitos = 0;
    while (fila.length) {
      const lote = fila.slice(0, BL);
      bca.textContent = 'Conferindo no Omie… ' + feitos + '/' + ids.length;
      if (prog) prog.pct(feitos / ids.length * 100).faixa(feitos / ids.length * 100, Math.min(feitos + lote.length, ids.length) / ids.length * 100 - 1, 'conferindo ' + (feitos + 1) + '–' + Math.min(feitos + lote.length, ids.length) + ' de ' + ids.length + '…');
      const j = await post({acao:'conferir_api', ids: lote, data_registro: document.getElementById('exp-reg').value, emissao: document.getElementById('exp-emi').value});
      if (!j) { if (prog) prog.fechar(); bca.disabled = false; bca.textContent = 'Conferir para envio'; return; }
      Object.assign(linhas, j.linhas);
      const rest = j.restantes || []; feitos += lote.length - rest.length;
      fila = rest.concat(fila.slice(BL));
    }
    if (prog) await prog.fim();
    bca.disabled = false; bca.textContent = 'Conferir para envio';
    const r = mostraConferencia(linhas); toast(r.nOk + ' linha(s) prontas' + (r.nErr ? ', ' + r.nErr + ' com erro (desmarcadas)' : ''));
    const tot = r.nOk + r.nErr;
    banner(r.nErr === 0 ? 'ok' : (r.nOk ? 'parcial' : 'erro'), r.nErr === 0 ? '✔ Conferência: ' + tot + ' de ' + tot + ' título(s) prontos para envio (100%)' : '⚠ Conferência: ' + r.nOk + ' pronto(s) · ' + r.nErr + ' para revisar (desmarcados — veja o motivo em vermelho na linha)');
    await resumoDuplicatas(linhas);
  });
  function banner(tipo, texto, detalhe){
    const b = document.getElementById('exp-resultado'); if (!b) return;
    const cores = {ok:['#e6f4ea','#1e7b34','#2e6b3a'], parcial:['#fff8d6','#c9a227','#6b5a00'], erro:['#fde8e4','#b4512f','#8a3418']};
    const c = cores[tipo] || cores.parcial; b.style.display = ''; b.style.background = c[0]; b.style.border = '1px solid ' + c[1]; b.style.color = c[2];
    b.innerHTML = texto.replace(/</g,'&lt;') + (detalhe ? '<details style="margin-top:6px;font-weight:400;font-size:13px"><summary>detalhes</summary><pre style="white-space:pre-wrap;margin:6px 0 0">' + detalhe.replace(/</g,'&lt;') + '</pre></details>' : '');
    b.scrollIntoView({block:'nearest'});
    if (window.CFModal) CFModal.aviso({tipo: tipo === 'ok' ? 'ok' : (tipo === 'erro' ? 'erro' : 'parcial'), titulo: texto.replace(/^[✔⚠✖]\s*/, '').split(':')[0], texto: texto.replace(/^[✔⚠✖]\s*/, ''), detalhe});
  }
  try { const salvo = sessionStorage.getItem('exp-resultado'); if (salvo) { const o = JSON.parse(salvo); banner(o.tipo, o.texto, o.detalhe); sessionStorage.removeItem('exp-resultado'); } } catch(e) {}
  const be = document.getElementById('btn-enviar');
  if (be) be.addEventListener('click', async () => {
    const ids = [...document.querySelectorAll('.exp-sel:checked')].map(c => +c.closest('tr').dataset.id);
    if (!ids.length) return;
    if (!await pergunta('Enviar ' + ids.length + ' título(s) para o Omie pela API? Cada linha é conferida antes; as que passarem são incluídas no Omie na hora (dá pra desfazer enquanto não forem baixadas).', 'Enviar para o Omie?', 'Sim, enviar')) return;
    be.disabled = true;
    const j = {enviadas:[], falhas:[], avisos:[], total:0, exportacao_id:null}; const BL = 12;   // o servidor envia o que couber em ~20 s e devolve o resto em "restantes"
    // envio de um bloco com nova tentativa quando a Hostinger corta (502/503/504/429 ou conexão caída). Reenviar é seguro: o servidor
    // vincula o que já entrou no Omie (pela lista e pelo "já cadastrado") em vez de duplicar.
    async function postEnvio(body, info){
      for (let tent = 1; tent <= 3; tent++) {
        body.csrf = csrf; body.empresa = empresa; body.tipo = tipo;
        let r = null, jj = null;
        try { r = await fetch('/capa-financeira/exportar.php', {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify(body)}); try { jj = await r.json(); } catch(e) {} } catch(e) { r = null; }
        if (r && r.ok && jj && jj.ok) return jj;
        const st = r ? r.status : 0;
        if (r && jj && !jj.ok && jj.erro) { await aviso('erro', 'Não foi possível concluir', jj.erro); return null; }   // erro de negócio: não insiste
        if (tent === 3 || ![0, 429, 502, 503, 504, 520, 521, 522, 524].includes(st)) { await aviso('erro', 'Não foi possível concluir', 'Erro ' + st + ': ' + (HTTP_EXPL[st] || 'resposta inesperada do servidor.')); return null; }
        const esp = 20 * tent;
        for (let s = esp; s > 0; s--) { if (info) info('o servidor cortou a requisição (erro ' + (st || 'de conexão') + ') — nova tentativa em ' + s + ' s (' + tent + '/2)…'); await new Promise(res => setTimeout(res, 1000)); }
      }
      return null;
    }
    const prog = window.CFModal ? CFModal.progresso({titulo: 'Enviando ' + ids.length + ' título(s) para o Omie', tau: 6}) : null;
    if (prog) prog.faixa(0, 6, 'lendo cadastros, categorias e títulos do Omie…');
    if (!await preparar(prog)) { if (prog) prog.fechar(); be.disabled = false; be.textContent = 'Enviar pro Omie (API)'; return; }
    let fila = ids.slice(), feitos = 0;
    while (fila.length) {
      const lote = fila.slice(0, BL); const ate = Math.min(feitos + lote.length, ids.length);
      be.textContent = 'Enviando… ' + feitos + '/' + ids.length;
      if (prog) prog.pct(feitos / ids.length * 100).faixa(feitos / ids.length * 100, ate / ids.length * 100 - 1, 'conferindo e enviando ' + (feitos + 1) + '–' + ate + ' de ' + ids.length + (j.enviadas.length ? ' · ' + j.enviadas.length + ' já no Omie' : '') + '…');
      const r = await postEnvio({acao:'enviar_api', ids: lote, exportacao_id: j.exportacao_id, ultimo: fila.length <= BL ? 1 : 0, data_registro: document.getElementById('exp-reg').value, emissao: document.getElementById('exp-emi').value}, t => { if (prog) prog.texto(t); be.textContent = t; });
      if (!r) { if (prog) prog.fechar(); if (j.enviadas.length) await aviso('parcial', 'O envio parou no meio', 'Já enviados: ' + j.enviadas.map(e => e.codigo).join(', ') + '. Os enviados aparecem em "Enviados pela API" e os demais continuam pendentes.'); be.disabled = false; be.textContent = 'Enviar pro Omie (API)'; if (j.enviadas.length) location.reload(); return; }
      j.enviadas.push(...r.enviadas); j.falhas.push(...r.falhas); j.avisos.push(...r.avisos); j.total += r.total; if (r.exportacao_id) j.exportacao_id = r.exportacao_id;
      const rest = r.restantes || []; feitos += lote.length - rest.length;
      fila = rest.concat(fila.slice(BL));
      if (r.parou) { fila.forEach(id => j.falhas.push({codigo: 'linha ' + id, msg: 'não tentado: ' + r.parou})); break; }
    }
    let det = '';
    if (j.enviadas.length) det += 'Enviados (' + j.enviadas.length + '):\n' + j.enviadas.map(e => '  ' + e.codigo + ' → cód. Omie ' + e.omie_id + (e.vinculado ? ' (já existia — vinculado)' : '')).join('\n');
    if (j.falhas.length) det += '\n\nNÃO enviados (' + j.falhas.length + '):\n' + j.falhas.map(f => '  ' + f.codigo + ': ' + f.msg).join('\n');
    if (j.avisos.length) det += '\n\nAvisos:\n' + j.avisos.map(a => '  ' + a).join('\n');
    if (prog) await prog.fim();
    const n = j.enviadas.length, f = j.falhas.length;
    const texto = f === 0 ? '✔ Envio concluído: ' + n + ' de ' + n + ' título(s) no Omie (100%) — ' + brl(j.total) : (n ? '⚠ Envio parcial: ' + n + ' enviado(s) (' + brl(j.total) + ') · ' + f + ' para revisar — continuam na lista com o motivo em vermelho' : '✖ Nenhum título enviado: ' + f + ' para revisar — veja o motivo em vermelho em cada linha');
    try { sessionStorage.setItem('exp-resultado', JSON.stringify({tipo: f === 0 ? 'ok' : (n ? 'parcial' : 'erro'), texto, detalhe: det.trim()})); } catch(e) { alert(texto + '\n\n' + det); }
    location.reload();
  });
  // alterações depois da exportação → Omie pela API (uma por vez; cada uma confere consultando de volta)
  async function aplicarAlt(tr) {
    const cel = tr.querySelector('.exp-alt-msg'), bt = tr.querySelector('.exp-aplicar');
    if (bt) bt.disabled = true; cel.innerHTML = '<span class="cf-flag cf-leve">⏳ processando no Omie…</span>';
    const j = await postRaw({acao: 'aplicar_alteracao', id: +tr.dataset.id});
    const ok = j && j.ok && (j.status === 'alterado' || j.status === 'ja_ok');
    const cls = ok ? 'cf-ok' : (j && j.status === 'manual' ? 'cf-leve' : 'cf-grave');
    cel.innerHTML = '<span class="cf-flag ' + cls + '">' + (ok ? '✔ ok — ' : (j && j.status === 'manual' ? '✋ ' : '✖ ')) + String(j ? (j.msg || j.erro || '') : 'sem resposta').replace(/</g, '&lt;') + '</span>';
    if (ok) { tr.style.opacity = .55; if (bt) bt.remove(); } else if (bt) bt.disabled = false;
    if (j && j.status === 'manual' && !tr.querySelector('.exp-cancelar-alt')) {   // já baixado: dá para desistir da alteração
      const c = document.createElement('button'); c.type = 'button'; c.className = 'btn cf-btn-sec exp-cancelar-alt'; c.style.cssText = 'padding:4px 10px;font-size:13px;margin-top:4px;display:block';
      c.textContent = '✖ Cancelar esta alteração'; c.title = 'desiste da alteração: a linha do portal volta a ser como foi enviada ao Omie';
      c.onclick = async () => {
        if (!confirm('Cancelar a alteração de ' + tr.querySelector('td b').textContent + '?\n\nA linha do portal volta a ser como foi enviada ao Omie (o título de lá não muda).')) return;
        c.disabled = true; const r = await postRaw({acao: 'cancelar_alteracao', id: +tr.dataset.id});
        if (r && r.ok) { cel.innerHTML = '<span class="cf-flag cf-ok">✔ ' + r.msg + '</span>'; tr.style.opacity = .55; tr.querySelectorAll('button').forEach(x => x.remove()); }
        else { c.disabled = false; cel.innerHTML += '<br><span class="cf-flag cf-grave">' + String(r ? r.erro : 'sem resposta').replace(/</g, '&lt;') + '</span>'; }
      };
      cel.after(c);
    }
    return ok ? 'ok' : (j && j.status === 'manual' ? 'manual' : 'erro');
  }
  document.querySelectorAll('.exp-aplicar').forEach(b => b.addEventListener('click', async () => {
    const r = await aplicarAlt(b.closest('tr'));
    if (window.CFModal) CFModal.aviso(r === 'ok' ? {tipo: 'ok', titulo: 'Alterado no Omie', texto: 'Conferido consultando o título de volta.'} : {tipo: r === 'manual' ? 'parcial' : 'erro', titulo: r === 'manual' ? 'Ajuste manual' : 'Não alterou', texto: b.closest('tr').querySelector('.exp-alt-msg').textContent});
  }));
  const bat = document.getElementById('exp-aplicar-todas');
  if (bat) bat.addEventListener('click', async () => {
    const trs = [...document.querySelectorAll('.exp-aplicar')].map(b => b.closest('tr'));
    if (!trs.length) return;
    if (!confirm('Aplicar no Omie as ' + trs.length + ' alteração(ões)? Cada título é alterado e conferido; os já baixados ficam para ajuste manual.')) return;
    bat.disabled = true;
    const prog = window.CFModal ? CFModal.progresso({titulo: 'Aplicando ' + trs.length + ' alteração(ões) no Omie', tau: 4}) : null;
    const cont = {ok: 0, manual: 0, erro: 0};
    for (let i = 0; i < trs.length; i++) {
      if (prog) prog.pct(i / trs.length * 100).faixa(i / trs.length * 100, (i + 1) / trs.length * 100 - 1, 'título ' + (i + 1) + ' de ' + trs.length + ' — alterando e conferindo…');
      cont[await aplicarAlt(trs[i])]++;
    }
    bat.disabled = false;
    const det = trs.map(tr => tr.querySelector('td b').textContent + ': ' + tr.querySelector('.exp-alt-msg').textContent).join('\n');
    if (prog) await prog.resultado({tipo: cont.erro ? (cont.ok ? 'parcial' : 'erro') : (cont.manual ? 'parcial' : 'ok'), titulo: cont.ok + ' de ' + trs.length + ' alterado(s) no Omie',
      texto: (cont.manual ? cont.manual + ' para ajuste manual (já baixados). ' : '') + (cont.erro ? cont.erro + ' com erro — veja o motivo na linha e tente de novo.' : ''), detalhe: det});
  });
  document.querySelectorAll('.exp-ajustado').forEach(b => b.addEventListener('click', async () => {
    const tr = b.closest('tr'); const j = await post({acao:'ajustado', id: +tr.dataset.id}); if (j) tr.remove();
  }));
})();
</script>
</div>
<?php portal_footer();
