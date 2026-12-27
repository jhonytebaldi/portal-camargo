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
require_once __DIR__ . '/../design-system/casco.php';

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
$CORES = ['conversa_cliente' => 'var(--cg-marinho)', 'conversa_corretor' => 'var(--cg-dourado)', 'abordado' => 'var(--cg-g-neutro)', 'sem_atendimento' => 'var(--cg-atraso-texto)',
          'ate_1h' => 'var(--cg-marinho-escuro)', 'ate_4h' => '#4a69bd', 'ate_24h' => 'var(--cg-g-medio)', 'mais' => 'var(--cg-ceu)', 'sem' => 'var(--cg-atraso-texto)'];
$ESCURO = ['conversa_corretor', 'abordado', 'ate_24h', 'mais'];   // segmentos claros: número em tinta escura

/** Barras empilhadas por corretor. Largura na escala do maior total, para comparar volume. */
$barras = function (string $campo, array $rotulos) use ($porCorretor, $CORES, $ESCURO): void {
    $max = max(1, max(array_column($porCorretor, 'leads') ?: [1]));
    echo '<div class="cg-legenda">';
    foreach ($rotulos as $k => $r) echo '<span><i style="background:' . $CORES[$k] . '"></i>' . h($r) . '</span>';
    echo '</div><div class="cg-barras">';
    foreach ($porCorretor as $c) {
        echo '<div class="cg-linha"><span title="' . h($c['nome']) . '">' . h($c['nome']) . '</span><span class="cg-trilho">';
        foreach ($rotulos as $k => $r) {
            if (!($v = $c[$campo][$k])) continue;
            $w = 100 * $v / $max;
            $dica = $c['nome'] . ' · ' . $r . ': ' . $v . ' de ' . $c['leads'];
            echo '<i' . (in_array($k, $ESCURO, true) ? ' class="escuro"' : '') . ' style="width:' . round($w, 3) . '%;background:' . $CORES[$k] . '" data-dica="' . h($dica) . '">' . ($w >= 7 ? $v : '') . '</i>';
        }
        echo '</span><b>' . $c['leads'] . '</b></div>';
    }
    echo '</div>';
};
$sel = fn(bool $on): string => $on ? ' selected' : '';

$apoio = 'Resultado das campanhas e atendimento dos leads por corretor.';
if ($coletas) $apoio .= (count($coletas) > 1 ? ' Coleta mais recente em ' : ' Dados coletados em ') . date('d/m/Y \à\s H\hi', strtotime(max($coletas))) . '.';
$nomes = array_column($campanhas, 'nome', 'id');
cg_abrir('Performance', 'Campanhas e atendimento', $u, $apoio, $campanha !== '' ? $nomes[$campanha] : '');
if ($leads): ?>
  <div class="cg-kpis"><?php
  cg_kpi('Leads recebidos', pf_n($t['leads']));
  cg_kpi('Atendidos por um corretor', pf_n($t['atendidos']), pf_pct($t['pct_atendidos']) . ' dos leads');
  cg_kpi('Sem nenhuma resposta', pf_n($t['sem_resposta']), pf_n($t['sem_resposta_24h']) . ' há mais de 24 h');
  cg_kpi('Espera mediana pela 1ª resposta', pf_h($t['mediana_h']), pf_n($t['ate_1h']) . ' respondidos em até 1 h');
  cg_kpi('Clientes que responderam', pf_n($t['cliente_respondeu']), pf_n($t['aguardando_corretor']) . ' esperam o corretor agora');
  cg_kpi('Avançaram no Robust', pf_n($t['avancaram']), pf_n($t['agendados']) . ' com agendamento ou além');
  if ($t['avaliados']) cg_kpi('Com interesse real', pf_n($t['com_interesse']), 'de ' . pf_n($t['avaliados']) . ' conversas avaliadas');
  ?></div>
<?php endif;
cg_conteudo(); ?>
<style>
.pf-funil .cg-linha{grid-template-columns:minmax(110px,220px) minmax(0,1fr) 96px}.pf-funil b small{font-weight:400;color:var(--cg-apagado)}
.pf-resumo{min-width:240px}
@media(max-width:600px){.pf-funil .cg-linha{grid-template-columns:minmax(0,1fr) 84px;gap:2px 10px}.pf-funil .cg-linha>span:first-child{grid-column:1/-1}}
</style>
<?php if (!$campanhas): ?>
  <section class="cg-secao"><div class="cg-largura cg-aviso"><?= $escopo === [] ? 'Seu usuário não está vinculado a um corretor nem a uma equipe. Fale com o administrador.' : 'Nenhuma campanha com dados para mostrar ainda.' ?></div></section>
<?php cg_fechar(); exit; endif; ?>

<div class="cg-faixa"><form class="cg-largura cg-campos" method="get">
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
  <button class="cg-botao principal" type="submit">Aplicar</button>
</form></div>

<?php if (!$leads): ?>
  <section class="cg-secao"><div class="cg-largura cg-aviso">Nenhum lead entrou entre <?= date('d/m/Y', strtotime($de)) ?> e <?= date('d/m/Y', strtotime($ate)) ?> com estes filtros.</div></section>
<?php else: ?>
<section class="cg-secao"><div class="cg-largura cg-duas">
  <div><h2>Situação dos leads</h2><p class="cg-apoio">Em que ponto está a conversa de cada corretor.</p><?php $barras('situacao', PF_SITUACOES); ?></div>
  <div><h2>Primeira resposta</h2><p class="cg-apoio">Quanto o cliente esperou até o corretor falar com ele.</p><?php $barras('faixa', PF_FAIXAS); ?></div>
</div></section>

<section class="cg-secao suave"><div class="cg-largura">
  <h2>Eficiência por corretor</h2><p class="cg-apoio">A espera mediana conta todos os leads: quem ainda não foi respondido entra com o tempo que já esperava na hora da coleta.</p>
  <div class="cg-rolar"><table class="cg-tabela" id="pf-corretores">
    <thead><tr><?php foreach (['Corretor', 'Leads', 'Atendidos', '% atendidos', 'Espera mediana', 'Em até 1 h', 'Clientes que responderam', 'Esperando o corretor', 'Sem resposta há mais de 24 h', 'Avançaram no Robust', 'Agendados'] as $i => $r): ?>
      <th<?= $i ? ' class="n"' : '' ?><?= $i === 1 ? ' aria-sort="descending"' : '' ?>><button type="button"><?= $r ?></button></th><?php endforeach; ?></tr></thead>
    <tbody><?php foreach ($porCorretor as $c): ?><tr>
      <td class="fixo" data-v="<?= h($c['nome']) ?>"><?php if ($c['id'][0] === '~'): ?><?= h($c['nome']) ?><?php else: ?><a href="?<?= h(http_build_query(['periodo' => $periodo, 'de' => $de, 'ate' => $ate, 'campanha' => $campanha, 'equipe' => $equipe ?: '', 'corretor' => $c['id']])) ?>"><?= h($c['nome']) ?></a><?php endif; ?></td>
      <?php foreach ([[$c['leads'], pf_n($c['leads'])], [$c['atendidos'], pf_n($c['atendidos'])], [$c['pct_atendidos'], pf_pct($c['pct_atendidos'])], [$c['mediana_h'], pf_h($c['mediana_h'])],
        [$c['ate_1h'], pf_n($c['ate_1h'])], [$c['cliente_respondeu'], pf_n($c['cliente_respondeu'])], [$c['aguardando_corretor'], pf_n($c['aguardando_corretor'])],
        [$c['sem_resposta_24h'], pf_n($c['sem_resposta_24h'])], [$c['avancaram'], pf_n($c['avancaram'])], [$c['agendados'], pf_n($c['agendados'])]] as [$v, $s]): ?><td class="n" data-v="<?= h((string)$v) ?>"><?= h($s) ?></td><?php endforeach; ?>
    </tr><?php endforeach; ?></tbody></table></div>
</div></section>

<section class="cg-secao"><div class="cg-largura cg-duas">
  <div><h2>Onde os leads param</h2><p class="cg-apoio">Porcentagens sobre os leads do WeSales.<?= $semRecorte && $conversas ? ' O Meta conta conversas, e a mesma pessoa pode abrir mais de uma.' : '' ?></p><div class="cg-barras pf-funil">
    <?php
    $etapas = [];
    if ($semRecorte && $conversas) $etapas['Conversas iniciadas (Meta)'] = $conversas;
    $etapas += ['Leads no WeSales' => $t['leads'], 'Atendidos pelo corretor' => $t['atendidos'], 'Cliente respondeu' => $t['cliente_respondeu'], 'Avançaram no Robust' => $t['avancaram'], 'Agendamento ou além' => $t['agendados']];
    $mx = max($etapas);
    foreach ($etapas as $r => $v): ?><div class="cg-linha"><span><?= $r ?></span><span class="cg-trilho"><?php if ($v): ?><i style="width:<?= round(100 * $v / $mx, 2) ?>%"></i><?php endif; ?></span><b><?= pf_n($v) ?><?= $r === 'Conversas iniciadas (Meta)' ? '' : ' <small>' . pf_pct(100 * $v / $t['leads']) . '</small>' ?></b></div><?php endforeach; ?>
  </div></div>

  <div><h2>Leads por <?= $porSemana ? 'semana' : 'dia' ?></h2><p class="cg-apoio">Pela data em que o cliente escreveu.</p>
    <div class="cg-legenda"><span><i style="background:var(--cg-g-neutro)"></i>Chegaram</span><span><i style="background:var(--cg-marinho)"></i>Atendidos até a coleta</span></div>
    <div class="cg-colunas"><?php $mx = max(1, max(array_column($serie, 'leads'))); $pular = (int)ceil(count($serie) / 7); $i = 0;
      foreach ($serie as $d => $v): $rot = date('d/m', strtotime($d)); ?><div class="cg-coluna" data-dica="<?= h(($porSemana ? 'Semana de ' : '') . "$rot: {$v['leads']} chegaram, {$v['atendidos']} atendidos") ?>">
        <?php if (count($serie) <= 14): ?><span><?= $v['leads'] ?: '' ?></span><?php endif; ?>
        <div><i style="height:<?= round(125 * $v['leads'] / $mx) ?>px;background:var(--cg-g-neutro)"></i><i style="height:<?= round(125 * $v['atendidos'] / $mx) ?>px;background:var(--cg-marinho)"></i></div>
        <small><?= $i++ % $pular === 0 ? $rot : '' ?></small></div><?php endforeach; ?></div></div>
</div></section>

<?php if ($fila): ?><section class="cg-secao suave"><div class="cg-largura">
  <h2>Clientes esperando o corretor (<?= count($fila) ?>)</h2><p class="cg-apoio">O tempo vale para a hora da coleta; abra a conversa para ver se já houve resposta depois.<?= count($fila) > 50 ? ' Mostrando os 50 primeiros; filtre por corretor para ver os demais.' : '' ?></p>
  <div class="cg-rolar"><table class="cg-tabela"><thead><tr><th>Prioridade</th><th>Cliente</th><th>Corretor</th><th class="n">Esperava há</th><th>O que aconteceu</th></tr></thead><tbody>
  <?php foreach (array_slice($fila, 0, 50) as $l): $nm = $l['nome'] !== '' ? $l['nome'] : 'Contato ' . substr($l['contato_id'], 0, 6); ?><tr>
    <td class="fixo"><?php if ($l['prioridade']): ?><span class="cg-etiqueta <?= h($l['prioridade']) ?>"><?= ['alta' => 'Alta', 'media' => 'Média', 'baixa' => 'Baixa'][$l['prioridade']] ?></span><?php else: ?>—<?php endif; ?></td>
    <td class="fixo"><?php if ($crm): ?><a href="<?= h($crm . rawurlencode($l['contato_id'])) ?>" target="_blank" rel="noopener"><?= h($nm) ?></a><?php else: ?><?= h($nm) ?><?php endif; ?></td>
    <td class="fixo"><?= h($l['corretor']) ?></td><td class="n"><?= h(pf_h($l['esperando_h'])) ?></td><td class="pf-resumo"><?= h($l['resumo'] ?: 'Cliente respondeu e aguarda retorno.') ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
</div></section><?php endif; ?>
<?php endif; ?>

<?php if ($anuncios): ?><section class="cg-secao"><div class="cg-largura">
  <h2>Anúncios</h2>
  <div class="cg-kpis claro"><?php
    cg_kpi('Investido no período', pf_rs($gasto)); cg_kpi('Conversas iniciadas', pf_n($conversas)); cg_kpi('Custo por conversa', $conversas ? pf_rs($gasto / $conversas) : '—');
    if ($semRecorte && $t['leads']) cg_kpi('Custo por lead no WeSales', pf_rs($gasto / $t['leads']));
  ?></div><br>
  <div class="cg-rolar"><table class="cg-tabela"><thead><tr><th>Anúncio</th><?php if ($campanha === ''): ?><th>Campanha</th><?php endif; ?><th class="n">Gasto</th><th class="n">% da verba</th><th class="n">Conversas</th><th class="n">Custo por conversa</th><th class="n">CTR</th><th class="n">Frequência</th><th class="n">Leads</th><th class="n">% atendidos</th><th class="n">Interesse real / avaliados</th></tr></thead><tbody>
  <?php foreach ($anuncios as $a): $la = pf_totais($leadsPorAnuncio[$a['campanha_id'] . '/' . $a['id']] ?? []); ?><tr>
    <td class="fixo"><?= h($a['nome']) ?></td><?php if ($campanha === ''): ?><td class="fixo"><?= h($a['campanha_nome']) ?></td><?php endif; ?>
    <td class="n"><?= pf_rs($a['gasto']) ?></td><td class="n"><?= pf_pct($gasto > 0 ? 100 * $a['gasto'] / $gasto : null) ?></td><td class="n"><?= pf_n($a['conversas']) ?></td><td class="n"><?= $a['conversas'] > 0 ? pf_rs($a['gasto'] / $a['conversas']) : '—' ?></td>
    <td class="n"><?= $a['impressoes'] > 0 ? number_format(100 * $a['cliques'] / $a['impressoes'], 2, ',', '.') . '%' : '—' ?></td><td class="n"><?= $a['frequencia'] === null ? '—' : number_format((float)$a['frequencia'], 2, ',', '.') ?></td>
    <td class="n"><?= pf_n($la['leads']) ?></td><td class="n"><?= pf_pct($la['pct_atendidos']) ?></td><td class="n"><?= $la['avaliados'] ? $la['com_interesse'] . ' / ' . $la['avaliados'] : '—' ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <p class="cg-miudo">Gasto e conversas são da campanha inteira<?= $semRecorte ? '' : ', mesmo com o filtro de equipe ou corretor; as colunas de leads seguem o filtro' ?>. A frequência é acumulada desde o início do anúncio. Leads que chegaram sem o código do anúncio não entram nas linhas.</p>
</div></section><?php endif; ?>

<?php if ($avaliacoes): ?><section class="cg-secao suave"><div class="cg-largura"><h2>Avaliação do atendimento</h2><p class="cg-apoio">Leitura das conversas pelo Claude, com os áudios transcritos.</p><div class="cg-cartoes">
  <?php foreach ($avaliacoes as $v): ?><article class="cg-cartao"><h3><?= h($v['broker_id'] === '' ? 'No conjunto' : ($v['corretor'] ?? 'Corretor não cadastrado')) ?></h3>
    <span class="cg-miudo"><?= h($v['titulo']) ?><?= $v['titulo'] !== '' ? ' · ' : '' ?><?= h($v['campanha_nome']) ?> · <?= date('d/m/Y', strtotime($v['data'])) ?></span>
    <ul><?php foreach (json_decode($v['pontos'], true) ?: [] as $p): ?><li><?= h($p) ?></li><?php endforeach; ?></ul></article><?php endforeach; ?>
</div></div></section><?php endif; ?>

<section class="cg-secao"><div class="cg-largura"><details class="cg-miudo"><summary>Como estes números são calculados</summary>
  <p>Cada lead conta uma vez por campanha, na data em que escreveu. Atendido quer dizer que o corretor mandou mensagem ou registrou uma ligação no WeSales depois disso; mensagem automática não conta. O tempo de resposta é em horas corridas, sem descontar noite nem fim de semana.</p>
  <p>Ligações feitas fora do sistema e conversas em números não conectados ao WeSales não aparecem. A avaliação e o interesse vêm da leitura das conversas pelo Claude, com os áudios transcritos automaticamente, e podem conter erros.</p>
  <?php if (count($coletas) > 1): ?><p>Última coleta: <?= h(implode('; ', array_map(fn($n, $q) => $n . ' em ' . date('d/m H\hi', strtotime($q)), array_keys($coletas), $coletas))) ?>.</p><?php endif; ?>
</details></div></section>
<script>
(function(){
  const f=document.querySelector('form.cg-campos'),p=f.periodo;
  p.addEventListener('change',()=>{const d=p.value==='datas';f.querySelectorAll('.pf-datas').forEach(e=>e.hidden=!d);if(!d)f.submit();});
  f.querySelectorAll('select:not([name=periodo])').forEach(s=>s.addEventListener('change',()=>f.submit()));
  // dica ao passar o mouse
  let dica=null;
  document.addEventListener('pointermove',e=>{
    const a=e.target.closest&&e.target.closest('[data-dica]');
    if(!a){if(dica)dica.hidden=true;return;}
    if(!dica){dica=document.createElement('div');dica.className='cg-dica';document.body.append(dica);}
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
<?php cg_fechar();
