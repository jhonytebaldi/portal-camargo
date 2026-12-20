<?php
/* =====================================================================
   painel-ceo/_comum.php — casco do Painel do CEO (só visualização).
   Layout escolhido pelo Jhony em 19/12/2026: a visão geral (cockpit) é a
   home e o menu lateral leva ao detalhe de cada área. Cores e tipos da
   Área do Construtor (marca Camargo): marinho #2A4797, dourado #F2B705,
   Barlow Condensed nos títulos e Ubuntu no texto.

   Modo apresentação (para mostrar a construtoras): faturamento, comissões,
   bônus, caixa e nomes de clientes ficam ocultos atrás de um olho, e os
   rankings de outras construtoras somem. Liga/desliga pelo botão do topo
   (fica na sessão).
   ===================================================================== */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/auth.php';
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/lib/Periodo.php';
require_once __DIR__ . '/lib/Dados.php';
require_once __DIR__ . '/lib/Planilha.php';
$__venda = dirname(__DIR__) . '/capa-financeira/vendas/lib/Venda.php';
if (is_file($__venda)) require_once $__venda;

function pc_guard(): array
{
    require_login();
    pc_instalar_se_preciso();
    $u = require_tool('painel-ceo');
    if (isset($_GET['apresentar'])) {
        $_SESSION['pc_apresentar'] = $_GET['apresentar'] === '1';
        $q = $_GET; unset($q['apresentar']);
        header('Location: ' . strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?') . ($q ? '?' . http_build_query($q) : ''));
        exit;
    }
    return $u;
}

function pc_apresentando(): bool { return !empty($_SESSION['pc_apresentar']); }

/* ---------------- formatação ---------------- */

function pc_rs(float $v, bool $curto = true): string
{
    $neg = $v < 0; $a = abs($v);
    if ($curto && $a >= 1e6) $s = 'R$ ' . number_format($a / 1e6, $a >= 1e7 ? 1 : 2, ',', '.') . ' mi';
    elseif ($curto && $a >= 1e4) $s = 'R$ ' . number_format($a / 1e3, 0, ',', '.') . ' mil';
    else $s = 'R$ ' . number_format($a, $curto ? 0 : 2, ',', '.');
    return ($neg ? '− ' : '') . $s;
}

function pc_pct(?float $v, int $casas = 0): string { return $v === null ? '—' : number_format($v * 100, $casas, ',', '.') . '%'; }

/** variação "▲ 18% vs nov/26" já em HTML */
function pc_var(float $atual, float $antes, string $rotulo): string
{
    if ($antes <= 0) return $atual > 0 ? '<span class="var">sem base em ' . h($rotulo) . '</span>' : '<span class="var">—</span>';
    $d = ($atual - $antes) / $antes;
    $cls = $d >= 0 ? 'up' : 'down';
    return '<span class="var ' . $cls . '">' . ($d >= 0 ? '▲' : '▼') . ' ' . pc_pct(abs($d)) . ($rotulo !== '' ? ' vs ' . h($rotulo) : '') . '</span>';
}

/** valor sensível: no modo apresentação aparece oculto, com um olho para revelar */
function pc_sens(string $html): string
{
    if (!pc_apresentando()) return $html;
    return '<span class="sens" data-oculto="1"><span class="sv">' . $html . '</span><span class="sm" aria-hidden="true">••••••</span>'
         . '<button type="button" class="olho" aria-label="Revelar valor" aria-pressed="false">' . pc_icone('olho') . '</button></span>';
}

function pc_icone(string $n): string
{
    return match ($n) {
        'olho' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>',
        'pin' => '<svg width="18" height="23" viewBox="0 0 22 28" aria-hidden="true"><path d="M11 0C4.9 0 0 4.9 0 11c0 8.2 11 17 11 17s11-8.8 11-17C22 4.9 17.1 0 11 0z" fill="#F2B705"/><circle cx="11" cy="11" r="4.5" fill="#2A4797"/></svg>',
        default => '',
    };
}

/** link para uma tela do painel preservando o período */
function pc_url(string $tela, Periodo $p, array $extra = []): string
{
    $q = array_merge($p->query(), $extra);
    return '/painel-ceo/' . $tela . ($q ? '?' . http_build_query($q) : '');
}

/* ---------------- casco ---------------- */

function pc_header(string $titulo, string $ativo, Periodo $p, array $u, string $sub = ''): void
{
    $css = '/painel-ceo/assets/pc.css?v=' . (@filemtime(__DIR__ . '/assets/pc.css') ?: 1);
    $js = '/painel-ceo/assets/pc.js?v=' . (@filemtime(__DIR__ . '/assets/pc.js') ?: 1);
    $menu = [
        'index.php' => 'Visão geral',
        'vendas.php' => 'Vendas e VGV',
        'financeiro.php' => 'Financeiro',
        'corretores.php' => 'Corretores',
        'clientes.php' => 'Clientes e mercado',
    ];
    $ap = pc_apresentando();
    $q = $_GET; unset($q['apresentar']);
    $self = strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?');
    $toggle = $self . '?' . http_build_query($q + ['apresentar' => $ap ? '0' : '1']);
    ?><!DOCTYPE html>
<html lang="pt-BR"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= h($titulo) ?> · Painel do CEO</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@500;700&family=Ubuntu:wght@400;500;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= h($css) ?>">
<script src="<?= h($js) ?>" defer></script>
</head><body class="<?= $ap ? 'apresentando' : '' ?>">
<div class="pc">
  <aside class="lado">
    <a class="marca" href="<?= h(pc_url('index.php', $p)) ?>"><?= pc_icone('pin') ?><span>IMOBILIÁRIA CAMARGO<small>Painel do CEO</small></span></a>
    <nav class="menu" aria-label="Áreas do painel">
      <?php foreach ($menu as $arq => $nome): ?>
        <a href="<?= h(pc_url($arq, $p)) ?>"<?= $arq === $ativo ? ' aria-current="page"' : '' ?>><?= h($nome) ?></a>
      <?php endforeach; ?>
    </nav>
    <div class="lado-pe">
      <a class="btn-ap<?= $ap ? ' on' : '' ?>" href="<?= h($toggle) ?>"><?= pc_icone('olho') ?> <?= $ap ? 'Sair do modo apresentação' : 'Modo apresentação' ?></a>
      <p>Só visualização. <?= h($u['nome']) ?> · <?php if (is_admin($u)): ?><a href="<?= h(pc_url('configurar.php', $p)) ?>">planilha</a> · <?php endif; ?><a href="/">portal</a> · <a href="/logout.php">sair</a></p>
    </div>
  </aside>
  <div class="conteudo">
    <?php if ($ap): ?><div class="faixa-ap"><?= pc_icone('olho') ?> Modo apresentação: faturamento, comissões, caixa, nomes de clientes e outras construtoras estão ocultos. Clique no olho para revelar um valor.</div><?php endif; ?>
    <header class="topo">
      <div>
        <p class="kick"><?= h($p->rotulo) ?></p>
        <h1><?= h($titulo) ?></h1>
        <?php if ($sub !== ''): ?><p class="sub"><?= h($sub) ?></p><?php endif; ?>
      </div>
      <?php pc_seletor($p, $ativo); ?>
    </header>
    <main><?php
}

function pc_seletor(Periodo $p, string $tela): void
{
    $hoje = date('Y-m-d'); $y = (int)date('Y'); $m = (int)date('n');
    $base = (int)substr($p->de, 0, 4);
    $tri = intdiv((int)substr($p->de, 5, 2) - 1, 3) + 1;
    ?>
    <form class="seletor" method="get" action="/painel-ceo/<?= h($tela) ?>">
      <div class="seg" role="group" aria-label="Tipo de período">
        <a href="?<?= h(http_build_query(['p' => 'mes', 'ref' => $p->tipo === 'mes' ? $p->ref : sprintf('%04d-%02d', $y, $m)])) ?>" aria-pressed="<?= $p->tipo === 'mes' ? 'true' : 'false' ?>">Mês</a>
        <a href="?<?= h(http_build_query(['p' => 'tri', 'ref' => $base . '-' . ($p->tipo === 'tri' ? $tri : intdiv($m - 1, 3) + 1)])) ?>" aria-pressed="<?= $p->tipo === 'tri' ? 'true' : 'false' ?>">Trimestre</a>
        <a href="?<?= h(http_build_query(['p' => 'ano', 'ref' => (string)$base])) ?>" aria-pressed="<?= $p->tipo === 'ano' ? 'true' : 'false' ?>">Ano</a>
        <a href="?<?= h(http_build_query(['p' => 'custom', 'de' => $p->de, 'ate' => $p->ate])) ?>" aria-pressed="<?= $p->tipo === 'custom' ? 'true' : 'false' ?>">Personalizado</a>
      </div>
      <?php if ($p->tipo === 'mes'): ?>
        <input type="hidden" name="p" value="mes">
        <label class="vh" for="pc-ref">Mês</label>
        <input id="pc-ref" type="month" name="ref" value="<?= h($p->ref) ?>" max="<?= h(substr($hoje, 0, 7)) ?>">
      <?php elseif ($p->tipo === 'tri'): ?>
        <input type="hidden" name="p" value="tri">
        <label class="vh" for="pc-ref">Trimestre</label>
        <select id="pc-ref" name="ref">
          <?php for ($yy = $y; $yy >= $y - 3; $yy--) for ($t = 4; $t >= 1; $t--): if ($yy === $y && $t > intdiv($m - 1, 3) + 1) continue; ?>
            <option value="<?= $yy . '-' . $t ?>"<?= $p->ref === $yy . '-' . $t ? ' selected' : '' ?>><?= $t ?>º tri <?= $yy ?></option>
          <?php endfor; ?>
        </select>
      <?php elseif ($p->tipo === 'ano'): ?>
        <input type="hidden" name="p" value="ano">
        <label class="vh" for="pc-ref">Ano</label>
        <select id="pc-ref" name="ref"><?php for ($yy = $y; $yy >= $y - 5; $yy--): ?><option<?= (string)$yy === $p->ref ? ' selected' : '' ?>><?= $yy ?></option><?php endfor; ?></select>
      <?php else: ?>
        <input type="hidden" name="p" value="custom">
        <label class="vh" for="pc-de">De</label><input id="pc-de" type="date" name="de" value="<?= h($p->de) ?>">
        <label class="vh" for="pc-ate">Até</label><input id="pc-ate" type="date" name="ate" value="<?= h($p->ate) ?>">
      <?php endif; ?>
      <?php foreach (['corretor', 'construtora', 'q'] as $k) if (isset($_GET[$k])): ?><input type="hidden" name="<?= $k ?>" value="<?= h((string)$_GET[$k]) ?>"><?php endif; ?>
      <button class="btn" type="submit">Ver</button>
    </form>
    <?php
}

function pc_footer(): void
{
    ?></main>
    <footer class="rodape">Painel do CEO · Imobiliária Camargo · só visualização · dados das ferramentas do portal e do Omie</footer>
  </div>
</div>
</body></html><?php
}

/** cartão de indicador */
function pc_kpi(string $rotulo, string $valorHtml, string $notaHtml = '', string $cls = ''): string
{
    return '<div class="kpi ' . h($cls) . '"><div class="kr">' . h($rotulo) . '</div><div class="kv">' . $valorHtml . '</div>' . ($notaHtml !== '' ? '<div class="kn">' . $notaHtml . '</div>' : '') . '</div>';
}

/** gráfico de barras simples (HTML/CSS, acessível): $itens = [[rotulo, valor, destaque?]] */
function pc_barras(array $itens, string $titulo, ?float $meta = null): string
{
    $max = max(1.0, $meta ?? 0, ...array_map(fn($i) => (float)$i[1], $itens ?: [[0, 0]]));
    $h = '<div class="barras" role="img" aria-label="' . h($titulo) . '">';
    if ($meta) $h .= '<div class="meta" style="bottom:' . round($meta / $max * 100, 2) . '%"><span>meta</span></div>';
    foreach ($itens as $i) {
        $pct = round(((float)$i[1]) / $max * 100, 2);
        $h .= '<div class="col' . (!empty($i[2]) ? ' on' : '') . '"><div class="b" style="height:' . $pct . '%" title="' . h($i[0] . ': ' . pc_rs((float)$i[1])) . '"></div><span>' . h($i[0]) . '</span></div>';
    }
    return $h . '</div>';
}

/**
 * VGV mês a mês (opção B aprovada pelo Jhony em 20/12/2026): barra do ano com o valor dentro, anos anteriores
 * como linhas por cima, meta mensal tracejada em dourado e, no mês corrente, a projeção até o fim do mês
 * (parte mais clara da barra). Cada barra é um link para as vendas daquele mês.
 * $anos = [ano => [1..12 => vgv]] (o primeiro é o ano das barras); $links = [mês => url]
 */
function pc_grafico_vgv(array $anos, ?float $meta, array $proj, array $links, int $mesOn = 0): string
{
    $W = 780; $H = 300; $L = 50; $R = 8; $T = 24; $B = 30;
    $cw = ($W - $L - $R) / 12;
    $ano = array_key_first($anos); $barras = $anos[$ano];
    $todos = [$meta ?? 0];
    foreach ($anos as $s) $todos[] = max($s);
    foreach ($proj as $v) $todos[] = $v;
    $max = max(1.0, ...$todos) * 1.08;
    $passo = 1e7;
    foreach ([1e5, 2e5, 2.5e5, 5e5, 1e6, 2e6, 2.5e6, 5e6, 1e7, 2e7, 5e7] as $c) if ($max / $c <= 5) { $passo = $c; break; }
    $y = fn(float $v) => round($T + ($H - $T - $B) * (1 - $v / $max), 1);
    $mi = fn(float $v) => $v >= 1e6 ? number_format($v / 1e6, 1, ',', '.') : number_format($v / 1e3, 0, ',', '.') . ' mil';
    $cores = ['#9fb3e6', '#c9b27a', '#8fa0a8'];
    $o = '<svg class="grafico" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="' . h('VGV por mês em ' . $ano) . '">';
    for ($g = 0; $g <= $max; $g += $passo) {
        $o .= '<line x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $y($g) . '" y2="' . $y($g) . '" stroke="#e2e6f2"/>'
            . '<text x="' . ($L - 8) . '" y="' . ($y($g) + 4) . '" text-anchor="end" class="gx">' . ($g ? $mi($g) . ($g >= 1e6 ? ' mi' : '') : '0') . '</text>';
    }
    for ($m = 1; $m <= 12; $m++) {
        $x = $L + $cw * ($m - 1); $bw = $cw * .66; $bx = round($x + ($cw - $bw) / 2, 1); $v = (float)($barras[$m] ?? 0);
        $rot = Periodo::MES3[$m];
        $tit = ucfirst(Periodo::MESES[$m]) . " $ano: " . pc_rs($v);
        foreach (array_slice($anos, 1, null, true) as $a => $s) $tit .= " · $a: " . pc_rs((float)($s[$m] ?? 0));
        if (isset($proj[$m])) $tit .= ' · projeção do mês: ' . pc_rs($proj[$m]);
        $o .= isset($links[$m]) ? '<a href="' . h($links[$m]) . '" class="gb' . ($m === $mesOn ? ' on' : '') . '">' : '<g class="gb">';
        $o .= '<title>' . h($tit) . '</title><rect x="' . $x . '" y="' . $T . '" width="' . $cw . '" height="' . ($H - $T - $B) . '" fill="transparent"/>';
        if (isset($proj[$m]) && $proj[$m] > $v) $o .= '<rect x="' . $bx . '" y="' . $y($proj[$m]) . '" width="' . round($bw, 1) . '" height="' . round($y(0) - $y($proj[$m]), 1) . '" rx="4" class="gproj"/>';
        if ($v > 0) $o .= '<rect x="' . $bx . '" y="' . $y($v) . '" width="' . round($bw, 1) . '" height="' . round($y(0) - $y($v), 1) . '" rx="4" class="gbar"/>';
        if ($v > 0) {
            $dentro = $y(0) - $y($v) > 26;
            $o .= '<text x="' . round($bx + $bw / 2, 1) . '" y="' . ($dentro ? $y(0) - 9 : $y($v) - 7) . '" text-anchor="middle" class="gv' . ($dentro ? ' in' : '') . '">' . $mi($v) . '</text>';
        }
        $o .= '<text x="' . round($x + $cw / 2, 1) . '" y="' . ($H - 11) . '" text-anchor="middle" class="gm">' . h(strtoupper($rot)) . '</text>';
        $o .= isset($links[$m]) ? '</a>' : '</g>';
    }
    $i = 0;
    foreach (array_slice($anos, 1, null, true) as $a => $s) {
        $c = $cores[$i % 3]; $pts = [];
        for ($m = 1; $m <= 12; $m++) $pts[] = round($L + $cw * ($m - 1) + $cw / 2, 1) . ',' . $y((float)($s[$m] ?? 0));
        $o .= '<polyline points="' . implode(' ', $pts) . '" fill="none" stroke="' . $c . '" stroke-width="3"' . ($i ? ' stroke-dasharray="7 5"' : '') . ' pointer-events="none"/>';
        foreach ($pts as $pt) { [$px, $py] = explode(',', $pt); $o .= '<circle cx="' . $px . '" cy="' . $py . '" r="4.5" fill="#fff" stroke="' . $c . '" stroke-width="2.5" pointer-events="none"/>'; }
        $i++;
    }
    if ($meta) $o .= '<line x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $y($meta) . '" y2="' . $y($meta) . '" stroke="#f2b705" stroke-width="2.5" stroke-dasharray="9 6" pointer-events="none"/>';
    $o .= '</svg>';
    // legenda
    $lg = '<div class="gleg"><span><i style="background:var(--navy)"></i>' . $ano . '</span>';
    $i = 0;
    foreach (array_slice($anos, 1, null, true) as $a => $s) $lg .= '<span><i class="ln' . ($i ? ' tr' : '') . '" style="border-color:' . $cores[$i++ % 3] . '"></i>' . $a . '</span>';
    if ($meta) $lg .= '<span><i class="ln tr" style="border-color:var(--acc)"></i>meta mensal (' . pc_rs($meta) . ')</span>';
    if ($proj) $lg .= '<span><i style="background:#c9d5f3"></i>projeção do mês</span>';
    return $lg . '</div><div class="rolar"><div class="grafico-min">' . $o . '</div></div>';
}

/** barra horizontal de ranking */
function pc_hbar(string $nomeHtml, float $valor, float $max, string $direitaHtml): string
{
    $w = $max > 0 ? round($valor / $max * 100, 2) : 0;
    return '<div class="hb"><span class="hn">' . $nomeHtml . '</span><span class="ht"><span style="width:' . $w . '%"></span></span><span class="hv">' . $direitaHtml . '</span></div>';
}

/** ranking por VGV com barras: mostra os $n primeiros e um "ver todos" que abre o resto no próprio cartão */
function pc_ranking(array $g, int $n = 5, string $vazio = 'Sem vendas no período.'): string
{
    if (!$g) return '<p class="vazio">' . h($vazio) . '</p>';
    $mx = max(array_column($g, 'vgv')) ?: 1;
    $linha = fn($x) => pc_hbar(h($x['nome']), $x['vgv'], $mx, $x['n'] . ' · ' . pc_rs($x['vgv']));
    $o = implode('', array_map($linha, array_slice($g, 0, $n)));
    if (count($g) > $n) $o .= '<details class="todos"><summary><span class="ab">Ver todos os ' . count($g) . '</span><span class="fe">Mostrar só os ' . $n . ' primeiros</span></summary>' . implode('', array_map($linha, array_slice($g, $n))) . '</details>';
    return $o;
}

/** lista de vendas que abre ao clicar (cliente, produto, corretor, VGV, bônus; detalhe com compradores, distribuição, capa) */
function pc_lista_vendas(array $vendas, int $limite = 0, ?Periodo $p = null): string
{
    if (!$vendas) return '<p class="vazio">Nenhuma venda registrada na capa de venda neste período.</p>';
    $ap = pc_apresentando();
    $mostrar = $limite > 0 ? array_slice($vendas, 0, $limite) : $vendas;
    $h = '<div class="vendas"><div class="vcab" aria-hidden="true"><span>Data</span><span>Cliente</span><span>Produto</span><span>Corretor</span><span class="n">VGV</span><span class="n">Bônus</span></div>';
    foreach ($mostrar as $v) {
        $cliente = $ap ? 'Cliente ' . h(mb_substr($v['cliente'], 0, 1)) . '.' : h($v['cliente'] ?: '(sem nome)');
        $produto = trim(($v['construtora'] ? $v['construtora'] : '') . ($v['unidade'] ? ' · ' . $v['unidade'] : '') . ($v['bairro'] ? ' · ' . $v['bairro'] : ''), ' ·');
        $h .= '<details class="venda"><summary>'
            . '<span class="vd">' . h(Periodo::br($v['data'])) . '</span>'
            . '<span class="vc"><b>' . $cliente . '</b></span>'
            . '<span class="vp">' . h($produto ?: '—') . '</span>'
            . '<span class="vr">' . h(PcDados::juntarNomes($v['corretores']) ?: '—') . '</span>'
            . '<span class="n vv">' . pc_rs($v['vgv'], false) . '</span>'
            . '<span class="n vb">' . ($v['bonus'] > 0 ? pc_sens(pc_rs($v['bonus'], false)) : '—') . '</span>'
            . '</summary><div class="vdet">';
        // compradores
        $cs = '';
        foreach ($v['compradores'] as $c) {
            $doc = $c['doc'] !== '' ? ' · ' . (strlen($c['doc']) === 14 ? 'CNPJ' : 'CPF') . ' ***' . h(substr($c['doc'], -3)) : '';
            $id = PcDados::idade($c['nascimento'], $v['data'] ?? date('Y-m-d'));
            $cs .= '<li>' . ($ap ? 'Comprador ' . h(mb_substr($c['nome'], 0, 1)) . '.' : h($c['nome']) . $doc) . ($id ? ' · ' . $id . ' anos' : '') . '</li>';
        }
        $h .= '<div><h4>Compradores</h4><ul>' . ($cs ?: '<li>—</li>') . '</ul></div>';
        $h .= '<div><h4>Imóvel</h4><p>' . h($v['construtora'] ?: '—') . '<br>' . h(trim($v['unidade'] . ($v['cod'] ? ' · cód. ' . $v['cod'] : ''))) . '<br>'
            . h(trim(($v['endereco'] ? $v['endereco'] . ', ' : '') . $v['bairro'], ', ')) . ($v['status_imovel'] ? '<br>' . h(ucfirst(strtolower($v['status_imovel']))) : '') . '</p></div>';
        $h .= '<div><h4>Valores</h4><p>Contrato ' . pc_rs($v['contrato'], false) . '<br>VGV ' . pc_rs($v['vgv'], false)
            . '<br>Comissão ' . pc_sens(pc_rs($v['comissao'], false)) . ($v['bonus'] > 0 ? '<br>Bônus ' . pc_sens(pc_rs($v['bonus'], false)) : '') . '</p></div>';
        $eq = '';
        foreach ($v['distribuicao'] as $d) if ($d['bloco'] === 'comissao' && $d['pct'] !== null) $eq .= '<li>' . h(ucfirst(mb_strtolower($d['cargo']))) . ': ' . h($d['nome']) . ' · ' . pc_pct($d['pct'] > 1 ? $d['pct'] / 100 : $d['pct'], 1) . ' da comissão</li>';
        if ($eq === '' && $v['captadores']) $eq = '<li>Captador: ' . h(PcDados::juntarNomes($v['captadores'])) . '</li>';
        $h .= '<div><h4>Equipe da venda</h4><ul>' . ($eq !== '' ? ($ap ? '<li>' . h(PcDados::juntarNomes($v['corretores']) ?: '—') . ' · divisão oculta</li>' : $eq) : '<li>' . h(PcDados::juntarNomes($v['corretores']) ?: '—') . '</li>') . '</ul>'
            . '<p class="mut">' . h($v['etapas'] ?? 'Capa .xlsx confirmada') . ($v['empresa'] ? ' · ' . h(ucfirst($v['empresa'])) : '') . '</p></div>';
        $h .= '</div></details>';
    }
    $h .= '</div>';
    if ($limite > 0 && count($vendas) > $limite && $p) $h .= '<p class="mais"><a href="' . h(pc_url('vendas.php', $p)) . '">Ver as ' . count($vendas) . ' vendas →</a></p>';
    return $h;
}
