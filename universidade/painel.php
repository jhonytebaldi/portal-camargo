<?php
/* universidade/painel.php — acompanhamento do treinamento (quem edita a área).
   Matriz pessoa × processo com a situação de cada um; ao abrir uma pessoa,
   o passo a passo dela em cada processo e o registro da prática assistida. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
$u = require_tool('universidade');
$pdo = db();
$areas = uc_areas();
$editaveis = array_values(array_filter(array_keys($areas), fn($id) => uc_edita($u, $id)));
if (!$editaveis) { http_response_code(403); exit('O painel de treinamento é para quem edita alguma área.'); }

$areaId = (int)($_GET['area'] ?? 0);
if (!in_array($areaId, $editaveis, true)) {
    // padrão: a primeira área editável que tenha processos publicados
    $com = $pdo->query("SELECT DISTINCT area_id FROM uc_processos WHERE status='publicado'")->fetchAll(PDO::FETCH_COLUMN);
    $areaId = $editaveis[0];
    foreach ($editaveis as $id) if (in_array((string)$id, array_map('strval', $com), true)) { $areaId = $id; break; }
}
// a área e tudo abaixo dela
$dentro = [$areaId]; $mudou = true;
while ($mudou) { $mudou = false; foreach ($areas as $id => $a) if (in_array((int)$a['parent_id'], $dentro, true) && !in_array($id, $dentro, true)) { $dentro[] = $id; $mudou = true; } }
$procs = $pdo->query("SELECT * FROM uc_processos WHERE status='publicado' AND area_id IN (" . implode(',', $dentro) . ') ORDER BY area_id, ordem, titulo')->fetchAll();

// pessoas: quem tem a área (ou uma acima/abaixo) liberada no admin e a ferramenta marcada — admins ficam de fora, a não ser que já tenham progresso
$cadeia = $dentro; $x = $areaId; $n = 0;
while ($x && isset($areas[$x]) && $n++ < 6) { $cadeia[] = $x; $x = (int)$areas[$x]['parent_id']; }
$pessoas = $pdo->query("SELECT DISTINCT us.id, us.nome, us.papel FROM users us JOIN uc_user_areas ua ON ua.user_id=us.id
    WHERE us.ativo=1 AND us.papel<>'admin' AND ua.area_id IN (" . implode(',', array_unique($cadeia)) . ') ORDER BY us.nome')->fetchAll();
$sit = uc_situacao($procs, array_map(fn($x) => (int)$x['id'], $pessoas));

$alvoId = (int)($_GET['u'] ?? 0);
$alvo = null; foreach ($pessoas as $pe) if ((int)$pe['id'] === $alvoId) $alvo = $pe;

uc_abrir($u, 'Painel de treinamento', uc_caminho_area($areaId) . ' · ' . count($pessoas) . ' pessoa' . (count($pessoas) === 1 ? '' : 's') . ' · ' . count($procs) . ' processo' . (count($procs) === 1 ? '' : 's') . ' publicado' . (count($procs) === 1 ? '' : 's'),
    $alvo ? ['Painel de treinamento' => 'painel.php?area=' . $areaId, $alvo['nome'] => ''] : ['Painel de treinamento' => '']);
?>
<form method="get" class="uc-linha-acoes" style="margin:0 0 14px">
  <label for="selArea" style="font-size:14px;font-weight:500">Área</label>
  <select id="selArea" name="area" onchange="this.form.submit()" style="min-height:44px;padding:0 12px;border:1.5px solid var(--line);border-radius:10px;font:inherit;font-size:15px">
    <?php foreach ($editaveis as $id): ?><option value="<?= $id ?>" <?= $id === $areaId ? 'selected' : '' ?>><?= h(uc_caminho_area($id)) ?></option><?php endforeach; ?>
  </select>
  <noscript><button class="btn peq">Ver</button></noscript>
</form>
<?php
if (!$procs) echo '<div class="uc-vazio">Nenhum processo publicado nesta área ainda. O painel passa a mostrar as pessoas quando o primeiro processo for publicado.</div>';
elseif (!$pessoas) echo '<div class="uc-vazio">Ninguém tem esta área liberada ainda. Libere em Admin › Usuários › “Universidade Camargo — áreas”.</div>';
elseif ($alvo) {
    $aid = (int)$alvo['id'];
    $prat = [];
    foreach ($pdo->query('SELECT p.processo_id, p.versao, p.aprovado, p.obs, p.em, a.nome avaliador FROM uc_praticas p LEFT JOIN users a ON a.id=p.avaliador_id WHERE p.user_id=' . $aid) as $r) $prat[(int)$r['processo_id']][(int)$r['versao']] = $r;
    $ult = $pdo->query('SELECT i.processo_id, MAX(g.atualizado_em) em FROM uc_progresso g JOIN uc_itens i ON i.id=g.item_id WHERE g.user_id=' . $aid . ' GROUP BY i.processo_id')->fetchAll(PDO::FETCH_KEY_PAIR);
    echo '<p><a href="painel.php?area=' . $areaId . '">← Voltar para todos</a></p>';
    foreach ($procs as $p) {
        $pid = (int)$p['id']; $s = $sit[$aid][$pid];
        echo '<div class="uc-card"><h2 style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">' . h($p['titulo']) . ' ' . uc_selo($s['estado']) . '</h2><ul class="uc-passos">';
        foreach ($s['passos'] as [$nome, $feito, $det]) echo '<li class="' . ($feito ? 'feito' : '') . '"><span class="bol" aria-hidden="true">' . ($feito ? '✓' : '') . '</span><span>' . h($nome) . ' — ' . ($feito ? 'feito' : 'pendente') . ($det !== '' ? '<small>' . h($det) . '</small>' : '') . '</span></li>';
        echo '</ul>';
        if (!empty($ult[$pid])) echo '<p class="uc-mini">Último acesso aos vídeos: ' . h(date('d/m/Y H:i', strtotime($ult[$pid]))) . '</p>';
        if ($p['exige_pratica']) {
            $pr = $prat[$pid][(int)$p['versao']] ?? null;
            echo '<form class="uc-form uc-pratica" data-pid="' . $pid . '" data-uid="' . $aid . '" style="margin-top:12px;padding-top:12px;border-top:1px solid var(--line)"><b style="font-size:14.5px">Prática assistida</b>'
               . ($pr ? '<p class="uc-mini">' . ($pr['aprovado'] ? 'Aprovada' : 'Precisa refazer') . ' por ' . h((string)$pr['avaliador']) . ' em ' . h(date('d/m/Y', strtotime($pr['em']))) . ($pr['obs'] !== '' ? ' — ' . h($pr['obs']) : '') . '</p>' : '<p class="uc-mini">Acompanhe a pessoa executando um caso real ou simulado e registre o resultado.</p>')
               . '<label>Observação<input type="text" name="obs" maxlength="400" value="' . h((string)($pr['obs'] ?? '')) . '"><span class="ex">ex: conciliou a semana de 01 a 05/12 sem ajuda</span></label>'
               . '<div class="uc-linha-acoes"><button class="btn peq" type="submit" value="1">Aprovar a prática</button><button class="btn sec peq" type="submit" value="0">Precisa refazer</button><span class="uc-msg" role="status"></span></div></form>';
        }
        echo '</div>';
    }
} else {
    echo '<div class="uc-matriz" tabindex="0" role="region" aria-label="Situação de cada pessoa em cada processo"><table><thead><tr><th scope="col">Pessoa</th>';
    foreach ($procs as $p) echo '<th scope="col"><a href="processo.php?id=' . (int)$p['id'] . '" style="color:inherit;text-decoration:none">' . h($p['titulo']) . '</a></th>';
    echo '<th scope="col">Concluídos</th></tr></thead><tbody>';
    $rot = ['nao' => '—', 'andamento' => '', 'certificado' => '✓', 'reciclar' => 'Refazer'];
    foreach ($pessoas as $pe) {
        $pidU = (int)$pe['id']; $ok = 0;
        echo '<tr><th scope="row"><a href="painel.php?area=' . $areaId . '&amp;u=' . $pidU . '">' . h($pe['nome']) . '</a></th>';
        foreach ($procs as $p) {
            $s = $sit[$pidU][(int)$p['id']]; if ($s['estado'] === 'certificado') $ok++;
            $txt = $s['estado'] === 'andamento' ? $s['pct'] . '%' : $rot[$s['estado']];
            echo '<td><span class="uc-cel uc-' . h($s['estado']) . '" title="' . h(UC_ESTADOS[$s['estado']] . ($s['nota'] !== null ? ' · prova ' . $s['nota'] . '%' : '')) . '">' . h($txt) . '<span style="position:absolute;left:-9999px"> ' . h(UC_ESTADOS[$s['estado']]) . '</span></span></td>';
        }
        echo '<td><b>' . $ok . '</b> de ' . count($procs) . '</td></tr>';
    }
    echo '</tbody></table></div>';
    echo '<div class="uc-legenda"><span><span class="uc-cel">—</span> não iniciado</span><span><span class="uc-cel uc-andamento">45%</span> em andamento</span><span><span class="uc-cel uc-certificado">✓</span> concluído</span><span><span class="uc-cel uc-reciclar">Refazer</span> o processo mudou depois que a pessoa concluiu</span></div>';
    echo '<p class="uc-mini">Clique no nome para ver o passo a passo da pessoa e registrar a prática assistida.</p>';

    // avisos de "desatualizado" pendentes nesta área
    $av = $pdo->query('SELECT a.id, a.texto, a.em, p.id pid, p.titulo, us.nome FROM uc_avisos a JOIN uc_processos p ON p.id=a.processo_id JOIN users us ON us.id=a.user_id
        WHERE a.resolvido_em IS NULL AND p.area_id IN (' . implode(',', $dentro) . ') ORDER BY a.em DESC')->fetchAll();
    if ($av) {
        echo '<h2 style="font-size:18px;margin-top:24px">Avisos de conteúdo desatualizado (' . count($av) . ')</h2>';
        foreach ($av as $a) echo '<div class="uc-aviso-item"><span><b>' . h($a['titulo']) . '</b> — ' . h($a['texto']) . '<br><span class="uc-mini">' . h($a['nome']) . ' · ' . h(date('d/m/Y H:i', strtotime($a['em']))) . '</span></span><a class="btn sec peq" href="editar.php?id=' . (int)$a['pid'] . '#avisos">Abrir</a></div>';
    }
}
echo uc_js('uc.js');
?>
<script>
document.querySelectorAll('.uc-pratica').forEach(f=>f.addEventListener('submit',async e=>{e.preventDefault();const m=f.querySelector('.uc-msg');
  const j=await ucPost('pratica',{processo_id:f.dataset.pid,user_id:f.dataset.uid,aprovado:e.submitter&&e.submitter.value==='1'?1:'',obs:f.obs.value});
  if(j.ok)location.reload();else{m.className='uc-msg erro';m.textContent=j.msg||'Não foi possível gravar.';}}));
</script>
<?php uc_fechar();
