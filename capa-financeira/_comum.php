<?php
/* =====================================================================
   capa-financeira/_comum.php — helpers do módulo Capa Financeira → Omie.

   Nível 1: exige a ferramenta 'capa-financeira' (financeiro/admin).
   Os arquivos enviados ficam FORA do public_html (CF_DATA_DIR no
   config.php; padrão ../capa-dados ao lado do portal-config).
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/../lib/layout.php';
require_once __DIR__ . '/../admin/comum.php';     // csrf_token() / csrf_check()
require_once __DIR__ . '/lib/Parser.php';
require_once __DIR__ . '/lib/Pix.php';
require_once __DIR__ . '/lib/Drive.php';

/** Pasta de dados do módulo (fora da web). */
function cf_data_dir(): string
{
    portal_load_config();
    $dir = defined('CF_DATA_DIR') ? CF_DATA_DIR : dirname(__DIR__, 2) . '/capa-dados';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    if (!is_dir($dir) || !is_writable($dir)) {
        // último recurso: dentro do módulo, protegido por .htaccess
        $dir = __DIR__ . '/dados';
        if (!is_dir($dir)) { @mkdir($dir, 0750, true); @file_put_contents($dir . '/.htaccess', "Require all denied\n"); }
    }
    return $dir;
}

/** Lê uma configuração (JSON decodificado quando possível). */
function cf_config(string $chave, mixed $padrao = null): mixed
{
    static $cache = [];
    if (!array_key_exists($chave, $cache)) {
        $st = db()->prepare('SELECT valor FROM cf_config WHERE chave = ?');
        $st->execute([$chave]);
        $v = $st->fetchColumn();
        if ($v === false) $cache[$chave] = null;
        else { $j = json_decode((string)$v, true); $cache[$chave] = (json_last_error() === JSON_ERROR_NONE) ? $j : $v; }
    }
    return $cache[$chave] ?? $padrao;
}

function cf_config_set(string $chave, mixed $valor): void
{
    $v = is_string($valor) ? $valor : json_encode($valor, JSON_UNESCAPED_UNICODE);
    db()->prepare('INSERT INTO cf_config (chave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)')->execute([$chave, $v]);
}

/** Parser configurado com o dicionário de condições atual. */
function cf_parser(): CapaParser
{
    $dict = cf_config('nf_dict');
    return new CapaParser(is_array($dict) && $dict ? $dict : null);
}

/** Categoria Omie para uma linha (função/natureza/tipo). */
function cf_categoria(string $tipo, ?string $funcao, ?string $natureza, ?string $statusImovel): ?string
{
    $map = cf_config('categorias', []);
    if ($natureza === 'REPASSE') return $map[$tipo === 'R' ? 'RECEBER_REPASSE' : 'REPASSE'] ?? null;
    if ($tipo === 'R') return $map[$statusImovel === 'PRONTO' ? 'RECEBER_NOVO' : 'RECEBER_NOVO'] ?? null; // PRONTO confirma na tela
    if ($natureza === 'BONUS') return $map['BONUS'] ?? null;
    $f = CapaParser::key($funcao ?? '');
    return $map[$f] ?? null;
}

/* ---------------- pessoas (dicionário) ---------------- */

/** Todas as pessoas ativas com seus apelidos. */
function cf_pessoas(bool $soAtivas = true): array
{
    $sql = 'SELECT * FROM cf_pessoas' . ($soAtivas ? ' WHERE ativo = 1' : '') . ' ORDER BY nome';
    $ps = db()->query($sql)->fetchAll();
    $al = db()->query('SELECT pessoa_id, alias, alias_key FROM cf_pessoa_aliases ORDER BY alias')->fetchAll();
    $byId = [];
    foreach ($ps as $p) { $p['aliases'] = []; $byId[(int)$p['id']] = $p; }
    foreach ($al as $a) if (isset($byId[(int)$a['pessoa_id']])) $byId[(int)$a['pessoa_id']]['aliases'][] = $a;
    return $byId;
}

/** Resolve um nome da capa para pessoa_id SÓ por igualdade exata (nome ou apelido). */
function cf_resolver_pessoa(string $nome, ?array $pessoas = null): ?int
{
    $k = CapaParser::key($nome);
    if ($k === '') return null;
    $pessoas = $pessoas ?? cf_pessoas();
    foreach ($pessoas as $id => $p) {
        if ($p['nome_key'] === $k) return $id;
        foreach ($p['aliases'] as $a) if ($a['alias_key'] === $k) return $id;
    }
    return null;
}

/** Sugestões (não automáticas): primeiro nome igual + palavras em comum (inclui desligados). */
function cf_sugerir_pessoas(string $nome, ?array $pessoas = null, int $max = 4): array
{
    $t = preg_split('/ /', CapaParser::key($nome), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (!$t) return [];
    $pessoas = $pessoas ?? cf_pessoas();
    $out = [];
    foreach ($pessoas as $id => $p) {
        $tp = preg_split('/ /', $p['nome_key'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $comum = count(array_intersect($t, $tp));
        $score = $comum * 10 + (($tp[0] ?? '') === $t[0] ? 25 : 0);
        if ($score >= 25) $out[$id] = $score;
    }
    arsort($out);
    return array_slice(array_keys($out), 0, $max, true);
}

function cf_add_alias(int $pessoaId, string $alias): void
{
    $k = CapaParser::key($alias);
    if ($k === '') return;
    db()->prepare('INSERT IGNORE INTO cf_pessoa_aliases (pessoa_id, alias, alias_key) VALUES (?,?,?)')->execute([$pessoaId, CapaParser::norm($alias), $k]);
}

/** Observação padronizada que vai para o Omie (facilita a busca lá). */
/**
 * Observação do título no Omie — PADRÃO ÚNICO (a equipe segue o mesmo ao lançar na mão):
 *   RECIBO: 1375-P001 | FAVORECIDO: Jhony Tebaldi | FUNCAO: DIRETOR (BONUS) | CLIENTE: … | CONSTRUTORA: … |
 *   IMOVEL: … | STATUS: PLANTA | VENDA: dd/mm/aaaa | COD: 1375 | COND: SE ENTREGAR IMOVEL
 * Contas a receber: RECIBO: 1375-R001 | PARCELA: 1/5 | CLIENTE … (sem FAVORECIDO/FUNCAO) … | FLUXO: PARCELA 01
 * Campos vazios são omitidos; separador " | "; rótulos sem acento e em maiúsculas.
 */
function cf_observacao(array $capa, array $l, ?string $favorecido = null): string
{
    // ordem: cliente e construtora primeiro (quem lê a observação no Omie procura por eles); quem enviou vai por último (OmieEnvio)
    $p = [];
    $p[] = 'CLIENTE: ' . $capa['cliente'];
    $p[] = 'CONSTRUTORA: ' . $capa['construtora'];
    if (!empty($l['codigo_integracao'])) $p[] = 'RECIBO: ' . $l['codigo_integracao'];
    if (($l['tipo'] ?? '') === 'P') {
        $fav = $favorecido ?: ($l['cf_raw'] ?? '');
        if ($fav !== '') $p[] = 'FAVORECIDO: ' . $fav;
        if (($l['natureza'] ?? '') === 'REPASSE') $p[] = 'NATUREZA: REPASSE';
        elseif (!empty($l['funcao'])) $p[] = 'FUNCAO: ' . $l['funcao'] . (($l['natureza'] ?? '') === 'BONUS' ? ' (BONUS)' : '');
    } else {
        if (($l['natureza'] ?? '') === 'REPASSE') $p[] = 'NATUREZA: REPASSE';
        if (!empty($l['parcela']) && !empty($l['total_parcelas'])) $p[] = 'PARCELA: ' . (int)$l['parcela'] . '/' . (int)$l['total_parcelas'];
    }
    if (!empty($l['unidade'])) $p[] = 'IMOVEL: ' . $l['unidade'];
    elseif (!empty($capa['unidade'])) $p[] = 'IMOVEL: ' . $capa['unidade'] . ($capa['bairro'] ? ' - ' . $capa['bairro'] : '');
    if (!empty($l['status_imovel'])) $p[] = 'STATUS: ' . $l['status_imovel'];
    if (!empty($capa['data_venda'])) $p[] = 'VENDA: ' . cf_data_br($capa['data_venda']);
    if (!empty($capa['cod'])) $p[] = 'COD: ' . $capa['cod'];
    if (!empty($l['condicao'])) $p[] = 'COND: ' . $l['condicao'];
    if (!empty($l['rotulo_fluxo'])) $p[] = 'FLUXO: ' . $l['rotulo_fluxo'];
    // bloco "OBSERVAÇÃO" escrito no fim da capa: vai por último (antes só do PIX e do ENVIADO POR, que o OmieEnvio acrescenta).
    // Numa linha só (quebras viram " / ", "|" vira "/") e limitado a 600 caracteres. A ferramenta de recibos ignora este rótulo.
    if (!empty($capa['obs_final'])) $p[] = 'OBS CAPA: ' . cf_obs_capa_linha((string)$capa['obs_final']);
    return implode(' | ', $p);
}

/** observação da capa numa linha só, sem o separador "|" e limitada, para caber na observação do Omie */
function cf_obs_capa_linha(string $txt, int $limite = 600): string
{
    $t = trim((string)preg_replace('/\s*[\r\n]+\s*/u', ' / ', trim(str_replace('|', '/', $txt))));
    $t = (string)preg_replace('/\s{2,}/u', ' ', $t);
    return mb_strlen($t, 'UTF-8') > $limite ? rtrim(mb_substr($t, 0, $limite - 1, 'UTF-8')) . '…' : $t;
}

/** campos que, alterados depois de exportar, precisam de ajuste manual no Omie (retrato gravado ao reabrir a capa) */
function cf_retrato(array $l): array
{
    return ['valor' => number_format((float)$l['valor'], 2, '.', ''), 'data_prevista' => $l['data_prevista'], 'categoria' => $l['categoria'], 'nota_fiscal' => (string)$l['nota_fiscal'],
            'pessoa_id' => $l['pessoa_id'] ? (int)$l['pessoa_id'] : null, 'chave_pix' => (string)$l['chave_pix'], 'conta_corrente' => (string)$l['conta_corrente'],
            'cliente_omie' => (string)$l['cliente_omie'], 'parcela' => $l['parcela'] ? (int)$l['parcela'] : null, 'total_parcelas' => $l['total_parcelas'] ? (int)$l['total_parcelas'] : null];
}
/** rótulos do que mudou entre o retrato e a linha atual (vazio = nada relevante mudou) */
function cf_diferencas_exp(?array $antes, array $l): array
{
    if (!$antes) return [];
    $agora = cf_retrato($l);
    $rot = ['valor' => 'valor', 'data_prevista' => 'vencimento', 'categoria' => 'categoria', 'nota_fiscal' => 'nota fiscal', 'pessoa_id' => 'fornecedor', 'chave_pix' => 'chave Pix',
            'conta_corrente' => 'conta corrente', 'cliente_omie' => 'cliente', 'parcela' => 'parcela', 'total_parcelas' => 'total de parcelas'];
    $dif = [];
    foreach ($rot as $k => $r) {
        if (!array_key_exists($k, $antes)) continue;
        // Pix preenchida automaticamente depois (estava vazia na exportação) não conta como alteração
        if ($k === 'chave_pix' && (string)$antes[$k] === '') continue;
        if ($antes[$k] != $agora[$k]) $dif[] = $r;
    }
    return $dif;
}

/* ---------------- formatação ---------------- */

function cf_brl(float|int|string|null $v): string
{
    if ($v === null || $v === '') return '—';
    return 'R$ ' . number_format((float)$v, 2, ',', '.');
}
function cf_data_br(?string $iso): string
{
    if (!$iso) return '—';
    $d = DateTimeImmutable::createFromFormat('Y-m-d', substr($iso, 0, 10));
    return $d ? $d->format('d/m/Y') : $iso;
}
/** Nível de um alerta: grave | leve. */
function cf_nivel_flag(string $f): string
{
    return str_starts_with($f, 'GRAVE:') ? 'grave' : 'leve';
}
/** Flags que não são alerta para conferir (informativas ou resolvidas por outro campo). */
const CF_FLAGS_INFO = ['PESSOA_NAO_IDENTIFICADA', 'REPASSE', 'CONDICAO_DO_BLOCO_CORRETORES', 'AJUSTE_ADMIN', 'DUP_MANUAL_LIBERADA'];
/** código curto do alerta (sem GRAVE:, sem detalhes) */
function cf_flag_codigo(string $f): string
{
    $c = str_starts_with($f, 'GRAVE:') ? substr($f, 6) : $f;
    return preg_replace('/[\s(].*$/', '', $c) ?? $c;
}
/** alertas que exigem conferência (exclui as informativas) */
function cf_flags_alerta(array $fl): array
{
    return array_values(array_filter($fl, fn($f) => !in_array(cf_flag_codigo($f), CF_FLAGS_INFO, true)));
}
/** texto da pílula na tabela: descrição + o detalhe que importa (nomes, datas); o texto completo vai no title */
function cf_flag_curto(string $f): string
{
    $c = cf_flag_codigo($f);
    $det = fn(string $prefix) => trim(substr($f, strlen($prefix)));
    $q = fn(string $t) => trim(preg_replace(["/^\\(\\s*'?/u", "/'?\\s*\\)$/u"], '', $t));   // tira parênteses/aspas das pontas
    switch ($c) {
        case 'FAVORECIDO_DIVERGE': if (preg_match("/coluna C='(.*?)' × histórico='(.*?)'/u", $f, $m)) return "Favorecido ≠ histórico: {$m[1]} × {$m[2]}"; return 'Favorecido diferente do histórico';
        case 'FAVORECIDO_ABREVIADO': if (preg_match("/histórico='(.*?)'/u", $f, $m)) return "Nome abreviado no histórico: {$m[1]}"; return 'Nome abreviado no histórico';
        case 'CLIENTES_HIST_GRAFIA': return 'Cliente ≈ capa (grafia): ' . $q($det('CLIENTES_HIST_GRAFIA'));
        case 'CLIENTES_HIST_DIFEREM_CAPA': return 'Cliente ≠ capa: ' . $q($det('CLIENTES_HIST_DIFEREM_CAPA'));
        case 'CONSTRUTORA_HIST_GRAFIA': return 'Construtora ≈ capa (grafia): ' . $q($det('CONSTRUTORA_HIST_GRAFIA'));
        case 'CONSTRUTORA_HIST_DIFERE_CAPA': return 'Construtora ≠ capa: ' . $q($det('CONSTRUTORA_HIST_DIFERE_CAPA'));
        case 'DATA_VENDA_HIST_DIFERE_G3': return 'Data da venda no histórico ≠ capa: ' . $q($det('DATA_VENDA_HIST_DIFERE_G3'));
        case 'COD_HIST_DIFERE_B6': return 'COD no histórico ≠ capa: ' . $q($det('COD_HIST_DIFERE_B6'));
        case 'COD_REPETIDO_OUTRO_CLIENTE': return 'COD repetido em capa de outro cliente — corrija o COD desta capa: ' . $q($det('GRAVE:COD_REPETIDO_OUTRO_CLIENTE'));
        case 'COMPRADOR_COM_CNPJ': return 'Comprador com CNPJ em vez de CPF: ' . $q($det('GRAVE:COMPRADOR_COM_CNPJ'));
        case 'COMPRADOR_DOC_INVALIDO': return 'Documento do comprador inválido: ' . $q($det('GRAVE:COMPRADOR_DOC_INVALIDO'));
        case 'CONDICAO_DIVERGE_BLOCO': return 'Condição do lançamento ≠ bloco de corretores: ' . str_replace(["lançamento='", "bloco de corretores='", "'"], ['', '', ''], $q($det('GRAVE:CONDICAO_DIVERGE_BLOCO')));
        case 'CONDICAO_NAO_APLICADA': return 'Condição do bloco de corretores sem lançamento: ' . $q($det('GRAVE:CONDICAO_NAO_APLICADA'));
        case 'CONDICAO_DIVERGE': return 'Condição da coluna G ≠ prefixo: ' . str_replace(["G='", "prefixo='", "'"], ['G=', 'prefixo=', ''], $q($det('CONDICAO_DIVERGE')));
        case 'POSSIVEL_DUPLICATA': if (preg_match('/linha (\d+)/', $f, $m)) return "Possível duplicata da linha {$m[1]} (mesmo favorecido, valor e data)"; return 'Possível duplicata nesta capa';
        case 'PARECE_BONUS': return 'Está como COMISSAO mas parece BÔNUS (valor bate com o bloco de bônus / coluna G)';
        case 'ARRASTO_DE_ANO': return 'Arrasto de ano: o ano sobe 1 a cada linha';
        case 'ANO_ABSURDO': return 'Ano fora do razoável — confira a data';
        case 'ANO_SUSPEITO': return 'Ano com poucos dígitos (ex.: 0202)';
        case 'ANTERIOR_A_VENDA': return 'Data anterior à data da venda';
        case 'DATA_FORA_DE_SEQUENCIA': return 'Data anterior à da linha anterior do mesmo grupo';
        case 'SEM_DATA': return 'Sem data prevista';
        case 'DATA_ILEGIVEL': return 'Data ilegível';
        case 'TIPO_COLUNA_X_HISTORICO': return 'Coluna (pagar/receber) não combina com o histórico';
        case 'HIST_SEM_RECIBO': return 'Histórico sem "RECIBO XXXX -" no início (lido mesmo assim; corrija na capa)';
        case 'HIST_TOKENS_INSUFICIENTES': return 'Histórico fora do padrão (faltam campos)';
        case 'HIST_SEM_DATA_VENDA': return 'Histórico sem "VENDA: dd/mm/aaaa"';
        case 'HIST_SEM_STATUS_IMOVEL': return 'Histórico sem PRONTO/PLANTA';
        case 'FLUXO_NAO_PAREADO': return 'Recebimentos não batem com o bloco FLUXO DE PAGAMENTO';
        case 'REPASSE': return 'Repasse a terceiro (não é comissão)';
        case 'NF_CORTADA_20': return 'Nota Fiscal cortada em 20 caracteres';
        case 'DUP_MANUAL_LIBERADA': return 'Envio liberado: ' . $q($det('DUP_MANUAL_LIBERADA'));
        case 'AJUSTE_ADMIN': return 'Ajuste de admin na exportação: ' . $q($det('AJUSTE_ADMIN'));
    }
    if (str_starts_with($f, 'CONDICAO_DESCONHECIDA')) return 'Condição fora do dicionário: ' . substr($f, strpos($f, ':') + 1);
    if (str_starts_with($f, 'FUNCAO_DESCONHECIDA')) return 'Função desconhecida: ' . substr($f, strpos($f, ':') + 1);
    if (str_starts_with($f, 'NATUREZA_DESCONHECIDA')) return 'Natureza desconhecida: ' . substr($f, strpos($f, ':') + 1);
    return cf_flag_texto($f);
}

/** Cabeçalho padrão das telas: trilha (esquerda), título, subtítulo e o menu do módulo (direita). */
function cf_cabecalho(string $titulo, string $sub, array $trilha, string $atual = '', string $extra = ''): void
{
    $menu = ['vendas' => ['/capa-financeira/vendas/', 'Vendas (formulário)'], 'capas' => ['/capa-financeira/', 'Capas'], 'exportar' => ['/capa-financeira/exportar.php', 'Exportar p/ Omie'], 'recibos' => ['/capa-financeira/recibos.php', 'Recibos'],
             'recibos-omie' => ['/recibos-omie/', 'Recibos do Omie'], 'pessoas' => ['/capa-financeira/pessoas.php', 'Pessoas'], 'config' => ['/capa-financeira/configuracoes.php', 'Configurações']];
    $js = __DIR__ . '/cf-modal.js';
    echo '<script src="/capa-financeira/cf-modal.js?v=' . (is_file($js) ? filemtime($js) : 1) . '"></script>';
    $js3 = __DIR__ . '/cf-quem-paga.js';
    echo '<script src="/capa-financeira/cf-quem-paga.js?v=' . (is_file($js3) ? filemtime($js3) : 1) . '"></script>';
    $js2 = __DIR__ . '/cf-omie-cad.js';
    echo '<script src="/capa-financeira/cf-omie-cad.js?v=' . (is_file($js2) ? filemtime($js2) : 1) . '"></script>';
    $js4 = __DIR__ . '/cf-cod.js';   // trava de COD já usado (modal grave; só admin libera)
    echo '<script src="/capa-financeira/cf-cod.js?v=' . (is_file($js4) ? filemtime($js4) : 1) . '" data-csrf="' . h(csrf_token()) . '"></script>';
    echo '<div class="cf-top"><div><nav class="cf-trilha"><a href="/">Portal</a>';
    foreach ($trilha as $i => [$txt, $href]) echo ' <span>›</span> ' . ($href && $i < count($trilha) - 1 ? '<a href="' . h($href) . '">' . h($txt) . '</a>' : '<b>' . h($txt) . '</b>');
    echo '</nav><h1 class="home-titulo">' . $titulo . '</h1>';
    if ($sub !== '') echo '<p class="home-sub">' . $sub . '</p>';
    echo $extra . '</div>';
    if (user_has_tool('capa-financeira')) {   // corretor (só recibos) não vê o menu do módulo
        echo '<nav class="cf-nav">';
        foreach ($menu as $k => [$href, $txt]) echo '<a href="' . $href . '"' . ($k === $atual ? ' class="on"' : '') . '>' . $txt . '</a>';
        echo '</nav>';
    }
    echo '</div>';
}
/** CPF/CNPJ só dígitos → com pontuação (outros tamanhos voltam como estão). */
function cf_fmt_doc(?string $d): string
{
    $d = preg_replace('/\D+/', '', (string)$d);
    if (strlen($d) === 11) return preg_replace('/(\d{3})(\d{3})(\d{3})(\d{2})/', '$1.$2.$3-$4', $d);
    if (strlen($d) === 14) return preg_replace('/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/', '$1.$2.$3/$4-$5', $d);
    return $d;
}
/** Texto amigável dos alertas. */
function cf_flag_texto(string $f): string
{
    $map = [
        'ANO_ABSURDO' => 'Ano da data fora do razoável — confirme a data',
        'ANO_SUSPEITO' => 'Ano com poucos dígitos (ex.: 0202)',
        'ANTERIOR_A_VENDA' => 'Data anterior à data da venda',
        'DATA_FORA_DE_SEQUENCIA' => 'Data anterior à da linha anterior do mesmo grupo',
        'DATA_ILEGIVEL' => 'Data ilegível',
        'SEM_DATA' => 'Sem data prevista',
        'HIST_SEM_DATA_VENDA' => 'Histórico sem "VENDA: dd/mm/aaaa"',
        'HIST_SEM_STATUS_IMOVEL' => 'Histórico sem PRONTO/PLANTA',
        'HIST_TOKENS_INSUFICIENTES' => 'Histórico fora do padrão (faltam campos)',
        'TIPO_COLUNA_X_HISTORICO' => 'Coluna (pagar/receber) não combina com o histórico',
        'HIST_SEM_RECIBO' => 'Histórico sem "RECIBO XXXX -" no início — foi lido no layout de pagar mesmo assim; corrija na capa',
        'GRAVE:PARECE_BONUS (bate com bloco BONUS da capa ou coluna G)' => 'Está como COMISSAO, mas o valor bate com o bloco de BÔNUS da capa (ou a coluna G diz BONUS)',
        'GRAVE:ARRASTO_DE_ANO (ano aumenta 1 a cada linha)' => 'Arrasto de ano na planilha (o ano sobe de 1 em 1 a cada linha)',
        'NF_CORTADA_20' => 'Nota Fiscal cortada em 20 caracteres',
    ];
    if (isset($map[$f])) return $map[$f];
    if (str_starts_with($f, 'GRAVE:FAVORECIDO_DIVERGE')) return 'Favorecido da coluna C é DIFERENTE do nome no histórico ' . substr($f, strlen('GRAVE:FAVORECIDO_DIVERGE '));
    if (str_starts_with($f, 'GRAVE:COD_REPETIDO_OUTRO_CLIENTE')) return 'Esta capa foi importada com um COD que já pertence à capa de outro cliente (provavelmente copiado de outra planilha). Corrija o COD no campo da capa — o aviso some ao trocar; se o COD estiver certo, confirme o aviso ' . substr($f, strlen('GRAVE:COD_REPETIDO_OUTRO_CLIENTE '));
    if (str_starts_with($f, 'DUP_MANUAL_LIBERADA')) return 'Havia no Omie um título parecido lançado à mão; o envio desta linha foi liberado ' . substr($f, strlen('DUP_MANUAL_LIBERADA '));
    if (str_starts_with($f, 'AJUSTE_ADMIN')) return 'Título ajustado por um administrador direto na tela de exportação (valor/vencimento alterado ou título excluído) ' . substr($f, strlen('AJUSTE_ADMIN '));
    if (str_starts_with($f, 'REPASSE')) return 'Repasse a terceiro (construtora): não é comissão — favorecido é a coluna C, sem função; confira a categoria (Repasse a Terceiros / Futuro)';
    if (str_starts_with($f, 'FAVORECIDO_ABREVIADO')) return 'Nome abreviado no histórico ' . substr($f, strlen('FAVORECIDO_ABREVIADO '));
    if (str_starts_with($f, 'CLIENTES_HIST_GRAFIA')) return 'Cliente no histórico com grafia um pouco diferente da capa (letra trocada/a mais) — escolha qual nome vale ' . substr($f, strlen('CLIENTES_HIST_GRAFIA '));
    if (str_starts_with($f, 'CONSTRUTORA_HIST_GRAFIA')) return 'Construtora no histórico com grafia um pouco diferente da capa — escolha qual nome vale ' . substr($f, strlen('CONSTRUTORA_HIST_GRAFIA '));
    if (str_starts_with($f, 'CLIENTES_HIST_DIFEREM_CAPA')) return 'Clientes no histórico diferem da capa ' . substr($f, strlen('CLIENTES_HIST_DIFEREM_CAPA '));
    if (str_starts_with($f, 'CONSTRUTORA_HIST_DIFERE_CAPA')) return 'Construtora no histórico difere da capa ' . substr($f, strlen('CONSTRUTORA_HIST_DIFERE_CAPA '));
    if (str_starts_with($f, 'DATA_VENDA_HIST_DIFERE_G3')) return 'Data da venda no histórico difere da capa (a capa vence) ' . substr($f, strlen('DATA_VENDA_HIST_DIFERE_G3 '));
    if (str_starts_with($f, 'COD_HIST_DIFERE_B6')) return 'COD no histórico difere do COD da capa ' . substr($f, strlen('COD_HIST_DIFERE_B6 '));
    if (str_starts_with($f, 'FLUXO_NAO_PAREADO')) return 'Os recebimentos não batem 1:1 com o bloco FLUXO DE PAGAMENTO da capa — parcelas numeradas pela ordem dos lançamentos ' . substr($f, strlen('FLUXO_NAO_PAREADO '));
    if (str_starts_with($f, 'ARQUIVO_IDENTICO_JA_ENVIADO')) return 'Este arquivo é idêntico a um já enviado ' . substr($f, strlen('ARQUIVO_IDENTICO_JA_ENVIADO '));
    if (str_starts_with($f, 'LINHAS_REMOVIDAS_NA_NOVA_VERSAO')) return 'Linhas da versão anterior que não existem mais nesta ' . substr($f, strlen('LINHAS_REMOVIDAS_NA_NOVA_VERSAO '));
    if (str_starts_with($f, 'GRAVE:COMPRADOR_COM_CNPJ')) return 'O documento do comprador na capa é um CNPJ (14 dígitos), não um CPF — se o comprador é pessoa jurídica, confirme; se for erro de digitação, corrija a capa e envie de novo. O cliente do contas a receber será procurado no Omie por esse documento ' . substr($f, strlen('GRAVE:COMPRADOR_COM_CNPJ '));
    if (str_starts_with($f, 'GRAVE:COMPRADOR_DOC_INVALIDO')) return 'O documento do comprador na capa não é CPF (11 dígitos) nem CNPJ (14) — corrija a capa ou confirme que vai seguir sem documento ' . substr($f, strlen('GRAVE:COMPRADOR_DOC_INVALIDO '));
    if (str_starts_with($f, 'GRAVE:CONDICAO_DIVERGE_BLOCO')) return 'A condição do lançamento (coluna G/prefixo) é diferente da que está no bloco "PAGAMENTO PARA CORRETORES" — corrija a capa para as duas baterem ' . substr($f, strlen('GRAVE:CONDICAO_DIVERGE_BLOCO '));
    if (str_starts_with($f, 'GRAVE:CONDICAO_NAO_APLICADA')) return 'Há uma condição no bloco "PAGAMENTO PARA CORRETORES" que não casou com nenhum lançamento a pagar (valor + data) — confira se o lançamento existe e se valor/data batem; sem isso a Nota Fiscal sai vazia ' . substr($f, strlen('GRAVE:CONDICAO_NAO_APLICADA '));
    if (str_starts_with($f, 'CONDICAO_DO_BLOCO_CORRETORES')) return 'Condição lida do bloco "PAGAMENTO PARA CORRETORES" (não estava na coluna G nem no histórico) ' . substr($f, strlen('CONDICAO_DO_BLOCO_CORRETORES '));
    if (str_starts_with($f, 'CONDICAO_BLOCO_FORA_DO_DICIONARIO')) return 'O bloco de corretores tem uma anotação que não é condição conhecida — se for condição de pagamento, cadastre no dicionário (Configurações) ou escreva na coluna G do lançamento; se não, ignore ' . substr($f, strlen('CONDICAO_BLOCO_FORA_DO_DICIONARIO '));
    if (str_starts_with($f, 'CONDICAO_AMBIGUA_BLOCO')) return 'Mais de uma condição no bloco de corretores para o mesmo valor e data — não dá para saber qual vale; informe a condição na coluna G ' . substr($f, strlen('CONDICAO_AMBIGUA_BLOCO '));
    if (str_starts_with($f, 'CONDICAO_DIVERGE')) return 'Condição da coluna G difere do prefixo do histórico — decida qual vale ' . substr($f, strlen('CONDICAO_DIVERGE '));
    if (str_starts_with($f, 'CONDICAO_DESCONHECIDA_CORTADA:')) return 'Condição não está no dicionário e passou de 20 caracteres: ' . substr($f, 30);
    if (str_starts_with($f, 'CONDICAO_DESCONHECIDA:')) return 'Condição não está no dicionário: ' . substr($f, 22);
    if (str_starts_with($f, 'FUNCAO_DESCONHECIDA:')) return 'Função desconhecida: ' . substr($f, 20);
    if (str_starts_with($f, 'NATUREZA_DESCONHECIDA:')) return 'Natureza desconhecida (esperado COMISSAO ou BONUS): ' . substr($f, 22);
    return $f;
}

/** painel de resultado da geração de recibos (bruto, líquido, descrição para NF com botão copiar) + botão "NF" no histórico. HTML+JS; chamar uma vez na página. */
function cf_recibos_nf_ui(): string
{
    return <<<'HTML'
<div id="rec-nf-painel" class="aviso" style="display:none;background:#e6f4ea;border-left-color:#1e7b34"></div>
<style>.nf-box{background:#fff;border:1px solid var(--line);border-radius:8px;padding:10px 12px;margin:8px 0}.nf-txt{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:12px;white-space:pre-wrap;word-break:break-word;background:#f7f7f4;border-radius:6px;padding:8px;margin:6px 0}.nf-meta{font-size:13px;color:#444}.nf-copiar{margin-left:8px}</style>
<script>
window.cfNf = {
  escape: s => String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;'),
  brl: v => 'R$ ' + (+v).toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.'),
  copiar: async (txt, btn) => { try { await navigator.clipboard.writeText(txt); } catch(e) { const ta = document.createElement('textarea'); ta.value = txt; document.body.appendChild(ta); ta.select(); document.execCommand('copy'); ta.remove(); } if (btn) { const t = btn.textContent; btn.textContent = '✔ copiado'; setTimeout(() => btn.textContent = t, 1800); } },
  card: r => { const d = r.descricao_nf || ''; const n = d.length;
    return '<div class="nf-box"><b>Recibo ' + cfNf.escape(r.numero) + '</b> <span class="nf-meta">· ' + cfNf.escape(r.recebedor || '') + '</span><div class="nf-meta">Valor bruto <b>' + cfNf.brl(r.bruto) + '</b> · líquido <b>' + cfNf.brl(r.valor) + '</b>' + (r.nf_encurtado ? ' · <span style="color:#b4512f">descrição encurtada para caber em 1300 caracteres</span>' : '') + '</div>'
      + '<div class="nf-meta" style="margin-top:6px">Descrição para Nota Fiscal (' + n + '/1300 caracteres) <button type="button" class="cf-x nf-copiar" onclick="cfNf.copiar(this.parentNode.nextSibling.textContent, this)">⧉ copiar</button></div><div class="nf-txt">' + cfNf.escape(d) + '</div>'
      + '<a class="cf-x" href="' + r.link + '" target="_blank">📄 abrir PDF</a></div>'; },
  painel: (recibos, msgTopo) => { const p = document.getElementById('rec-nf-painel'); if (!p) return; p.style.display = ''; p.innerHTML = '<b>' + cfNf.escape(msgTopo) + '</b>' + recibos.map(cfNf.card).join('') + '<p><button type="button" class="btn cf-btn-sec" onclick="location.reload()">Continuar (atualizar a lista)</button></p>'; p.scrollIntoView({block:'start'}); },
  mostrar: (el) => { const r = JSON.parse(el.dataset.nf); let box = document.getElementById('rec-nf-painel'); if (!box) return; box.style.display = ''; box.innerHTML = '<b>Descrição para Nota Fiscal</b>' + cfNf.card(r) + '<p><button type="button" class="btn cf-btn-sec" onclick="document.getElementById(\'rec-nf-painel\').style.display=\'none\'">fechar</button></p>'; box.scrollIntoView({block:'start'}); }
};
</script>
HTML;
}

/** CPF (11) ou CNPJ (14) com dígitos verificadores válidos. */
/**
 * Endereço de um cadastro novo no Omie (obrigatório: sem endereço o Omie não emite boleto).
 * Recebe {cep, logradouro, numero, complemento, bairro, cidade, uf, ibge} e devolve os campos do Omie.
 * Lança RuntimeException dizendo o que falta e como resolver.
 */
function cf_endereco_omie(mixed $e, string $quem = ''): array
{
    $de = $quem !== '' ? ' de ' . $quem : '';
    if (!is_array($e)) throw new RuntimeException('falta o endereço' . $de . ' — o Omie precisa dele para emitir boleto; preencha CEP, rua, número, bairro, cidade e UF');
    $t = fn(string $k, int $max) => mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)($e[$k] ?? ''))), 0, $max);
    $cep = preg_replace('/\D+/', '', (string)($e['cep'] ?? '')) ?? '';
    $uf = strtoupper($t('uf', 2));
    $falta = [];
    if (strlen($cep) !== 8) $falta[] = 'CEP com 8 dígitos';
    if ($t('logradouro', 60) === '') $falta[] = 'rua/avenida';
    if ($t('numero', 10) === '') $falta[] = 'número (use S/N se não tiver)';
    if ($t('bairro', 60) === '') $falta[] = 'bairro';
    if ($t('cidade', 34) === '') $falta[] = 'cidade';
    if (!in_array($uf, ['AC','AL','AP','AM','BA','CE','DF','ES','GO','MA','MT','MS','MG','PA','PB','PR','PE','PI','RJ','RN','RS','RO','RR','SC','SP','SE','TO'], true)) $falta[] = 'UF (sigla do estado, ex.: SC)';
    if ($falta) throw new RuntimeException('endereço' . $de . ' incompleto — falta: ' . implode(', ', $falta) . '. O Omie precisa do endereço completo para emitir boleto.');
    // cidade no padrão do Omie: "JOINVILLE (SC)" — maiúsculas, sem acento
    $cid = strtoupper((string)(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $t('cidade', 34)) ?: $t('cidade', 34)));
    $cid = trim((string)preg_replace('/[^A-Z0-9 \'-]/', '', $cid));
    $o = ['cep' => $cep, 'endereco' => mb_strtoupper($t('logradouro', 60)), 'endereco_numero' => mb_strtoupper($t('numero', 10)), 'bairro' => mb_strtoupper($t('bairro', 60)),
          'cidade' => $cid . ' (' . $uf . ')', 'estado' => $uf];
    if ($t('complemento', 60) !== '') $o['complemento'] = mb_strtoupper($t('complemento', 60));
    $ibge = preg_replace('/\D+/', '', (string)($e['ibge'] ?? '')) ?? '';
    if (strlen($ibge) === 7) $o['cidade_ibge'] = $ibge;
    return $o;
}

function cf_doc_valido(string $doc): bool
{
    $d = preg_replace('/\D+/', '', $doc);
    if (strlen($d) === 11) {
        if (preg_match('/^(\d)\1{10}$/', $d)) return false;
        for ($t = 9; $t < 11; $t++) { $soma = 0; for ($i = 0; $i < $t; $i++) $soma += (int)$d[$i] * (($t + 1) - $i); $dv = (($soma * 10) % 11) % 10; if ((int)$d[$t] !== $dv) return false; }
        return true;
    }
    if (strlen($d) === 14) {
        if (preg_match('/^(\d)\1{13}$/', $d)) return false;
        $pesos = [[5,4,3,2,9,8,7,6,5,4,3,2], [6,5,4,3,2,9,8,7,6,5,4,3,2]];
        for ($t = 12; $t < 14; $t++) { $soma = 0; foreach ($pesos[$t - 12] as $i => $pz) $soma += (int)$d[$i] * $pz; $dv = $soma % 11 < 2 ? 0 : 11 - $soma % 11; if ((int)$d[$t] !== $dv) return false; }
        return true;
    }
    return false;
}
