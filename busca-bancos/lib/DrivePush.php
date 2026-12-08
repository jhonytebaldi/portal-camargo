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
     * Envia ao Drive os arquivos destas contas/meses, em lotes. Devolve ['enviados' => n, 'erros' => [texto]].
     * Nunca lança exceção: se o Drive falhar, a importação continua valendo e o erro aparece na tela.
     */
    public static function enviar(PDO $pdo, array $pares, bool $registrar = true): array
    {
        $res = ['enviados' => 0, 'erros' => [], 'arquivos' => []];
        if (!$pares || !self::configurado($pdo)) return $res;
        $lote = []; $tam = 0;
        $manda = function () use ($pdo, &$lote, &$tam, &$res) {
            if (!$lote) return;
            try {
                $r = self::post($pdo, ['acao' => 'gravar', 'arquivos' => $lote]);
                foreach ($r['arquivos'] ?? [] as $a) { if (!empty($a['erro'])) $res['erros'][] = ($a['nome'] ?? '?') . ': ' . $a['erro']; else { $res['enviados']++; $res['arquivos'][] = $a['nome']; } }
                if (!isset($r['arquivos'])) $res['erros'][] = 'o script do Drive respondeu: ' . mb_substr(json_encode($r, JSON_UNESCAPED_UNICODE), 0, 200);
            } catch (Throwable $e) { $res['erros'][] = $e->getMessage(); }
            $lote = []; $tam = 0;
        };
        foreach ($pares as [$cid, $mes]) {
            try { $a = self::arquivo($pdo, $cid, $mes); } catch (Throwable $e) { $res['erros'][] = $mes . ': ' . $e->getMessage(); continue; }
            if (!$a) continue;
            $b64 = base64_encode($a['conteudo']);
            if ($lote && ($tam + strlen($b64) > 8_000_000 || count($lote) >= 10)) $manda();
            $lote[] = ['caminho' => $a['caminho'], 'nome' => $a['nome'], 'base64' => $b64]; $tam += strlen($b64);
        }
        $manda();
        if ($registrar) BbImportador::configSet($pdo, 'push_ultimo', date('Y-m-d H:i:s') . ' · ' . $res['enviados'] . ' arquivo(s)' . ($res['erros'] ? ' · ' . count($res['erros']) . ' erro(s): ' . mb_substr($res['erros'][0], 0, 150) : ''));
        return $res;
    }

    /** todas as contas e meses que a Cobertura mostra */
    public static function todos(PDO $pdo): array
    {
        $g = BbCobertura::grade($pdo, BbCobertura::contas($pdo)); $out = [];
        foreach ($g['linhas'] ?? [] as $cid => $meses) foreach ($meses as $m => $x) if (in_array($x['st'], ['cheio', 'parcial'], true) || $x['n'] > 0) $out[] = [(int)$cid, $m];
        return $out;
    }

    public static function testar(PDO $pdo): array
    {
        return self::post($pdo, ['acao' => 'testar']);
    }

    private static function post(PDO $pdo, array $dados): array
    {
        $url = (string)BbImportador::config($pdo, 'push_url', '');
        if (!preg_match('~^https://script\.google(usercontent)?\.com/~', $url)) throw new RuntimeException('URL do script do Drive inválida');
        $dados['token'] = (string)BbImportador::config($pdo, 'push_token', '');
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($dados), CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 120, CURLOPT_CONNECTTIMEOUT => 15]);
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
        return <<<JS
// Busca Bancos (portal.imobcamargo.com.br) → Google Drive
// Recebe do portal o .ofx de cada conta e mês e grava em ANO / MM - MÊS / EMPRESA - BANCO CONTA.ofx,
// atualizando o conteúdo do arquivo de mesmo nome quando ele já existe (mantém o mesmo arquivo e o histórico de versões).
const PASTA_RAIZ = '$pasta';
const TOKEN = '$token';

function doPost(e) {
  let d;
  try { d = JSON.parse(e.postData.contents); } catch (x) { return saida({erro: 'pedido inválido'}); }
  if (d.token !== TOKEN) return saida({erro: 'código errado'});
  const raiz = DriveApp.getFolderById(PASTA_RAIZ);
  if (d.acao === 'testar') return saida({ok: true, pasta: raiz.getName()});
  const trava = LockService.getScriptLock(); trava.waitLock(60000);
  const out = [];
  try {
    (d.arquivos || []).forEach(function (a) {
      try {
        let p = raiz;
        String(a.caminho).split('/').filter(String).forEach(function (n) { const it = p.getFoldersByName(n); p = it.hasNext() ? it.next() : p.createFolder(n); });
        const bytes = Utilities.base64Decode(a.base64);
        // já existe arquivo com esse nome: troca o conteúdo dele (vale para arquivo de outro dono, basta poder editar)
        const lista = []; const it = p.getFilesByName(a.nome); while (it.hasNext()) lista.push(it.next());
        lista.sort(function (x, y) { return (x.getSize() > 0 ? 0 : 1) - (y.getSize() > 0 ? 0 : 1) || x.getDateCreated() - y.getDateCreated(); });
        let f;
        if (lista.length) {
          f = lista[0];
          const r = UrlFetchApp.fetch('https://www.googleapis.com/upload/drive/v3/files/' + f.getId() + '?uploadType=media&supportsAllDrives=true',
            {method: 'patch', contentType: 'application/octet-stream', payload: bytes, headers: {Authorization: 'Bearer ' + ScriptApp.getOAuthToken()}, muteHttpExceptions: true});
          if (r.getResponseCode() >= 300) throw new Error('não consegui atualizar o arquivo (' + r.getResponseCode() + '): ' + r.getContentText().slice(0, 150));
          // cópias repetidas com o mesmo nome: vão para a lixeira (as que esta conta pode apagar)
          for (let i = 1; i < lista.length; i++) { try { lista[i].setTrashed(true); } catch (x) {} }
        } else {
          f = p.createFile(Utilities.newBlob(bytes, 'application/octet-stream', a.nome));
        }
        out.push({nome: a.caminho + '/' + a.nome, id: f.getId()});
      } catch (x) { out.push({nome: a.caminho + '/' + a.nome, erro: String(x)}); }
    });
  } finally { trava.releaseLock(); }
  return saida({ok: true, arquivos: out});
}

function saida(o) { return ContentService.createTextOutput(JSON.stringify(o)).setMimeType(ContentService.MimeType.JSON); }
JS;
    }
}
