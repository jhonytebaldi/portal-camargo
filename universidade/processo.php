<?php
/* universidade/processo.php — a página de um processo: vídeos (player próprio),
   POP, instruções de trabalho, documentos/links e a situação do treinamento
   de quem está vendo. Serve para treinar e para consultar depois. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
[$u, $p, $edita] = uc_guard_processo((int)($_GET['id'] ?? 0));
$pid = (int)$p['id']; $uid = (int)$u['id'];
$pdo = db();

$itens = uc_itens($pid);
$porTipo = ['video' => [], 'it' => [], 'doc' => [], 'link' => []];
$emPreparo = 0;
foreach ($itens as $it) {
    if ((int)$it['embutido'] === 1) continue;
    if (!$edita && uc_item_oculto($it)) { if ($it['tipo'] === 'video') $emPreparo++; continue; }
    $porTipo[$it['tipo']][] = $it;
}
$videos = $porTipo['video'];

$prog = [];
if ($videos) {
    $st = $pdo->prepare('SELECT item_id, posicao, mapa, pct FROM uc_progresso WHERE user_id=? AND item_id IN (' . implode(',', array_map(fn($v) => (int)$v['id'], $videos)) . ')');
    $st->execute([$uid]);
    foreach ($st as $r) $prog[(int)$r['item_id']] = $r;
}
// vídeo em exibição: o pedido (?i=), senão o primeiro ainda não concluído, senão o primeiro
$atual = null;
foreach ($videos as $v) if ((int)$v['id'] === (int)($_GET['i'] ?? 0)) $atual = $v;
if (!$atual) foreach ($videos as $v) if ((int)($prog[(int)$v['id']]['pct'] ?? 0) < UC_PCT_VIDEO) { $atual = $v; break; }
if (!$atual && $videos) $atual = $videos[0];

$sit = uc_situacao([$p], [$uid])[$uid][$pid];
$nQuestoes = (int)$pdo->query('SELECT COUNT(*) FROM uc_questoes WHERE ativo=1 AND processo_id=' . $pid)->fetchColumn();
$dono = null;
if ($p['dono_user_id']) { $st = $pdo->prepare('SELECT nome FROM users WHERE id=?'); $st->execute([$p['dono_user_id']]); $dono = $st->fetchColumn() ?: null; }
$temPop = trim((string)$p['pop']) !== '';
// aba aberta: a do item pedido na busca (?i= de uma IT/doc), senão vídeo, senão POP
$pedido = uc_item((int)($_GET['i'] ?? 0));
$abaInicial = $pedido && (int)$pedido['processo_id'] === $pid && $pedido['tipo'] !== 'video' ? ($pedido['tipo'] === 'it' ? 'instrucoes' : 'documentos') : ($videos ? 'videos' : ($temPop ? 'pop' : 'instrucoes'));

$acoes = ($edita ? '<a class="btn" href="editar.php?id=' . $pid . '">Editar processo</a>' : '');
uc_abrir($u, $p['titulo'], $p['resumo'], [uc_caminho_area((int)$p['area_id']) => '/universidade/'], $acoes);

if ($p['status'] !== 'publicado') echo '<div class="uc-nota" style="margin-bottom:16px"><b>Rascunho.</b> Só quem edita esta área enxerga este processo. Publique em “Editar processo” quando estiver pronto.</div>';
if ($emPreparo) echo '<div class="uc-nota" style="margin-bottom:16px">' . ($emPreparo === 1 ? 'Há 1 vídeo novo sendo preparado' : 'Há ' . $emPreparo . ' vídeos novos sendo preparados') . ' (legenda e capítulos). ' . ($emPreparo === 1 ? 'Ele aparece' : 'Eles aparecem') . ' aqui assim que ficar' . ($emPreparo === 1 ? '' : 'em') . ' pronto' . ($emPreparo === 1 ? '' : 's') . '.</div>';
if ($sit['estado'] === 'reciclar') echo '<div class="uc-nota" style="margin-bottom:16px"><b>Este processo mudou (versão ' . (int)$p['versao'] . ').</b> ' . h($p['nota_versao'] !== '' ? 'O que mudou: ' . $p['nota_versao'] : 'Reveja o conteúdo') . ' — é preciso refazer os passos pendentes ao lado.</div>';
?>
<div class="uc-cols">
<div>
  <div class="uc-abas" role="tablist" data-inicial="<?= h($abaInicial) ?>">
    <?php if ($videos): ?><button type="button" role="tab" data-aba="videos">Vídeos (<?= count($videos) ?>)</button><?php endif; ?>
    <button type="button" role="tab" data-aba="pop">POP</button>
    <button type="button" role="tab" data-aba="instrucoes">Instruções (<?= count($porTipo['it']) ?>)</button>
    <button type="button" role="tab" data-aba="documentos">Documentos e links (<?= count($porTipo['doc']) + count($porTipo['link']) ?>)</button>
  </div>

  <?php if ($videos): $v = $atual; $vid = (int)$v['id']; $pg = $prog[$vid] ?? null;
      $caps = uc_capitulos($v['corpo']);
      $st = $pdo->prepare('SELECT ini, fim, texto FROM uc_legendas WHERE item_id=? ORDER BY ini, id'); $st->execute([$vid]); $falas = $st->fetchAll();
      $inicio = isset($_GET['t']) && (int)($_GET['i'] ?? 0) === $vid ? max(0, (float)$_GET['t']) : ''; ?>
  <section id="aba-videos" role="tabpanel">
    <h2 style="font-size:18px;margin:0 0 10px"><?= h($v['titulo']) ?><?= uc_item_oculto($v) ? ' <span class="uc-selo uc-rascunho">' . h(UC_PROC[$v['proc_estado']] ?? '') . ' · só quem edita vê</span>' : '' ?></h2>
    <div class="uc-player" data-item="<?= $vid ?>" data-dur="<?= h((string)$v['duracao']) ?>" data-pos="<?= h((string)($pg['posicao'] ?? 0)) ?>" data-mapa="<?= h((string)($pg['mapa'] ?? '')) ?>"
         data-pct="<?= (int)($pg['pct'] ?? 0) ?>" data-concluido="<?= (int)($pg['pct'] ?? 0) >= UC_PCT_VIDEO ? 1 : 0 ?>" data-inicio="<?= h((string)$inicio) ?>" data-legenda="<?= $falas ? 1 : 0 ?>" data-caps="<?= h(json_encode($caps, JSON_UNESCAPED_UNICODE)) ?>">
      <video preload="metadata" playsinline controlslist="nodownload" disablepictureinpicture oncontextmenu="return false" src="midia.php?i=<?= $vid ?>">
        <?php if ($falas): ?><track kind="subtitles" srclang="pt-BR" label="Português" src="legenda.php?i=<?= $vid ?>"><?php endif; ?>
      </video>
    </div>
    <div class="uc-assist"><span class="uc-barra<?= (int)($pg['pct'] ?? 0) >= UC_PCT_VIDEO ? ' ok' : '' ?>" data-assistido="<?= $vid ?>" style="max-width:260px"><i style="width:<?= (int)($pg['pct'] ?? 0) ?>%"></i></span><span class="txt"><?= (int)($pg['pct'] ?? 0) ?>% assistido</span>
      <span style="margin-left:auto">Conta como concluído com <?= UC_PCT_VIDEO ?>% assistido de verdade — pular trechos não conta.</span></div>

    <?php if ($caps): ?>
    <div class="uc-card" style="margin-top:16px"><h2>Capítulos</h2>
      <ul class="uc-caps"><?php foreach ($caps as $c): ?><li><button type="button" data-ir="<?= $vid ?>" data-t="<?= h((string)$c['t']) ?>"><span class="t"><?= h(uc_tempo($c['t'])) ?></span><span><?= h($c['titulo']) ?></span></button></li><?php endforeach; ?></ul>
    </div>
    <?php endif; ?>
    <?php if ($falas): ?>
    <div class="uc-card" style="margin-top:16px"><h2>Transcrição <small>clique numa fala para ir ao ponto do vídeo</small></h2>
      <input class="uc-filtro" type="search" data-alvo="falas-<?= $vid ?>" placeholder="Procurar uma palavra neste vídeo" aria-label="Procurar na transcrição">
      <ul class="uc-falas" id="falas-<?= $vid ?>" data-item="<?= $vid ?>" style="list-style:none;margin:0"><?php foreach ($falas as $f): ?><li><button type="button" data-ir="<?= $vid ?>" data-t="<?= h((string)$f['ini']) ?>" data-f="<?= h((string)$f['fim']) ?>"><span class="t"><?= h(uc_tempo((float)$f['ini'])) ?></span><span><?= h($f['texto']) ?></span></button></li><?php endforeach; ?></ul>
    </div>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <section id="aba-pop" role="tabpanel" hidden>
    <?php if ($temPop): ?>
      <div class="uc-card">
        <?= uc_md($p['pop']) ?>
        <div class="uc-ciencia">
          <?php if ($sit['ciencia']): ?>
            <span class="uc-selo uc-certificado">Você deu ciência da versão <?= (int)$p['versao'] ?></span>
          <?php else: ?>
            <span>Leu e entendeu o procedimento (versão <?= (int)$p['versao'] ?>)?</span>
            <button class="btn" type="button" id="btnCiencia">Li e estou ciente</button>
          <?php endif; ?>
        </div>
      </div>
    <?php else: ?><div class="uc-vazio">O POP deste processo ainda não foi escrito.</div><?php endif; ?>
  </section>

  <section id="aba-instrucoes" role="tabpanel" hidden>
    <?php if (!$porTipo['it']): ?><div class="uc-vazio">Ainda não há instruções de trabalho (passo a passo de tela) neste processo.</div><?php endif; ?>
    <?php foreach ($porTipo['it'] as $it): ?>
      <details class="uc-it" id="item-<?= (int)$it['id'] ?>"<?= (int)$it['id'] === (int)($_GET['i'] ?? 0) || count($porTipo['it']) === 1 ? ' open' : '' ?>>
        <summary><?= h($it['titulo']) ?><?= $it['rascunho'] ? ' <span class="uc-selo uc-rascunho">Rascunho automático · só quem edita vê</span>' : '' ?></summary>
        <div class="corpo"><?= uc_md($it['corpo']) ?></div>
      </details>
    <?php endforeach; ?>
  </section>

  <section id="aba-documentos" role="tabpanel" hidden>
    <?php if (!$porTipo['doc'] && !$porTipo['link']): ?><div class="uc-vazio">Nenhum documento padrão ou link útil cadastrado.</div><?php else: ?>
    <div class="uc-card"><ul class="uc-anexos">
      <?php foreach ($porTipo['doc'] as $it): ?><li id="item-<?= (int)$it['id'] ?>"><span aria-hidden="true">📄</span><a href="midia.php?i=<?= (int)$it['id'] ?>" target="_blank" rel="noopener"><?= h($it['titulo']) ?></a><span class="d"><?= h(strtoupper(pathinfo($it['nome_orig'], PATHINFO_EXTENSION))) ?> · <?= h(uc_bytes((int)$it['tamanho'])) ?> · <a href="midia.php?i=<?= (int)$it['id'] ?>&amp;baixar=1">baixar</a></span></li><?php endforeach; ?>
      <?php foreach ($porTipo['link'] as $it): ?><li id="item-<?= (int)$it['id'] ?>"><span aria-hidden="true">🔗</span><a href="<?= h((string)$it['corpo']) ?>" target="_blank" rel="noopener noreferrer"><?= h($it['titulo']) ?></a><span class="d"><?= h((string)parse_url((string)$it['corpo'], PHP_URL_HOST)) ?></span></li><?php endforeach; ?>
    </ul></div>
    <?php endif; ?>
  </section>
</div>

<aside>
  <div class="uc-card">
    <h2>Seu treinamento</h2>
    <p style="margin:0 0 8px"><?= uc_selo($sit['estado']) ?></p>
    <?php if (!$sit['passos']): ?><p class="uc-mini">Este processo ainda não tem vídeo, POP nem prova.</p><?php endif; ?>
    <ul class="uc-passos">
      <?php foreach ($sit['passos'] as [$nome, $feito, $det]): ?>
        <li class="<?= $feito ? 'feito' : '' ?>"><span class="bol" aria-hidden="true"><?= $feito ? '✓' : '' ?></span><span><?= h($nome) ?><span class="uc-mini" style="display:inline"> — <?= $feito ? 'feito' : 'pendente' ?></span><?php if ($det !== ''): ?><small><?= h($det) ?></small><?php endif; ?></span></li>
      <?php endforeach; ?>
    </ul>
    <?php if ($nQuestoes && $p['status'] === 'publicado'): ?>
      <a class="btn" style="width:100%;margin-top:12px" href="prova.php?id=<?= $pid ?>"><?= $sit['prova'] ? 'Refazer a prova' : 'Fazer a prova' ?></a>
    <?php endif; ?>
  </div>

  <?php if (count($videos) > 1): ?>
  <div class="uc-card"><h2>Vídeos deste processo</h2>
    <ol class="uc-lista-videos">
      <?php foreach ($videos as $n => $v): $pc = (int)($prog[(int)$v['id']]['pct'] ?? 0); ?>
        <li class="<?= $pc >= UC_PCT_VIDEO ? 'ok' : '' ?>"><a class="<?= $atual && (int)$v['id'] === (int)$atual['id'] ? 'on' : '' ?>" href="processo.php?id=<?= $pid ?>&amp;i=<?= (int)$v['id'] ?>#videos"<?= $atual && (int)$v['id'] === (int)$atual['id'] ? ' aria-current="true"' : '' ?>>
          <span class="n"><?= $pc >= UC_PCT_VIDEO ? '✓' : $n + 1 ?></span><span class="t"><?= h($v['titulo']) ?><?= $v['obrigatorio'] ? '' : ' <span class="uc-mini" style="display:inline">(opcional)</span>' ?></span><span class="d"><?= (float)$v['duracao'] > 0 ? h(uc_tempo((float)$v['duracao'])) . ' · ' : '' ?><?= $pc ?>%</span></a></li>
      <?php endforeach; ?>
    </ol>
  </div>
  <?php endif; ?>

  <div class="uc-card">
    <h2>Sobre este processo</h2>
    <p class="uc-mini">Versão <?= (int)$p['versao'] ?> · atualizado em <?= h(date('d/m/Y', strtotime($p['atualizado_em']))) ?></p>
    <?php if ($dono): ?><p class="uc-mini">Responsável: <?= h((string)$dono) ?></p><?php endif; ?>
    <?php if ($p['revisar_em']): ?><p class="uc-mini">Próxima revisão: <?= h(date('d/m/Y', strtotime($p['revisar_em']))) ?></p><?php endif; ?>
    <button class="btn sec peq" type="button" id="btnAviso" style="margin-top:8px">Avisar que algo está desatualizado</button>
  </div>
</aside>
</div>

<dialog class="uc-dlg" id="dlgAviso">
  <form class="uc-form" method="dialog" id="formAviso">
    <h3>O que está desatualizado?</h3>
    <label>Conte em poucas palavras<textarea name="texto" maxlength="600" required style="font-family:inherit;min-height:110px"></textarea><span class="ex">ex: no minuto 3 a tela do Omie já mudou; o botão agora fica em Finanças &gt; Extrato</span></label>
    <div class="uc-linha-acoes"><button class="btn" type="submit">Enviar aviso</button><button class="btn sec" type="button" id="avisoCancelar">Cancelar</button><span class="uc-msg" id="avisoMsg" role="status"></span></div>
  </form>
</dialog>
<?= uc_js('uc.js') ?>
<script>
(function(){
  const PID=<?= $pid ?>;
  const bc=document.getElementById('btnCiencia');
  if(bc) bc.addEventListener('click',async()=>{bc.disabled=true;const j=await ucPost('ciencia',{processo_id:PID});if(j.ok)location.reload();else{bc.disabled=false;alert(j.msg||'Não foi possível registrar.');}});
  const dlg=document.getElementById('dlgAviso'),f=document.getElementById('formAviso'),msg=document.getElementById('avisoMsg');
  document.getElementById('btnAviso').onclick=()=>{msg.textContent='';msg.className='uc-msg';f.reset();dlg.showModal();};
  document.getElementById('avisoCancelar').onclick=()=>dlg.close();
  f.addEventListener('submit',async e=>{e.preventDefault();const j=await ucPost('aviso',{processo_id:PID,texto:f.texto.value});
    if(j.ok){msg.className='uc-msg ok';msg.textContent='Aviso enviado. Obrigado!';setTimeout(()=>dlg.close(),1200);}else{msg.className='uc-msg erro';msg.textContent=j.msg||'Não foi possível enviar.';}});
  // quando o último vídeo obrigatório fecha os 90%, atualiza o checklist ao lado
  document.addEventListener('uc:video-concluido',()=>{const s=document.createElement('div');s.className='ok-box';s.setAttribute('role','status');s.style.margin='10px 0';s.innerHTML='Vídeo concluído. <a href="'+location.pathname+'?id='+PID+'">Atualizar a página</a> para ver o próximo passo.';document.querySelector('.uc-assist').after(s);});
  const alvo=<?= json_encode($pedido && (int)$pedido['processo_id'] === $pid && $pedido['tipo'] !== 'video' ? 'item-' . (int)$pedido['id'] : '') ?>;
  if(alvo){const el=document.getElementById(alvo);if(el)setTimeout(()=>el.scrollIntoView({block:'center'}),50);}
})();
</script>
<?php uc_fechar();
