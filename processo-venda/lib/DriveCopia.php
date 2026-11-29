<?php
/* =====================================================================
   processo-venda/lib/DriveCopia.php — cópia do processo no Google Drive.

   Estrutura que a Camargo já usa (não inventar outra):
     <pasta dos processos> / PROCESSOS 2026 / 11-NOVEMBRO / COMPRADOR 1 E COMPRADOR 2 X CONSTRUTORA
   A pasta do ano e a do mês são APROVEITADAS quando existem (procura pelo ano / pelo número do mês
   no nome); só são criadas se faltarem. O mês é o do aceite da proposta (a venda).

   A cópia é automática, sem clique: começa quando o contrato assinado é conferido e roda de novo a cada marco (documento conferido,
   assinado que volta da ZapSign, contrato pedido, contrato/termos enviados, processo concluído).
   Roda DEPOIS de responder ao navegador, para não travar a tela; o estado fica em pv_drive.
   Só vão para o Drive os arquivos conferidos como legíveis.
   ===================================================================== */
declare(strict_types=1);

const PV_MESES = [1 => 'JANEIRO', 'FEVEREIRO', 'MARÇO', 'ABRIL', 'MAIO', 'JUNHO', 'JULHO', 'AGOSTO', 'SETEMBRO', 'OUTUBRO', 'NOVEMBRO', 'DEZEMBRO'];

function pv_drive_estado(int $procId): array
{
    try { $st = db()->prepare('SELECT * FROM pv_drive WHERE processo_id = ?'); $st->execute([$procId]); $r = $st->fetch(); } catch (Throwable $e) { $r = null; }
    if (!$r) return ['dados' => ['arquivos' => []], 'pendente' => 0, 'erro' => null, 'tentativa_em' => null, 'copiado_em' => null];
    $r['dados'] = json_decode((string)($r['dados'] ?? ''), true) ?: ['arquivos' => []];
    return $r;
}

function pv_drive_gravar(int $procId, array $campos): void
{
    $st = db()->prepare('SELECT COUNT(*) FROM pv_drive WHERE processo_id = ?'); $st->execute([$procId]);
    if (!(int)$st->fetchColumn()) db()->prepare('INSERT INTO pv_drive (processo_id, pendente) VALUES (?, 0)')->execute([$procId]);
    $set = []; $args = [];
    foreach ($campos as $k => $v) { if (!in_array($k, ['dados', 'pendente', 'erro', 'tentativa_em', 'copiado_em'], true)) continue; $set[] = "$k = ?"; $args[] = $k === 'dados' ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v; }
    if (!$set) return;
    $args[] = $procId;
    db()->prepare('UPDATE pv_drive SET ' . implode(', ', $set) . ' WHERE processo_id = ?')->execute($args);
}

/**
 * A cópia vale para este processo? Começa quando o CONTRATO ASSINADO é conferido (Jhony, 29/11/2026): antes disso não
 * existe pasta no Drive. Processo que já tem pasta (criada pela regra antiga, no aceite) continua copiando.
 */
function pv_drive_ativo(array $proc): bool
{
    if (pv_config('drive_pasta') === '' || !in_array($proc['status'], ['aceito', 'juridico', 'concluido'], true)) return false;
    $st = db()->prepare("SELECT COUNT(*) FROM pv_documentos WHERE processo_id = ? AND comprador_id IS NULL AND tipo = 'contrato' AND conferencia = 'ok'");
    $st->execute([(int)$proc['id']]);
    if ((int)$st->fetchColumn() > 0) return true;
    return (string)(pv_drive_estado((int)$proc['id'])['dados']['pasta'] ?? '') !== '';
}

/** Nome da pasta do processo: "COMPRADOR 1 E COMPRADOR 2 X CONSTRUTORA" */
function pv_drive_nome_pasta(array $proc, array $comps): string
{
    $nomes = array_map(fn($c) => mb_strtoupper(Roteiro::nomeComprador($c['resp'], (string)$c['nome'])), $comps);
    $constr = mb_strtoupper(trim((string)($proc['dados']['V1']['nome'] ?? $proc['construtora'] ?? '')));
    $nome = implode(' E ', $nomes) . ' X ' . ($constr !== '' ? $constr : mb_strtoupper((string)$proc['obra']));
    return trim(preg_replace('/\s+/u', ' ', preg_replace('/[\\\\\/:*?"<>|]+/u', ' ', $nome) ?? '') ?? '');
}

/** Acha (ou cria) ano → mês → pasta do processo. Devolve o id da pasta do processo. */
function pv_drive_pasta(array $proc, array $comps, ?string $jaConhecida): string
{
    $norm = fn(string $s) => pv_chave_obra($s);
    $data = null;
    foreach (array_reverse((array)($proc['dados']['aceites'] ?? [])) as $a) if (($a['resposta'] ?? '') === 'aceita') { $data = strtotime((string)$a['em']); break; }
    $data = $data ?: strtotime((string)$proc['criado_em']);
    $ano = date('Y', $data); $mes = (int)date('n', $data);
    $raiz = pv_config('drive_pasta');
    // ano: qualquer pasta com o ano no nome ("PROCESSOS 2026"); se houver mais de uma, a que começa por PROCESSOS
    $cand = array_values(array_filter(CfDrive::subpastas($raiz), fn($f) => (bool)preg_match('/(^|\D)' . $ano . '(\D|$)/', $f['name'])));
    usort($cand, fn($a, $b) => (int)!str_starts_with($norm($a['name']), 'PROCESSOS') <=> (int)!str_starts_with($norm($b['name']), 'PROCESSOS'));
    $idAno = $cand[0]['id'] ?? CfDrive::garantirPasta($raiz, 'PROCESSOS ' . $ano);
    // mês: pasta que começa pelo número do mês ("11-NOVEMBRO", "1 - JANEIRO") ou traz o nome do mês
    $subs = CfDrive::subpastas($idAno); $idMes = null;
    foreach ($subs as $f) if (preg_match('/^\s*0?' . $mes . '\s*(\D|$)/', $f['name'])) { $idMes = $f['id']; break; }
    if (!$idMes) foreach ($subs as $f) if (str_contains($norm($f['name']), $norm(PV_MESES[$mes]))) { $idMes = $f['id']; break; }
    $idMes = $idMes ?: CfDrive::garantirPasta($idAno, $mes . '-' . PV_MESES[$mes]);
    // processo: reaproveita a pasta já usada, ou uma com o mesmo nome (sem ligar para acento, caixa e espaços)
    $nome = pv_drive_nome_pasta($proc, $comps); $pastas = CfDrive::subpastas($idMes);
    if ($jaConhecida) foreach ($pastas as $f) if ($f['id'] === $jaConhecida) return $jaConhecida;
    foreach ($pastas as $f) if ($norm($f['name']) === $norm($nome)) return $f['id'];
    return CfDrive::garantirPasta($idMes, $nome);
}

/** Faz a cópia agora. Devolve quantos arquivos foram enviados ou atualizados. Lança RuntimeException com a causa. */
function pv_drive_sincronizar(int $procId): int
{
    require_once dirname(__DIR__, 2) . '/capa-financeira/_comum.php';
    require_once __DIR__ . '/Pdfs.php';
    $proc = pv_carregar($procId);
    if (!$proc || !pv_drive_ativo($proc)) return 0;
    $trava = fopen(pv_data_dir() . '/drive-' . $procId . '.lock', 'c');
    if (!$trava || !flock($trava, LOCK_EX | LOCK_NB)) return 0;             // outra cópia deste processo já está rodando
    try {
        pv_drive_gravar($procId, ['tentativa_em' => pv_agora()]);
        $est = pv_drive_estado($procId); $drv = $est['dados']; $drv['arquivos'] = (array)($drv['arquivos'] ?? []);
        $comps = pv_compradores($procId); $docs = pv_documentos($procId); $d = $proc['dados']; $n = 0;
        $pasta = pv_drive_pasta($proc, $comps, $drv['pasta'] ?? null);
        if (($drv['pasta'] ?? null) !== $pasta) { $drv['pasta'] = $pasta; $drv['arquivos'] = []; }
        pv_drive_gravar($procId, ['dados' => $drv]);                        // a pasta já fica registrada mesmo que o envio dos arquivos falhe
        $limpo = fn(string $s) => trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N} ._()-]+/u', ' ', $s) ?? '') ?? '');
        $manda = function (string $chave, string $nome, string $mime, string $bytes, bool $seMudou = false) use (&$drv, &$n, $pasta, $procId) {
            $h = md5($bytes);
            if ($seMudou && isset($drv['arquivos'][$chave]) && ($drv['hash'][$chave] ?? '') === $h) return;
            $drv['arquivos'][$chave] = CfDrive::enviarArquivo($pasta, $nome, $mime, $bytes, $drv['arquivos'][$chave] ?? null);
            $drv['hash'][$chave] = $h; $n++;
            pv_drive_gravar($procId, ['dados' => $drv]);                    // grava a cada arquivo: se cair no meio, não reenvia tudo
        };
        // PDFs montados pelo portal: só reenviam quando o conteúdo muda (a data de geração fica fora da comparação)
        $temAss = !empty(pv_docs_validos($docs[0] ?? [])['proposta']);
        if (!$temAss) $manda('pdf_proposta', '01 Proposta (gerada pelo portal, sem assinatura).pdf', 'application/pdf', Pdfs::proposta($proc, $comps, false), true);
        if (!Roteiro::pendenciasProtocolo($d)) $manda('pdf_protocolo', '02 Protocolo de contrato.pdf', 'application/pdf', Pdfs::protocolo($proc, $comps, false), true);
        // arquivos conferidos como legíveis que ainda não foram copiados
        $rot = [];
        foreach ($comps as $c) foreach (Roteiro::documentosComprador($proc, $c['resp'], true) as $i) $rot[(int)$c['id']][$i['tipo']] = $i['nome'] . ' - ' . Roteiro::nomeComprador($c['resp'], (string)$c['nome']);
        foreach (Roteiro::documentosProcesso($proc, ['V10' => 'sim'] + $d) as $i) $rot[0][$i['tipo']] = $i['nome'];
        $novos = 0;
        foreach ($docs as $cid => $porTipo) foreach ($porTipo as $tp => $ls) { $k = 0; foreach ($ls as $x) {
            if (($x['conferencia'] ?? null) !== 'ok') continue; $k++;
            if (isset($drv['arquivos']['doc_' . $x['id']])) continue;
            $arq = pv_data_dir() . '/' . $procId . '/' . basename((string)$x['arquivo']); if (!is_file($arq)) continue;
            $manda('doc_' . $x['id'], $limpo(($rot[$cid][$tp] ?? $tp) . ($k > 1 ? ' ' . $k : '')) . '.' . pathinfo($arq, PATHINFO_EXTENSION), (string)$x['mime'], (string)file_get_contents($arq)); $novos++;
        } }
        // a capa CPV muda a cada documento que chega: reenvia quando houve novidade (ou na primeira vez)
        if ($n > 0 || !isset($drv['arquivos']['pdf_capa'])) $manda('pdf_capa', '00 Capa CPV.pdf', 'application/pdf', Pdfs::capa($proc, $comps, $docs));
        pv_drive_gravar($procId, ['dados' => $drv, 'pendente' => 0, 'erro' => null, 'copiado_em' => pv_agora()]);
        if ($n > 0) pv_hist($procId, 'drive', "Cópia no Drive atualizada ($n arquivo" . ($n > 1 ? 's' : '') . ')', null, 'portal');
        return $n;
    } catch (Throwable $e) {
        // conta de serviço sem espaço próprio: a pasta do processo é criada, mas os arquivos só sobem depois que a
        // conta dona do Drive autorizar o portal. Não adianta insistir a cada 5 minutos: fica marcado como SEM_ESPACO.
        if (str_contains($e->getMessage(), 'falta de espaço')) { pv_drive_gravar($procId, ['pendente' => 0, 'erro' => 'SEM_ESPACO']); return 0; }
        pv_drive_gravar($procId, ['pendente' => 1, 'erro' => mb_substr($e->getMessage(), 0, 480)]);
        throw $e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage());
    } finally { flock($trava, LOCK_UN); fclose($trava); }
}

/**
 * Marca o processo para copiar e roda a cópia depois que a resposta já foi entregue ao navegador.
 * Chamada nos marcos do processo; não faz nada antes do contrato assinado conferido ou sem pasta cadastrada.
 */
function pv_drive_agendar(int $procId): void
{
    static $agendados = [];
    $proc = pv_carregar($procId);
    if (!$proc || !pv_drive_ativo($proc) || isset($agendados[$procId])) return;
    $agendados[$procId] = true;
    try { pv_drive_gravar($procId, ['pendente' => 1]); } catch (Throwable $e) { return; }   // tabela ainda não migrada: a venda não pode parar por causa da cópia
    register_shutdown_function(function () use ($procId) {
        ignore_user_abort(true); @set_time_limit(300);
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        elseif (function_exists('litespeed_finish_request')) @litespeed_finish_request();
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // não segura as outras telas do mesmo usuário
        try { pv_drive_sincronizar($procId); } catch (Throwable $e) { error_log('processo-venda/drive: ' . $e->getMessage()); }
    });
}

/** Resumo para a tela. Se ficou pendente há mais de 5 minutos (cópia que falhou ou caiu), tenta de novo sozinho. */
function pv_drive_resumo(array $proc): array
{
    if (pv_config('drive_pasta') === '') return ['ligado' => false];
    $e = pv_drive_estado((int)$proc['id']); $ativo = pv_drive_ativo($proc);
    if ($ativo && (int)$e['pendente'] === 1 && (!$e['tentativa_em'] || strtotime((string)$e['tentativa_em']) < time() - 300)) pv_drive_agendar((int)$proc['id']);
    return ['ligado' => true, 'ativo' => $ativo, 'pendente' => (int)$e['pendente'] === 1, 'erro' => (string)($e['erro'] ?? ''), 'copiado_em' => (string)($e['copiado_em'] ?? ''),
            'pasta' => (string)($e['dados']['pasta'] ?? ''), 'arquivos' => count((array)($e['dados']['arquivos'] ?? []))];
}

/**
 * Processo cancelado que já tinha pasta no Drive: a pasta ganha "(CANCELADA) " na frente do nome (e perde ao reabrir).
 * Não apaga nada. Se o Drive não responder, o processo segue normalmente.
 */
function pv_drive_marcar_cancelada(int $procId, bool $cancelada): void
{
    try {
        $id = (string)(pv_drive_estado($procId)['dados']['pasta'] ?? '');
        if ($id === '' || pv_config('drive_pasta') === '') return;
        require_once dirname(__DIR__, 2) . '/capa-financeira/_comum.php';
        $nome = (string)(CfDrive::meta($id)['name'] ?? ''); if ($nome === '') return;
        $limpo = trim((string)preg_replace('/^\s*\(CANCELADA\)\s*/iu', '', $nome));
        $novo = $cancelada ? '(CANCELADA) ' . $limpo : $limpo;
        if ($novo !== $nome) CfDrive::renomear($id, $novo);
    } catch (Throwable $e) { error_log('processo-venda/drive renomear: ' . $e->getMessage()); }
}
