<?php
/* =====================================================================
   processo-venda/processo.php?id= — painel do processo (corretor).
   A página é montada no navegador (pv.js) a partir do estado devolvido
   pela api.php; cada campo grava ao sair dele e as conferências são
   refeitas no servidor a cada gravação.
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/api-estado.inc.php';
[$u, $proc] = pv_guard((int)($_GET['id'] ?? 0));
$estado = pv_estado((int)$proc['id'], $u);
$cfg = [
    'csrf' => csrf_token(), 'admin' => is_admin($u), 'estado' => $estado,
    'listas' => ['pagamentos' => Roteiro::PAGAMENTOS, 'tipos' => Roteiro::TIPOS_IMOVEL, 'situacoes' => Roteiro::SITUACOES, 'equipe' => Roteiro::EQUIPE, 'cidades' => Roteiro::CIDADES,
                 'formas' => Roteiro::FORMAS_ARRAS, 'parcelas' => Roteiro::TIPOS_PARCELA, 'contratos' => Roteiro::CONTRATOS, 'paredes' => Roteiro::PAREDES, 'pisos' => Roteiro::PISOS,
                 'rebaixo' => Roteiro::REBAIXO, 'recebimento' => Roteiro::RECEBIMENTO, 'aceite' => Roteiro::ACEITE, 'correcao' => Roteiro::CORRECAO, 'cub' => Roteiro::CUB_PCT, 'cub_base' => Roteiro::CUB_BASE, 'atendimentos' => Roteiro::ATENDIMENTOS],
    'pessoas' => pv_pessoas(), 'construtoras' => pv_construtoras(), 'obras' => pv_obras_nomes(),
];
portal_header('Processo de Venda', $u);
echo pv_css();
?>
<div id="pv" class="pv-app"><p class="pv-mini">Carregando…</p></div>
<script>window.PVC = <?= str_replace('</', '<\\/', json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>;</script>
<script src="/processo-venda/qrcode.js?v=1"></script>
<script src="/processo-venda/pv-util.js?v=<?= @filemtime(__DIR__ . '/pv-util.js') ?: 1 ?>"></script>
<script src="/processo-venda/pv-foto.js?v=<?= @filemtime(__DIR__ . '/pv-foto.js') ?: 1 ?>"></script>
<script src="/capa-financeira/cf-cod.js?v=<?= @filemtime(__DIR__ . '/../capa-financeira/cf-cod.js') ?: 1 ?>" data-csrf="<?= h(csrf_token()) ?>"></script>
<script src="/processo-venda/pv.js?v=<?= @filemtime(__DIR__ . '/pv.js') ?: 1 ?>"></script>
<?php portal_footer();
