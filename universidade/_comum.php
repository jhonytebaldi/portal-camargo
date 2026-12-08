<?php
/* =====================================================================
   universidade/_comum.php — acesso, regras e utilitários da Universidade Camargo.

   Nível 1: ferramenta 'universidade' (user_tools).
   Nível 2: áreas liberadas no admin (uc_user_areas), com dois níveis:
            'ver'    — assiste, lê, faz prova;
            'editar' — além disso cria/edita processos, sobe vídeos, monta provas
                       e acompanha o painel de treinamento da área.
            A permissão numa área vale para as subáreas. Admin edita tudo.
   Vídeos e documentos ficam FORA da web (uc_data_dir) e só saem por midia.php,
   que confere a permissão a cada pedido.
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/../lib/layout.php';
require_once __DIR__ . '/../admin/comum.php';     // csrf_token() / csrf_check()
require_once __DIR__ . '/schema.php';

const UC_PCT_VIDEO = 90;          // % realmente assistido para o vídeo contar como concluído
const UC_TRECHO = 5;              // segundos por trecho do mapa de progresso
const UC_MAX_ARQUIVO = 2147483648; // 2 GB por arquivo (o envio é feito em partes)
const UC_MIMES_VIDEO = ['mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm'];
const UC_MIMES_DOC = ['pdf' => 'application/pdf', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xls' => 'application/vnd.ms-excel',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'doc' => 'application/msword', 'csv' => 'text/csv', 'txt' => 'text/plain',
    'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
    'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'zip' => 'application/zip'];

function uc_agora(): string { return date('Y-m-d H:i:s'); }

/** Pasta de dados do módulo (fora da web). */
function uc_data_dir(): string
{
    portal_load_config();
    $dir = defined('UC_DATA_DIR') ? UC_DATA_DIR : dirname(__DIR__, 2) . '/universidade-dados';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    if (!is_dir($dir) || !is_writable($dir)) {
        $dir = __DIR__ . '/dados';       // último recurso: dentro do módulo, fechado por .htaccess
        if (!is_dir($dir)) { @mkdir($dir, 0750, true); @file_put_contents($dir . '/.htaccess', "Require all denied\n"); }
    }
    return $dir;
}

function uc_json(array $x, int $http = 200): void
{
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($x, JSON_UNESCAPED_UNICODE);
    exit;
}

/* ------------------------------------------------------------------ configuração e automação */

function uc_cfg(string $k, string $padrao = ''): string
{
    try { $st = db()->prepare('SELECT v FROM uc_config WHERE k=?'); $st->execute([$k]); $v = $st->fetchColumn(); return $v === false ? $padrao : (string)$v; }
    catch (Throwable $e) { return $padrao; }
}

function uc_cfg_gravar(string $k, string $v): void
{
    db()->prepare('INSERT INTO uc_config (k,v,atualizado_em) VALUES (?,?,?) ON DUPLICATE KEY UPDATE v=VALUES(v), atualizado_em=VALUES(atualizado_em)')->execute([$k, $v, uc_agora()]);
}

/** O processamento automático está ligado? (existe uma chave de serviço gerada) */
function uc_automacao_ligada(): bool
{
    static $c = null;
    return $c ??= (uc_cfg('api_token_hash') !== '' || (defined('UC_TOKEN') && UC_TOKEN !== ''));
}

/** Chave de serviço do processamento: config.php (UC_TOKEN) ou gerada pelo admin (uc_config). */
function uc_token_valido(string $tok): bool
{
    if (strlen($tok) < 32) return false;
    if (defined('UC_TOKEN') && UC_TOKEN !== '' && hash_equals(UC_TOKEN, $tok)) return true;
    $hash = uc_cfg('api_token_hash');
    return $hash !== '' && hash_equals($hash, hash('sha256', $tok));
}

const UC_PROC = ['fila' => 'Na fila do processamento automático', 'processando' => 'Em processamento', 'pronto' => 'Processado', 'erro' => 'O processamento falhou'];

/** Itens que quem só treina ainda não pode ver: vídeo na fila/processando e IT em rascunho. */
function uc_item_oculto(array $it): bool
{
    return (int)($it['rascunho'] ?? 0) === 1 || in_array($it['proc_estado'] ?? '', ['fila', 'processando'], true);
}

/* ------------------------------------------------------------------ áreas e permissões */

/** Todas as áreas ativas: [id => linha], já em ordem. */
function uc_areas(): array
{
    static $c = null;
    if ($c !== null) return $c;
    $c = [];
    foreach (db()->query('SELECT * FROM uc_areas WHERE ativo=1 ORDER BY ordem, nome')->fetchAll() as $a) $c[(int)$a['id']] = $a;
    return $c;
}

/** "Administrativo › Financeiro" */
function uc_caminho_area(int $id): string
{
    $areas = uc_areas(); $p = []; $n = 0;
    while ($id && isset($areas[$id]) && $n++ < 6) { array_unshift($p, $areas[$id]['nome']); $id = (int)$areas[$id]['parent_id']; }
    return implode(' › ', $p);
}

/** Nível do usuário na área: 'editar', 'ver' ou null. Herda das áreas acima. */
function uc_nivel(array $u, int $areaId): ?string
{
    if (is_admin($u)) return 'editar';
    static $perm = [];
    $uid = (int)$u['id'];
    if (!isset($perm[$uid])) {
        $st = db()->prepare('SELECT area_id, nivel FROM uc_user_areas WHERE user_id=?'); $st->execute([$uid]);
        $perm[$uid] = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    $areas = uc_areas(); $melhor = null; $n = 0;
    while ($areaId && isset($areas[$areaId]) && $n++ < 6) {
        $nv = $perm[$uid][$areaId] ?? null;
        if ($nv === 'editar') return 'editar';
        if ($nv === 'ver') $melhor = 'ver';
        $areaId = (int)$areas[$areaId]['parent_id'];
    }
    return $melhor;
}

function uc_edita(array $u, int $areaId): bool { return uc_nivel($u, $areaId) === 'editar'; }

/** Ids das áreas que o usuário enxerga (com ao menos 'ver'). */
function uc_areas_visiveis(array $u): array
{
    $ids = [];
    foreach (uc_areas() as $id => $a) if (uc_nivel($u, $id) !== null) $ids[] = $id;
    return $ids;
}

/** O usuário edita alguma área? (mostra os atalhos de edição e o painel) */
function uc_edita_alguma(array $u): bool
{
    foreach (uc_areas() as $id => $a) if (uc_edita($u, $id)) return true;
    return false;
}

function uc_processo(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM uc_processos WHERE id=?'); $st->execute([$id]);
    return $st->fetch() ?: null;
}

/**
 * Guarda de página: exige a ferramenta, o processo e a permissão na área dele.
 * Rascunho só aparece para quem edita. Retorna [usuario, processo, podeEditar].
 */
function uc_guard_processo(int $id, bool $exigeEditar = false, bool $json = false): array
{
    $u = require_tool('universidade');
    $p = uc_processo($id);
    $nivel = $p ? uc_nivel($u, (int)$p['area_id']) : null;
    $ok = $p && $nivel !== null && (!$exigeEditar || $nivel === 'editar') && ($p['status'] === 'publicado' || $nivel === 'editar');
    if (!$ok) {
        if ($json) uc_json(['ok' => false, 'msg' => 'Você não tem acesso a este processo.'], 403);
        http_response_code($p ? 403 : 404);
        exit($p ? 'Você não tem acesso a este processo.' : 'Processo não encontrado.');
    }
    return [$u, $p, $nivel === 'editar'];
}

function uc_item(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM uc_itens WHERE id=?'); $st->execute([$id]);
    return $st->fetch() ?: null;
}

function uc_itens(int $processoId): array
{
    $st = db()->prepare('SELECT * FROM uc_itens WHERE processo_id=? ORDER BY ordem, id'); $st->execute([$processoId]);
    return $st->fetchAll();
}

/* ------------------------------------------------------------------ tempo, capítulos, legendas */

/** "1:02:03", "02:03", "02:03.500" ou "02:03,500" → segundos */
function uc_seg(string $t): float
{
    $t = str_replace(',', '.', trim($t)); $s = 0.0;
    foreach (explode(':', $t) as $parte) $s = $s * 60 + (float)$parte;
    return $s;
}

function uc_tempo(float $s): string
{
    $s = (int)floor(max(0, $s));
    return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
}

/** Capítulos do vídeo: uma linha por capítulo, "mm:ss Título". */
function uc_capitulos(?string $corpo): array
{
    $caps = [];
    foreach (preg_split('/\R/', (string)$corpo) as $l) {
        if (preg_match('/^\s*((?:\d{1,2}:)?\d{1,2}:\d{2})\s*[-–—]?\s*(.+)$/u', $l, $m)) $caps[] = ['t' => uc_seg($m[1]), 'titulo' => trim($m[2])];
    }
    usort($caps, fn($a, $b) => $a['t'] <=> $b['t']);
    return $caps;
}

/** Lê uma legenda .vtt ou .srt e devolve [[ini, fim, texto], ...]. */
function uc_ler_legenda(string $txt): array
{
    $txt = preg_replace('/^\xEF\xBB\xBF/', '', $txt);
    if (!mb_check_encoding($txt, 'UTF-8')) $txt = mb_convert_encoding($txt, 'UTF-8', 'Windows-1252');
    $falas = [];
    foreach (preg_split('/\R{2,}/', trim(str_replace("\r\n", "\n", $txt))) as $bloco) {
        $linhas = array_values(array_filter(array_map('trim', explode("\n", $bloco)), fn($l) => $l !== ''));
        foreach ($linhas as $i => $l) {
            if (preg_match('/^((?:\d+:)?\d{1,2}:\d{2}[.,]\d{1,3})\s*-->\s*((?:\d+:)?\d{1,2}:\d{2}[.,]\d{1,3})/', $l, $m)) {
                $fala = trim(preg_replace('/\s+/u', ' ', strip_tags(implode(' ', array_slice($linhas, $i + 1)))));
                if ($fala !== '') $falas[] = [uc_seg($m[1]), uc_seg($m[2]), mb_substr($fala, 0, 600)];
                break;
            }
        }
    }
    return $falas;
}

/* ------------------------------------------------------------------ texto com marcação (POP e IT) */

/** Só aceita endereços seguros em links e imagens. */
function uc_url_ok(string $url): bool
{
    return (bool)preg_match('~^(https?://|/(?!/)|midia\.php\?|processo\.php\?|mailto:)~i', $url);
}

function uc_md_inline(string $s): string
{
    $s = h($s);
    $s = preg_replace_callback('/`([^`]+)`/', fn($m) => '<code>' . $m[1] . '</code>', $s);
    $s = preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)\)/', function ($m) {
        $url = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
        return uc_url_ok($url) ? '<img class="uc-img" loading="lazy" alt="' . $m[1] . '" src="' . h($url) . '">' : $m[0];
    }, $s);
    $s = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', function ($m) {
        $url = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
        if (!uc_url_ok($url)) return $m[0];
        $fora = (bool)preg_match('~^https?://~i', $url);
        return '<a href="' . h($url) . '"' . ($fora ? ' target="_blank" rel="noopener noreferrer"' : '') . '>' . $m[1] . '</a>';
    }, $s);
    $s = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $s);
    $s = preg_replace('/(?<![*\w])\*(?!\s)(.+?)(?<!\s)\*(?![*\w])/s', '<em>$1</em>', $s);
    return $s;
}

/**
 * Marcação simples → HTML seguro. Aceita: # títulos, listas (- e 1.), **negrito**, *itálico*, `código`,
 * [links](url), ![imagens](midia.php?i=N), tabelas com |, > avisos e --- separador.
 */
function uc_md(?string $txt): string
{
    $linhas = preg_split('/\R/', (string)$txt);
    $out = ''; $para = []; $lista = null; $tabela = [];
    $fechaPara = function () use (&$out, &$para) { if ($para) { $out .= '<p>' . uc_md_inline(implode("\n", $para)) . '</p>'; $para = []; } };
    $fechaLista = function () use (&$out, &$lista) { if ($lista) { $out .= "</$lista>"; $lista = null; } };
    $fechaTabela = function () use (&$out, &$tabela) {
        if (!$tabela) return;
        $celulas = fn(string $l) => array_map('trim', explode('|', trim(trim($l), '|')));
        $out .= '<div class="uc-tbl"><table class="grid">';
        $temCab = isset($tabela[1]) && preg_match('/^\s*\|?[\s:|-]+\|?\s*$/', $tabela[1]) && str_contains($tabela[1], '-');
        foreach ($tabela as $i => $l) {
            if ($temCab && $i === 1) continue;
            $tag = ($temCab && $i === 0) ? 'th' : 'td';
            $out .= '<tr>'; foreach ($celulas($l) as $c) $out .= "<$tag>" . uc_md_inline($c) . "</$tag>"; $out .= '</tr>';
        }
        $out .= '</table></div>'; $tabela = [];
    };
    foreach ($linhas as $l) {
        if (preg_match('/^\s*\|.*\|\s*$/', $l)) { $fechaPara(); $fechaLista(); $tabela[] = $l; continue; }
        $fechaTabela();
        if (trim($l) === '') { $fechaPara(); $fechaLista(); continue; }
        if (preg_match('/^(#{1,3})\s+(.+)$/', $l, $m)) { $fechaPara(); $fechaLista(); $n = strlen($m[1]) + 1; $out .= "<h$n>" . uc_md_inline($m[2]) . "</h$n>"; continue; }
        if (preg_match('/^\s*(-{3,}|\*{3,})\s*$/', $l)) { $fechaPara(); $fechaLista(); $out .= '<hr>'; continue; }
        if (preg_match('/^\s*>\s?(.*)$/', $l, $m)) { $fechaPara(); $fechaLista(); $out .= '<div class="uc-nota">' . uc_md_inline($m[1]) . '</div>'; continue; }
        if (preg_match('/^\s*([-*•]|\d+[.)])\s+(.+)$/', $l, $m)) {
            $fechaPara(); $tipo = ctype_digit($m[1][0]) ? 'ol' : 'ul';
            if ($lista !== $tipo) { $fechaLista(); $out .= "<$tipo>"; $lista = $tipo; }
            $out .= '<li>' . uc_md_inline($m[2]) . '</li>'; continue;
        }
        $fechaLista(); $para[] = $l;
    }
    $fechaPara(); $fechaLista(); $fechaTabela();
    return '<div class="uc-texto">' . str_replace("\n", '<br>', $out) . '</div>';
}

/* ------------------------------------------------------------------ situação do treinamento */

/**
 * Situação de cada usuário em cada processo, em lote.
 * Devolve [user_id][processo_id] => [
 *   'estado' => 'nao' | 'andamento' | 'certificado' | 'reciclar',
 *   'pct' => 0..100, 'video' => 0..100 (média dos obrigatórios), 'ciencia' => bool, 'prova' => bool, 'nota' => ?int,
 *   'tentativas' => int, 'pratica' => bool, 'passos' => [['nome', feito(bool), detalhe], ...] ]
 */
function uc_situacao(array $processos, array $userIds): array
{
    $res = [];
    $pids = array_values(array_unique(array_map(fn($p) => (int)$p['id'], $processos)));
    $uids = array_values(array_unique(array_map('intval', $userIds)));
    if (!$pids || !$uids) return $res;
    $pdo = db();
    $inP = implode(',', $pids); $inU = implode(',', $uids);

    $videos = [];      // [pid] => [item_id, ...] obrigatórios
    foreach ($pdo->query("SELECT id, processo_id FROM uc_itens WHERE tipo='video' AND obrigatorio=1 AND proc_estado NOT IN ('fila','processando') AND processo_id IN ($inP)") as $r) $videos[(int)$r['processo_id']][] = (int)$r['id'];
    $temQuestao = $pdo->query("SELECT processo_id, COUNT(*) FROM uc_questoes WHERE ativo=1 AND processo_id IN ($inP) GROUP BY processo_id")->fetchAll(PDO::FETCH_KEY_PAIR);
    $prog = [];        // [uid][item] => pct
    $itens = array_merge([0], ...array_values($videos));
    foreach ($pdo->query("SELECT user_id, item_id, pct FROM uc_progresso WHERE user_id IN ($inU) AND item_id IN (" . implode(',', $itens) . ")") as $r) $prog[(int)$r['user_id']][(int)$r['item_id']] = (int)$r['pct'];
    $cien = [];        // [uid][pid] => maior versão com ciência
    foreach ($pdo->query("SELECT user_id, processo_id, MAX(versao) v FROM uc_ciencias WHERE user_id IN ($inU) AND processo_id IN ($inP) GROUP BY user_id, processo_id") as $r) $cien[(int)$r['user_id']][(int)$r['processo_id']] = (int)$r['v'];
    $tent = [];        // [uid][pid] => ['n' => tentativas na versão atual, 'nota' => melhor nota na versão atual, 'ok' => aprovado na atual, 'antiga' => aprovado em versão anterior]
    foreach ($pdo->query("SELECT t.user_id, t.processo_id, t.versao, t.nota, t.aprovado, p.versao atual FROM uc_tentativas t JOIN uc_processos p ON p.id=t.processo_id
                          WHERE t.user_id IN ($inU) AND t.processo_id IN ($inP)") as $r) {
        $t = &$tent[(int)$r['user_id']][(int)$r['processo_id']];
        $t ??= ['n' => 0, 'nota' => null, 'ok' => false, 'antiga' => false];
        if ((int)$r['versao'] === (int)$r['atual']) { $t['n']++; $t['nota'] = max((int)$r['nota'], (int)($t['nota'] ?? 0)); if ($r['aprovado']) $t['ok'] = true; }
        elseif ($r['aprovado']) $t['antiga'] = true;
        unset($t);
    }
    $prat = [];        // [uid][pid] => [versao => aprovado]
    foreach ($pdo->query("SELECT user_id, processo_id, versao, aprovado FROM uc_praticas WHERE user_id IN ($inU) AND processo_id IN ($inP)") as $r) $prat[(int)$r['user_id']][(int)$r['processo_id']][(int)$r['versao']] = (bool)$r['aprovado'];

    foreach ($uids as $uid) foreach ($processos as $p) {
        $pid = (int)$p['id']; $ver = (int)$p['versao'];
        $passos = []; $soma = 0.0;
        $vs = $videos[$pid] ?? [];
        $vPct = 100;
        if ($vs) {
            $vistos = 0; $acum = 0;
            foreach ($vs as $iid) { $x = $prog[$uid][$iid] ?? 0; $acum += min(100, $x); if ($x >= UC_PCT_VIDEO) $vistos++; }
            $vPct = (int)round($acum / count($vs));
            $feito = $vistos === count($vs);
            $passos[] = ['Assistir aos vídeos', $feito, $vistos . ' de ' . count($vs) . ' · ' . $vPct . '%'];
            $soma += $feito ? 1 : min(0.99, $vPct / 100);
        }
        $temPop = trim((string)($p['pop'] ?? '')) !== '';
        $cOk = ($cien[$uid][$pid] ?? 0) === $ver;
        if ($temPop) { $passos[] = ['Ler o POP e dar ciência', $cOk, $cOk ? 'versão ' . $ver : (($cien[$uid][$pid] ?? 0) ? 'ciência dada na versão ' . $cien[$uid][$pid] : '')]; $soma += $cOk ? 1 : 0; }
        $t = $tent[$uid][$pid] ?? ['n' => 0, 'nota' => null, 'ok' => false, 'antiga' => false];
        $temProva = !empty($temQuestao[$pid]);
        if ($temProva) { $passos[] = ['Passar na prova (mínimo ' . (int)$p['nota_minima'] . '%)', $t['ok'], $t['n'] ? 'melhor nota ' . $t['nota'] . '% em ' . $t['n'] . ' tentativa' . ($t['n'] > 1 ? 's' : '') : '']; $soma += $t['ok'] ? 1 : 0; }
        $prOk = ($prat[$uid][$pid][$ver] ?? false) === true;
        if ($p['exige_pratica']) { $passos[] = ['Prática assistida', $prOk, isset($prat[$uid][$pid][$ver]) && !$prOk ? 'precisa refazer' : '']; $soma += $prOk ? 1 : 0; }

        $n = count($passos);
        $feitos = count(array_filter($passos, fn($x) => $x[1]));
        $jaFoi = ($cien[$uid][$pid] ?? 0) > 0 && ($cien[$uid][$pid] ?? 0) < $ver || $t['antiga'] || array_filter(array_diff_key($prat[$uid][$pid] ?? [], [$ver => 1]));
        $estado = $n === 0 ? 'nao' : ($feitos === $n ? 'certificado' : ($jaFoi ? 'reciclar' : ($soma > 0 ? 'andamento' : 'nao')));
        $res[$uid][$pid] = ['estado' => $estado, 'pct' => $n ? (int)floor($soma / $n * 100) : 0, 'video' => $vPct, 'ciencia' => $cOk, 'prova' => $t['ok'], 'nota' => $t['nota'],
            'tentativas' => $t['n'], 'pratica' => $prOk, 'tem_prova' => $temProva, 'passos' => $passos];
    }
    return $res;
}

const UC_ESTADOS = ['nao' => 'Não iniciado', 'andamento' => 'Em andamento', 'certificado' => 'Concluído', 'reciclar' => 'Refazer (processo mudou)'];

/* ------------------------------------------------------------------ casco das páginas */

function uc_css(): string
{
    $f = __DIR__ . '/uc.css';
    return '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@500;700&family=Ubuntu:wght@400;500;700&display=swap" rel="stylesheet">'
         . '<link rel="stylesheet" href="/universidade/uc.css?v=' . (@filemtime($f) ?: 1) . '">';
}

function uc_js(string $arq): string
{
    return '<script src="/universidade/' . $arq . '?v=' . (@filemtime(__DIR__ . '/' . $arq) ?: 1) . '"></script>';
}

/** Abre a página: cabeçalho do portal + faixa azul do módulo com trilha, título e busca. */
function uc_abrir(array $u, string $titulo, string $sub = '', array $trilha = [], string $acoes = '', string $q = ''): void
{
    portal_header($titulo . ' · Universidade', $u);
    echo uc_css();
    echo '<meta name="csrf" content="' . h(csrf_token()) . '">';
    echo '<div class="uc-top"><div class="uc-top-txt"><div class="uc-trilha"><a href="/universidade/">Universidade Camargo</a>';
    foreach ($trilha as $rot => $url) echo ' › ' . ($url ? '<a href="' . h($url) . '">' . h((string)$rot) . '</a>' : '<b>' . h((string)$rot) . '</b>');
    echo '</div><h1 class="home-titulo">' . h($titulo) . '</h1>' . ($sub !== '' ? '<p class="home-sub">' . h($sub) . '</p>' : '') . '</div>';
    echo '<div class="uc-top-acoes"><form class="uc-busca" action="/universidade/busca.php" method="get" role="search">'
       . '<input type="search" name="q" value="' . h($q) . '" placeholder="Buscar em processos, instruções e vídeos" aria-label="Buscar na Universidade"><button class="btn" type="submit">Buscar</button></form>'
       . ($acoes !== '' ? '<div class="uc-acoes">' . $acoes . '</div>' : '') . '</div></div>';
}

function uc_fechar(): void { portal_footer(); }

function uc_selo(string $estado): string
{
    return '<span class="uc-selo uc-' . h($estado) . '">' . h(UC_ESTADOS[$estado] ?? $estado) . '</span>';
}

function uc_bytes(int $b): string
{
    return $b >= 1073741824 ? number_format($b / 1073741824, 1, ',', '.') . ' GB' : ($b >= 1048576 ? number_format($b / 1048576, 0, ',', '.') . ' MB' : max(1, (int)round($b / 1024)) . ' KB');
}

/** "8M" / "2G" do php.ini em bytes */
function uc_ini_bytes(string $v): int
{
    $v = trim($v); if ($v === '' || $v === '0' || $v === '-1') return PHP_INT_MAX;
    $n = (float)$v; $un = strtolower(substr($v, -1));
    return (int)($n * ($un === 'g' ? 1073741824 : ($un === 'm' ? 1048576 : ($un === 'k' ? 1024 : 1))));
}

/** Tamanho de cada parte do envio: cabe com folga nos limites do PHP deste servidor (entre 512 KB e 8 MB). */
function uc_tamanho_parte(): int
{
    $lim = min(uc_ini_bytes((string)ini_get('upload_max_filesize')), uc_ini_bytes((string)ini_get('post_max_size')) - 131072);
    return (int)max(524288, min(8388608, (int)floor($lim * 0.9)));
}
