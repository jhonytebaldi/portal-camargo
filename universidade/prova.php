<?php
/* universidade/prova.php — prova do processo.
   Sorteia as questões do banco e embaralha as opções a cada tentativa; o
   gabarito fica só no servidor (sessão). Libera depois dos vídeos e da
   ciência do POP. Cada tentativa fica registrada com a versão do processo. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
[$u, $p, $edita] = uc_guard_processo((int)($_GET['id'] ?? $_POST['id'] ?? 0));
$pid = (int)$p['id']; $uid = (int)$u['id'];
$pdo = db();
portal_session_start();

$st = $pdo->prepare('SELECT * FROM uc_questoes WHERE ativo=1 AND processo_id=?'); $st->execute([$pid]);
$banco = []; foreach ($st as $q) { $q['opcoes'] = json_decode((string)$q['opcoes'], true) ?: []; $banco[(int)$q['id']] = $q; }
$sit = uc_situacao([$p], [$uid])[$uid][$pid];
$pend = array_values(array_filter($sit['passos'], fn($x) => !$x[1] && (str_starts_with($x[0], 'Assistir') || str_starts_with($x[0], 'Ler'))));

$resultado = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $prova = $_SESSION['uc_prova'][$pid] ?? null;
    if (!$prova || (int)$prova['versao'] !== (int)$p['versao']) { header('Location: prova.php?id=' . $pid . '&expirou=1'); exit; }
    unset($_SESSION['uc_prova'][$pid]);
    $acertos = 0; $resp = [];
    foreach ($prova['q'] as [$qid, $ordem]) {
        $q = $banco[$qid] ?? null; if (!$q) continue;
        $marc = $_POST['q'][$qid] ?? null;                       // posição mostrada na tela
        $orig = ($marc !== null && isset($ordem[(int)$marc])) ? $ordem[(int)$marc] : null;   // índice real da opção
        $certa = $orig !== null && $orig === (int)$q['correta'];
        if ($certa) $acertos++;
        $resp[] = ['q' => $qid, 'marcada' => $orig, 'certa' => $certa, 'ordem' => $ordem];
    }
    $total = count($resp);
    if (!$total) { header('Location: prova.php?id=' . $pid); exit; }
    $nota = (int)round($acertos / $total * 100);
    $aprov = $nota >= (int)$p['nota_minima'];
    if ($p['status'] === 'publicado') {
        $pdo->prepare('INSERT INTO uc_tentativas (user_id,processo_id,versao,acertos,total,nota,aprovado,respostas,em) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$uid, $pid, $p['versao'], $acertos, $total, $nota, $aprov ? 1 : 0, json_encode(array_map(fn($r) => ['q' => $r['q'], 'marcada' => $r['marcada'], 'certa' => $r['certa']], $resp)), uc_agora()]);
    }
    $resultado = compact('acertos', 'total', 'nota', 'aprov', 'resp');
}

uc_abrir($u, 'Prova · ' . $p['titulo'], '', [uc_caminho_area((int)$p['area_id']) => '/universidade/', $p['titulo'] => 'processo.php?id=' . $pid]);

if ($resultado) {
    echo '<div class="uc-card" style="text-align:center"><div class="uc-nota-final">' . $resultado['nota'] . '%</div><p style="font-size:17px;margin:8px 0">'
       . ($resultado['aprov'] ? '<b style="color:var(--ok)">Aprovado.</b>' : '<b style="color:var(--clay)">Ainda não foi desta vez.</b>')
       . ' Você acertou ' . $resultado['acertos'] . ' de ' . $resultado['total'] . ' · mínimo ' . (int)$p['nota_minima'] . '%.</p>'
       . ($p['status'] !== 'publicado' ? '<p class="uc-mini">Processo em rascunho: esta tentativa foi só um teste e não ficou registrada.</p>' : '')
       . '<div class="uc-linha-acoes" style="justify-content:center"><a class="btn" href="processo.php?id=' . $pid . '">Voltar ao processo</a>'
       . ($resultado['aprov'] ? '' : '<a class="btn sec" href="prova.php?id=' . $pid . '">Tentar de novo</a>') . '</div></div>';
    echo '<h2 style="font-size:18px">Suas respostas</h2>';
    foreach ($resultado['resp'] as $n => $r) {
        $q = $banco[$r['q']];
        echo '<div class="uc-q"><p class="en">' . ($n + 1) . '. ' . h($q['enunciado']) . '</p>';
        foreach ($r['ordem'] as $orig) {
            $cls = '';
            if ($orig === $r['marcada']) $cls = $r['certa'] ? 'certa' : 'errada';
            elseif ($resultado['aprov'] && $orig === (int)$q['correta']) $cls = 'certa';     // o gabarito só aparece para quem passou
            echo '<label class="' . $cls . '" style="cursor:default"><span aria-hidden="true">' . ($orig === $r['marcada'] ? ($r['certa'] ? '✓' : '✗') : '○') . '</span><span>' . h((string)($q['opcoes'][$orig] ?? ''))
               . ($orig === $r['marcada'] ? ' <span class="uc-mini" style="display:inline">— sua resposta' . ($r['certa'] ? ', correta' : ', incorreta') . '</span>' : '') . '</span></label>';
        }
        if ($r['marcada'] === null) echo '<p class="uc-mini">Você não respondeu esta questão.</p>';
        if (($r['certa'] || $resultado['aprov']) && trim((string)$q['explicacao']) !== '') echo '<div class="exp">' . h($q['explicacao']) . '</div>';
        elseif (!$r['certa']) echo '<div class="exp">Reveja este ponto no vídeo ou no POP antes de tentar de novo.</div>';
        echo '</div>';
    }
} elseif (!$banco) {
    echo '<div class="uc-vazio">Este processo ainda não tem prova.</div>';
} elseif ($pend && !$edita) {
    echo '<div class="uc-card"><h2>Antes da prova</h2><p>A prova libera depois destes passos:</p><ul class="uc-passos">';
    foreach ($pend as [$nome, , $det]) echo '<li><span class="bol"></span><span>' . h($nome) . ($det !== '' ? '<small>' . h($det) . '</small>' : '') . '</span></li>';
    echo '</ul><a class="btn" style="margin-top:12px" href="processo.php?id=' . $pid . '">Voltar ao processo</a></div>';
} else {
    $ids = array_keys($banco); shuffle($ids);
    $ids = array_slice($ids, 0, max(1, min(count($ids), (int)$p['n_questoes'])));
    $prova = ['versao' => (int)$p['versao'], 'q' => []];
    foreach ($ids as $qid) { $ordem = array_keys($banco[$qid]['opcoes']); shuffle($ordem); $prova['q'][] = [$qid, $ordem]; }
    $_SESSION['uc_prova'][$pid] = $prova;
    if (!empty($_GET['expirou'])) echo '<div class="uc-nota" style="margin-bottom:14px">A prova anterior expirou (o processo mudou ou a página ficou aberta em outra aba). Estas são questões novas.</div>';
    if ($pend && $edita) echo '<div class="uc-nota" style="margin-bottom:14px">Você edita esta área, então pode abrir a prova antes de concluir os vídeos e o POP.</div>';
    echo '<p class="home-sub">' . count($ids) . ' quest' . (count($ids) > 1 ? 'ões' : 'ão') . ' · mínimo de ' . (int)$p['nota_minima'] . '% para passar · você pode refazer quantas vezes precisar (as questões mudam).</p>';
    echo '<form method="post" action="prova.php?id=' . $pid . '" id="formProva"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="id" value="' . $pid . '">';
    foreach ($prova['q'] as $n => [$qid, $ordem]) {
        $q = $banco[$qid];
        echo '<fieldset class="uc-q"><legend>' . ($n + 1) . '. ' . h($q['enunciado']) . '</legend>';
        foreach ($ordem as $pos => $orig) echo '<label><input type="radio" name="q[' . $qid . ']" value="' . $pos . '" required><span>' . h((string)$q['opcoes'][$orig]) . '</span></label>';
        echo '</fieldset>';
    }
    echo '<div class="uc-linha-acoes"><button class="btn" type="submit">Entregar a prova</button><a class="btn sec" href="processo.php?id=' . $pid . '">Sair sem entregar</a></div></form>';
}
uc_fechar();
