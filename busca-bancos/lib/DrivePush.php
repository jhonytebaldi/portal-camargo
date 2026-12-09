<?php
/* =====================================================================
   busca-bancos/lib/DrivePush.php — manda para uma pasta do Google Drive o .ofx de cada conta e mês que mudou, na mesma
   estrutura do "Baixar completo" (ANO / MM - MÊS / EMPRESA - BANCO CONTA.ofx). Quem grava no Drive é um script do Google
   (Apps Script publicado como app da Web pelo dono da pasta); o portal só chama a URL dele com um código secreto.
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/OfxExport.php';

final class BbDrivePush
{
    public const PASTA_PADRAO = '1rJqfghetDnTix5VX3W-s0vOGMxbMbQEd';

    public static function configurado(PDO $pdo): bool
    {
        return (string)BbImportador::config($pdo, 'push_url', '') !== '' && (string)BbImportador::config($pdo, 'push_token', '') !== '';
    }

    /** contas e meses (YYYY-MM) mexidos pelos resultados de uma importação (importado ou repetido, que pode ter guardado o original) */
    public static function mesesDe(array $resultados): array
    {
        $out = [];
        foreach ($resultados as $r) {
            if (!in_array($r['status'] ?? '', ['ok', 'repetido'], true) || empty($r['conta']['id']) || empty($r['de'])) continue;
            $fim = max((string)($r['ate'] ?? $r['de']), (string)($r['ate_declarado'] ?? ''), (string)($r['ultimo'] ?? ''));
            if ($fim < $r['de']) $fim = $r['de'];
            for ($m = substr($r['de'], 0, 7); $m <= substr($fim, 0, 7); $m = date('Y-m', strtotime($m . '-01 +1 month'))) $out[(int)$r['conta']['id'] . '|' . $m] = [(int)$r['conta']['id'], $m];
        }
        return array_values($out);
    }

    /** o melhor .ofx de uma conta num mês (o mesmo critério do menu da Cobertura): ['caminho', 'nome', 'conteudo', 'fonte'] ou null */
    public static function arquivo(PDO $pdo, int $cid, string $mes): ?array
    {
        $op = BbOfxExport::opcoesMes($pdo, $cid, $mes);
        $m = $op['opcoes'][0] ?? null;
        if (!$m) return null;
        $c = BbCobertura::contas($pdo)[$cid];
        if ($m['tipo'] === 'original' || $m['tipo'] === 'parcial' || $m['tipo'] === 'varios') {
            $st = $pdo->prepare('SELECT conteudo FROM bb_arquivo_bruto WHERE arquivo_id = ?'); $st->execute([(int)$m['arquivo']]);
            $conteudo = (string)gzdecode((string)$st->fetchColumn());
        } else {
            $conteudo = BbOfxExport::arquivoMes($pdo, $cid, $mes, $m['tipo'] === 'recorte' ? (int)$m['arquivo'] : null)['conteudo'];
        }
        return ['caminho' => substr($mes, 0, 4) . '/' . substr($mes, 5) . ' - ' . BbOfxExport::seguro(BbOfxExport::MESES[substr($mes, 5)]),
            'nome' => BbOfxExport::nomeConta($c) . '.ofx', 'conteudo' => $conteudo, 'fonte' => $m['rotulo']];
    }

    /**
     * Envia ao Drive os arquivos destas contas/meses que mudaram desde o último envio (ou todos, com $forcar).
     * Para no primeiro lote que falhar inteiro, para não repetir o mesmo erro dezenas de vezes.
     * Devolve ['enviados', 'iguais', 'erros' => [texto], 'arquivos' => [nome], 'parou' => bool]. Nunca lança exceção.
     */
    public static function enviar(PDO $pdo, array $pares, bool $registrar = true, bool $forcar = false): array
    {
        $res = ['enviados' => 0, 'iguais' => 0, 'erros' => [], 'arquivos' => [], 'parou' => false];
        if (!$pares || !self::configurado($pdo)) return $res;
        $ja = [];
        foreach ($pdo->query('SELECT conta_id, mes, hash FROM bb_drive_push') as $r) $ja[$r['conta_id'] . '|' . $r['mes']] = $r['hash'];
        $grava = $pdo->prepare('REPLACE INTO bb_drive_push (conta_id, mes, hash, file_id, enviado_em) VALUES (?, ?, ?, ?, NOW())');
        $lote = []; $tam = 0;
        $manda = function () use ($pdo, &$lote, &$tam, &$res, $grava) {
            if (!$lote || $res['parou']) { $lote = []; $tam = 0; return; }
            $porNome = []; foreach ($lote as $x) $porNome[$x['caminho'] . '/' . $x['nome']] = $x;
            $ok = 0;
            try {
                $r = self::post($pdo, ['acao' => 'gravar', 'arquivos' => array_map(fn($x) => ['caminho' => $x['caminho'], 'nome' => $x['nome'], 'base64' => $x['base64']], $lote)]);
                if (!isset($r['arquivos'])) throw new RuntimeException('o script do Drive respondeu: ' . mb_substr(json_encode($r, JSON_UNESCAPED_UNICODE), 0, 200));
                foreach ($r['arquivos'] as $a) {
                    if (!empty($a['erro'])) { $res['erros'][] = ($a['nome'] ?? '?') . ': ' . $a['erro']; continue; }
                    $x = $porNome[$a['nome'] ?? ''] ?? null;
                    if ($x) $grava->execute([$x['conta'], $x['mes'], $x['hash'], (string)($a['id'] ?? '')]);
                    $res['enviados']++; $res['arquivos'][] = $a['nome']; $ok++;
                }
            } catch (Throwable $e) { $res['erros'][] = $e->getMessage(); }
            if ($ok === 0) $res['parou'] = true;   // lote inteiro falhou: não adianta seguir
            $lote = []; $tam = 0;
        };
        foreach ($pares as [$cid, $mes]) {
            if ($res['parou']) break;
            try { $a = self::arquivo($pdo, $cid, $mes); } catch (Throwable $e) { $res['erros'][] = $mes . ': ' . $e->getMessage(); continue; }
            if (!$a || trim($a['conteudo']) === '') continue;   // nada para gravar (não manda arquivo vazio)
            $hash = sha1($a['caminho'] . '/' . $a['nome'] . "\n" . preg_replace('~<DTSERVER>[^\r\n<]*~', '', $a['conteudo']));   // a data de geração do recriado muda a cada vez
            if (!$forcar && ($ja[$cid . '|' . $mes] ?? '') === $hash) { $res['iguais']++; continue; }
            $b64 = base64_encode($a['conteudo']);
            if ($lote && ($tam + strlen($b64) > 8_000_000 || count($lote) >= 10)) $manda();
            $lote[] = ['caminho' => $a['caminho'], 'nome' => $a['nome'], 'base64' => $b64, 'conta' => $cid, 'mes' => $mes, 'hash' => $hash]; $tam += strlen($b64);
        }
        $manda();
        if ($registrar && ($res['enviados'] || $res['erros'])) BbImportador::configSet($pdo, 'push_ultimo', date('Y-m-d H:i:s') . ' · ' . $res['enviados'] . ' arquivo(s)' . ($res['erros'] ? ' · ' . count($res['erros']) . ' erro(s): ' . mb_substr($res['erros'][0], 0, 150) : ''));
        return $res;
    }

    /** quantas contas/meses já estão no Drive com o arquivo atual (aproximado: conta o que foi enviado) */
    public static function jaEnviados(PDO $pdo): int
    {
        return (int)$pdo->query('SELECT COUNT(*) FROM bb_drive_push')->fetchColumn();
    }

    /** todas as contas e meses que a Cobertura mostra */
    public static function todos(PDO $pdo): array
    {
        $g = BbCobertura::grade($pdo, BbCobertura::contas($pdo)); $out = [];
        foreach ($g['linhas'] ?? [] as $cid => $meses) foreach ($meses as $m => $x) if (in_array($x['st'], ['cheio', 'parcial'], true) || $x['n'] > 0) $out[] = [(int)$cid, $m];
        return $out;
    }

    public const VERSAO_SCRIPT = 4;

    /** confere se o script publicado responde, está na versão atual e tem todas as autorizações; lança exceção com o motivo */
    public static function testar(PDO $pdo): array
    {
        $r = self::post($pdo, ['acao' => 'testar']);
        if ((int)($r['versao'] ?? 0) !== self::VERSAO_SCRIPT) throw new RuntimeException('o script publicado no Google está desatualizado. Copie o script de novo aqui, cole no lugar do antigo, salve, rode a função "autorizar" e publique uma nova versão (Implantar → Gerenciar implantações → lápis → Nova versão).');
        return $r;
    }

    /** apaga as cópias repetidas (mesmo nome na mesma pasta) que a conta do script puder apagar */
    public static function limpar(PDO $pdo, string $caminho): array
    {
        return self::post($pdo, ['acao' => 'limpar', 'caminho' => $caminho]);
    }

    private static function post(PDO $pdo, array $dados): array
    {
        $url = (string)BbImportador::config($pdo, 'push_url', '');
        if (!preg_match('~^https://script\.google(usercontent)?\.com/~', $url)) throw new RuntimeException('URL do script do Drive inválida');
        $dados['token'] = (string)BbImportador::config($pdo, 'push_token', '');
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($dados), CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 300, CURLOPT_CONNECTTIMEOUT => 15]);
        $corpo = curl_exec($ch); $cod = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
        if ($corpo === false) throw new RuntimeException('não consegui falar com o script do Drive: ' . $err);
        $j = json_decode((string)$corpo, true);
        if (!is_array($j)) throw new RuntimeException('o script do Drive não respondeu direito (HTTP ' . $cod . '). Confira se ele foi publicado como "App da Web", acesso "Qualquer pessoa".');
        if (!empty($j['erro'])) throw new RuntimeException('script do Drive: ' . $j['erro']);
        return $j;
    }

    /** código do Apps Script (o dono da pasta cola em script.google.com e publica como app da Web) */
    public static function script(PDO $pdo): string
    {
        $token = (string)BbImportador::config($pdo, 'push_token', '');
        $pasta = (string)BbImportador::config($pdo, 'push_pasta', self::PASTA_PADRAO);
        $versao = self::VERSAO_SCRIPT;
        return <<<JS
// Busca Bancos (portal.imobcamargo.com.br) → Google Drive · versão $versao
// Recebe do portal o .ofx de cada conta e mês e grava em ANO / MM - MÊS / EMPRESA - BANCO CONTA.ofx.
// Se já existe arquivo com o mesmo nome, atualiza o conteúdo dele (mesmo arquivo, com histórico de versões do Drive).
// Depois de colar: escolha a função "autorizar" no topo e clique em Executar (uma vez), aceitando as permissões.
const VERSAO = $versao;
const PASTA_RAIZ = '$pasta';
const TOKEN = '$token';

function autorizar() {
  // só serve para o Google pedir as permissões (Drive e conexão externa) para a conta que publica o script
  const raiz = DriveApp.getFolderById(PASTA_RAIZ);
  UrlFetchApp.fetch('https://www.googleapis.com/drive/v3/files/' + PASTA_RAIZ + '?fields=name&supportsAllDrives=true', {headers: {Authorization: 'Bearer ' + ScriptApp.getOAuthToken()}});
  Logger.log('Tudo autorizado. Pasta: ' + raiz.getName());
}

function doPost(e) {
  let d;
  try { d = JSON.parse(e.postData.contents); } catch (x) { return saida({erro: 'pedido inválido'}); }
  if (d.token !== TOKEN) return saida({erro: 'código errado'});
  try {
    const raiz = DriveApp.getFolderById(PASTA_RAIZ);
    if (d.acao === 'testar') {
      const r = UrlFetchApp.fetch('https://www.googleapis.com/drive/v3/files/' + PASTA_RAIZ + '?fields=name,capabilities/canAddChildren&supportsAllDrives=true',
        {headers: {Authorization: 'Bearer ' + ScriptApp.getOAuthToken()}, muteHttpExceptions: true});
      if (r.getResponseCode() >= 300) return saida({erro: 'a conta do script não consegue ler a pasta (' + r.getResponseCode() + ')', versao: VERSAO});
      const pastas = ['']; const anos = raiz.getFolders();
      while (anos.hasNext()) { const a = anos.next(); pastas.push(a.getName()); const ms = a.getFolders(); while (ms.hasNext()) pastas.push(a.getName() + '/' + ms.next().getName()); }
      return saida({ok: true, pasta: raiz.getName(), versao: VERSAO, pastas: pastas.sort()});
    }
    const trava = LockService.getScriptLock(); trava.waitLock(120000);
    try {
      if (d.acao === 'limpar') {
        let p = raiz;
        for (const n of String(d.caminho || '').split('/').filter(String)) { const it = p.getFoldersByName(n); if (!it.hasNext()) return saida({ok: true, apagadas: 0, presas: []}); p = it.next(); }
        return saida(limpar(p, String(d.caminho || '')));
      }
      const out = [];
      (d.arquivos || []).forEach(function (a) {
        try { out.push({nome: a.caminho + '/' + a.nome, id: gravar(raiz, a)}); }
        catch (x) { out.push({nome: a.caminho + '/' + a.nome, erro: String(x)}); }
      });
      return saida({ok: true, arquivos: out});
    } finally { trava.releaseLock(); }
  } catch (x) {
    const m = String(x);
    if (/permission|autoriza|authoriz/i.test(m)) return saida({erro: 'falta autorizar o script: abra-o no Google, escolha a função "autorizar", clique em Executar e aceite. (' + m.slice(0, 120) + ')'});
    return saida({erro: m});
  }
}

// arquivos com o nome pedido, o que fica primeiro: com conteúdo, depois o mais antigo
function mesmos(pasta, nome) {
  const l = []; const it = pasta.getFilesByName(nome); while (it.hasNext()) l.push(it.next());
  l.sort(function (x, y) { return (x.getSize() > 0 ? 0 : 1) - (y.getSize() > 0 ? 0 : 1) || x.getDateCreated() - y.getDateCreated(); });
  return l;
}

function gravar(raiz, a) {
  let p = raiz;
  String(a.caminho).split('/').filter(String).forEach(function (n) { const it = p.getFoldersByName(n); p = it.hasNext() ? it.next() : p.createFolder(n); });
  const bytes = Utilities.base64Decode(a.base64);
  const l = mesmos(p, a.nome);
  if (!l.length) return p.createFile(Utilities.newBlob(bytes, 'application/octet-stream', a.nome)).getId();
  const r = UrlFetchApp.fetch('https://www.googleapis.com/upload/drive/v3/files/' + l[0].getId() + '?uploadType=media&supportsAllDrives=true',
    {method: 'patch', contentType: 'application/octet-stream', payload: bytes, headers: {Authorization: 'Bearer ' + ScriptApp.getOAuthToken()}, muteHttpExceptions: true});
  if (r.getResponseCode() >= 300) throw new Error('não consegui atualizar o arquivo (' + r.getResponseCode() + '): ' + r.getContentText().slice(0, 150));
  for (let i = 1; i < l.length; i++) { try { l[i].setTrashed(true); } catch (x) {} }
  return l[0].getId();
}

// cópias repetidas (mesmo nome) nesta pasta, sem entrar nas subpastas: fica a mais antiga com conteúdo; as outras vão para a lixeira
function limpar(pasta, caminho) {
  const res = {ok: true, apagadas: 0, presas: []};
  const nomes = {}; const it = pasta.getFiles(); while (it.hasNext()) { const n = it.next().getName(); nomes[n] = (nomes[n] || 0) + 1; }
  Object.keys(nomes).forEach(function (n) {
    if (nomes[n] < 2) return;
    mesmos(pasta, n).slice(1).forEach(function (f) { try { f.setTrashed(true); res.apagadas++; } catch (x) { res.presas.push((caminho ? caminho + '/' : '') + n); } });
  });
  return res;
}

function saida(o) { return ContentService.createTextOutput(JSON.stringify(o)).setMimeType(ContentService.MimeType.JSON); }
JS;
    }
}
