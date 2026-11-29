<?php
/* =====================================================================
   processo-venda/index.php — lista dos processos e abertura de um novo.
   A abertura pede só o mínimo (imóvel, forma de pagamento e nome+celular
   dos compradores) para o corretor já entregar o QR code ao cliente.
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
$u = require_tool('processo-venda');
$erro = ''; $duplicado = 0;
// troca de imóvel: abre um processo novo com os compradores, as respostas e os documentos de outro (?de=<id>)
$origem = null; $origComps = [];
if (($deId = (int)($_POST['de'] ?? $_GET['de'] ?? 0)) > 0) {
    $o = pv_carregar($deId);
    if ($o && pv_pode($u, $o) && $o['status'] !== 'concluido') { $origem = $o; $origComps = pv_compradores($deId); }
    if ($origem && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $_POST += ['pagamento' => $origem['pagamento'], 'A8' => (string)($origem['dados']['A8'] ?? 'nao'), 'A8_revenda' => (string)($origem['dados']['A8_revenda'] ?? '')];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $obra = mb_substr(trim((string)($_POST['obra'] ?? '')), 0, 160);
    $unidade = mb_substr(trim((string)($_POST['unidade'] ?? '')), 0, 80);
    $pag = (string)($_POST['pagamento'] ?? '');
    $comps = [];
    if ($origem) foreach ($origComps as $oc) $comps[] = [(string)$oc['nome'], (string)$oc['celular'], null];
    else foreach ((array)($_POST['c_nome'] ?? []) as $i => $nome) {
        $cel = Roteiro::digitos((string)($_POST['c_cel'][$i] ?? ''));
        if (trim((string)$nome) === '' && $cel === '') continue;
        [$nome, $en] = pv_nome_comprador((string)$nome);
        if ($en) { $erro = 'Comprador ' . ($i + 1) . ': ' . $en; break; }
        if (strlen($cel) < 10 || strlen($cel) > 11) { $erro = 'Comprador ' . ($i + 1) . ': digite o celular com DDD.'; break; }
        $comps[] = [$nome, $cel, json_decode((string)($_POST['c_omie'][$i] ?? ''), true)];
    }
    if ($erro === '' && $obra === '') $erro = 'Diga qual é a obra.';
    if ($erro === '' && !isset(Roteiro::PAGAMENTOS[$pag])) $erro = 'Escolha como o cliente vai pagar.';
    if ($erro === '' && !isset(Roteiro::TIPOS_IMOVEL[$_POST['A3'] ?? ''])) $erro = 'Escolha o tipo de imóvel.';
    if ($erro === '' && !isset(Roteiro::SITUACOES[$_POST['A4'] ?? ''])) $erro = 'Escolha a situação do imóvel.';
    if ($erro === '' && !in_array($_POST['A8'] ?? '', ['sim', 'nao'], true)) $erro = 'Responda se tem carro na negociação.';
    if ($erro === '' && !$comps) $erro = 'Inclua ao menos um comprador.';
    if ($erro === '' && count($comps) > 6) $erro = 'Limite de 6 compradores por processo.';
    // clique duplo ou processo repetido: mesmo primeiro comprador na mesma obra, ainda em aberto
    if ($erro === '' && empty($_POST['mesmo_assim'])) {
        $st = db()->prepare("SELECT p.id, p.unidade, p.criado_em, p.criado_por FROM pv_processos p JOIN pv_compradores c ON c.processo_id = p.id AND c.ordem = 1
                             WHERE p.status NOT IN ('cancelado','recusado','concluido') AND p.obra = ? AND c.nome = ? ORDER BY p.id DESC LIMIT 1");
        $st->execute([$obra, $comps[0][0]]);
        if ($dup = $st->fetch()) {
            if ((int)$dup['criado_por'] === (int)$u['id'] && strtotime((string)$dup['criado_em']) > time() - 120) { header('Location: /processo-venda/processo.php?id=' . (int)$dup['id']); exit; }   // clique duplo: abre o que acabou de ser criado
            $duplicado = (int)$dup['id'];
            $erro = 'Já existe o processo #' . $duplicado . ' em aberto para ' . $comps[0][0] . ' nesta obra' . ($dup['unidade'] !== '' ? ' (unidade ' . $dup['unidade'] . ')' : '') . '.';
        }
    }
    if ($erro === '') {
        $pdo = db();
        $d = ['A1' => Roteiro::digitos((string)($_POST['A1'] ?? '')), 'A3' => (string)$_POST['A3'], 'A4' => (string)$_POST['A4'], 'A8' => (string)$_POST['A8'],
              'A8_revenda' => mb_substr(trim((string)($_POST['A8_revenda'] ?? '')), 0, 160),
              'A7' => ['corretor1' => ['nome' => (string)$u['nome'], 'user_id' => (int)$u['id']], 'diretor1' => ['nome' => pv_diretores()[0], 'user_id' => null], 'diretor2' => ['nome' => pv_diretores()[1], 'user_id' => null]],
              'V1' => ['nome' => mb_substr(trim((string)($_POST['vendedor'] ?? '')), 0, 160)],
              'V2' => ['rua' => mb_substr(trim((string)($_POST['rua'] ?? '')), 0, 160), 'numero' => mb_substr(trim((string)($_POST['numero'] ?? '')), 0, 20), 'bairro' => mb_substr(trim((string)($_POST['bairro'] ?? '')), 0, 160),
                       'cidade' => in_array($_POST['cidade'] ?? '', Roteiro::CIDADES, true) ? (string)$_POST['cidade'] : '', 'cep' => Roteiro::digitos((string)($_POST['cep'] ?? ''))]];
        if (($v = Roteiro::dinheiro($_POST['valor'] ?? '')) !== null && $v > 0) $d['V4'] = $v;
        // o que o Robust trouxe de características já entra como rascunho do protocolo; as da obra já vendida têm preferência
        $R = array_filter(['m2' => Roteiro::dinheiro($_POST['m2'] ?? '') ?? '', 'vagas' => Roteiro::digitos((string)($_POST['vagas'] ?? '')), 'quartos' => Roteiro::digitos((string)($_POST['quartos'] ?? '')),
                           'suite' => (int)($_POST['suites'] ?? 0) > 0 ? 'sim' : '', 'entrega' => preg_match('/^\d{4}-\d{2}$/', (string)($_POST['entrega'] ?? '')) ? (string)$_POST['entrega'] : ''], fn($x) => $x !== '' && $x !== null);
        $d['R'] = (pv_obra($obra) ?? []) + $R;
        if ($origem) {                                   // equipe e testemunhas acompanham os compradores
            $d['origem'] = (int)$origem['id'];
            if (!empty($origem['dados']['A7'])) $d['A7'] = (array)$origem['dados']['A7'];
            if (!empty($origem['dados']['testemunhas'])) $d['testemunhas'] = (array)$origem['dados']['testemunhas'];
        }
        $pdo->beginTransaction();
        try {
            $agora = pv_agora();
            $pdo->prepare('INSERT INTO pv_processos (status, versao, obra, unidade, construtora, pagamento, dados, rev, criado_por, criado_em, atualizado_por, atualizado_em) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute(['aberto', 1, $obra, $unidade, $d['V1']['nome'], $pag, json_encode($d, JSON_UNESCAPED_UNICODE), 1, (int)$u['id'], $agora, (int)$u['id'], $agora]);
            $id = (int)$pdo->lastInsertId();
            if ($origem) pv_trocar_imovel_copiar($origem, $origComps, $id, $u);
            else foreach ($comps as $i => [$nome, $cel, $om]) pv_add_comprador($id, $nome, $cel, $i + 1, pv_pre_respostas($om, $nome));
            pv_hist($id, 'abriu', ($origem ? 'Troca de imóvel (veio do processo #' . (int)$origem['id'] . ', ' . $origem['obra'] . '): ' : 'Abriu o processo: ') . $obra . ($unidade !== '' ? ', unidade ' . $unidade : '') . ' — ' . Roteiro::PAGAMENTOS[$pag], $u);
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
        if ($origem) pv_trocar_imovel_encerrar($origem, $id, $u);
        header('Location: /processo-venda/processo.php?id=' . $id);
        exit;
    }
}

// lista: admin vê todos; os demais, os que abriram, os em que participam e os das equipes que enxergam
$todos = db()->query("SELECT p.*, u.nome AS criado_nome FROM pv_processos p LEFT JOIN users u ON u.id = p.criado_por ORDER BY p.atualizado_em DESC LIMIT 400")->fetchAll();
$lista = [];
foreach ($todos as $p) { $p['dados'] = json_decode((string)($p['dados'] ?? ''), true) ?: []; if (pv_pode($u, $p)) $lista[] = $p; }
$ids = array_map(fn($p) => (int)$p['id'], $lista); $compPor = [];
if ($ids) {
    foreach (db()->query('SELECT processo_id, nome, respostas, concluido_em FROM pv_compradores WHERE processo_id IN (' . implode(',', $ids) . ') ORDER BY ordem, id') as $c) $compPor[(int)$c['processo_id']][] = $c;
}
$novo = isset($_GET['novo']) || $erro !== '' || $origem;
$p = fn(string $k, string $pad = '') => h((string)($_POST[$k] ?? $pad));

portal_header('Processo de Venda', $u);
echo pv_css();
?>
<script>
(function () {   // aviso deixado pela tela do processo (ex.: "Processo #12 excluído")
  let m = ''; try { m = sessionStorage.getItem('pv-aviso') || ''; sessionStorage.removeItem('pv-aviso'); } catch (e) {}
  if (!m) return;
  document.addEventListener('DOMContentLoaded', () => { const d = document.createElement('div'); d.className = 'pv-soma ok'; d.setAttribute('role', 'status'); d.textContent = m; const alvo = document.querySelector('.pv-card, .pv-linha, table'); if (alvo) alvo.before(d); });
})();
</script>
<div class="pv-top">
  <div><nav class="pv-trilha"><a href="/">Portal</a> › <b>Processo de Venda</b></nav>
  <h1 class="home-titulo">Processo de Venda</h1>
  <p class="home-sub">Proposta, pré-análise, documentos e protocolo de contrato num lugar só.</p></div>
  <div class="pv-acoes"><?php if (is_admin($u)): ?><a class="btn sec" href="configuracoes.php">Configurações</a><?php endif; ?><?php if (!$novo): ?><a class="btn" href="?novo=1">Novo processo</a><?php endif; ?></div>
</div>

<?php if ($novo): ?>
<form method="post" class="pv-card pv-form" id="abertura" autocomplete="off">
  <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
  <?php if ($origem): ?>
  <input type="hidden" name="de" value="<?= (int)$origem['id'] ?>">
  <h2>Trocar o imóvel</h2>
  <p class="pv-mini">Abre um processo novo para <b><?= h(implode(' e ', array_map(fn($c) => Roteiro::nomeComprador($c['resp'], (string)$c['nome']), $origComps))) ?></b> com outro imóvel. As respostas e os documentos pessoais já enviados vêm junto; proposta, pré-análise, termos e protocolo são gerados de novo. O processo #<?= (int)$origem['id'] ?> (<?= h($origem['obra']) ?>) fica guardado no histórico, como <?= $origem['status'] === 'recusado' ? 'recusado' : 'cancelado' ?>.</p>
  <?php else: ?>
  <h2>Novo processo</h2>
  <?php endif; ?>
  <?php if ($erro !== ''): ?><div class="erro" role="alert"><?= h($erro) ?><?php if ($duplicado): ?> <a href="processo.php?id=<?= $duplicado ?>">Abrir o processo #<?= $duplicado ?></a> ou <button class="pv-link" name="mesmo_assim" value="1">criar outro mesmo assim</button>.<?php endif; ?></div><?php endif; ?>

  <fieldset><legend>Imóvel</legend>
    <div class="pv-linha">
      <label class="curto">Código no Robust<input name="A1" id="A1" inputmode="numeric" value="<?= $p('A1') ?>"><small class="pv-ex">opcional · ex.: 1138</small></label>
      <button type="button" class="btn sec" id="puxar">Puxar dados</button>
      <span class="pv-mini" id="puxar-msg" role="status">Comece por aqui: o código traz endereço, tipo e construtora. Não vira o COD da venda.</span>
    </div>
    <div class="pv-linha">
      <label>Nome do empreendimento<input name="obra" id="obra" required list="dl-obras" autocomplete="off" value="<?= $p('obra') ?>"><small class="pv-ex">ex.: ROCHA Rua Xaxim - Iririú (construtor em maiúsculas + rua - bairro)</small></label>
      <datalist id="dl-obras"><?php foreach (pv_obras_nomes() as $o): ?><option value="<?= h($o) ?>"><?php endforeach; ?></datalist>
      <label class="curto">Unidade<input name="unidade" value="<?= $p('unidade') ?>"><small class="pv-ex">ex.: 02</small></label>
    </div>
    <div class="pv-linha">
      <label class="curto">CEP do imóvel<input name="cep" id="cep" inputmode="numeric" value="<?= $p('cep') ?>"><small class="pv-ex">ex.: 89201-000</small></label>
      <span class="pv-mini" id="cep-msg" role="status">Digite o CEP e o endereço vem preenchido.</span>
    </div>
    <div class="pv-linha">
      <label>Rua<input name="rua" id="rua" value="<?= $p('rua') ?>"></label>
      <label class="curto">Número<input name="numero" id="numero" value="<?= $p('numero') ?>"></label>
      <label>Bairro<input name="bairro" id="bairro" value="<?= $p('bairro') ?>"></label>
      <label class="curto">Cidade<select name="cidade" id="cidade"><option value=""></option><?php foreach (Roteiro::CIDADES as $c): ?><option<?= ($_POST['cidade'] ?? 'Joinville') === $c ? ' selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?></select></label>
    </div>
    <input type="hidden" name="valor" id="valor" value="<?= $p('valor') ?>"><input type="hidden" name="vendedor" id="vendedor" value="<?= $p('vendedor') ?>">
    <?php foreach (['m2', 'vagas', 'quartos', 'suites', 'entrega'] as $k): ?><input type="hidden" name="<?= $k ?>" id="<?= $k ?>" value="<?= $p($k) ?>"><?php endforeach; ?>
    <div class="pv-linha">
      <div class="pv-grupo" role="radiogroup" aria-label="Tipo de imóvel"><span>Tipo de imóvel</span>
        <?php foreach (Roteiro::TIPOS_IMOVEL as $k => $r): ?><label class="pv-radio"><input type="radio" name="A3" value="<?= $k ?>" required<?= ($_POST['A3'] ?? '') === $k ? ' checked' : '' ?>><span><?= h($r) ?></span></label><?php endforeach; ?></div>
      <div class="pv-grupo" role="radiogroup" aria-label="Situação"><span>Situação</span>
        <?php foreach (Roteiro::SITUACOES as $k => $r): ?><label class="pv-radio"><input type="radio" name="A4" value="<?= $k ?>" required<?= ($_POST['A4'] ?? 'planta') === $k ? ' checked' : '' ?>><span><?= h($r) ?></span></label><?php endforeach; ?></div>
    </div>
  </fieldset>

  <fieldset><legend>Negociação</legend>
    <div class="pv-linha">
      <div class="pv-grupo" role="radiogroup" aria-label="Como o cliente vai pagar"><span>Como o cliente vai pagar?</span>
        <?php foreach (Roteiro::PAGAMENTOS as $k => $r): ?><label class="pv-radio"><input type="radio" name="pagamento" value="<?= $k ?>" required<?= ($_POST['pagamento'] ?? 'financiamento') === $k ? ' checked' : '' ?>><span><?= h($r) ?></span></label><?php endforeach; ?></div>
      <div class="pv-grupo" role="radiogroup" aria-label="Carro na negociação"><span>Tem carro na negociação?</span>
        <label class="pv-radio"><input type="radio" name="A8" value="nao" required<?= ($_POST['A8'] ?? 'nao') === 'nao' ? ' checked' : '' ?>><span>Não</span></label>
        <label class="pv-radio"><input type="radio" name="A8" value="sim"<?= ($_POST['A8'] ?? '') === 'sim' ? ' checked' : '' ?>><span>Sim</span></label></div>
      <label id="revenda-l"<?= ($_POST['A8'] ?? '') === 'sim' ? '' : ' hidden' ?>>Qual revenda?<input name="A8_revenda" value="<?= $p('A8_revenda') ?>"></label>
    </div>
  </fieldset>

  <?php if (!$origem): ?>
  <fieldset><legend>Compradores</legend>
    <p class="pv-mini">Nome completo e celular de cada um. Quem já é cliente aparece enquanto você digita: escolha para trazer CPF e endereço do Omie já preenchidos. Cada comprador recebe o próprio QR code.</p>
    <div id="comps">
      <?php $nomes = (array)($_POST['c_nome'] ?? ['']); foreach ($nomes as $i => $n): ?>
      <div class="pv-linha comp"><input type="hidden" name="c_omie[]" value="<?= h((string)($_POST['c_omie'][$i] ?? '')) ?>"><label>Nome completo<input name="c_nome[]" value="<?= h((string)$n) ?>"<?= $i === 0 ? ' required' : '' ?>></label>
        <label class="curto">Celular<input name="c_cel[]" type="tel" inputmode="tel" value="<?= h((string)($_POST['c_cel'][$i] ?? '')) ?>"<?= $i === 0 ? ' required' : '' ?>><small class="pv-ex">ex.: (47) 99999-0000</small></label></div>
      <?php endforeach; ?>
    </div>
    <button type="button" class="btn sec" id="mais">Adicionar comprador</button>
  </fieldset>
  <?php endif; ?>

  <div class="pv-acoes"><a href="<?= $origem ? 'processo.php?id=' . (int)$origem['id'] : '/processo-venda/' ?>" class="btn sec">Cancelar</a><button class="btn"><?= $origem ? 'Abrir o processo com o novo imóvel' : 'Abrir processo e gerar os QR codes' ?></button></div>
</form>
<script src="/processo-venda/pv-util.js?v=<?= @filemtime(__DIR__ . '/pv-util.js') ?: 1 ?>"></script>
<script>
(function () {
  const $ = id => document.getElementById(id), csrf = <?= json_encode(csrf_token()) ?>;
  const fone = d => { d = d.replace(/\D+/g, '').slice(0, 11); if (d.length < 3) return d; if (d.length < 7) return '(' + d.slice(0, 2) + ') ' + d.slice(2); if (d.length < 11) return '(' + d.slice(0, 2) + ') ' + d.slice(2, 6) + '-' + d.slice(6); return '(' + d.slice(0, 2) + ') ' + d.slice(2, 7) + '-' + d.slice(7); };
  document.addEventListener('input', e => { if (e.target.name === 'c_cel[]') e.target.value = fone(e.target.value); });
  if ($('mais')) $('mais').onclick = () => {
    if (document.querySelectorAll('#comps .comp').length >= 6) return;
    const d = document.createElement('div'); d.className = 'pv-linha comp';
    d.innerHTML = '<input type="hidden" name="c_omie[]"><label>Nome completo<input name="c_nome[]"></label><label class="curto">Celular<input name="c_cel[]" type="tel" inputmode="tel"><small class="pv-ex">ex.: (47) 99999-0000</small></label>';
    $('comps').appendChild(d); ligarComp(d); d.querySelector('input[name="c_nome[]"]').focus();
  };
  function ligarComp(linha) {
    const nome = linha.querySelector('input[name="c_nome[]"]'), oculto = linha.querySelector('input[name="c_omie[]"]'), cel = linha.querySelector('input[name="c_cel[]"]');
    nome.addEventListener('input', () => { oculto.value = ''; });          // mudou o nome à mão: deixa de valer o cadastro escolhido
    PVU.omie(nome, {csrf, aoEscolher: c => { oculto.value = JSON.stringify(c); if (!cel.value && c.celular) cel.value = fone(c.celular); let m = linha.querySelector('.pv-omie'); if (!m) { m = document.createElement('p'); m.className = 'pv-omie ok'; linha.appendChild(m); } m.textContent = 'Cadastro do Omie: ' + PVU.fmtDoc(c.doc) + (c.rua ? ' · ' + c.rua + (c.numero ? ', ' + c.numero : '') + (c.cidade ? ' · ' + c.cidade : '') : ''); }});
  }
  document.querySelectorAll('#comps .comp').forEach(ligarComp);
  $('cep').addEventListener('input', async function () {
    const d = this.value.replace(/\D+/g, '').slice(0, 8); this.value = d.replace(/^(\d{5})(\d)/, '$1-$2');
    if (d.length !== 8) return;
    const e = await PVU.cep(d), msg = $('cep-msg');
    if (e === null) { msg.textContent = 'CEP não encontrado. Confira ou preencha o endereço à mão.'; return; }
    if (!e) { msg.textContent = 'Não foi possível buscar o CEP agora. Preencha o endereço à mão.'; return; }
    $('rua').value = e.rua; $('bairro').value = e.bairro;
    if (['Joinville', 'Araquari'].includes(e.cidade)) { $('cidade').value = e.cidade; msg.textContent = 'Endereço preenchido pelo CEP. Falta o número.'; $('numero').focus(); }
    else msg.textContent = 'Este CEP é de ' + e.cidade + '/' + e.uf + '. A Camargo atende só Joinville e Araquari: confira o CEP.';
  });
  document.getElementById('abertura').addEventListener('submit', function () { setTimeout(() => this.querySelectorAll('button').forEach(b => { b.disabled = true; }), 0); });
  document.querySelectorAll('input[name=A8]').forEach(r => r.onchange = () => { $('revenda-l').hidden = !(r.value === 'sim' && r.checked); });
  let obraAuto = '';
  $('A1').addEventListener('change', () => { if ($('A1').value.trim()) $('puxar').click(); });
  $('A1').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); $('puxar').click(); } });
  $('puxar').onclick = async () => {
    const msg = $('puxar-msg'), cod = $('A1').value.replace(/\D+/g, '');
    if (!cod) { msg.textContent = 'Digite o código primeiro.'; return; }
    msg.textContent = 'Consultando o Robust…';
    try {
      const r = await fetch('api.php', {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF': csrf}, body: JSON.stringify({acao: 'robust', codigo: cod})});
      const j = await r.json();
      if (!j.ok) { msg.textContent = j.erro; return; }
      const i = j.imovel, set = (id, v) => { if (v !== null && v !== undefined && v !== '' && $(id)) $(id).value = v; };
      // padrão do nome: CONSTRUTOR + rua + bairro. Só troca se o campo está vazio ou ainda com o nome que veio do último código
      if (!$('obra').value || $('obra').value === obraAuto) { obraAuto = i.obra || i.titulo || ''; set('obra', obraAuto); }
      set('rua', i.rua); set('numero', i.numero); set('bairro', i.bairro); set('cep', (i.cep || '').replace(/^(\d{5})(\d{3})$/, '$1-$2')); set('valor', i.valor);
      set('m2', i.m2); set('vagas', i.vagas); set('quartos', i.quartos); set('suites', i.suites); set('entrega', i.entrega);
      if (['Joinville', 'Araquari'].includes(i.cidade)) $('cidade').value = i.cidade;
      if (i.tipo) { const r = document.querySelector('input[name=A3][value=' + i.tipo + ']'); if (r) r.checked = true; }
      set('vendedor', i.vendedor);
      msg.textContent = 'Dados copiados do imóvel ' + cod + (i.vendedor ? ' (' + i.vendedor + ')' : '') + '. Confira antes de abrir.';
    } catch (e) { msg.textContent = 'Não foi possível consultar agora. Preencha à mão.'; }
  };
})();
</script>
<?php endif; ?>

<?php if (!$novo): ?>
<?php if (!$lista): ?>
  <div class="pv-card pv-vazio"><p>Nenhum processo ainda.</p><p class="pv-mini">Abra o primeiro na hora da proposta: o cliente preenche os dados dele no celular enquanto você monta os valores.</p><a class="btn" href="?novo=1">Novo processo</a></div>
<?php else: ?>
<?php $nEnc = count(array_filter($lista, fn($x) => in_array($x['status'], ['cancelado', 'recusado'], true))); ?>
<div class="pv-linha"><label class="pv-busca">Buscar<input type="search" id="q"><small class="pv-ex">busque por comprador, obra ou corretor</small></label>
<?php if ($nEnc): ?><label class="pv-marca-l"><input type="checkbox" id="ver-enc"> mostrar cancelados e recusados (<?= $nEnc ?>)</label><?php endif; ?></div>
<table class="grid pv-lista" id="lista">
  <thead><tr><th>Compradores</th><th>Obra</th><th>Roteiro do cliente</th><th>Situação</th><th>Corretor</th><th>Atualizado</th></tr></thead>
  <tbody>
  <?php foreach ($lista as $pr):
      $cs = $compPor[(int)$pr['id']] ?? []; $nomes = []; $ok = 0;
      foreach ($cs as $c) { $r = json_decode((string)($c['respostas'] ?? ''), true) ?: []; $nomes[] = Roteiro::nomeComprador($r, (string)$c['nome']); if (!empty($c['concluido_em'])) $ok++; }
  ?>
    <tr data-enc="<?= in_array($pr['status'], ['cancelado', 'recusado'], true) ? 1 : 0 ?>">
      <td><a href="processo.php?id=<?= (int)$pr['id'] ?>"><b><?= h(implode(' e ', $nomes) ?: '—') ?></b></a></td>
      <td><?= h($pr['obra'] . ($pr['unidade'] !== '' ? ' · un. ' . $pr['unidade'] : '')) ?></td>
      <td><?= $ok ?> de <?= count($cs) ?> concluído<?= count($cs) > 1 ? 's' : '' ?></td>
      <td><span class="pv-tag s-<?= h($pr['status']) ?>"><?= h(pv_status_rotulo($pr['status'])) ?></span><?= (int)$pr['versao'] > 1 ? ' <span class="pv-mini">v' . (int)$pr['versao'] . '</span>' : '' ?></td>
      <td><?= h((string)($pr['criado_nome'] ?? '')) ?></td>
      <td><?= h(date('d/m H:i', strtotime((string)$pr['atualizado_em']))) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<script>
(function () {
  const q = document.getElementById('q'), enc = document.getElementById('ver-enc'), limpa = s => s.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
  // cancelados e recusados ficam fora da lista principal; a busca procura em todos
  function filtrar() {
    const t = limpa(q.value);
    document.querySelectorAll('#lista tbody tr').forEach(tr => { tr.hidden = t ? !limpa(tr.textContent).includes(t) : (tr.dataset.enc === '1' && !(enc && enc.checked)); });
  }
  q.addEventListener('input', filtrar); if (enc) enc.addEventListener('change', filtrar); filtrar();
})();
</script>
<?php endif; ?>
<?php endif; ?>
<?php portal_footer();
