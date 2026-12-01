<?php
/* =====================================================================
   capa-financeira/cod-conflitos.php — relatório (só admin) dos CODs que já estão
   em mais de uma venda: capas, vendas do formulário e processos de venda cujo COD
   aparece em outro lugar (capa, venda, processo ou títulos do Omie) sem liberação.
   Serve para limpar o que ficou de antes da trava de COD.
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/_cod.php';

$u = require_tool('capa-financeira');
if (!is_admin($u)) { http_response_code(403); portal_header('CODs em conflito', $u); echo '<div class="erro">Só administradores veem este relatório.</div>'; portal_footer(); exit; }
$pdo = db();
@set_time_limit(110);

$ix = OmieApi::contas() ? cf_cod_omie_indice(!empty($_GET['reler']), 15) : ['completo' => true, 'progresso' => ''];
$linhas = [];   // cod → [[tipo, titulo, link, usos]]
$t0 = microtime(true); $cortou = false;

// capas (a versão mais nova de cada cadeia)
foreach ($pdo->query("SELECT * FROM cf_capas WHERE status IN ('revisao','confirmada') AND cod IS NOT NULL AND cod <> '' ORDER BY id DESC") as $c) {
    if ((microtime(true) - $t0) > 60) { $cortou = true; break; }
    $b = cf_cod_bloqueio_capa($pdo, $c);
    if ($b) $linhas[$b['cod']][] = ['Capa #' . $c['id'] . ' (' . $c['status'] . ')', (string)$c['cliente'], '/capa-financeira/revisar.php?id=' . $c['id'], $b['usos']];
}
// vendas do formulário
try {
    foreach ($pdo->query("SELECT id, cod_imovel, construtora FROM cv_vendas WHERE status <> 'cancelada' AND cod_imovel <> ''") as $v) {
        if ((microtime(true) - $t0) > 80) { $cortou = true; break; }
        $b = cf_cod_conferir($pdo, (string)$v['cod_imovel'], cf_cod_ctx_venda($pdo, (int)$v['id']));
        if ($b) $linhas[$b['cod']][] = ['Venda #' . $v['id'] . ' (formulário)', (string)$v['construtora'], '/capa-financeira/vendas/editar.php?id=' . $v['id'], $b['usos']];
    }
} catch (Throwable $e) {}
// processos de venda
try {
    foreach ($pdo->query("SELECT id, status, obra, dados FROM pv_processos WHERE status NOT IN ('cancelado','recusado')") as $p) {
        $d = json_decode((string)$p['dados'], true) ?: []; $cod = cf_cod_norm($d['R']['cod'] ?? '');
        if ($cod === '' || (microtime(true) - $t0) > 95) continue;
        $b = cf_cod_conferir($pdo, $cod, cf_cod_ctx_processo($pdo, (int)$p['id'], $d));
        if ($b) $linhas[$b['cod']][] = ['Processo #' . $p['id'] . ' (' . $p['status'] . ')', (string)$p['obra'], '/processo-venda/processo.php?id=' . $p['id'], $b['usos']];
    }
} catch (Throwable $e) {}
ksort($linhas, SORT_NATURAL);

portal_header('CODs em conflito', $u);
cf_cabecalho('CODs em conflito', count($linhas) . ' COD(s) usados em mais de uma venda, sem liberação de administrador. Abra cada item e corrija o COD — ou libere, se for mesmo para seguir assim (ex.: unidade revendida depois de distrato).', [['Capa Financeira', '/capa-financeira/'], ['CODs em conflito', null]], 'capas');
if (!$ix['completo']) echo '<div class="aviso"><b>A leitura dos títulos do Omie ainda não terminou</b> (' . h($ix['progresso']) . '). Recarregue a página para continuar — os conflitos com o Omie podem estar incompletos.</div>';
if ($cortou) echo '<div class="aviso">O relatório passou do tempo e foi cortado: recarregue para ver o restante.</div>';
?>
<p><a class="btn cf-btn-sec" href="?reler=1" onclick="return confirm('Reler todos os títulos do Omie (leva alguns minutos, em várias recargas)?')">Reler títulos do Omie</a></p>
<?php if (!$linhas): ?><div class="cf-pend ok">Nenhum COD em conflito.</div><?php else: ?>
<div class="cf-tbl-wrap"><table class="grid cf-tbl"><thead><tr><th>COD</th><th>Onde está travado</th><th>Também usado em</th></tr></thead><tbody>
<?php foreach ($linhas as $cod => $itens): foreach ($itens as $i => [$tit, $quem, $link, $usos]): ?>
<tr><?php if ($i === 0): ?><td rowspan="<?= count($itens) ?>"><b><?= h((string)$cod) ?></b></td><?php endif; ?>
  <td><a href="<?= h($link) ?>" target="_blank"><?= h($tit) ?></a><br><small><?= h($quem) ?></small></td>
  <td><small><?= implode('<br>', array_map(fn($x) => h($x['titulo']) . ($x['detalhe'] !== '' ? ' — ' . h(mb_substr($x['detalhe'], 0, 90)) : ''), $usos)) ?></small></td></tr>
<?php endforeach; endforeach; ?>
</tbody></table></div>
<?php endif;
portal_footer();
