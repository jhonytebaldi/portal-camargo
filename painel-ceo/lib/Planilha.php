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
    public const ID_2025 = '1Ds9-ZomaAhllRJQsFmWfWozzcxCFERHZ5ESoxj-lpfc';   // RELATÓRIO VENDAS 2025
    public const ANO_PRINCIPAL = 2026;                                       // ano da planilha principal
    private static ?array $dados2025 = null;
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
    /** '' = histórico 2025 desligado */
    public static function id2025(): string { $v = self::cfg('vendas_2025_id'); return $v === null ? self::ID_2025 : (string)$v; }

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
        return self::$dados = self::ler(self::arqCache(), fn() => self::baixar(), $forcar);
    }

    /** planilha RELATÓRIO VENDAS 2025 (layout antigo), mesmo esquema de cache */
    public static function dados2025(bool $forcar = false): ?array
    {
        if (self::$dados2025 !== null && !$forcar) return self::$dados2025;
        if (self::id2025() === '') return self::$dados2025 = null;
        return self::$dados2025 = self::ler(dirname(self::arqCache()) . '/planilha-vendas-2025.json', function () {
            $j = self::ponte(['id' => self::id2025(), 'abas' => self::ABA_VENDAS]);
            if (empty($j['abas'][self::ABA_VENDAS])) throw new RuntimeException('a aba "' . self::ABA_VENDAS . '" não foi encontrada na planilha de 2025');
            return $j;
        }, $forcar);
    }

    private static function ler(string $f, callable $baixar, bool $forcar): ?array
    {
        if (!self::configurada()) return null;
        if (!$forcar && is_file($f) && time() - filemtime($f) < self::CACHE_SEG) {
            $j = json_decode((string)file_get_contents($f), true);
            if (is_array($j)) return $j;
        }
        try {
            $j = $baixar();
            @file_put_contents($f, json_encode($j, JSON_UNESCAPED_UNICODE));
            return $j;
        } catch (Throwable $e) {
            self::$erro = $e->getMessage();
            $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
            return is_array($j) ? $j : null;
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

    /** colunas da RELATÓRIO VENDAS 2025: cada linha é a cota de uma EQUIPE (parceria entre equipes = uma
        linha em cada bloco, com metade do VGV); a 1ª coluna, sem título, é o mês da venda */
    public const COLUNAS_2025 = [
        'data' => ['data da proposta', 0], 'corretor1' => ['corretor', 0], 'corretor2' => ['corretor', 1],
        'construtora' => ['constr', 0], 'captador' => ['capta', 0], 'bairro' => ['bairro', 0],
        'imovel' => ['imovel', 0], 'categoria' => ['categ', 0], 'tipo' => ['tipo', 0], 'cliente' => ['client', 0],
        'vgv' => ['=vgv', 0], 'status' => ['status', 0], 'obs' => ['obs', 0], 'parceria' => ['parceria', 0],
        'data_lead' => ['data que chegou', 0], 'profissao' => ['ativ', 0], 'bairro_origem' => ['bairro', 1],
        'estado_civil' => ['estado', 0], 'possui' => ['possui', 0], 'animal' => ['anima', 0],
        'nascimento' => ['data de nascimento', 0], 'canal' => ['canal', 0],
    ];
    public const MESES = ['janeiro' => 1, 'fevereiro' => 2, 'marco' => 3, 'abril' => 4, 'maio' => 5, 'junho' => 6, 'julho' => 7, 'agosto' => 8, 'setembro' => 9, 'outubro' => 10, 'novembro' => 11, 'dezembro' => 12];

    /** mapeia cabeçalho → índice de coluna. [campo => índice|null] + 'linha' do cabeçalho */
    public static function mapa(array $linhas, array $colunas = self::COLUNAS): array
    {
        $hi = null;
        foreach (array_slice($linhas, 0, 10, true) as $i => $l) {
            $n = array_map(fn($c) => PcDados::chave((string)$c), $l);
            if (in_array('bairro', $n, true) && count(array_filter($n, fn($c) => str_starts_with($c, 'client'))) > 0) { $hi = $i; break; }
        }
        if ($hi === null) return ['linha' => null];
        $cab = array_map(fn($c) => PcDados::chave((string)$c), $linhas[$hi]);
        $out = ['linha' => $hi, 'cabecalhos' => $linhas[$hi]];
        foreach ($colunas as $campo => [$pref, $nth]) {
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

    /** vendas das planilhas (2026 + histórico 2025), normalizadas no formato de PcDados */
    public static function vendas(): array
    {
        $v26 = self::vendas2026();
        $v25 = self::vendas2025();
        if (!$v25) return $v26;
        // venda que passou de uma planilha para a outra (proposta em dez/25, assinada em jan/26):
        // fica a da planilha nova. Só compara com as linhas da planilha nova que têm proposta do ano
        // anterior, para não confundir clientes diferentes com sobrenome comum e valor parecido.
        $viradas = array_filter($v26, fn($b) => !empty($b['virada']));
        $v25 = array_values(array_filter($v25, function ($a) use ($viradas) {
            foreach ($viradas as $b) if (self::mesmaVenda($a, $b)) return false;
            return true;
        }));
        return array_merge($v26, $v25);
    }

    private static function mesmaVenda(array $a, array $b): bool
    {
        if (PcDados::chave($a['cliente']) === '' || PcDados::chave($b['cliente']) === '') return false;
        $ta = array_filter(explode(' ', PcDados::chave($a['cliente'])), fn($t) => strlen($t) > 2);
        $tb = array_filter(explode(' ', PcDados::chave($b['cliente'])), fn($t) => strlen($t) > 2);
        if (count(array_intersect($ta, $tb)) < 2 && PcDados::chave($a['cliente']) !== PcDados::chave($b['cliente'])) return false;
        return $a['vgv'] > 0 && $b['vgv'] > 0 && abs($a['vgv'] - $b['vgv']) / max($a['vgv'], $b['vgv']) < .08;
    }

    /** RELATÓRIO VENDAS 2025: junta as linhas da mesma venda feita em parceria entre equipes */
    public static function vendas2025(): array
    {
        $linhas = self::dados2025()['abas'][self::ABA_VENDAS] ?? null;
        if (!is_array($linhas)) return [];
        $m = self::mapa($linhas, self::COLUNAS_2025);
        if ($m['linha'] === null) return [];
        $g = fn(array $l, string $c) => $m[$c] !== null ? trim((string)($l[$m[$c]] ?? '')) : '';
        $ano = 2025;
        $grupos = [];
        foreach (array_slice($linhas, $m['linha'] + 1, null, true) as $i => $l) {
            $cliente = $g($l, 'cliente');
            $vgv = (float)(self::dinheiro($g($l, 'vgv')) ?? 0);
            if ($cliente === '' && !$vgv) continue;
            $mes = self::MESES[PcDados::chave((string)($l[0] ?? ''))] ?? null;
            $d = self::data($g($l, 'data'));
            if ($d !== null && ((int)substr($d, 0, 4) !== $ano || ($mes && (int)substr($d, 5, 2) !== $mes))) $d = null;
            if ($d === null && $mes) $d = sprintf('%04d-%02d-01', $ano, $mes);
            $status = mb_strtoupper(trim($g($l, 'status')));
            $cors = array_values(array_unique(array_filter([PcDados::nomeBonito($g($l, 'corretor1')), PcDados::nomeBonito($g($l, 'corretor2'))])));
            $nasc = self::data($g($l, 'nascimento'));
            $v = [
                'id' => 'h' . ($i + 1), 'origem' => 'planilha 2025', 'linha' => $i + 1, 'data' => $d,
                'empresa' => '', 'status' => $status, 'caiu' => self::caiu($status), 'etapas' => null,
                'compradores' => array_map(fn($n) => ['nome' => $n, 'doc' => '', 'nascimento' => null], self::separar($cliente)),
                'cliente' => PcDados::nomeBonito($cliente),
                'construtora' => PcDados::nomeBonito($g($l, 'construtora')),
                'bairro' => PcDados::nomeBonito($g($l, 'bairro')), 'endereco' => '', 'unidade' => '', 'cod' => '',
                'status_imovel' => mb_strtoupper($g($l, 'tipo')), 'tipo' => PcDados::nomeBonito($g($l, 'imovel')),
                'categoria' => PcDados::nomeBonito($g($l, 'categoria')), 'data_assinatura' => null, 'data_lead' => self::data($g($l, 'data_lead')),
                'parceria' => $g($l, 'parceria'), 'contrato' => $vgv, 'vgv' => $vgv, 'bonus' => 0.0,
                'comissao' => 0.0, 'comissao_liquida' => null, 'corretores' => $cors, 'equipes' => [],
                'captadores' => array_values(array_filter([PcDados::nomeBonito($g($l, 'captador'))])),
                'distribuicao' => [], 'obs' => $g($l, 'obs'),
                'perfil' => [
                    'profissao' => PcDados::nomeBonito($g($l, 'profissao')), 'bairro_origem' => PcDados::nomeBonito($g($l, 'bairro_origem')),
                    'estado_civil' => PcDados::nomeBonito($g($l, 'estado_civil')), 'possui' => $g($l, 'possui'), 'animal' => $g($l, 'animal'),
                    'idade' => $nasc && $d ? PcDados::idade($nasc, $d) : null, 'canal' => PcDados::nomeBonito($g($l, 'canal')),
                ],
            ];
            // parceria entre equipes: a mesma venda aparece no bloco de cada equipe, cada uma com a sua cota
            $k = stripos($v['parceria'], 'sim') !== false ? 'p|' . PcDados::chave($cliente) . '|' . substr((string)$d, 0, 7) . '|' . ($v['caiu'] ? 1 : 0) : 'l' . $i;
            if (isset($grupos[$k])) {
                $a = &$grupos[$k];
                $a['vgv'] += $v['vgv']; $a['contrato'] += $v['contrato'];
                $a['corretores'] = array_values(array_unique(array_merge($a['corretores'], $v['corretores'])));
                $a['captadores'] = array_values(array_unique(array_merge($a['captadores'], $v['captadores'])));
                foreach ($v['perfil'] as $pk => $pv) if (empty($a['perfil'][$pk]) && $pv) $a['perfil'][$pk] = $pv;
                unset($a);
            } else {
                $grupos[$k] = $v;
            }
        }
        // 2ª passada: metade de parceria sem par porque o nome foi escrito diferente em cada bloco
        // (Gislaine Sergio × Gislene Sérgio): mesmo mês, mesmo VGV e um nome parecido
        $soltas = array_filter($grupos, fn($v, $k) => str_starts_with((string)$k, 'p|') && count($v['corretores']) <= 1 && stripos($v['parceria'], 'sim') !== false, ARRAY_FILTER_USE_BOTH);
        $usadas = [];
        foreach ($soltas as $k => $a) {
            if (isset($usadas[$k]) || !isset($grupos[$k])) continue;
            foreach ($soltas as $k2 => $b) {
                if ($k2 === $k || isset($usadas[$k2]) || !isset($grupos[$k2])) continue;
                if (substr((string)$a['data'], 0, 7) !== substr((string)$b['data'], 0, 7) || $a['caiu'] !== $b['caiu']) continue;
                if (abs($a['vgv'] - $b['vgv']) > 1 || $a['corretores'] === $b['corretores']) continue;
                if (!self::nomeParecido($a['cliente'], $b['cliente'])) continue;
                $grupos[$k]['vgv'] += $b['vgv']; $grupos[$k]['contrato'] += $b['contrato'];
                $grupos[$k]['corretores'] = array_values(array_unique(array_merge($a['corretores'], $b['corretores'])));
                foreach ($b['perfil'] as $pk => $pv) if (empty($grupos[$k]['perfil'][$pk]) && $pv) $grupos[$k]['perfil'][$pk] = $pv;
                unset($grupos[$k2]); $usadas[$k] = $usadas[$k2] = true;
                break;
            }
        }
        return array_values($grupos);
    }

    /** algum nome (5+ letras) igual ou com uma letra de diferença */
    private static function nomeParecido(string $a, string $b): bool
    {
        $ta = array_filter(explode(' ', PcDados::chave($a)), fn($t) => strlen($t) >= 5);
        $tb = array_filter(explode(' ', PcDados::chave($b)), fn($t) => strlen($t) >= 5);
        foreach ($ta as $t) foreach ($tb as $u) if ($t === $u || levenshtein($t, $u) <= 1) return true;
        return false;
    }

    /** VENDAS CAMARGO 2026 (planilha principal) */
    public static function vendas2026(): array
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
            // proposta de dezembro assinada em janeiro: é venda do ano da planilha
            $virada = $data !== null && (int)substr($data, 0, 4) < self::ANO_PRINCIPAL;
            if ($virada) {
                $ass = self::data($g($l, 'data_assinatura'));
                $data = $ass !== null && (int)substr($ass, 0, 4) === self::ANO_PRINCIPAL ? $ass : self::ANO_PRINCIPAL . '-01-01';
            }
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
                'parceria' => $g($l, 'parceria'), 'virada' => $virada,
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
    /** venda que não conta no VGV: caiu, distrato, cancelada, e também a que ainda é só PROPOSTA ou
        CONTRATO (a aba CLASSIFICAÇÃO de 2025 soma no VGV do ano só ASSINADO e PRÉ-CONTRATO) */
    public static function caiu(string $status): bool
    {
        $s = PcDados::chave($status);
        if ($s === 'contrato' || str_starts_with($s, 'proposta')) return true;
        return (bool)preg_match('/\b(caid|caiu|distrat|cancel|desist)/', $s);
    }
    private static function separar(string $s): array
    {
        $s = PcDados::nomeBonito($s);
        $p = preg_split('/\s+e\s+|\s*[,;\/&]\s*/iu', $s) ?: [];
        return array_values(array_filter(array_map('trim', $p)));
    }
}
