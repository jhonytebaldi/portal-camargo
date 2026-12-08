<?php
/* universidade/areas.php — árvore de áreas da Universidade (só admin).
   Quem vê/edita cada área é marcado em Admin › Usuários. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
$u = require_tool('universidade');
if (!is_admin($u)) { http_response_code(403); exit('Apenas administradores.'); }
uc_instalar_se_preciso();
$areas = uc_areas();
$n = db()->query('SELECT area_id, COUNT(*) FROM uc_processos GROUP BY area_id')->fetchAll(PDO::FETCH_KEY_PAIR);
$filhos = []; foreach ($areas as $id => $a) $filhos[(int)$a['parent_id']][] = $id;
uc_abrir($u, 'Áreas', 'Área nova já entra como “ver e treinar” para todos que têm a Universidade liberada; restrições são feitas em Admin › Usuários. A permissão numa área vale para as subáreas.', ['Áreas' => '']);

$linha = function (int $id, int $nivel) use (&$linha, $areas, $filhos, $n): void {
    $a = $areas[$id];
    echo '<form class="uc-item-ed uc-area-ed" data-id="' . $id . '" style="margin-left:' . ($nivel * 28) . 'px"><div class="uc-form"><div class="uc-g3">'
       . '<label>Nome<input type="text" name="nome" maxlength="120" required value="' . h($a['nome']) . '"></label>'
       . '<label>Descrição curta<input type="text" name="descricao" maxlength="255" value="' . h($a['descricao']) . '"></label>'
       . '<label>Fica dentro de<select name="parent_id"><option value="">(área principal)</option>';
    foreach ($areas as $oid => $o) if ($oid !== $id && !(int)$o['parent_id']) echo '<option value="' . $oid . '"' . ((int)$a['parent_id'] === $oid ? ' selected' : '') . '>' . h($o['nome']) . '</option>';
    echo '</select></label></div><div class="uc-linha-acoes"><label style="display:flex;gap:8px;align-items:center">Ordem<input type="number" name="ordem" value="' . (int)$a['ordem'] . '" style="width:90px;margin:0"></label>'
       . '<button class="btn peq" type="submit">Salvar</button><button class="btn perigo peq" type="button" data-arquivar>Remover área</button>'
       . '<span class="uc-mini">' . (int)($n[$id] ?? 0) . ' processo(s)</span><span class="uc-msg" role="status"></span></div></div></form>';
    foreach ($filhos[$id] ?? [] as $f) $linha($f, $nivel + 1);
};
foreach ($filhos[0] ?? [] as $raiz) $linha($raiz, 0);
?>
<div class="uc-card" style="margin-top:20px"><h2>Nova área</h2>
<form class="uc-form uc-area-ed" data-id="0"><div class="uc-g3">
  <label>Nome<input type="text" name="nome" maxlength="120" required><span class="ex">ex: Marketing</span></label>
  <label>Descrição curta<input type="text" name="descricao" maxlength="255"></label>
  <label>Fica dentro de<select name="parent_id"><option value="">(área principal)</option><?php foreach ($areas as $oid => $o) if (!(int)$o['parent_id']) echo '<option value="' . $oid . '">' . h($o['nome']) . '</option>'; ?></select></label>
</div><input type="hidden" name="ordem" value="<?= (count($areas) + 1) * 10 ?>">
<div class="uc-linha-acoes"><button class="btn" type="submit">Criar área</button><span class="uc-msg" role="status"></span></div></form></div>
<div class="uc-card" style="margin-top:20px"><h2>Processamento automático dos vídeos <small><?= uc_automacao_ligada() ? 'ligado' : 'desligado' ?></small></h2>
  <p>Com a chave gerada, todo vídeo novo entra numa fila: uma rotina agendada do Claude baixa o vídeo, gera a legenda com os tempos, marca os capítulos e escreve um rascunho do tutorial (instrução com telas e GIFs), do POP e das questões. O vídeo só aparece para quem treina quando a legenda fica pronta; os textos esperam a aprovação de quem edita.</p>
  <div class="uc-linha-acoes"><button class="btn<?= uc_automacao_ligada() ? ' sec' : '' ?>" type="button" id="btnToken"><?= uc_automacao_ligada() ? 'Gerar nova chave (a anterior deixa de valer)' : 'Gerar chave e ligar' ?></button><span class="uc-msg" id="tokenMsg" role="status"></span></div>
  <div id="tokenBox" hidden class="uc-form" style="margin-top:10px"><label>Chave de serviço — copie agora, ela não será mostrada de novo<input type="text" id="tokenVal" readonly onclick="this.select()" style="font-family:ui-monospace,Consolas,monospace"></label></div>
  <form class="uc-form" id="formGloss" style="margin-top:16px"><label>Glossário — nomes que a transcrição precisa acertar
    <textarea name="glossario" style="min-height:90px;font-family:inherit"><?= h(uc_cfg('glossario')) ?></textarea><span class="ex">ex: Omie, Sicredi, Sicoob, Asaas, OFX, Busca Bancos, MZ7, GBRAC, Monteluce (separe por vírgula)</span></label>
    <div class="uc-linha-acoes"><button class="btn sec peq" type="submit">Salvar glossário</button><span class="uc-msg" role="status"></span></div></form>
</div>
<?= uc_js('uc.js') ?>
<script>
(function(){
  const bt=document.getElementById('btnToken'),tm=document.getElementById('tokenMsg');
  bt.addEventListener('click',async()=>{if(bt.dataset.c!=='1'){bt.dataset.c='1';bt.textContent='Confirmar: gerar chave';return;}bt.disabled=true;const j=await ucPost('token_gerar',{});
    if(j.ok){document.getElementById('tokenBox').hidden=false;document.getElementById('tokenVal').value=j.token;tm.className='uc-msg ok';tm.textContent='Chave gerada.';}else{bt.disabled=false;tm.className='uc-msg erro';tm.textContent=j.msg||'Erro.';}});
  const fg=document.getElementById('formGloss');
  fg.addEventListener('submit',async e=>{e.preventDefault();const m=fg.querySelector('.uc-msg');const j=await ucPost('glossario_salvar',{glossario:fg.glossario.value});m.className='uc-msg '+(j.ok?'ok':'erro');m.textContent=j.ok?'Salvo.':(j.msg||'Erro.');});
})();
</script>
<script>
document.querySelectorAll('.uc-area-ed').forEach(f=>{
  const m=f.querySelector('.uc-msg');
  f.addEventListener('submit',async e=>{e.preventDefault();const j=await ucPost('area_salvar',{area_id:f.dataset.id,nome:f.nome.value,descricao:f.descricao.value,parent_id:f.parent_id.value,ordem:f.ordem.value});
    if(j.ok)location.reload();else{m.className='uc-msg erro';m.textContent=j.msg||'Não foi possível salvar.';}});
  const b=f.querySelector('[data-arquivar]');
  if(b)b.addEventListener('click',async()=>{if(b.dataset.c!=='1'){b.dataset.c='1';b.textContent='Confirmar remoção';return;}
    const j=await ucPost('area_arquivar',{area_id:f.dataset.id});if(j.ok)location.reload();else{m.className='uc-msg erro';m.textContent=j.msg||'Não foi possível remover.';b.dataset.c='';b.textContent='Remover área';}});
});
</script>
<?php uc_fechar();
