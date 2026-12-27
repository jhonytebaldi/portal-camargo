<?php
/* =====================================================================
   performance/index.php — resultado das campanhas e atendimento dos leads.

   Nível 1: exige a ferramenta 'performance'.
   Nível 2: corretor vê só os próprios leads; gestor, os das equipes
            liberadas; admin vê tudo. Investimento: só admin e gestor.
   Vale para qualquer número de campanhas e corretores: quem aparece é quem
   recebeu lead no período. Dados: api-importar.php.
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
require_once __DIR__ . '/../lib/layout.php';

$u = require_tool('performance');
$escopo = pf_escopo($u);
$investe = pf_ve_investimento($u);
$pdo = db();
[$periodo, $de, $ate] = pf_periodo($_GET, date('Y-m-d'));

/* ---- filtros: cada valor da URL só vale se estiver no que o usuário pode ver ---- */
$campanhas = [];
if ($escopo === null || $investe) {
    $campanhas = $pdo->query('SELECT id, nome, coletado_em FROM pf_campanhas ORDER BY coletado_em DESC, nome')->fetchAll();
} elseif ($escopo) {
    $st = $pdo->prepare('SELECT id, nome, coletado_em FROM pf_campanhas WHERE id IN (SELECT campanha_id FROM pf_leads WHERE ' . pf_in('broker_id', $escopo) . ') ORDER BY coletado_em DESC, nome');
    $st->execute($escopo);
    $campanhas = $st->fetchAll();
}
$campanha = (string)($_GET['campanha'] ?? '');
if (!in_array($campanha, array_column($campanhas, 'id'), true)) $campanha = '';

$equipes = [];
if ($tids = allowed_team_ids($u)) {
    $st = $pdo->prepare('SELECT t.id, t.nome, tb.broker_id FROM teams t JOIN team_brokers tb ON tb.team_id = t.id WHERE ' . pf_in('t.id', $tids) . ' ORDER BY t.nome');
    $st->execute($tids);
    foreach ($st->fetchAll() as $r) { $equipes[(int)$r['id']]['nome'] = $r['nome']; $equipes[(int)$r['id']]['brokers'][] = (string)$r['broker_id']; }
}
$equipe = (int)($_GET['equipe'] ?? 0);
if (!isset($equipes[$equipe])) $equipe = 0;

$leadsEscopo = pf_leads($de, $ate, $campanha, $escopo);
if ($equipe) $leadsEscopo = array_values(array_filter($leadsEscopo, fn($l) => in_array((string)$l['broker_id'], $equipes[$equipe]['brokers'], true)));
$corretores = [];
foreach ($leadsEscopo as $l) if ($l['broker_id']) $corretores[(string)$l['broker_id']] = $l['corretor'];
asort($corretores);
$corretor = (string)($_GET['corretor'] ?? '');
if (!isset($corretores[$corretor])) $corretor = '';
$leads = $corretor === '' ? $leadsEscopo : array_values(array_filter($leadsEscopo, fn($l) => (string)$l['broker_id'] === $corretor));

/* ---- blocos ---- */
$t = pf_totais($leads);
$porCorretor = [];
foreach (pf_agrupar($leads, fn($l) => $l['broker_id'] ?: '~' . $l['corretor']) as $bid => $ls) {
    $porCorretor[] = ['id' => (string)$bid, 'nome' => $ls[0]['corretor']] + pf_totais($ls);
}
usort($porCorretor, fn($a, $b) => [$b['leads'], $a['nome']] <=> [$a['leads'], $b['nome']]);

// O Meta não separa gasto por corretor: com recorte de pessoas, conversas e gasto não se comparam aos leads da tela.
$semRecorte = $escopo === null && !$equipe && $corretor === '';
$anuncios = $investe ? pf_anuncios($de, $ate, $campanha) : [];
$gasto = array_sum(array_column($anuncios, 'gasto'));
$conversas = array_sum(array_column($anuncios, 'conversas'));
$leadsPorAnuncio = pf_agrupar($leads, fn($l) => $l['campanha_id'] . '/' . $l['anuncio_id']);

$diasDif = (int)round((strtotime($ate) - strtotime($de)) / 86400) + 1;
$porSemana = $diasDif > 31;
$serie = [];
for ($ts = strtotime("$de 12:00"), $fim = strtotime("$ate 12:00"); $ts <= $fim; $ts = strtotime('+1 day', $ts)) {
    $k = $porSemana ? date('Y-m-d', strtotime('monday this week', $ts)) : date('Y-m-d', $ts);
    $serie[$k] = $serie[$k] ?? ['leads' => 0, 'atendidos' => 0];
}
foreach ($leads as $l) {
    $d = substr($l['entrou_em'], 0, 10);
    $k = $porSemana ? date('Y-m-d', strtotime('monday this week', strtotime("$d 12:00"))) : $d;
    $serie[$k]['leads']++;
    if ($l['atendido']) $serie[$k]['atendidos']++;
}

$ordem = ['alta' => 0, 'media' => 1, 'baixa' => 2];
$fila = array_values(array_filter($leads, fn($l) => $l['prioridade'] !== null || $l['situacao'] === 'conversa_corretor'));
foreach ($fila as &$l) {
    $desde = $l['aguardando_desde'] ?? ($l['atendido'] ? null : $l['entrou_em']);   // já atendido e sem a hora: espera desconhecida
    $l['esperando_h'] = $desde === null ? null : pf_horas($desde, $l['coletado_em']);
}
unset($l);
usort($fila, fn($a, $b) => [$ordem[$a['prioridade']] ?? 3, -$a['esperando_h']] <=> [$ordem[$b['prioridade']] ?? 3, -$b['esperando_h']]);
$avaliacoes = pf_avaliacoes($ate, $campanha, $corretor !== '' ? [$corretor] : ($equipe ? array_values(array_intersect($equipes[$equipe]['brokers'], $escopo ?? $equipes[$equipe]['brokers'])) : $escopo));

$coletas = array_column($campanha === '' ? $campanhas : array_filter($campanhas, fn($c) => $c['id'] === $campanha), 'coletado_em', 'nome');
$crm = defined('GHL_LOCATION') && GHL_LOCATION !== '' ? rtrim(defined('GHL_APP_URL') ? GHL_APP_URL : 'https://app.wesalescrm.com', '/') . '/v2/location/' . rawurlencode(GHL_LOCATION) . '/contacts/detail/' : '';
$CORES = ['conversa_cliente' => '#2a6fb0', 'conversa_corretor' => '#e08a1e', 'abordado' => '#d3d0c5', 'sem_atendimento' => '#a3262a',
          'ate_1h' => '#1c4f80', 'ate_4h' => '#2a6fb0', 'ate_24h' => '#7fadd6', 'mais' => '#c5daee', 'sem' => '#a3262a'];
$ESCURO = ['conversa_corretor', 'abordado', 'ate_24h', 'mais'];   // segmentos claros: número em tinta escura

/** Barras empilhadas por corretor. Largura na escala do maior total, para comparar volume. */
$barras = function (string $campo, array $rotulos) use ($porCorretor, $CORES, $ESCURO): void {
    $max = max(1, max(array_column($porCorretor, 'leads') ?: [1]));
    echo '<div class="pf-leg">';
    foreach ($rotulos as $k => $r) echo '<span><i style="background:' . $CORES[$k] . '"></i>' . h($r) . '</span>';
    echo '</div><div class="pf-barras">';
    foreach ($porCorretor as $c) {
        echo '<div class="pf-bl"><span class="pf-bn" title="' . h($c['nome']) . '">' . h($c['nome']) . '</span><span class="pf-bt">';
        foreach ($rotulos as $k => $r) {
            if (!($v = $c[$campo][$k])) continue;
            $w = 100 * $v / $max;
            $dica = $c['nome'] . ' · ' . $r . ': ' . $v . ' de ' . $c['leads'];
            echo '<i class="pf-seg' . (in_array($k, $ESCURO, true) ? ' esc' : '') . '" style="width:' . round($w, 3) . '%;background:' . $CORES[$k] . '" data-dica="' . h($dica) . '">' . ($w >= 7 ? $v : '') . '</i>';
        }
        echo '</span><b>' . $c['leads'] . '</b></div>';
    }
    echo '</div>';
};
$tile = function (string $rotulo, string $valor, string $nota = '', bool $alerta = false): void {
    echo '<div class="pf-tile' . ($alerta ? ' alerta' : '') . '"><span>' . h($rotulo) . '</span><b>' . h($valor) . '</b>' . ($nota !== '' ? '<small>' . h($nota) . '</small>' : '') . '</div>';
};
$sel = fn(bool $on): string => $on ? ' selected' : '';

portal_header('Performance', $u);
?>
<style>
main.wrap{max-width:1200px}
.pf-filtros{display:flex;flex-wrap:wrap;gap:8px;align-items:end;margin:14px 0 18px}
.pf-filtros label{font-size:12px;color:var(--mute);display:grid;gap:3px;min-width:0}
.pf-filtros select,.pf-filtros input{padding:9px 11px;border:2px solid var(--line);border-radius:6px;font:inherit;font-size:14px;background:#fff;color:var(--ink);max-width:100%}
.pf-card{background:#fff;border:1px solid var(--line);border-radius:10px;padding:16px 20px;margin:0 0 18px;min-width:0}
.pf-card h2{margin:0 0 10px;font-size:17px}
.pf-nota{font-size:12.5px;color:var(--mute);margin:10px 0 0}
.pf-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin:0 0 18px}
.pf-tile{background:#fff;border:1px solid var(--line);border-radius:8px;padding:12px 14px;display:flex;flex-direction:column;gap:2px}
.pf-tile.alerta{border-left:4px solid #a3262a}
.pf-tile span{font-size:12.5px;color:var(--mute)}.pf-tile b{font-size:25px;line-height:1.2}.pf-tile small{font-size:12px;color:var(--mute)}
.pf-duas{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,440px),1fr));gap:18px;align-items:start}
.pf-leg{display:flex;flex-wrap:wrap;gap:4px 14px;font-size:12.5px;color:var(--mute);margin-bottom:12px}
.pf-leg i{display:inline-block;width:11px;height:11px;border-radius:3px;margin-right:6px;vertical-align:-1px}
.pf-barras{display:grid;gap:8px}
.pf-bl{display:grid;grid-template-columns:minmax(80px,130px) minmax(0,1fr) 34px;gap:10px;align-items:center;font-size:13px}
.pf-bn{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.pf-bl b{font-weight:600;font-variant-numeric:tabular-nums}
.pf-bt{display:flex;height:20px;gap:2px}
.pf-seg{display:block;box-sizing:border-box;font-style:normal;font-weight:600;font-size:11.5px;line-height:20px;text-align:center;color:#fff;overflow:hidden;min-width:3px}
.pf-seg.esc{color:var(--ink)}.pf-seg:last-child{border-radius:0 4px 4px 0}.pf-seg:hover,.pf-col:hover i{filter:brightness(.92)}
.pf-funil{display:grid;gap:8px}
.pf-funil .pf-bl{grid-template-columns:minmax(110px,230px) minmax(0,1fr) 92px}
.pf-funil .pf-bt i{background:#2a6fb0;border-radius:0 4px 4px 0;min-width:2px}
.pf-funil b small{font-weight:400;color:var(--mute)}
.pf-dias{display:flex;gap:4px;height:170px;align-items:stretch;padding:0 12px}
.pf-col{flex:1;min-width:0;display:flex;flex-direction:column;justify-content:flex-end;text-align:center}
.pf-col .n{font-size:11.5px;font-variant-numeric:tabular-nums}.pf-col .d{font-size:11px;color:var(--mute);height:18px;white-space:nowrap}
.pf-pilha{display:flex;align-items:flex-end;justify-content:center;gap:2px}
.pf-pilha i{display:block;width:45%;max-width:18px;border-radius:4px 4px 0 0}
.pf-rolar{overflow-x:auto}
.pf-tab{border-collapse:collapse;width:100%;font-size:13.5px}
.pf-tab th{font-size:11.5px;color:var(--mute);border-bottom:2px solid var(--line);padding:6px 10px;text-align:right;vertical-align:bottom;font-weight:600}
.pf-tab td{border-bottom:1px solid var(--line);padding:8px 10px;text-align:right;font-variant-numeric:tabular-nums;vertical-align:top}
.pf-tab .l{text-align:left}.pf-tab td.l{white-space:nowrap}.pf-tab td.r{min-width:240px;text-align:left}
.pf-tab th button{all:unset;cursor:pointer}.pf-tab th button:focus-visible{outline:2px solid var(--moss)}
.pf-tab th[aria-sort=descending] button::after{content:" ↓"}.pf-tab th[aria-sort=ascending] button::after{content:" ↑"}
.pf-tab a{color:var(--moss);font-weight:600;text-decoration:none}
.pf-pri{border:1px solid var(--line);border-radius:999px;padding:1px 9px;font-size:12px;white-space:nowrap}
.pf-pri.alta{border-color:#a3262a;color:#a3262a}.pf-pri.media{border-color:#9a5b00;color:#9a5b00}
.pf-aval h3{margin:0;font-size:15px}.pf-aval ul{margin:8px 0 0;padding-left:18px;font-size:14px}.pf-aval li{margin:5px 0}
.pf-dica{position:fixed;z-index:30;pointer-events:none;background:var(--ink);color:#fff;font-size:12.5px;padding:6px 9px;border-radius:6px;max-width:260px}
.pf-metodo{font-size:13.5px;color:var(--mute)}.pf-metodo summary{cursor:pointer;font-weight:600}
@media(max-width:560px){.pf-card{padding:14px}.pf-funil .pf-bl{grid-template-columns:minmax(0,1fr) 84px;gap:2px 10px}.pf-funil .pf-bl>span:first-child{grid-column:1/-1}.pf-col .n{font-size:10px}.pf-col:nth-child(even) .d{visibility:hidden}}
</style>
<h1 class="home-titulo">Performance</h1>
<p class="home-sub">Resultado das campanhas e atendimento dos leads por corretor.<?php if ($coletas): ?>
  <b><?= count($coletas) > 1 ? 'Coleta mais recente' : 'Dados coletados' ?> em <?= date('d/m/Y \à\s H\hi', strtotime(max($coletas))) ?></b>.<?php endif; ?></p>

<?php if (!$campanhas): ?>
  <div class="aviso"><?= $escopo === [] ? 'Seu usuário não está vinculado a um corretor nem a uma equipe. Fale com o administrador.' : 'Nenhuma campanha com dados para mostrar ainda.' ?></div>
<?php portal_footer(); exit; endif; ?>

<form class="pf-filtros" method="get">
  <label>Período<select name="periodo">
    <?php foreach (['7' => 'Últimos 7 dias', '30' => 'Últimos 30 dias', 'mes' => 'Este mês', 'mes_passado' => 'Mês passado', 'datas' => 'Escolher datas'] as $k => $r): ?><option value="<?= $k ?>"<?= $sel($periodo === (string)$k) ?>><?= $r ?></option><?php endforeach; ?>
  </select></label>
  <label class="pf-datas"<?= $periodo === 'datas' ? '' : ' hidden' ?>>De<input type="date" name="de" value="<?= $de ?>"></label>
  <label class="pf-datas"<?= $periodo === 'datas' ? '' : ' hidden' ?>>Até<input type="date" name="ate" value="<?= $ate ?>"></label>
  <label>Campanha<select name="campanha"><option value="">Todas</option>
    <?php foreach ($campanhas as $c): ?><option value="<?= h($c['id']) ?>"<?= $sel($campanha === $c['id']) ?>><?= h($c['nome']) ?></option><?php endforeach; ?></select></label>
  <?php if ($equipes): ?><label>Equipe<select name="equipe"><option value="">Todas</option>
    <?php foreach ($equipes as $k => $e): ?><option value="<?= $k ?>"<?= $sel($equipe === $k) ?>><?= h($e['nome']) ?></option><?php endforeach; ?></select></label><?php endif; ?>
  <?php if (count($corretores) > 1): ?><label>Corretor<select name="corretor"><option value="">Todos</option>
    <?php foreach ($corretores as $k => $n): ?><option value="<?= h((string)$k) ?>"<?= $sel($corretor === (string)$k) ?>><?= h($n) ?></option><?php endforeach; ?></select></label><?php endif; ?>
  <button class="btn" type="submit">Aplicar</button>
</form>

<?php if (!$leads): ?>
  <div class="aviso">Nenhum lead entrou entre <?= date('d/m/Y', strtotime($de)) ?> e <?= date('d/m/Y', strtotime($ate)) ?> com estes filtros.</div>
<?php else: ?>
<section class="pf-tiles" aria-label="Resumo do atendimento">
  <?php
  $tile('Leads recebidos', pf_n($t['leads']));
  $tile('Atendidos por um corretor', pf_n($t['atendidos']), pf_pct($t['pct_atendidos']) . ' dos leads');
  $tile('Sem nenhuma resposta', pf_n($t['sem_resposta']), pf_n($t['sem_resposta_24h']) . ' há mais de 24 h', $t['sem_resposta'] > 0);
  $tile('Espera mediana pela 1ª resposta', pf_h($t['mediana_h']), pf_n($t['ate_1h']) . ' respondidos em até 1 h');
  $tile('Clientes que responderam', pf_n($t['cliente_respondeu']), pf_n($t['aguardando_corretor']) . ' esperam o corretor agora');
  $tile('Avançaram no Robust', pf_n($t['avancaram']), pf_n($t['agendados']) . ' com agendamento ou além');
  if ($t['avaliados']) $tile('Com interesse real', pf_n($t['com_interesse']), 'de ' . pf_n($t['avaliados']) . ' conversas avaliadas');
  ?>
</section>

<div class="pf-duas">
  <section class="pf-card"><h2>Situação dos leads de cada corretor</h2><?php $barras('situacao', PF_SITUACOES); ?></section>
  <section class="pf-card"><h2>Tempo até a primeira resposta</h2><?php $barras('faixa', PF_FAIXAS); ?></section>
</div>

<section class="pf-card">
  <h2>Eficiência por corretor</h2>
  <div class="pf-rolar"><table class="pf-tab" id="pf-corretores">
    <thead><tr><?php foreach (['Corretor', 'Leads', 'Atendidos', '% atendidos', 'Espera mediana', 'Em até 1 h', 'Clientes que responderam', 'Esperando o corretor', 'Sem resposta há mais de 24 h', 'Avançaram no Robust', 'Agendados'] as $i => $r): ?>
      <th<?= $i ? '' : ' class="l"' ?><?= $i === 1 ? ' aria-sort="descending"' : '' ?>><button type="button"><?= $r ?></button></th><?php endforeach; ?></tr></thead>
    <tbody><?php foreach ($porCorretor as $c): ?><tr>
      <td class="l" data-v="<?= h($c['nome']) ?>"><?php if ($c['id'][0] === '~'): ?><?= h($c['nome']) ?><?php else: ?><a href="?<?= h(http_build_query(['periodo' => $periodo, 'de' => $de, 'ate' => $ate, 'campanha' => $campanha, 'equipe' => $equipe ?: '', 'corretor' => $c['id']])) ?>"><?= h($c['nome']) ?></a><?php endif; ?></td>
      <?php foreach ([[$c['leads'], pf_n($c['leads'])], [$c['atendidos'], pf_n($c['atendidos'])], [$c['pct_atendidos'], pf_pct($c['pct_atendidos'])], [$c['mediana_h'], pf_h($c['mediana_h'])],
        [$c['ate_1h'], pf_n($c['ate_1h'])], [$c['cliente_respondeu'], pf_n($c['cliente_respondeu'])], [$c['aguardando_corretor'], pf_n($c['aguardando_corretor'])],
        [$c['sem_resposta_24h'], pf_n($c['sem_resposta_24h'])], [$c['avancaram'], pf_n($c['avancaram'])], [$c['agendados'], pf_n($c['agendados'])]] as [$v, $s]): ?><td data-v="<?= h((string)$v) ?>"><?= h($s) ?></td><?php endforeach; ?>
    </tr><?php endforeach; ?></tbody></table></div>
  <p class="pf-nota">A espera mediana conta todos os leads: quem ainda não foi respondido entra com o tempo que já esperava na hora da coleta.</p>
</section>

<div class="pf-duas">
  <section class="pf-card"><h2>Onde os leads param</h2><div class="pf-funil">
    <?php
    $etapas = [];
    if ($semRecorte && $conversas) $etapas['Conversas iniciadas (Meta)'] = $conversas;
    $etapas += ['Leads no WeSales' => $t['leads'], 'Atendidos pelo corretor' => $t['atendidos'], 'Cliente respondeu' => $t['cliente_respondeu'], 'Avançaram no Robust' => $t['avancaram'], 'Agendamento ou além' => $t['agendados']];
    $mx = max($etapas);
    foreach ($etapas as $r => $v): ?><div class="pf-bl"><span><?= $r ?></span><span class="pf-bt"><?php if ($v): ?><i style="width:<?= round(100 * $v / $mx, 2) ?>%"></i><?php endif; ?></span><b><?= pf_n($v) ?><?= $r === 'Conversas iniciadas (Meta)' ? '' : ' <small>' . pf_pct(100 * $v / $t['leads']) . '</small>' ?></b></div><?php endforeach; ?>
  </div><p class="pf-nota">Porcentagens sobre os leads do WeSales.<?= $semRecorte && $conversas ? ' O Meta conta conversas, e a mesma pessoa pode abrir mais de uma.' : '' ?></p></section>

  <section class="pf-card"><h2>Leads por <?= $porSemana ? 'semana' : 'dia' ?> de chegada</h2>
    <div class="pf-leg"><span><i style="background:#d3d0c5"></i>Chegaram</span><span><i style="background:#2a6fb0"></i>Atendidos até a coleta</span></div>
    <div class="pf-dias"><?php $mx = max(1, max(array_column($serie, 'leads'))); $pular = (int)ceil(count($serie) / 12); $i = 0;
      foreach ($serie as $d => $v): $rot = date('d/m', strtotime($d)); ?><div class="pf-col" data-dica="<?= h(($porSemana ? 'Semana de ' : '') . "$rot: {$v['leads']} chegaram, {$v['atendidos']} atendidos") ?>">
        <?php if (count($serie) <= 14): ?><span class="n"><?= $v['leads'] ?: '' ?></span><?php endif; ?>
        <span class="pf-pilha"><i style="height:<?= round(125 * $v['leads'] / $mx) ?>px;background:#d3d0c5"></i><i style="height:<?= round(125 * $v['atendidos'] / $mx) ?>px;background:#2a6fb0"></i></span>
        <span class="d"><?= $i++ % $pular === 0 ? $rot : '' ?></span></div><?php endforeach; ?></div>
  </section>
</div>

<?php if ($fila): ?><section class="pf-card">
  <h2>Clientes esperando o corretor (<?= count($fila) ?>)</h2>
  <div class="pf-rolar"><table class="pf-tab"><thead><tr><th class="l">Prioridade</th><th class="l">Cliente</th><th class="l">Corretor</th><th>Esperava há</th><th class="l">O que aconteceu</th></tr></thead><tbody>
  <?php foreach (array_slice($fila, 0, 50) as $l): $nm = $l['nome'] !== '' ? $l['nome'] : 'Contato ' . substr($l['contato_id'], 0, 6); ?><tr>
    <td class="l"><?php if ($l['prioridade']): ?><span class="pf-pri <?= h($l['prioridade']) ?>"><?= ['alta' => 'Alta', 'media' => 'Média', 'baixa' => 'Baixa'][$l['prioridade']] ?></span><?php else: ?>—<?php endif; ?></td>
    <td class="l"><?php if ($crm): ?><a href="<?= h($crm . rawurlencode($l['contato_id'])) ?>" target="_blank" rel="noopener"><?= h($nm) ?></a><?php else: ?><?= h($nm) ?><?php endif; ?></td>
    <td class="l"><?= h($l['corretor']) ?></td><td><?= h(pf_h($l['esperando_h'])) ?></td><td class="r"><?= h($l['resumo'] ?: 'Cliente respondeu e aguarda retorno.') ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <p class="pf-nota">O tempo vale para a hora da coleta; abra a conversa para ver se já houve resposta depois.<?= count($fila) > 50 ? ' Mostrando os 50 primeiros; filtre por corretor para ver os demais.' : '' ?></p>
</section><?php endif; ?>
<?php endif; ?>

<?php if ($anuncios): ?><section class="pf-card">
  <h2>Anúncios</h2>
  <div class="pf-tiles"><?php
    $tile('Investido no período', pf_rs($gasto)); $tile('Conversas iniciadas', pf_n($conversas)); $tile('Custo por conversa', $conversas ? pf_rs($gasto / $conversas) : '—');
    if ($semRecorte && $t['leads']) $tile('Custo por lead no WeSales', pf_rs($gasto / $t['leads']));
  ?></div>
  <div class="pf-rolar"><table class="pf-tab"><thead><tr><th class="l">Anúncio</th><?php if ($campanha === ''): ?><th class="l">Campanha</th><?php endif; ?><th>Gasto</th><th>% da verba</th><th>Conversas</th><th>Custo por conversa</th><th>CTR</th><th>Frequência</th><th>Leads</th><th>% atendidos</th><th>Interesse real / avaliados</th></tr></thead><tbody>
  <?php foreach ($anuncios as $a): $la = pf_totais($leadsPorAnuncio[$a['campanha_id'] . '/' . $a['id']] ?? []); ?><tr>
    <td class="l"><?= h($a['nome']) ?></td><?php if ($campanha === ''): ?><td class="l"><?= h($a['campanha_nome']) ?></td><?php endif; ?>
    <td><?= pf_rs($a['gasto']) ?></td><td><?= pf_pct($gasto > 0 ? 100 * $a['gasto'] / $gasto : null) ?></td><td><?= pf_n($a['conversas']) ?></td><td><?= $a['conversas'] > 0 ? pf_rs($a['gasto'] / $a['conversas']) : '—' ?></td>
    <td><?= $a['impressoes'] > 0 ? number_format(100 * $a['cliques'] / $a['impressoes'], 2, ',', '.') . '%' : '—' ?></td><td><?= $a['frequencia'] === null ? '—' : number_format((float)$a['frequencia'], 2, ',', '.') ?></td>
    <td><?= pf_n($la['leads']) ?></td><td><?= pf_pct($la['pct_atendidos']) ?></td><td><?= $la['avaliados'] ? $la['com_interesse'] . ' / ' . $la['avaliados'] : '—' ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <p class="pf-nota">Gasto e conversas são da campanha inteira<?= $semRecorte ? '' : ', mesmo com o filtro de equipe ou corretor; as colunas de leads seguem o filtro' ?>. A frequência é acumulada desde o início do anúncio. Leads que chegaram sem o código do anúncio não entram nas linhas.</p>
</section><?php endif; ?>

<?php if ($avaliacoes): ?><h2 class="cf-h2">Avaliação do atendimento</h2><div class="pf-duas">
  <?php foreach ($avaliacoes as $v): ?><section class="pf-card pf-aval"><h3><?= h($v['broker_id'] === '' ? 'No conjunto' : ($v['corretor'] ?? 'Corretor não cadastrado')) ?></h3>
    <span class="pf-nota"><?= h($v['titulo']) ?><?= $v['titulo'] !== '' ? ' · ' : '' ?><?= h($v['campanha_nome']) ?> · <?= date('d/m/Y', strtotime($v['data'])) ?></span>
    <ul><?php foreach (json_decode($v['pontos'], true) ?: [] as $p): ?><li><?= h($p) ?></li><?php endforeach; ?></ul></section><?php endforeach; ?>
</div><?php endif; ?>

<details class="pf-metodo"><summary>Como estes números são calculados</summary>
  <p>Cada lead conta uma vez por campanha, na data em que escreveu. Atendido quer dizer que o corretor mandou mensagem ou registrou uma ligação no WeSales depois disso; mensagem automática não conta. O tempo de resposta é em horas corridas, sem descontar noite nem fim de semana.</p>
  <p>Ligações feitas fora do sistema e conversas em números não conectados ao WeSales não aparecem. A avaliação e o interesse vêm da leitura das conversas pelo Claude, com os áudios transcritos automaticamente, e podem conter erros.</p>
  <?php if (count($coletas) > 1): ?><p>Última coleta: <?= h(implode('; ', array_map(fn($n, $q) => $n . ' em ' . date('d/m H\hi', strtotime($q)), array_keys($coletas), $coletas))) ?>.</p><?php endif; ?>
</details>
<script>
(function(){
  const f=document.querySelector('.pf-filtros'),p=f.periodo;
  p.addEventListener('change',()=>{const d=p.value==='datas';f.querySelectorAll('.pf-datas').forEach(e=>e.hidden=!d);if(!d)f.submit();});
  f.querySelectorAll('select:not([name=periodo])').forEach(s=>s.addEventListener('change',()=>f.submit()));
  // dica ao passar o mouse
  let dica=null;
  document.addEventListener('pointermove',e=>{
    const a=e.target.closest&&e.target.closest('[data-dica]');
    if(!a){if(dica)dica.hidden=true;return;}
    if(!dica){dica=document.createElement('div');dica.className='pf-dica';document.body.append(dica);}
    dica.hidden=false;dica.textContent=a.dataset.dica;
    dica.style.left=Math.max(6,Math.min(innerWidth-dica.offsetWidth-6,e.clientX+12))+'px';
    dica.style.top=Math.max(6,e.clientY-dica.offsetHeight-10)+'px';
  });
  // ordenar a tabela de corretores
  const t=document.getElementById('pf-corretores');
  if(t)t.querySelectorAll('th button').forEach((b,i)=>b.addEventListener('click',()=>{
    const th=b.parentElement,desc=th.getAttribute('aria-sort')?th.getAttribute('aria-sort')!=='descending':i>0;
    t.querySelectorAll('th').forEach(x=>x.removeAttribute('aria-sort'));th.setAttribute('aria-sort',desc?'descending':'ascending');
    const v=r=>r.cells[i].dataset.v,rs=[...t.tBodies[0].rows];
    rs.sort((a,b)=>(i?v(a)-v(b):v(a).localeCompare(v(b),'pt-BR'))*(desc?-1:1));t.tBodies[0].append(...rs);
  }));
})();
</script>
<?php portal_footer();
