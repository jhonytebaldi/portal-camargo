<?php
/* =====================================================================
   processo-venda/lib/Contrato.php — a etapa do contrato, depois do aceite:

   1) pedido ao jurídico por e-mail, com protocolo, proposta e documentos já anexados;
   2) conferência do contrato que volta do jurídico contra os dados do processo
      (só procura se cada dado APARECE no texto do PDF; não lê cláusulas);
   3) quem assina o contrato: compradores, vendedor e Imobiliária Camargo (tudo digital, sem testemunhas).
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/PdfTexto.php';

const PV_EMAIL_MAX_ANEXOS = 17 * 1024 * 1024;      // soma dos anexos; acima disso a maioria dos provedores recusa

/* ------------------------------------------------------------------ e-mail */

/** E-mail de quem está logado: o próprio login, quando é um e-mail; senão o do corretor vinculado ao usuário. '' se não houver. */
function pv_email_do_usuario(array $u): string
{
    $l = trim((string)($u['login'] ?? ''));
    if (filter_var($l, FILTER_VALIDATE_EMAIL)) return mb_strtolower($l);
    if (!empty($u['broker_id'])) {
        try { $st = db()->prepare('SELECT email FROM brokers WHERE id = ?'); $st->execute([(string)$u['broker_id']]); $e = trim((string)$st->fetchColumn()); if (filter_var($e, FILTER_VALIDATE_EMAIL)) return mb_strtolower($e); } catch (Throwable $e) {}
    }
    return '';
}

/**
 * Envia um e-mail com anexos pelo mail() do servidor. $anexos: [['nome','mime','bytes'], …].
 * Em teste (PV_MAIL_ARQ = pasta), grava o .eml em vez de enviar.
 */
function pv_email_enviar(array $para, array $cc, string $assunto, string $texto, array $anexos = [], string $responderPara = ''): void
{
    $ok = fn($e) => (bool)filter_var($e, FILTER_VALIDATE_EMAIL);
    $para = array_values(array_filter(array_map('trim', $para), $ok)); $cc = array_values(array_filter(array_map('trim', $cc), $ok));
    if (!$para) throw new RuntimeException('Não há destinatário válido para o e-mail.');
    $de = pv_config('email_remetente'); if (!$ok($de)) throw new RuntimeException('Falta cadastrar o e-mail remetente do portal (Configurações).');
    $q = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
    $lim = 'pv' . bin2hex(random_bytes(12));
    $cab = ['From: ' . $q('Imobiliária Camargo — Portal') . ' <' . $de . '>', 'MIME-Version: 1.0', 'Content-Type: multipart/mixed; boundary="' . $lim . '"'];
    if ($cc) $cab[] = 'Cc: ' . implode(', ', $cc);
    if ($ok($responderPara)) $cab[] = 'Reply-To: ' . $responderPara;
    $corpo = "--$lim\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($texto)) . "\r\n";
    foreach ($anexos as $a) {
        $nome = str_replace(['"', "\r", "\n"], '', (string)$a['nome']);
        $corpo .= "--$lim\r\nContent-Type: " . $a['mime'] . '; name="' . $q($nome) . "\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"" . $q($nome) . "\"\r\n\r\n" . chunk_split(base64_encode((string)$a['bytes'])) . "\r\n";
    }
    $corpo .= "--$lim--\r\n";
    if (defined('PV_MAIL_ARQ')) {                                   // ambiente de teste: nada sai de verdade
        if (!is_dir(PV_MAIL_ARQ)) @mkdir(PV_MAIL_ARQ, 0750, true);
        file_put_contents(rtrim((string)PV_MAIL_ARQ, '/') . '/' . date('Ymd-His') . '-' . substr($lim, 2, 6) . '.eml', 'To: ' . implode(', ', $para) . "\r\nSubject: $assunto\r\n" . implode("\r\n", $cab) . "\r\n\r\n" . $corpo);
        return;
    }
    if (!@mail(implode(', ', $para), $q($assunto), $corpo, implode("\r\n", $cab), '-f' . $de)) throw new RuntimeException('O servidor não aceitou o envio do e-mail. Tente de novo ou use o botão de abrir no seu e-mail.');
}

/**
 * O que vai para o jurídico: protocolo (gerado agora), proposta (a assinada, se houver; senão a gerada) e os documentos
 * conferidos dos compradores. Devolve [anexos, ficaram de fora por tamanho].
 */
function pv_juridico_anexos(array $proc, array $comps): array
{
    require_once __DIR__ . '/Pdfs.php';
    $id = (int)$proc['id']; $docs = pv_documentos($id); $dir = pv_data_dir() . '/' . $id;
    $limpa = fn(string $s) => trim((string)preg_replace('/[^\p{L}\p{N} ._()-]+/u', ' ', $s));
    $ler = function (array $d) use ($dir): ?string { $f = $dir . '/' . basename((string)$d['arquivo']); return is_file($f) ? (string)file_get_contents($f) : null; };
    $ext = fn(array $d) => PV_MIMES[$d['mime']] ?? 'pdf';
    $anexos = [['nome' => '01 Protocolo de contrato.pdf', 'mime' => 'application/pdf', 'bytes' => Pdfs::protocolo($proc, $comps, false)]];
    $assinada = null; foreach (array_reverse($docs[0]['proposta'] ?? []) as $d) if (($d['conferencia'] ?? null) === 'ok') { $assinada = $d; break; }
    if ($assinada && ($b = $ler($assinada)) !== null) $anexos[] = ['nome' => '02 Proposta assinada.' . $ext($assinada), 'mime' => $assinada['mime'], 'bytes' => $b];
    else $anexos[] = ['nome' => '02 Proposta (sem assinatura).pdf', 'mime' => 'application/pdf', 'bytes' => Pdfs::proposta($proc, $comps, false)];
    $total = array_sum(array_map(fn($a) => strlen($a['bytes']), $anexos)); $fora = [];
    foreach ($comps as $c) {
        $nome = Roteiro::nomeComprador($c['resp'], (string)$c['nome']); $rot = [];
        foreach (Roteiro::documentosComprador($proc, $c['resp'], true) as $i) $rot[$i['tipo']] = $i['nome'];
        foreach ($docs[(int)$c['id']] ?? [] as $tipo => $ls) { $n = 0; foreach ($ls as $d) {
            if (($d['conferencia'] ?? null) !== 'ok') continue;
            $n++; $arq = $limpa(($rot[$tipo] ?? $tipo) . ' - ' . $nome . ($n > 1 ? ' ' . $n : '')) . '.' . $ext($d);
            if ($total + (int)$d['tamanho'] > PV_EMAIL_MAX_ANEXOS || ($b = $ler($d)) === null) { $fora[] = $arq; continue; }
            $anexos[] = ['nome' => $arq, 'mime' => $d['mime'], 'bytes' => $b]; $total += strlen($b);
        } }
    }
    return [$anexos, $fora];
}

/** Texto do e-mail ao jurídico. */
function pv_juridico_texto(array $proc, array $comps, array $anexos, array $fora, array $u): string
{
    $d = $proc['dados']; $R = (array)($d['R'] ?? []);
    $nomes = implode(' e ', array_map(fn($c) => Roteiro::nomeComprador($c['resp'], (string)$c['nome']), $comps));
    $l = ['Olá,', '', 'Segue o pedido de contrato do processo nº ' . (int)$proc['id'] . '.', '',
          'Compradores: ' . $nomes, 'Vendedor: ' . (string)($d['V1']['nome'] ?? ''), 'Imóvel: ' . $proc['obra'] . ($proc['unidade'] !== '' ? ', unidade ' . $proc['unidade'] : ''),
          'Valor da proposta: ' . Roteiro::brl((float)($d['V4'] ?? 0))];
    if (Roteiro::correcaoTexto($R) !== '') $l[] = 'Correção das parcelas: ' . Roteiro::correcaoTexto($R);
    if (!empty($R['entrega_contrato'])) $l[] = 'Entrega combinada do contrato: ' . date('d/m/Y \à\s H:i', strtotime((string)$R['entrega_contrato']));
    if (trim((string)($R['obs'] ?? '')) !== '') $l[] = 'Observações: ' . trim((string)$R['obs']);
    $l[] = ''; $l[] = 'Em anexo (' . count($anexos) . '):'; foreach ($anexos as $a) $l[] = ' - ' . $a['nome'];
    if ($fora) { $l[] = ''; $l[] = 'Não couberam neste e-mail e seguem à parte:'; foreach ($fora as $f) $l[] = ' - ' . $f; }
    $l[] = ''; $l[] = 'Pedido feito por ' . (string)$u['nome'] . ' pelo Portal Camargo. Responda a este e-mail para falar com quem pediu.';
    return implode("\r\n", $l);
}

/* -------------------------------------------------------------- conferência */

/**
 * Procura no texto do contrato os dados do processo. Devolve ['sem_texto'=>bool, 'chars'=>int, 'itens'=>[['grupo','rot','valor','ok'], …]].
 * Compara sem acento, caixa, espaços e pontuação: o que importa é o dado aparecer.
 */
function pv_contrato_conferir(array $proc, array $comps, string $texto): array
{
    $norm = function (string $s): string {
        $s = mb_strtoupper($s); $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s); if ($t !== false) $s = $t;
        return (string)preg_replace('/[^A-Z0-9]+/', '', $s);
    };
    $compacto = $norm($texto); $digitos = (string)preg_replace('/\D+/', '', $texto);
    if (strlen($compacto) < 40) return ['sem_texto' => true, 'chars' => strlen($compacto), 'itens' => []];
    $itens = [];
    $nome = function (string $g, string $rot, string $v) use (&$itens, $norm, $compacto) { $v = trim($v); if ($v === '') return; $itens[] = ['grupo' => $g, 'rot' => $rot, 'valor' => $v, 'ok' => str_contains($compacto, $norm($v))]; };
    $doc = function (string $g, string $rot, string $v) use (&$itens, $digitos) { $v = Roteiro::digitos($v); if ($v === '') return; $itens[] = ['grupo' => $g, 'rot' => $rot, 'valor' => Roteiro::fmtDoc($v), 'ok' => str_contains($digitos, $v)]; };
    // dinheiro: procura "347.000,00" inteiro (com os centavos), para não confundir com outro número
    $valor = function (string $g, string $rot, float $v) use (&$itens, $texto) {
        if ($v <= 0) return;
        $fmt = number_format($v, 2, ',', '.'); $limpo = (string)preg_replace('/\s+/', '', $texto);
        $itens[] = ['grupo' => $g, 'rot' => $rot, 'valor' => 'R$ ' . $fmt, 'ok' => str_contains($limpo, $fmt)];
    };
    foreach ($comps as $c) {
        $r = $c['resp']; $n = Roteiro::nomeComprador($r, (string)$c['nome']);
        $nome('Compradores', 'Nome', $n); $doc('Compradores', 'CPF/CNPJ de ' . explode(' ', $n)[0], (string)($r['C1'] ?? ''));
    }
    $d = $proc['dados']; $v1 = (array)($d['V1'] ?? []);
    $nome('Vendedor', 'Nome', (string)($v1['nome'] ?? '')); $doc('Vendedor', 'CNPJ/CPF', (string)($v1['cnpj'] ?? ''));
    $v2 = (array)($d['V2'] ?? []);
    $nome('Imóvel', 'Rua', (string)preg_replace('/^(rua|r\.|avenida|av\.?)\s+/iu', '', (string)($v2['rua'] ?? '')));
    $nome('Imóvel', 'Bairro', (string)($v2['bairro'] ?? ''));
    $valor('Valores', 'Valor total', (float)($d['V4'] ?? 0)); $valor('Valores', 'Sinal', (float)($d['V7'] ?? 0));
    $rotT = ['fgts' => 'FGTS', 'financiamento' => 'Financiamento', 'parcelamento' => 'Parcela', 'reforco' => 'Reforço', 'bem' => 'Bem na negociação', 'outro' => 'Outro'];
    $vistos = [];
    foreach (Roteiro::linhasParcelas($d) as $l) {
        if ($l['tipo'] === 'sinal') continue;
        $un = (float)$l['valor']; $k = $l['tipo'] . '|' . $un; if (isset($vistos[$k])) continue; $vistos[$k] = true;
        $valor('Valores', ($rotT[$l['tipo']] ?? $l['tipo']) . ($l['qtd'] > 1 ? ' (' . $l['qtd'] . 'x)' : ''), (float)$un);
    }
    return ['sem_texto' => false, 'chars' => strlen($compacto), 'itens' => $itens];
}

/** Confere o arquivo mais recente de "Contrato para assinatura" e guarda o resultado em dados.contrato_conf. */
function pv_contrato_conferir_e_gravar(array $proc, array $u): ?array
{
    $id = (int)$proc['id']; $ls = pv_documentos($id)[0]['contrato_minuta'] ?? []; $doc = null;
    foreach (array_reverse($ls) as $x) if (($x['conferencia'] ?? null) !== 'recusado') { $doc = $x; break; }
    if (!$doc) return null;
    $arq = pv_data_dir() . '/' . $id . '/' . basename((string)$doc['arquivo']);
    $res = pv_contrato_conferir($proc, pv_compradores($id), $doc['mime'] === 'application/pdf' ? PdfTexto::deArquivo($arq) : '');
    $res += ['doc' => (int)$doc['id'], 'arquivo' => (string)$doc['nome_original'], 'em' => pv_agora()];
    $st = db()->prepare('SELECT dados, rev FROM pv_processos WHERE id = ?'); $st->execute([$id]); $row = $st->fetch();
    $d = json_decode((string)$row['dados'], true) ?: []; $d['contrato_conf'] = $res;
    db()->prepare('UPDATE pv_processos SET dados = ?, rev = rev + 1 WHERE id = ?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $id]);
    return $res;
}

/* ------------------------------------------------------------ quem assina */

/** Signatários do contrato: compradores, vendedor e Imobiliária Camargo. Devolve [lista, faltas]. */
function pv_contrato_signatarios(array $proc, array $comps): array
{
    $sig = []; $falta = []; $d = $proc['dados']; $ok = fn($e) => (bool)filter_var($e, FILTER_VALIDATE_EMAIL);
    foreach ($comps as $c) {
        $r = $c['resp']; $n = Roteiro::nomeComprador($r, (string)$c['nome']); $pj = strlen((string)($r['C1'] ?? '')) === 14;
        if (!$ok($r['C14'] ?? '')) $falta[] = 'e-mail de ' . $n;
        $sig[] = ['papel' => 'Comprador', 'nome' => $pj ? (string)($r['J3'] ?? $n) : $n, 'email' => (string)($r['C14'] ?? ''), 'celular' => (string)($r['C13'] ?? ''), 'cpf' => $pj ? (string)($r['J4'] ?? '') : (string)($r['C1'] ?? '')];
    }
    // quem assina pelo vendedor fica no protocolo (R), que continua editável depois que a proposta é assinada; sem isso, vale o cadastro do vendedor
    $v = (array)($d['V1'] ?? []); $R = (array)($d['R'] ?? []);
    $vn = trim((string)($R['vend_assina'] ?? '')) ?: (string)($v['nome'] ?? ''); $ve = trim((string)($R['vend_email'] ?? '')) ?: (string)($v['email'] ?? '');
    if ($vn === '') $falta[] = 'nome de quem assina pelo vendedor';
    if (!$ok($ve)) $falta[] = 'e-mail de quem assina pelo vendedor';
    $sig[] = ['papel' => 'Vendedor', 'nome' => $vn, 'email' => $ve, 'celular' => '', 'cpf' => ''];
    $in = pv_config('imob_assina_nome'); $ie = pv_config('imob_assina_email');
    if ($in === '' || !$ok($ie)) $falta[] = 'quem assina pela Imobiliária Camargo (Configurações)';
    $sig[] = ['papel' => 'Imobiliária Camargo', 'nome' => $in, 'email' => $ie, 'celular' => '', 'cpf' => ''];
    return [$sig, $falta];
}
