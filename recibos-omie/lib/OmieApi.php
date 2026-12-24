<?php
/* =====================================================================
   recibos-omie/lib/OmieApi.php — cliente mínimo da API do Omie (curl).
   Chaves ficam FORA do repositório, no config.php:
     define('OMIE_CONTAS', '{"vertical":{"nome":"VERTICAL","app_key":"…","app_secret":"…"},
                             "camargo":{"nome":"IMOBILIARIA CAMARGO","app_key":"…","app_secret":"…"}}');
   Sem OMIE_CONTAS a ferramenta funciona só com o relatório .xlsx (sem validação).
   ===================================================================== */
declare(strict_types=1);

final class OmieApi
{
    public const URL = 'https://app.omie.com.br/api/v1/';

    /** @return array<string, array{nome:string, app_key:string, app_secret:string}> */
    public static function contas(): array
    {
        if (!defined('OMIE_CONTAS')) return [];
        $v = OMIE_CONTAS;
        if (is_string($v)) $v = json_decode($v, true) ?: [];
        $out = [];
        foreach ((array)$v as $id => $c) if (!empty($c['app_key']) && !empty($c['app_secret'])) $out[(string)$id] = ['nome' => (string)($c['nome'] ?? strtoupper((string)$id)), 'app_key' => (string)$c['app_key'], 'app_secret' => (string)$c['app_secret']];
        return $out;
    }
    public static function disponivel(): bool { return (bool)self::contas(); }

    /* ---- proteção contra o anti-abuso do Omie ----
       O Omie recusa a MESMA chamada repetida em menos de ~60 s ("Consumo redundante", Client-6) e, se insistir,
       bloqueia a chave por ~30 min (MISUSE_API_PROCESS). Então: leituras idênticas são servidas de um cache curto,
       um bloqueio conhecido é respeitado sem bater na API, e há um intervalo mínimo entre chamadas. */
    public const CACHE_LEITURA_SEG = 120;
    private static float $ultima = 0.0;

    private static function cacheDir(): string
    {
        $d = (defined('CF_DATA_DIR') ? CF_DATA_DIR : dirname(__DIR__, 3) . '/capa-dados') . '/omie-cache';
        if (!is_dir($d)) @mkdir($d, 0750, true);
        if (!is_dir($d) || !is_writable($d)) { $d = sys_get_temp_dir() . '/portal-omie-cache'; if (!is_dir($d)) @mkdir($d, 0700, true); }
        return $d;
    }
    private static function ehLeitura(string $method): bool { return (bool)preg_match('/^(Consultar|Listar|Pesquisar|Obter)/', $method); }

    /** segundos restantes de um bloqueio informado pelo Omie (0 = livre) */
    public static function bloqueadoPor(string $conta): int
    {
        $f = self::cacheDir() . '/bloqueio-' . preg_replace('/\W+/', '', $conta);
        $ate = is_file($f) ? (int)file_get_contents($f) : 0;
        return max(0, $ate - time());
    }
    private static function registrarBloqueio(string $conta, string $msg): void
    {
        if (preg_match('/(\d+) segundos/u', $msg, $m)) { $seg = (int)$m[1]; }
        else $seg = str_contains($msg, 'MISUSE') ? 1800 : 60;
        @file_put_contents(self::cacheDir() . '/bloqueio-' . preg_replace('/\W+/', '', $conta), (string)(time() + $seg + 2));
    }

    /** chamada única; lança RuntimeException com a mensagem do Omie */
    /** $fresco = ignora o cache de leitura (ex.: o usuário acabou de cadastrar algo no Omie e quer ver agora). Só use com ≥60 s desde a última chamada igual (REDUNDANT). */
    public static function call(string $conta, string $path, string $method, array $param = [], bool $fresco = false): array
    {
        $c = self::contas()[$conta] ?? null;
        if (!$c) throw new RuntimeException("conta Omie '$conta' não configurada (OMIE_CONTAS no config.php)");
        $leitura = self::ehLeitura($method);
        $chave = self::cacheDir() . '/r-' . md5($conta . '|' . $path . '|' . $method . '|' . json_encode($param));
        if ($fresco && $leitura && is_file($chave) && (time() - filemtime($chave)) < 60) $fresco = false;   // repetir em <60 s dá REDUNDANT: usa o cache mesmo
        if (!$fresco && $leitura && is_file($chave) && (time() - filemtime($chave)) < self::CACHE_LEITURA_SEG) {
            $j = json_decode((string)file_get_contents($chave), true);
            if (is_array($j)) { if (isset($j['__erro'])) throw new RuntimeException($j['__erro']); return $j; }
        }
        if (($resta = self::bloqueadoPor($conta)) > 0) throw new RuntimeException("API do Omie bloqueada temporariamente (anti-abuso) — tente de novo em " . ceil($resta / 60) . " min");
        // gravação idêntica a uma que o Omie acabou de recusar: não reenviar (o Omie conta a repetição como abuso) — devolve o mesmo erro
        $fw = self::cacheDir() . '/w-' . md5($conta . '|' . $path . '|' . $method . '|' . json_encode($param));
        if (!$leitura && is_file($fw) && (time() - filemtime($fw)) < 300) {
            $msg = (string)file_get_contents($fw);
            throw new RuntimeException($msg . ' (pedido idêntico recusado há menos de 5 min — não foi reenviado para não bloquear a API; corrija a causa antes de tentar de novo)');
        }
        // guarda contra o bloqueio de 30 min: o Omie bloqueia na 10ª resposta com erro SEGUIDA no mesmo método (contador zera 60 s após o último erro)
        $fe = self::cacheDir() . '/e-' . preg_replace('/\W+/', '', $conta . '-' . $method);
        $erros = is_file($fe) ? json_decode((string)file_get_contents($fe), true) ?: ['n' => 0, 'q' => 0] : ['n' => 0, 'q' => 0];
        if (time() - (int)$erros['q'] > 90) $erros = ['n' => 0, 'q' => 0];
        if ($erros['n'] >= 7) throw new RuntimeException("pausa preventiva: $method já devolveu {$erros['n']} erros seguidos no Omie — na 10ª o Omie bloqueia a API por 30 min. Aguarde 2 minutos e tente de novo; se repetir, há um problema nos dados (veja a mensagem do erro anterior)");
        // intervalo mínimo entre chamadas (o Omie penaliza rajadas)
        $dt = microtime(true) - self::$ultima; if ($dt < 0.35) usleep((int)((0.35 - $dt) * 1e6));
        self::$ultima = microtime(true);
        $body = json_encode(['call' => $method, 'app_key' => $c['app_key'], 'app_secret' => $c['app_secret'], 'param' => [$param ?: new stdClass()]], JSON_UNESCAPED_UNICODE);
        $ch = curl_init(self::URL . ltrim($path, '/'));
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
        $ca = getenv('CURL_CA_BUNDLE') ?: getenv('SSL_CERT_FILE'); if ($ca && is_file($ca)) curl_setopt($ch, CURLOPT_CAINFO, $ca);
        $raw = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($raw === false) throw new RuntimeException('Omie indisponível: ' . $err);
        $j = json_decode((string)$raw, true);
        if (!is_array($j)) throw new RuntimeException("resposta inesperada do Omie (HTTP $code)");
        if (isset($j['faultstring'])) {
            $msg = 'Omie: ' . $j['faultstring'] . (isset($j['faultcode']) ? ' [' . $j['faultcode'] . ']' : '');
            if (str_contains($msg, 'Client-1013')) $msg = 'o serviço "' . trim($path, '/') . '" do Omie está indisponível no momento (resposta "Dados do WebService não foram encontrados" para qualquer chamada) — é instabilidade do Omie, não um problema dos dados; aguarde e tente mais tarde';
            else @file_put_contents($fe, json_encode(['n' => (int)$erros['n'] + 1, 'q' => time()]));
            if (str_contains($msg, 'MISUSE') || str_contains($msg, 'REDUNDANT') || str_contains($msg, 'Client-6]')) self::registrarBloqueio($conta, $msg);
            // erros "de negócio" em leitura (não existe / sem registros) também entram no cache curto — repetir a pergunta é o que o Omie pune
            elseif ($leitura && preg_match('/n[ãa]o (existem|cadastrad|encontrad|localizad)|Client-103|Client-105|Client-5113/iu', $msg)) @file_put_contents($chave, json_encode(['__erro' => $msg]));
            // lembra a gravação recusada (ver acima) — menos as recusas passageiras ("já existe uma requisição desse método sendo
            // executada" Client-1880 / "esta requisição já foi processada ou está sendo processada… tente novamente às hh:mm:ss"):
            // nelas o mesmo pedido PRECISA ser reenviado depois do horário indicado (visto em 17/11/2026)
            elseif (!$leitura && !preg_match('/Client-1880|sendo executada|sendo processada|j[áa] foi processada/iu', $msg)) @file_put_contents($fw, $msg);
            throw new RuntimeException($msg);
        }
        if ($leitura) @file_put_contents($chave, (string)$raw);
        if ($erros['n'] > 0) @unlink($fe);   // sucesso zera a sequência de erros
        return $j;
    }
    /** esquece o cache de uma leitura específica (ex.: depois de incluir/excluir o título) */
    public static function esquecer(string $conta, string $path, string $method, array $param = []): void
    {
        @unlink(self::cacheDir() . '/r-' . md5($conta . '|' . $path . '|' . $method . '|' . json_encode($param)));
    }

    /** esquece uma gravação recusada (ver call): só depois de CONFERIR no Omie que ela não entrou, para poder reenviar o mesmo pedido */
    public static function esquecerRecusa(string $conta, string $path, string $method, array $param = []): void
    {
        @unlink(self::cacheDir() . '/w-' . md5($conta . '|' . $path . '|' . $method . '|' . json_encode($param)));
    }

    /** títulos a pagar por vencimento (PesquisarLancamentos, paginado). [] de cabecTitulo + resumo */
    public static function titulosPagar(string $conta, string $deIso, string $ateIso, int $maxPaginas = 20): array
    {
        $out = []; $pag = 1;
        do {
            $r = self::call($conta, 'financas/pesquisartitulos/', 'PesquisarLancamentos', ['nPagina' => $pag, 'nRegPorPagina' => 500, 'cNatureza' => 'P',
                'dDtVencDe' => self::br($deIso), 'dDtVencAte' => self::br($ateIso), 'cOrdenarPor' => 'DATA_VENCIMENTO']);
            foreach ($r['titulosEncontrados'] ?? [] as $t) $out[] = $t;
            $tot = (int)($r['nTotPaginas'] ?? 1); $pag++;
        } while ($pag <= $tot && $pag <= $maxPaginas);
        return $out;
    }

    /** procura um título pelo CNPJ/CPF + vencimento (validação do relatório) */
    public static function procurarTitulo(string $conta, string $doc, string $vencIso): array
    {
        // sem filtro por CPF: a pesquisa por dia de vencimento (sempre com resultado quando há títulos) é filtrada aqui — evita a resposta
        // "não existem registros", que o Omie conta como erro (10 seguidos = bloqueio de 30 min)
        // o Omie devolve no máximo 100 títulos por página (mesmo pedindo 500): em dia de muitos pagamentos (ex.: 114 no dia 05/11/2026)
        // ler só a 1ª página fazia os títulos das páginas seguintes aparecerem como "não encontrados no Omie" — lê todas as páginas
        static $porDia = [];   // todos os títulos do dia, lidos uma vez por requisição (vários fornecedores vencem no mesmo dia)
        $kd = $conta . '|' . $vencIso;
        $todos = $porDia[$kd] ?? null;
        if ($todos === null) { $todos = []; $pag = 1; $tot = 1;
        do {
            try { $r = self::call($conta, 'financas/pesquisartitulos/', 'PesquisarLancamentos', ['nPagina' => $pag, 'nRegPorPagina' => 100, 'cNatureza' => 'P', 'dDtVencDe' => self::br($vencIso), 'dDtVencAte' => self::br($vencIso)]); }
            catch (RuntimeException $e) { if (preg_match('/n[ãa]o existem registros|Client-5113|Client-1013/iu', $e->getMessage())) break; throw $e; }
            $lista = $r['titulosEncontrados'] ?? [];
            array_push($todos, ...$lista);
            $tot = max(1, (int)($r['nTotPaginas'] ?? 1));
            $pag++;
        } while ($lista && $pag <= $tot && $pag <= 30);
        $porDia[$kd] = $todos; }
        $dig = preg_replace('/\D+/', '', $doc);
        return array_values(array_filter($todos, fn($t) => preg_replace('/\D+/', '', (string)(($t['cabecTitulo'] ?? $t)['cCPFCNPJCliente'] ?? '')) === $dig));
    }

    /** fornecedor por código Omie, com cache em ro_fornecedores */
    public static function fornecedor(PDO $pdo, string $conta, int $codigo): array
    {
        $st = $pdo->prepare('SELECT * FROM ro_fornecedores WHERE conta = ? AND codigo_omie = ?'); $st->execute([$conta, $codigo]);
        if ($f = $st->fetch()) return $f;
        try { $r = self::call($conta, 'geral/clientes/', 'ConsultarCliente', ['codigo_cliente_omie' => $codigo]); }
        catch (Throwable $e) { return ['codigo_omie' => $codigo, 'razao_social' => '', 'nome_fantasia' => '', 'cnpj_cpf' => '']; }
        $f = ['conta' => $conta, 'codigo_omie' => $codigo, 'razao_social' => (string)($r['razao_social'] ?? ''), 'nome_fantasia' => (string)($r['nome_fantasia'] ?? ''), 'cnpj_cpf' => (string)($r['cnpj_cpf'] ?? '')];
        $pdo->prepare('INSERT INTO ro_fornecedores (conta, codigo_omie, razao_social, nome_fantasia, cnpj_cpf) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE razao_social = VALUES(razao_social), nome_fantasia = VALUES(nome_fantasia), cnpj_cpf = VALUES(cnpj_cpf)')
            ->execute([$conta, $codigo, $f['razao_social'], $f['nome_fantasia'], $f['cnpj_cpf']]);
        return $f;
    }

    /** categorias código → descrição (cache 1 dia em ro_categorias) */
    public static function categorias(PDO $pdo, string $conta): array
    {
        $st = $pdo->prepare('SELECT codigo, descricao, atualizado_em FROM ro_categorias WHERE conta = ?'); $st->execute([$conta]);
        $rows = $st->fetchAll(); $map = [];
        $velho = !$rows || strtotime((string)$rows[0]['atualizado_em']) < time() - 86400;
        foreach ($rows as $r) $map[$r['codigo']] = $r['descricao'];
        if ($velho) {
            try {
                $pag = 1;
                do {
                    $r = self::call($conta, 'geral/categorias/', 'ListarCategorias', ['pagina' => $pag, 'registros_por_pagina' => 500]);
                    foreach ($r['categoria_cadastro'] ?? [] as $c) $map[(string)$c['codigo']] = (string)$c['descricao'];
                    $tot = (int)($r['total_de_paginas'] ?? 1); $pag++;
                } while ($pag <= $tot && $pag < 10);
                $ins = $pdo->prepare('INSERT INTO ro_categorias (conta, codigo, descricao, atualizado_em) VALUES (?,?,?,NOW()) ON DUPLICATE KEY UPDATE descricao = VALUES(descricao), atualizado_em = NOW()');
                foreach ($map as $k => $v) $ins->execute([$conta, $k, $v]);
            } catch (Throwable $e) { /* fica com o cache */ }
        }
        return $map;
    }

    public static function br(string $iso): string { return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m) ? "$m[3]/$m[2]/$m[1]" : $iso; }
    public static function iso(?string $br): ?string { return $br && preg_match('/^(\d{2})\/(\d{2})\/(\d{4})/', $br, $m) ? "$m[3]-$m[2]-$m[1]" : null; }
}
