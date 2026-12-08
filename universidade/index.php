<?php
/* universidade/index.php — entrada da Universidade Camargo: as áreas que o
   usuário enxerga, os processos de cada uma e a situação do treinamento dele. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
$u = require_tool('universidade');
uc_instalar_se_preciso();

$areas = uc_areas();
$visiveis = uc_areas_visiveis($u);
$procs = []; $porArea = [];
if ($visiveis) {
    foreach (db()->query('SELECT * FROM uc_processos WHERE area_id IN (' . implode(',', $visiveis) . ') ORDER BY ordem, titulo')->fetchAll() as $p) {
        if ($p['status'] !== 'publicado' && !uc_edita($u, (int)$p['area_id'])) continue;
        $procs[] = $p; $porArea[(int)$p['area_id']][] = $p;
    }
}
$publicados = array_values(array_filter($procs, fn($p) => $p['status'] === 'publicado'));
$sit = uc_situacao($publicados, [(int)$u['id']])[(int)$u['id']] ?? [];
$concl = count(array_filter($sit, fn($s) => $s['estado'] === 'certificado'));
$refazer = count(array_filter($sit, fn($s) => $s['estado'] === 'reciclar'));
$filhos = [];
foreach ($areas as $id => $a) $filhos[(int)$a['parent_id']][] = $id;

$sub = $publicados ? 'Você concluiu ' . $concl . ' de ' . count($publicados) . ' processo' . (count($publicados) > 1 ? 's' : '') . ($refazer ? ' · ' . $refazer . ' para refazer porque o processo mudou' : '') . '.'
                   : 'Processos padrão, instruções de trabalho e treinamentos de cada área.';
$acoes = (uc_edita_alguma($u) ? '<a class="btn sec" href="painel.php">Painel de treinamento</a>' : '') . (is_admin($u) ? '<a class="btn sec" href="areas.php">Áreas</a>' : '');
uc_abrir($u, 'Universidade Camargo', $sub, [], $acoes);

/** Cartões dos processos de uma área. */
$cartoes = function (int $areaId) use ($porArea, $sit, $u): void {
    $lista = $porArea[$areaId] ?? [];
    $edita = uc_edita($u, $areaId);
    if (!$lista && !$edita) { echo '<div class="uc-vazio">Ainda não há processos publicados nesta área.</div>'; return; }
    echo '<div class="uc-procs">';
    foreach ($lista as $p) {
        $s = $sit[(int)$p['id']] ?? null;
        echo '<a class="uc-proc" href="processo.php?id=' . (int)$p['id'] . '"><span class="nm">' . h($p['titulo']) . '</span><span class="ds">' . h($p['resumo']) . '</span><span class="rod">';
        if ($p['status'] !== 'publicado') echo '<span class="uc-selo uc-rascunho">Rascunho · só quem edita vê</span>';
        elseif ($s) echo '<span class="uc-barra' . ($s['estado'] === 'certificado' ? ' ok' : '') . '"><i style="width:' . (int)$s['pct'] . '%"></i></span>' . uc_selo($s['estado']);
        echo '</span></a>';
    }
    if ($edita) echo '<button type="button" class="uc-proc uc-novo" data-area="' . $areaId . '" style="border-style:dashed;cursor:pointer;font:inherit;text-align:left"><span class="nm" style="color:var(--moss)">+ Novo processo</span><span class="ds">Cria um rascunho nesta área para você montar.</span></button>';
    echo '</div>';
};

if (!$visiveis) {
    echo '<div class="aviso">Nenhuma área da Universidade está liberada para o seu acesso ainda. Fale com o administrador do portal.</div>';
} else {
    foreach ($filhos[0] ?? [] as $raiz) {
        // a área de cima aparece se o usuário a enxerga ou enxerga alguma subárea
        $subs = array_values(array_filter($filhos[$raiz] ?? [], fn($id) => in_array($id, $visiveis, true)));
        $veRaiz = in_array($raiz, $visiveis, true);
        if (!$veRaiz && !$subs) continue;
        echo '<section class="uc-area"><h2 class="uc-area-tit">' . h($areas[$raiz]['nome']) . ($areas[$raiz]['descricao'] !== '' ? '<small>' . h($areas[$raiz]['descricao']) . '</small>' : '') . '</h2>';
        if ($veRaiz && (!empty($porArea[$raiz]) || !$subs)) { echo '<div style="margin-top:10px">'; $cartoes($raiz); echo '</div>'; }
        foreach ($subs as $sid) {
            echo '<h3 class="uc-sub-tit">' . h($areas[$sid]['nome']) . (uc_edita($u, $sid) ? ' <a class="uc-mini" href="painel.php?area=' . $sid . '">ver quem já treinou</a>' : '') . '</h3>';
            $cartoes($sid);
        }
        echo '</section>';
    }
}
?>
<dialog class="uc-dlg" id="dlgNovo">
  <form class="uc-form" method="dialog" id="formNovo">
    <h3>Novo processo</h3>
    <label>Nome do processo<input type="text" name="titulo" maxlength="160" required autocomplete="off"><span class="ex">ex: Conciliação Bancária</span></label>
    <div class="uc-linha-acoes"><button class="btn" type="submit">Criar rascunho</button><button class="btn sec" type="button" id="novoCancelar">Cancelar</button><span class="uc-msg erro" id="novoMsg" role="alert"></span></div>
  </form>
</dialog>
<?= uc_js('uc.js') ?>
<script>
(function(){
  const dlg=document.getElementById('dlgNovo'), f=document.getElementById('formNovo'), msg=document.getElementById('novoMsg'); let area=0;
  document.querySelectorAll('.uc-novo').forEach(b=>b.addEventListener('click',()=>{area=b.dataset.area;msg.textContent='';f.reset();dlg.showModal();}));
  document.getElementById('novoCancelar').onclick=()=>dlg.close();
  f.addEventListener('submit',async e=>{e.preventDefault();const j=await ucPost('proc_criar',{area_id:area,titulo:f.titulo.value});if(j.ok)location.href='editar.php?id='+j.id;else msg.textContent=j.msg||'Não foi possível criar.';});
})();
</script>
<?php uc_fechar();
