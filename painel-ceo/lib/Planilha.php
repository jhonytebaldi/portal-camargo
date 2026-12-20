<?php
/* =====================================================================
   painel-ceo/lib/Planilha.php — leitura da planilha "VENDAS CAMARGO".

   O portal não tem credencial do Google. A "ponte do Drive" (Apps Script
   avulso em painel-ceo/apps-script/ponte-drive.gs, rodando com a conta do
   Jhony, só leitura) devolve qualquer planilha do Drive pelo ID. URL e
   senha da ponte ficam em pc_config (tela Configurar planilha).
   Leitura com cache de 10 min em arquivo, fora da web.

   As colunas são achadas pelo CABEÇALHO (não pela posição), então mudar a
   ordem das colunas na planilha não quebra o painel. Colunas repetidas
   (CORRETOR 1/2, EQUIPE 1/2, os dois BAIRRO) são pegas pela ordem.
   ===================================================================== */
declare(strict_types=1);

final class PcPlanilha
{
    public const CACHE_SEG = 600;
    public const ABA_VENDAS = 'LISTA GERAL DE VENDAS';
    public const ABA_RANKINGS = 'RANKINGS';
    public const ID_PADRAO = '1R0St0ZfRy2jdXFYNLRc9QPGnXPyfJp7bNhJqniEQYCI'; // VENDAS CAMARGO 2026
    private static ?array $dados = null;
    private static ?string $erro = null;

    /* ---------------- configuração (pc_config) ---------------- */

    public static function cfg(string $k): ?string
    {
        try {
            $st = db()->prepare('SELECT valor FROM pc_config WHERE chave = ?');
            $st->execute([$k]);
            $v = $st->fetchColumn();
            return $v === false ? null : (string)$v;
        } catch (Throwable $e) { return null; }
    }
    public static function salvarCfg(string $k, string $v): void
    {
        $pdo = db();
        $pdo->prepare('DELETE FROM pc_config WHERE chave = ?')->execute([$k]);
        $pdo->prepare('INSERT INTO pc_config (chave, valor) VALUES (?, ?)')->execute([$k, $v]);
    }
    public static function configurada(): bool { return (string)self::cfg('ponte_url') !== '' && (string)self::cfg('ponte_senha') !== ''; }
    public static function idVendas(): string { return (string)(self::cfg('vendas_id') ?: self::ID_PADRAO); }

    /** senha da ponte: gerada uma vez, mostrada na tela de configuração para colar no script */
    public static function senha(): string
    {
        $t = (string)self::cfg('ponte_senha');
        if ($t === '') { $t = bin2hex(random_bytes(16)); self::salvarCfg('ponte_senha', $t); }
        return $t;
    }

    /** chama a ponte: $params = ['id'=>..., 'abas'=>...] ou ['acao'=>'listar'] */
    public static function ponte(array $params, ?string $url = null, ?string $senha = null): array
    {
        $url = $url ?? (string)self::cfg('ponte_url'); $senha = $senha ?? (string)self::cfg('ponte_senha');
        if (!preg_match('~^https://script\.google(usercontent)?\.com/~', $url)) throw new RuntimeException('a URL precisa ser a do app da Web do Apps Script (começa com https://script.google.com/ e termina em /exec)');
        $ch = curl_init($url . (str_contains($url, '?') ? '&' : '?') . http_build_query(['senha' => $senha] + $params));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 45, CURLOPT_MAXREDIRS => 5]);
        $ca = getenv('CURL_CA_BUNDLE') ?: getenv('SSL_CERT_FILE'); if ($ca && is_file($ca)) curl_setopt($ch, CURLOPT_CAINFO, $ca);
        $raw = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($raw === false) throw new RuntimeException('a ponte do Drive não respondeu: ' . $err);
        $j = json_decode((string)$raw, true);
        if (!is_array($j)) throw new RuntimeException("a ponte do Drive devolveu algo inesperado (HTTP $code). Confira se a implantação está como \"Qualquer pessoa\" e se a URL termina em /exec.");
        if (empty($j['ok'])) throw new RuntimeException('a ponte do Drive recusou: ' . (string)($j['erro'] ?? 'erro desconhecido'));
        return $j;
    }

    /* ---------------- leitura ---------------- */

    private static function arqCache(): string
    {
        $d = (defined('CF_DATA_DIR') ? CF_DATA_DIR : dirname(__DIR__, 3) . '/capa-dados') . '/painel-ceo';
        if (!is_dir($d)) @mkdir($d, 0750, true);
        if (!is_dir($d) || !is_writable($d)) { $d = sys_get_temp_dir() . '/portal-painel-ceo'; if (!is_dir($d)) @mkdir($d, 0700, true); }
        return $d . '/planilha-vendas.json';
    }

    /** baixa a planilha de vendas (sem cache). Lança RuntimeException com mensagem para o usuário. */
    public static function baixar(?string $url = null, ?string $senha = null, ?string $id = null): array
    {
        $j = self::ponte(['id' => $id ?? self::idVendas(), 'abas' => self::ABA_VENDAS . ',' . self::ABA_RANKINGS], $url, $senha);
        if (empty($j['abas'][self::ABA_VENDAS])) throw new RuntimeException('a aba "' . self::ABA_VENDAS . '" não foi encontrada na planilha');
        return $j;
    }

    /** dados da planilha (cache de 10 min; se a ponte falhar, usa o último que deu certo). null = não configurada ou nunca leu. */
    public static function dados(bool $forcar = false): ?array
    {
        if (self::$dados !== null && !$forcar) return self::$dados;
        if (!self::configurada()) return null;
        $f = self::arqCache();
        if (!$forcar && is_file($f) && time() - filemtime($f) < self::CACHE_SEG) {
            $j = json_decode((string)file_get_contents($f), true);
            if (is_array($j)) return self::$dados = $j;
        }
        try {
            $j = self::baixar();
            @file_put_contents($f, json_encode($j, JSON_UNESCAPED_UNICODE));
            return self::$dados = $j;
        } catch (Throwable $e) {
            self::$erro = $e->getMessage();
            $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
            return self::$dados = (is_array($j) ? $j : null);
        }
    }
    public static function erro(): ?string { return self::$erro; }
    public static function lidaEm(): ?int { $f = self::arqCache(); return is_file($f) ? filemtime($f) : null; }

    /* ---------------- vendas ---------------- */

    /** colunas reconhecidas: campo => [prefixo do cabeçalho normalizado, ordem entre os repetidos] */
    public const COLUNAS = [
        'data' => ['data', 0], 'corretor1' => ['corretor', 0], 'corretor2' => ['corretor', 1],
        'equipe1' => ['equipe', 0], 'equipe2' => ['equipe', 1],
        'construtora' => ['constr', 0], 'captador' => ['capta', 0], 'bairro' => ['bairro', 0],
        'imovel' => ['imovel', 0], 'categoria' => ['categ', 0], 'tipo' => ['tipo', 0], 'cliente' => ['client', 0],
        'vgv_venda' => ['vgv da venda', 0], 'vgv' => ['=vgv', 0], 'fracao' => ['valor da venda', 0], 'status' => ['status', 0],
        'bonus' => ['bonus', 0], 'sinal' => ['sinal', 0], 'obs' => ['obs', 0],
        'data_assinatura' => ['data da assinatura', 0], 'data_lead' => ['data que chegou', 0],
        'profissao' => ['profiss', 0], 'bairro_origem' => ['bairro', 1], 'estado_civil' => ['estado', 0],
        'possui' => ['possui', 0], 'animal' => ['anima', 0], 'idade' => ['idade', 0], 'canal' => ['canal', 0],
        'parceria' => ['parceria', 0],
    ];

    /** mapeia cabeçalho → índice de coluna. [campo => índice|null] + 'linha' do cabeçalho */
    public static function mapa(array $linhas): array
    {
        $hi = null;
        foreach (array_slice($linhas, 0, 10, true) as $i => $l) {
            $n = array_map(fn($c) => PcDados::chave((string)$c), $l);
            if (in_array('bairro', $n, true) && count(array_filter($n, fn($c) => str_starts_with($c, 'client'))) > 0) { $hi = $i; break; }
        }
        if ($hi === null) return ['linha' => null];
        $cab = array_map(fn($c) => PcDados::chave((string)$c), $linhas[$hi]);
        $out = ['linha' => $hi, 'cabecalhos' => $linhas[$hi]];
        foreach (self::COLUNAS as $campo => [$pref, $nth]) {
            $achou = null; $k = 0;
            foreach ($cab as $i => $c) {
                $bate = str_starts_with($pref, '=') ? $c === substr($pref, 1) : ($c === rtrim($pref) || str_starts_with($c, $pref));
                if ($campo === 'data' && !str_starts_with($c, 'data')) $bate = false;
                if ($bate) { if ($k === $nth) { $achou = $i; break; } $k++; }
            }
            $out[$campo] = $achou;
        }
        return $out;
    }

    /** vendas da planilha normalizadas no mesmo formato de PcDados (mais os campos de perfil) */
    public static function vendas(): array
    {
        $d = self::dados();
        $linhas = $d['abas'][self::ABA_VENDAS] ?? null;
        if (!is_array($linhas)) return [];
        $m = self::mapa($linhas);
        if ($m['linha'] === null) return [];
        $g = fn(array $l, string $c) => $m[$c] !== null ? trim((string)($l[$m[$c]] ?? '')) : '';
        $out = [];
        foreach (array_slice($linhas, $m['linha'] + 1, null, true) as $i => $l) {
            $cliente = $g($l, 'cliente');
            $data = self::data($g($l, 'data'));
            // VGV DA VENDA = valor cheio da venda; a coluna VGV é a cota de cada corretor (metade na parceria)
            $vgv = self::dinheiro($g($l, 'vgv_venda'));
            if ($vgv === null) $vgv = self::dinheiro($g($l, 'vgv'));
            if ($cliente === '' && !$vgv) continue;
            $c1 = PcDados::nomeBonito($g($l, 'corretor1')); $c2 = PcDados::nomeBonito($g($l, 'corretor2'));
            $cors = array_values(array_unique(array_filter([$c1, $c2])));
            $status = mb_strtoupper(trim($g($l, 'status')));
            $out[] = [
                'id' => 'p' . ($i + 1), 'origem' => 'planilha', 'linha' => $i + 1, 'data' => $data,
                'empresa' => '', 'status' => $status, 'caiu' => self::caiu($status), 'etapas' => null,
                'compradores' => array_map(fn($n) => ['nome' => $n, 'doc' => '', 'nascimento' => null], self::separar($cliente)),
                'cliente' => PcDados::nomeBonito($cliente),
                'construtora' => PcDados::nomeBonito($g($l, 'construtora')),
                'bairro' => PcDados::nomeBonito($g($l, 'bairro')), 'endereco' => '',
                'unidade' => '', 'cod' => '', 'status_imovel' => mb_strtoupper($g($l, 'tipo')),
                'tipo' => PcDados::nomeBonito($g($l, 'imovel')), 'categoria' => PcDados::nomeBonito($g($l, 'categoria')),
                'data_assinatura' => self::data($g($l, 'data_assinatura')), 'data_lead' => self::data($g($l, 'data_lead')),
                'parceria' => $g($l, 'parceria'),
                'contrato' => (float)($vgv ?? 0),
                'vgv' => (float)($vgv ?? 0), 'bonus' => (float)(self::dinheiro($g($l, 'bonus')) ?? 0),
                'comissao' => 0.0, 'comissao_liquida' => null,
                'corretores' => $cors,
                'equipes' => array_values(array_filter([PcDados::nomeBonito($g($l, 'equipe1')), PcDados::nomeBonito($g($l, 'equipe2'))])),
                'captadores' => array_values(array_filter([PcDados::nomeBonito($g($l, 'captador'))])),
                'distribuicao' => [], 'obs' => $g($l, 'obs'),
                'perfil' => [
                    'profissao' => PcDados::nomeBonito($g($l, 'profissao')), 'bairro_origem' => PcDados::nomeBonito($g($l, 'bairro_origem')),
                    'estado_civil' => PcDados::nomeBonito($g($l, 'estado_civil')), 'possui' => $g($l, 'possui'), 'animal' => $g($l, 'animal'),
                    'idade' => self::inteiro($g($l, 'idade')), 'canal' => PcDados::nomeBonito($g($l, 'canal')),
                ],
            ];
        }
        return $out;
    }

    /** metas da aba RANKINGS: [chave do nome => ['nome', 'anual', 'mes']] */
    public static function metas(): array
    {
        $linhas = self::dados()['abas'][self::ABA_RANKINGS] ?? null;
        if (!is_array($linhas)) return [];
        foreach ($linhas as $i => $l) {
            foreach ($l as $j => $c) {
                if (!str_starts_with(PcDados::chave((string)$c), 'metas ')) continue;
                // cabeçalho achado: corretor à esquerda; "META MÊS" na mesma linha
                $jm = null;
                foreach ($l as $jj => $cc) if ($jj > $j && PcDados::chave((string)$cc) === 'meta mes') { $jm = $jj; break; }
                $out = [];
                for ($r = $i + 1; $r < count($linhas); $r++) {
                    $nome = trim((string)($linhas[$r][$j - 1] ?? ''));
                    if ($nome === '') { if ($out) break; continue; }
                    $anual = self::dinheiro((string)($linhas[$r][$j] ?? ''));
                    if ($anual === null) continue;
                    $out[PcDados::chave($nome)] = ['nome' => PcDados::nomeBonito($nome), 'anual' => $anual, 'mes' => $jm !== null ? self::dinheiro((string)($linhas[$r][$jm] ?? '')) : $anual / 12];
                }
                return $out;
            }
        }
        return [];
    }

    /* ---------------- conversões do texto da planilha ---------------- */

    public static function dinheiro(string $s): ?float
    {
        $s = trim(str_replace(['R$', ' ', "\u{a0}"], '', $s));
        if ($s === '' || $s === '-') return null;
        $neg = str_starts_with($s, '-') || str_starts_with($s, '(');
        $s = trim($s, '-()');
        if (preg_match('/^\d{1,3}(\.\d{3})*(,\d+)?$/', $s) || preg_match('/^\d+,\d+$/', $s)) $s = str_replace(['.', ','], ['', '.'], $s);
        elseif (preg_match('/^\d{1,3}(,\d{3})*(\.\d+)?$/', $s)) $s = str_replace(',', '', $s);
        if (!is_numeric($s)) return null;
        return ($neg ? -1 : 1) * (float)$s;
    }
    public static function pct(string $s): ?float
    {
        $s = trim($s); if ($s === '') return null;
        $temPct = str_contains($s, '%');
        $v = self::dinheiro(str_replace('%', '', $s));
        if ($v === null) return null;
        return $temPct || $v > 1 ? $v / 100 : $v;
    }
    public static function inteiro(string $s): ?int { return preg_match('/\d+/', $s, $m) ? (int)$m[0] : null; }
    public static function data(string $s): ?string
    {
        $s = trim($s);
        if (preg_match('~^(\d{1,2})/(\d{1,2})/(\d{2,4})~', $s, $m)) {
            $y = (int)$m[3]; if ($y < 100) $y += 2000;
            return checkdate((int)$m[2], (int)$m[1], $y) ? sprintf('%04d-%02d-%02d', $y, $m[2], $m[1]) : null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m)) return "$m[1]-$m[2]-$m[3]";
        // "10/jan./26" (formato da planilha VENDAS CAMARGO)
        if (preg_match('~^(\d{1,2})[/ -]([a-zç]{3})\.?[/ -](\d{2,4})~iu', $s, $m)) {
            $mes = array_search(mb_strtolower($m[2]), ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'], true);
            $y = (int)$m[3]; if ($y < 100) $y += 2000;
            if ($mes !== false && checkdate($mes + 1, (int)$m[1], $y)) return sprintf('%04d-%02d-%02d', $y, $mes + 1, $m[1]);
        }
        return null;
    }
    /** venda que não conta no VGV (caiu, distrato, cancelada) */
    public static function caiu(string $status): bool
    {
        $s = PcDados::chave($status);
        return (bool)preg_match('/\b(caid|caiu|distrat|cancel|desist)/', $s);
    }
    private static function separar(string $s): array
    {
        $s = PcDados::nomeBonito($s);
        $p = preg_split('/\s+e\s+|\s*[,;\/&]\s*/iu', $s) ?: [];
        return array_values(array_filter(array_map('trim', $p)));
    }
}
