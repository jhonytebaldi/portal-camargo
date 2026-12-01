<?php
/* processo-venda/api-estado.inc.php — funções compartilhadas pela api.php e pela tela do processo:
   leitura do imóvel no Robust, estado completo do processo e limpeza do que vem da tela. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';

/** Lê o imóvel no Robust pelo código (só leitura), aproveitando a integração das Listas 3C. */
function pv_robust(string $codigo): array
{
    $cod = Roteiro::digitos($codigo);
    if ($cod === '') return ['ok' => false, 'erro' => 'Digite o código.'];
    $apis = dirname(__DIR__) . '/listas-3c/lib/Apis.php'; $integ = dirname(__DIR__) . '/listas-3c/lib/Integracoes.php';
    if (!is_file($apis) || !is_file($integ)) return ['ok' => false, 'erro' => 'A integração com o Robust não está instalada neste portal.'];
    try {
        require_once $integ; require_once $apis;
        $d = L3cRobust::doConfig()->get('/imoveis/' . $cod);
        $d = $d['data'] ?? $d;
    } catch (Throwable $e) {
        return ['ok' => false, 'erro' => str_contains($e->getMessage(), 'HTTP 404') ? "O Robust não tem o imóvel $cod." : 'Não foi possível consultar o Robust agora: ' . $e->getMessage()];
    }
    $s = fn($k) => trim((string)($d[$k] ?? ''));
    $n = fn($k) => isset($d[$k]) && (float)$d[$k] > 0 ? (string)(0 + $d[$k]) : '';
    $tipo = mb_strtolower($s('tipo'));
    $mes = isset($d['mes_conclusao']) && $d['mes_conclusao'] !== null ? (int)$d['mes_conclusao'] + 1 : 0;   // no Robust o mês conta de zero
    $ano = (int)($d['ano_conclusao'] ?? 0);
    // construtora/proprietário: o nome do campo varia no Robust, então procura pelos campos que falam disso
    $vend = ''; $vendCampo = '';
    $nomeDe = function ($v) use (&$nomeDe): string {
        if (is_string($v)) return preg_match('/\p{L}{2}/u', $v) && !preg_match('/^https?:/i', $v) ? trim($v) : '';
        if (!is_array($v)) return '';
        foreach (['razao_social', 'nome', 'nome_fantasia', 'titulo'] as $k) if (!empty($v[$k]) && is_string($v[$k])) return trim($v[$k]);
        return array_is_list($v) && $v ? $nomeDe($v[0]) : '';
    };
    foreach (['/constru|incorpor/i', '/propriet/i'] as $re) {
        foreach ((array)$d as $k => $v) if ($vend === '' && preg_match($re, (string)$k) && !preg_match('/_id$|^id_|data|ano|mes|valor|area|status|padrao/i', (string)$k) && ($nm = $nomeDe($v)) !== '') { $vend = mb_substr($nm, 0, 160); $vendCampo = (string)$k; }
    }
    return ['ok' => true, 'imovel' => [
        'titulo' => $s('titulo'), 'obra' => $vend !== '' ? pv_nome_obra($vend, $s('endereco_logradouro') ?: $s('endereco'), $s('endereco_bairro')) : '', 'vendedor' => $vend, 'vendedor_campo' => $vendCampo,
        'tipo' => str_contains($tipo, 'apart') ? 'apartamento' : (str_contains($tipo, 'gemin') || str_contains($tipo, 'sobrado') ? 'geminado' : (str_contains($tipo, 'terreno') ? 'terreno' : (str_contains($tipo, 'casa') ? 'casa' : ''))),
        'rua' => $s('endereco_logradouro') ?: $s('endereco'), 'numero' => $s('endereco_numero'), 'bairro' => $s('endereco_bairro'), 'cidade' => $s('endereco_cidade'), 'cep' => Roteiro::digitos($s('endereco_cep')),
        'quartos' => $n('quartos'), 'suites' => $n('suites'), 'vagas' => $n('vagas'), 'm2' => $n('area_privativa') ?: $n('area_util') ?: $n('area_total'),
        'valor' => isset($d['valor_venda']) ? (float)$d['valor_venda'] : null,
        'entrega' => $ano > 2000 ? sprintf('%04d-%02d', $ano, $mes >= 1 && $mes <= 12 ? $mes : 12) : '',
    ]];
}

/** Resumo da proposta do processo de origem (troca de imóvel), para o corretor ter a referência ao montar a nova. */
function pv_proposta_anterior(int $origemId): ?array
{
    $o = $origemId > 0 ? pv_carregar($origemId) : null; if (!$o) return null;
    $d = $o['dados']; $porTipo = [];
    foreach (Roteiro::linhasParcelas($d) as $l) $porTipo[$l['tipo']] = ($porTipo[$l['tipo']] ?? 0) + $l['total'];
    $ult = null; foreach ((array)($d['aceites'] ?? []) as $a) $ult = $a;
    return ['id' => (int)$o['id'], 'obra' => $o['obra'], 'unidade' => $o['unidade'], 'vendedor' => (string)($d['V1']['nome'] ?? ''), 'pagamento' => $o['pagamento'],
            'total' => (float)($d['V4'] ?? 0), 'sinal' => (float)($d['V7'] ?? 0), 'financiamento' => (float)($porTipo['financiamento'] ?? 0), 'fgts' => (float)($porTipo['fgts'] ?? 0),
            'parcelado' => (float)(($porTipo['parcelamento'] ?? 0) + ($porTipo['reforco'] ?? 0)), 'documentacao' => (float)($d['V5_valor'] ?? 0),
            'situacao' => pv_status_rotulo($o['status']), 'resposta' => $ult ? (Roteiro::ACEITE[$ult['resposta']] ?? '') : '', 'obs' => (string)($ult['obs'] ?? ''),
            'quando' => date('d/m/Y', strtotime((string)$o['criado_em']))];
}

/** Estado completo para a tela. */
function pv_estado(int $id, array $u): array
{
    $proc = pv_carregar($id); $d = $proc['dados'];
    $docs = pv_documentos($id); $temFgts = pv_tem_fgts($d);
    $comps = pv_compradores($id); $defs = [];
    foreach (Roteiro::perguntas() as $q) $defs[$q['id']] = $q;
    $view = function (array $x): array { return ['id' => (int)$x['id'], 'nome' => $x['nome_original'], 'por' => $x['enviado_por'], 'em' => $x['criado_em'], 'mime' => $x['mime'], 'conf' => $x['conferencia'] ?? null, 'motivo' => (string)($x['motivo'] ?? ''), 'conf_por' => (string)($x['conferido_por'] ?? '')]; };
    $compOut = [];
    foreach ($comps as $c) {
        $r = pv_resumo_comprador($proc, $c, $docs[(int)$c['id']] ?? [], $temFgts);
        $lista = array_map(function ($i) use ($docs, $c, $view) { $i['enviados'] = array_map($view, $docs[(int)$c['id']][$i['tipo']] ?? []); return $i; }, $r['docs']);
        $respostas = [];
        foreach (Roteiro::visiveis($proc, $c['resp']) as $q) {
            $v = $c['resp'][$q['id']] ?? null; $txt = Roteiro::rotulo($q, $v);
            if ($q['tipo'] === 'cep' && $txt !== '') $txt = implode(', ', array_filter([trim(($c['resp'][$q['id'] . '_rua'] ?? '') . ' ' . ($c['resp'][$q['id'] . '_numero'] ?? '')), $c['resp'][$q['id'] . '_compl'] ?? '', $c['resp'][$q['id'] . '_bairro'] ?? '', trim(($c['resp'][$q['id'] . '_cidade'] ?? '') . '/' . ($c['resp'][$q['id'] . '_uf'] ?? ''), '/'), 'CEP ' . $txt]));
            $ex = [];
            foreach (Roteiro::subcampos($q, $v) as $s) { $sv = $c['resp'][$q['id'] . '_' . $s['id']] ?? ''; if ($sv !== '') $ex[] = Roteiro::rotulo($s, $sv); }
            if ($ex) $txt .= ' — ' . implode(' · ', $ex);
            $respostas[] = ['id' => $q['id'], 'p' => $q['titulo'], 'r' => $txt];
        }
        $compOut[] = [
            'id' => (int)$c['id'], 'nome' => $r['nome'], 'celular' => Roteiro::fmtFone((string)$c['celular']), 'celular_dig' => (string)$c['celular'],
            'link' => pv_link_cliente((string)$c['token']), 'link_corretor' => '/processo-venda/c.php?t=' . $c['token'] . '&por=corretor',
            'expira' => Roteiro::dataBr((string)$c['token_expira']),
            'ok' => $r['ok'], 'total' => $r['total'], 'comecou' => !empty($c['aceite_em']) || $r['ok'] > 1, 'concluido' => !empty($c['concluido_em']),
            'digitado' => !empty($c['digitado_por']), 'imagem' => $c['resp']['X_cl9'] ?? '',
            'docs' => $lista, 'faltam' => count($r['faltam']), 'respostas' => $respostas,
            'conferido' => !empty(($d['V11'] ?? [])[(int)$c['id']]),
            'p12' => $c['resp']['P12'] ?? '', 'pj' => strlen((string)($c['resp']['C1'] ?? '')) === 14,
            'omie' => ['codigo' => (string)($c['resp']['X_omie_doc'] ?? ($c['resp']['C1'] ?? '')) === (string)($c['resp']['C1'] ?? '') ? (int)($c['resp']['X_omie_codigo'] ?? 0) : 0, 'msg' => (string)($c['resp']['X_omie_msg'] ?? ''), 'erro' => (string)($c['resp']['X_omie_erro'] ?? '')],
        ];
    }
    $docsProc = array_map(function ($i) use ($docs, $view) { $i['enviados'] = array_map($view, $docs[0][$i['tipo']] ?? []); return $i; }, Roteiro::documentosProcesso($proc, $d));
    $conf = Roteiro::conferencias($proc, $d, array_map(fn($c) => ['id' => (int)$c['id'], 'nome' => (string)$c['nome'], 'resp' => $c['resp'], 'concluido' => !empty($c['concluido_em'])], $comps), pv_docs_tipos($docs), pv_docs_sem_conferir($docs));
    $hist = array_map(fn($h) => ['acao' => $h['acao'], 'detalhe' => $h['detalhe'], 'quem' => $h['user_nome'], 'quando' => date('d/m/Y H:i', strtotime((string)$h['quando']))], pv_historico($id, 80));
    return [
        'ok' => true, 'id' => $id, 'rev' => (int)$proc['rev'], 'status' => $proc['status'], 'status_rotulo' => pv_status_rotulo($proc['status']), 'versao' => (int)$proc['versao'],
        'origem' => (int)($d['origem'] ?? 0), 'anterior' => pv_proposta_anterior((int)($d['origem'] ?? 0)), 'trocado_por' => (int)($d['trocado_por'] ?? 0), 'obra' => $proc['obra'], 'unidade' => $proc['unidade'], 'pagamento' => $proc['pagamento'], 'dados' => (object)$d,
        'criado_por' => (string)($proc['criado_nome'] ?? ''), 'criado_em' => date('d/m/Y H:i', strtotime((string)$proc['criado_em'])),
        'compradores' => $compOut, 'docs' => $docsProc, 'conferencias' => $conf, 'liberado' => Roteiro::liberado($conf),
        'soma' => Roteiro::somaParcelas($d), 'linhas' => Roteiro::linhasParcelas($d), 'pend_protocolo' => Roteiro::pendenciasProtocolo($d),
        'obra_salva' => pv_obra($proc['obra']), 'historico' => $hist,
        'zapsign' => (object)($d['zapsign'] ?? []), 'zapsign_ok' => pv_config('zapsign_token') !== '',
        'contrato' => (function () use ($proc, $comps, $d, $docs) {
            [$sig, $falta] = pv_contrato_signatarios($proc, $comps);
            return ['pedido_email' => $d['pedido_email'] ?? null, 'conf' => $d['contrato_conf'] ?? null, 'signatarios' => array_map(fn($s) => ['papel' => $s['papel'], 'nome' => $s['nome'], 'email' => $s['email']], $sig), 'faltas' => $falta,
                    'remetente_ok' => (bool)filter_var(pv_config('email_remetente'), FILTER_VALIDATE_EMAIL), 'minuta' => array_values(array_map(fn($x) => ['id' => (int)$x['id'], 'nome' => $x['nome_original'], 'conf' => $x['conferencia'] ?? null], array_filter($docs[0]['contrato_minuta'] ?? [], fn($x) => ($x['conferencia'] ?? null) !== 'recusado')))];
        })(),
        'contatos' => ['juridico_email' => pv_config('juridico_email'), 'juridico_whatsapp' => Roteiro::digitos(pv_config('juridico_whatsapp')), 'interno_email' => pv_config('interno_email'), 'interno_whatsapp' => Roteiro::digitos(pv_config('interno_whatsapp'))],
        'pacote' => (function () use ($proc, $comps, $docs) { $pk = pv_pacote($proc, $comps, $docs); $n = []; foreach ($comps as $c) if (in_array((int)$c['id'], $pk['pre'], true)) $n[] = Roteiro::nomeComprador($c['resp'], (string)$c['nome']); return ['pre' => $n, 'ficha' => $pk['ficha']]; })(),
        'correcao_texto' => Roteiro::correcaoTexto($d),
        'admin' => is_admin($u), 'travada' => (bool)pv_proposta_enviada($proc), 'limite' => pv_limite_upload(), 'drive' => pv_drive_resumo($proc),
    ];
}

/** Limpa o que veio da tela: só chaves conhecidas, cada uma com o seu formato. */
function pv_limpar_patch(array $p, array $d): array
{
    $txt = fn($v, int $max = 160) => mb_substr(trim(preg_replace('/\s+/u', ' ', is_scalar($v) ? (string)$v : '') ?? ''), 0, $max);
    $din = fn($v) => ($n = Roteiro::dinheiro($v)) === null || $n < 0 ? '' : $n;
    $em = fn($v, array $ok) => in_array((string)$v, $ok, true) ? (string)$v : '';
    $data = fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) ? (string)$v : '';

    foreach (['A1' => fn($v) => Roteiro::digitos((string)$v), 'A3' => fn($v) => $em($v, array_keys(Roteiro::TIPOS_IMOVEL)), 'A4' => fn($v) => $em($v, array_keys(Roteiro::SITUACOES)),
              'A8' => fn($v) => $em($v, ['sim', 'nao']), 'A8_revenda' => $txt, 'V4' => $din, 'V5' => fn($v) => $em($v, ['sim', 'nao']), 'V5_valor' => $din,
              'V6' => fn($v) => $em($v, ['construtor', 'cliente']), 'V7' => $din, 'V7_forma' => fn($v) => $em($v, array_keys(Roteiro::FORMAS_ARRAS)), 'V7_cartao_x' => fn($v) => ($x = (int)Roteiro::digitos((string)$v)) >= 1 && $x <= 24 ? $x : '', 'V7_cartao_original' => $din, 'V7_cartao_juros' => $din,
              'V10' => fn($v) => $em($v, ['sim', 'nao']), 'correcao' => fn($v) => $em($v, array_keys(Roteiro::CORRECAO)), 'cub_op' => fn($v) => $em($v, array_map('strval', array_keys(Roteiro::CUB_PCT))), 'cub_base' => fn($v) => $em($v, array_keys(Roteiro::CUB_BASE)), 'cub_outro' => fn($v) => ($n = Roteiro::dinheiro($v)) === null || $n <= 0 || $n > 300 ? '' : $n, 'obs' => fn($v) => $txt($v, 1000)] as $k => $f)
        if (array_key_exists($k, $p)) $d[$k] = $f($p[$k]);

    $grupo = function (string $k, array $campos) use (&$d, $p) {
        if (!isset($p[$k]) || !is_array($p[$k])) return;
        $d[$k] = is_array($d[$k] ?? null) ? $d[$k] : [];
        foreach ($campos as $c => $f) if (array_key_exists($c, $p[$k])) $d[$k][$c] = $f($p[$k][$c]);
    };
    $grupo('V1', ['nome' => $txt, 'omie' => fn($v) => (int)$v ?: '', 'numero' => fn($v) => $txt($v, 20), 'cnpj' => fn($v) => Roteiro::digitos((string)$v), 'endereco' => fn($v) => $txt($v, 200), 'bairro' => $txt, 'cidade' => $txt, 'uf' => fn($v) => mb_strtoupper($txt($v, 2)), 'cep' => fn($v) => Roteiro::digitos((string)$v), 'email' => $txt, 'celular' => fn($v) => Roteiro::digitos((string)$v)]);
    $grupo('V2', ['cep' => fn($v) => Roteiro::digitos((string)$v), 'rua' => $txt, 'numero' => fn($v) => $txt($v, 20), 'bairro' => $txt, 'cidade' => fn($v) => $em($v, Roteiro::CIDADES)]);
    $grupo('V3', ['iptu' => $txt, 'matricula' => $txt, 'cartorio' => $txt]);
    $sim = ['imovel' => $din, 'renda' => $din, 'financiado' => $din, 'prestacao' => $din];
    $grupo('V9', $sim); $grupo('V10d', $sim);
    $num = fn($v) => ($x = Roteiro::digitos((string)$v)) === '' ? '' : (string)min(99, (int)$x);
    $grupo('R', ['contrato' => fn($v) => $em($v, array_keys(Roteiro::CONTRATOS)), 'vend_assina' => $txt, 'vend_email' => fn($v) => mb_strtolower($txt($v)), 'minuta' => $txt, 'm2' => fn($v) => ($n = Roteiro::dinheiro($v)) === null ? '' : $n, 'vagas' => $num,
                 'cozinha' => $num, 'lavabo' => $num, 'sala' => $num, 'quartos' => $num, 'suite' => fn($v) => $em($v, ['sim', 'nao']), 'banheiro' => $num, 'outros' => fn($v) => $txt($v, 200),
                 'paredes' => fn($v) => $em($v, array_keys(Roteiro::PAREDES)), 'piso1' => fn($v) => $em($v, array_keys(Roteiro::PISOS)), 'piso2' => fn($v) => $em($v, array_merge(array_keys(Roteiro::PISOS), ['nao'])),
                 'rebaixo' => fn($v) => $em($v, array_keys(Roteiro::REBAIXO)), 'entrega' => fn($v) => preg_match('/^\d{4}-\d{2}$/', (string)$v) ? (string)$v : '',
                 'comissao_pct' => fn($v) => ($n = Roteiro::dinheiro($v)) === null || $n <= 0 || $n > 100 ? '' : $n, 'comissao_base' => $din,
                 'recebimento' => fn($v) => $em($v, array_keys(Roteiro::RECEBIMENTO)), 'recebimento_outro' => $txt, 'cod' => fn($v) => Roteiro::digitos((string)$v),
                 'entrega_contrato' => fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', (string)$v) ? (string)$v : '', 'obs' => fn($v) => $txt($v, 500)]);

    // padrão de onde o CUB incide ao escolher a correção: só CUB = saldo devedor; CUB com seguro de obra = parcelas da entrada (o seguro fica com o valor financiado)
    if (isset($p['correcao']) && !isset($p['cub_base']) && in_array($d['correcao'] ?? '', ['cub', 'cub_seguro'], true)) $d['cub_base'] = $d['correcao'] === 'cub_seguro' ? 'parcelas' : 'saldo';
    if (in_array($d['correcao'] ?? '', ['cub', 'cub_seguro'], true) && ($d['cub_base'] ?? '') === '') $d['cub_base'] = 'saldo';
    if (in_array($d['correcao'] ?? '', ['cub', 'cub_seguro'], true) && ($d['cub_op'] ?? '') === '') $d['cub_op'] = '100';     // CUB: 100% é o padrão
    if (isset($p['visitas']) && is_array($p['visitas'])) {
        $out = [];
        foreach (array_slice(array_values($p['visitas']), 0, 12) as $v) { if (!is_array($v)) continue; $out[] = ['tipo' => $em($v['tipo'] ?? '', array_keys(Roteiro::ATENDIMENTOS)) ?: 'imovel', 'cod' => mb_substr(Roteiro::digitos((string)($v['cod'] ?? '')), 0, 8), 'desc' => $txt($v['desc'] ?? '', 200), 'data' => $data($v['data'] ?? '')]; }
        $d['visitas'] = $out;
    }
    if (isset($p['A7']) && is_array($p['A7'])) {
        $nomes = [];
        try { foreach (db()->query('SELECT id, nome FROM users WHERE ativo = 1') as $r) $nomes[mb_strtoupper(trim((string)$r['nome']))] = (int)$r['id']; } catch (Throwable $e) {}
        $d['A7'] = is_array($d['A7'] ?? null) ? $d['A7'] : [];
        foreach (array_keys(Roteiro::EQUIPE) as $papel) if (array_key_exists($papel, $p['A7'])) {
            $nome = $txt(is_array($p['A7'][$papel]) ? ($p['A7'][$papel]['nome'] ?? '') : $p['A7'][$papel]);
            $d['A7'][$papel] = ['nome' => $nome, 'user_id' => $nomes[mb_strtoupper($nome)] ?? null];
        }
    }
    if (isset($p['parcelas']) && is_array($p['parcelas'])) {
        $out = [];
        foreach (array_slice(array_values($p['parcelas']), 0, 60) as $l) {
            $tp = $em($l['tipo'] ?? '', array_keys(Roteiro::TIPOS_PARCELA));
            if ($tp === '' || $tp === 'sinal') continue;                       // o sinal vem do V7
            $out[] = ['tipo' => $tp, 'qtd' => $tp === 'parcelamento' ? max(1, min(420, (int)($l['qtd'] ?? 1))) : 1, 'valor' => $din($l['valor'] ?? '') ?: 0, 'venc' => $data($l['venc'] ?? ''), 'desc' => $txt($l['desc'] ?? '', 60)];
        }
        $d['parcelas_extra'] = $out;
    }
    if (isset($p['sinal_venc'])) $d['sinal_venc'] = $data($p['sinal_venc']);
    // a linha do sinal é sempre a primeira e vale o V7
    $d['parcelas'] = array_merge((float)($d['V7'] ?? 0) > 0 ? [['tipo' => 'sinal', 'qtd' => 1, 'valor' => (float)$d['V7'], 'venc' => (string)($d['sinal_venc'] ?? ''), 'desc' => '']] : [], (array)($d['parcelas_extra'] ?? []));

    if (isset($p['justificativas']) && is_array($p['justificativas'])) {
        $d['justificativas'] = is_array($d['justificativas'] ?? null) ? $d['justificativas'] : [];
        foreach ($p['justificativas'] as $k => $v) { $k = preg_replace('/[^a-z0-9_]/', '', (string)$k); if ($k === '') continue; $t = $txt($v, 300); if ($t === '') unset($d['justificativas'][$k]); else $d['justificativas'][$k] = $t; }
    }
    if (isset($p['termo_ir']) && is_array($p['termo_ir'])) {
        $d['termo_ir'] = is_array($d['termo_ir'] ?? null) ? $d['termo_ir'] : [];
        foreach ($p['termo_ir'] as $cid => $ym) if (preg_match('/^\d{4}-\d{2}$/', (string)$ym)) $d['termo_ir'][(int)$cid] = (string)$ym;
    }
    return $d;
}

