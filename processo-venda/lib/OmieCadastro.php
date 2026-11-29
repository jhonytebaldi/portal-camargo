<?php
/* =====================================================================
   processo-venda/lib/OmieCadastro.php — o Omie a serviço do preenchimento.

   1) Busca (só para o corretor, logado): construtoras e clientes que já existem no Omie aparecem
      enquanto ele digita; ao escolher, CNPJ/CPF, endereço e contato vêm preenchidos.
      O link do cliente NUNCA consulta o Omie: seria um jeito de qualquer pessoa com um link
      descobrir nome e endereço de terceiros pelo CPF.
   2) Cadastro automático: quando o contrato assinado sobe (ou o processo é concluído), cada comprador
      que ainda não existe no Omie é cadastrado, com o endereço do roteiro. Roda depois de responder à tela.

   Usa a mesma integração da Capa Financeira (OmieEnvio / OmieCompradores, cache de cadastros e proteções
   contra o anti-abuso do Omie). Compradores sempre na base da VERTICAL (compartilhada com a Camargo).
   ===================================================================== */
declare(strict_types=1);

/** Carrega a integração; false se o Omie não está configurado neste portal. */
function pv_omie_carregar(): bool
{
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        require_once dirname(__DIR__, 2) . '/capa-financeira/_comum.php';
        require_once dirname(__DIR__, 2) . '/capa-financeira/vendas/lib/OmieCompradores.php';
        return $ok = OmieCompradores::disponivel();
    } catch (Throwable $e) { error_log('processo-venda/omie: ' . $e->getMessage()); return $ok = false; }
}

/** Simulação local (CV_OMIE_FAKE): lista do arquivo omie-fake-clientes.json; null em produção. */
function pv_omie_fake(): ?array
{
    if (!(defined('CV_OMIE_FAKE') && CV_OMIE_FAKE)) return null;
    $f = (defined('CF_DATA_DIR') ? CF_DATA_DIR : sys_get_temp_dir()) . '/omie-fake-clientes.json';
    return is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
}

/** @return list<array{codigo:int,nome:string,doc:string}>  $tipo: 'pj' (construtoras), 'pf' ou '' */
function pv_omie_buscar(string $termo, string $tipo = ''): array
{
    if (!pv_omie_carregar()) return [];
    $out = [];
    if (pv_omie_fake() !== null) {              // desenvolvimento local: arquivo de simulação da Capa Financeira
        foreach (pv_omie_fake() as $c) {
            $doc = Roteiro::digitos((string)$c['doc']);
            if (mb_stripos((string)$c['nome'], $termo) === false && !str_contains($doc, Roteiro::digitos($termo) ?: '#')) continue;
            if (($tipo === 'pj' && strlen($doc) !== 14) || ($tipo === 'pf' && strlen($doc) !== 11)) continue;
            $out[] = ['codigo' => (int)$c['codigo'], 'nome' => (string)$c['nome'], 'doc' => $doc];
        }
        return array_slice($out, 0, 8);
    }
    foreach (OmieEnvio::buscarCadastros(OmieCompradores::EMPRESA, $termo, 30) as $c) {
        if (($c['inativo'] ?? 'N') === 'S') continue;
        $doc = Roteiro::digitos((string)($c['cnpj_cpf'] ?? ''));
        if ($tipo === 'pj' && strlen($doc) !== 14) continue;
        if ($tipo === 'pf' && strlen($doc) !== 11) continue;
        $out[] = ['codigo' => (int)$c['codigo_cliente_omie'], 'nome' => (string)$c['razao_social'], 'doc' => $doc];
        if (count($out) >= 8) break;
    }
    return $out;
}

/** Dados completos de um cadastro (endereço, e-mail, telefone) para preencher os campos. */
function pv_omie_detalhe(int $codigo): array
{
    if (!pv_omie_carregar() || $codigo <= 0) throw new RuntimeException('Omie não disponível.');
    if (pv_omie_fake() !== null) {
        $c = null; foreach (pv_omie_fake() as $x) if ((int)$x['codigo'] === $codigo) $c = ['razao_social' => $x['nome'], 'cnpj_cpf' => $x['doc']] + $x;
        if (!$c) throw new RuntimeException('Cadastro não encontrado.');
    } else
    $c = OmieApi::call(OmieCompradores::EMPRESA, 'geral/clientes/', 'ConsultarCliente', ['codigo_cliente_omie' => $codigo]);
    $cid = trim((string)preg_replace('/\s*\([A-Z]{2}\)\s*$/', '', (string)($c['cidade'] ?? '')));
    $cid = $cid !== '' ? mb_convert_case(mb_strtolower($cid), MB_CASE_TITLE) : '';
    $tit = fn($k) => ($v = trim((string)($c[$k] ?? ''))) === '' ? '' : mb_convert_case(mb_strtolower($v), MB_CASE_TITLE);
    return ['codigo' => $codigo, 'nome' => trim((string)($c['razao_social'] ?? '')), 'doc' => Roteiro::digitos((string)($c['cnpj_cpf'] ?? '')),
            'email' => mb_strtolower(trim(explode(',', (string)($c['email'] ?? ''))[0])), 'cep' => Roteiro::digitos((string)($c['cep'] ?? '')),
            'rua' => $tit('endereco'), 'numero' => trim((string)($c['endereco_numero'] ?? '')), 'complemento' => $tit('complemento'), 'bairro' => $tit('bairro'),
            'cidade' => $cid, 'uf' => strtoupper(trim((string)($c['estado'] ?? ''))),
            'celular' => Roteiro::digitos((string)($c['telefone1_ddd'] ?? '') . (string)($c['telefone1_numero'] ?? ''))];
}

/**
 * Confere e cadastra no Omie os compradores do processo. Quem já existe (pelo CPF/CNPJ) só é vinculado.
 * Guarda o resultado nas respostas do comprador (X_omie_codigo / X_omie_msg / X_omie_erro).
 * Devolve [cadastrados, já existiam, erros].
 */
function pv_omie_cadastrar_compradores(int $procId): array
{
    if (!pv_omie_carregar()) return [0, 0, 0];
    $novos = 0; $ja = 0; $erros = 0;
    foreach (pv_compradores($procId) as $c) {
        $r = $c['resp']; $doc = (string)($r['C1'] ?? '');
        if ($doc === '') continue;
        // já vinculado — a não ser que o CPF/CNPJ tenha sido corrigido depois: aí o vínculo antigo não vale mais
        if (!empty($r['X_omie_codigo']) && (string)($r['X_omie_doc'] ?? $doc) === $doc) { $ja++; continue; }
        $nome = Roteiro::nomeComprador($r, (string)$c['nome']);
        $grava = function (array $x) use ($c) {
            $st = db()->prepare('SELECT respostas FROM pv_compradores WHERE id = ?'); $st->execute([(int)$c['id']]);
            $atual = Roteiro::migrar(json_decode((string)$st->fetchColumn(), true) ?: []);
            unset($atual['X_omie_erro']); $x += ['X_omie_doc' => (string)($atual['C1'] ?? '')];
            db()->prepare('UPDATE pv_compradores SET respostas = ? WHERE id = ?')->execute([json_encode($x + $atual, JSON_UNESCAPED_UNICODE), (int)$c['id']]);
        };
        try {
            $l = OmieCompradores::localizar($doc, $nome);
            if ($l['status'] === 'ok' && $l['codigo']) { $grava(['X_omie_codigo' => (int)$l['codigo'], 'X_omie_msg' => 'já era cadastrado no Omie']); $ja++; continue; }
            if ($l['status'] === 'erro') throw new RuntimeException($l['msg']);
            $res = OmieCompradores::cadastrar(['documento' => $doc, 'nome' => mb_strtoupper($nome), 'email' => (string)($r['C14'] ?? ''),
                'endereco' => ['cep' => (string)($r['C15'] ?? ''), 'logradouro' => (string)($r['C15_rua'] ?? ''), 'numero' => (string)($r['C15_numero'] ?? ''), 'complemento' => (string)($r['C15_compl'] ?? ''),
                               'bairro' => (string)($r['C15_bairro'] ?? ''), 'cidade' => (string)($r['C15_cidade'] ?? ''), 'uf' => (string)($r['C15_uf'] ?? '')]]);
            if (!$res['ok']) throw new RuntimeException($res['msg']);
            $grava(['X_omie_codigo' => (int)$res['codigo'], 'X_omie_msg' => 'cadastrado no Omie pelo portal em ' . date('d/m/Y')]);
            pv_hist($procId, 'omie', "$nome cadastrado no Omie (cód. {$res['codigo']})", null, 'portal'); $novos++;
        } catch (Throwable $e) {
            $grava(['X_omie_erro' => mb_substr($e->getMessage(), 0, 300)]);
            pv_hist($procId, 'omie', "Não foi possível cadastrar $nome no Omie: " . mb_substr($e->getMessage(), 0, 200), null, 'portal'); $erros++;
        }
    }
    return [$novos, $ja, $erros];
}

/** Roda o cadastro no Omie depois de responder à tela (o contrato assinado acabou de subir, ou o processo foi concluído). */
function pv_omie_agendar(int $procId): void
{
    static $feito = [];
    if (isset($feito[$procId])) return; $feito[$procId] = true;
    register_shutdown_function(function () use ($procId) {
        ignore_user_abort(true); @set_time_limit(120);
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request(); elseif (function_exists('litespeed_finish_request')) @litespeed_finish_request();
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        try { pv_omie_cadastrar_compradores($procId); } catch (Throwable $e) { error_log('processo-venda/omie: ' . $e->getMessage()); }
    });
}
