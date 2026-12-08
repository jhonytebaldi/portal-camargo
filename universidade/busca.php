<?php
/* universidade/busca.php — busca em tudo que o usuário pode ver: títulos e
   POPs dos processos, instruções, documentos, links e a FALA dos vídeos
   (o resultado abre o vídeo no minuto certo). */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
$u = require_tool('universidade');
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
$pdo = db();

// processos que o usuário pode abrir
$procs = [];
$vis = uc_areas_visiveis($u);
if ($vis) foreach ($pdo->query('SELECT id, area_id, titulo, resumo, pop, status FROM uc_processos WHERE area_id IN (' . implode(',', $vis) . ')') as $p) {
    if ($p['status'] === 'publicado' || uc_edita($u, (int)$p['area_id'])) $procs[(int)$p['id']] = $p;
}
$res = [];
$norm = function (string $s): string {
    $s = mb_strtolower($s);
    return strtr($s, ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','ê'=>'e','è'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','ü'=>'u','ç'=>'c']);
};
/** Trecho do texto em volta da primeira palavra achada, com as palavras marcadas. */
$trecho = function (string $txt, array $pal) use ($norm): string {
    $limpo = trim(preg_replace('/\s+/u', ' ', preg_replace('/[#*`>|]+/', ' ', $txt)));
    $n = $norm($limpo); $pos = false;
    foreach ($pal as $w) { $x = mb_strpos($n, $w); if ($x !== false && ($pos === false || $x < $pos)) $pos = $x; }
    $ini = max(0, (int)$pos - 70);
    $corte = ($ini > 0 ? '…' : '') . mb_substr($limpo, $ini, 220) . (mb_strlen($limpo) > $ini + 220 ? '…' : '');
    $html = h($corte);
    foreach ($pal as $w) {
        // marca ignorando acentos: procura no texto normalizado e envolve o mesmo intervalo no original
        $base = $norm($corte); $out = ''; $i = 0; $orig = $corte; $partes = [];
        while (($x = mb_strpos($base, $w, $i)) !== false) { $partes[] = [$x, mb_strlen($w)]; $i = $x + mb_strlen($w); }
        if (!$partes) continue;
        $cur = 0;
        foreach ($partes as [$x, $len]) { $out .= h(mb_substr($orig, $cur, $x - $cur)) . "\x01" . h(mb_substr($orig, $x, $len)) . "\x02"; $cur = $x + $len; }
        $html = $out . h(mb_substr($orig, $cur)); break;       // marca a primeira palavra da busca (suficiente para localizar)
    }
    return str_replace(["\x01", "\x02"], ['<mark>', '</mark>'], $html);
};

$pal = array_values(array_filter(array_map($norm, preg_split('/\s+/u', $q)), fn($w) => mb_strlen($w) >= 2));
if ($pal && $procs) {
    $in = implode(',', array_keys($procs));
    $like = fn(string $col) => implode(' AND ', array_fill(0, count($pal), "$col LIKE ?"));
    $args = fn(int $vezes = 1) => array_merge(...array_fill(0, $vezes, array_map(fn($w) => '%' . addcslashes($w, '%_\\') . '%', $pal)));

    // 1) processos: título, resumo e POP
    foreach ($procs as $p) {
        $tudo = $norm($p['titulo'] . ' ' . $p['resumo'] . ' ' . $p['pop']);
        foreach ($pal as $w) if (!str_contains($tudo, $w)) continue 2;
        $noTitulo = !array_filter($pal, fn($w) => !str_contains($norm($p['titulo']), $w));
        $res[] = ['peso' => $noTitulo ? 0 : 2, 'tag' => 'Processo', 'onde' => uc_caminho_area((int)$p['area_id']), 'tit' => $p['titulo'],
                  'trecho' => $trecho($noTitulo && trim($p['resumo']) !== '' ? $p['resumo'] : $p['resumo'] . ' ' . $p['pop'], $pal), 'url' => 'processo.php?id=' . (int)$p['id'] . ($noTitulo ? '' : '#pop')];
    }
    // 2) itens: instruções, documentos, links e títulos de vídeo (com capítulos)
    $st = $pdo->prepare("SELECT id, processo_id, tipo, titulo, corpo, rascunho, proc_estado FROM uc_itens WHERE embutido=0 AND processo_id IN ($in) AND " . $like("CONCAT(titulo,' ',COALESCE(corpo,''))") . ' LIMIT 60');
    $st->execute($args());
    $rot = ['video' => 'Vídeo', 'it' => 'Instrução', 'doc' => 'Documento', 'link' => 'Link'];
    foreach ($st as $it) {
        if (uc_item_oculto($it) && !uc_edita($u, (int)$procs[(int)$it['processo_id']]['area_id'])) continue;
        $p = $procs[(int)$it['processo_id']]; $url = 'processo.php?id=' . (int)$p['id'] . '&i=' . (int)$it['id']; $tit = $it['titulo']; $tr = $trecho((string)$it['corpo'], $pal);
        if ($it['tipo'] === 'video') {
            $url .= '#videos';
            foreach (uc_capitulos($it['corpo']) as $c) {         // se a palavra está num capítulo, abre direto nele
                foreach ($pal as $w) if (!str_contains($norm($c['titulo']), $w)) continue 2;
                $url = 'processo.php?id=' . (int)$p['id'] . '&i=' . (int)$it['id'] . '&t=' . (int)$c['t'] . '#videos'; $tr = h(uc_tempo($c['t'])) . ' — ' . $trecho($c['titulo'], $pal); break;
            }
        }
        $res[] = ['peso' => 1, 'tag' => $rot[$it['tipo']] ?? 'Item', 'onde' => uc_caminho_area((int)$p['area_id']) . ' › ' . $p['titulo'], 'tit' => $tit, 'trecho' => $tr, 'url' => $url];
    }
    // 3) falas dos vídeos
    $st = $pdo->prepare("SELECT l.item_id, l.ini, l.texto, i.titulo, i.processo_id FROM uc_legendas l JOIN uc_itens i ON i.id=l.item_id
                         WHERE i.proc_estado NOT IN ('fila','processando') AND i.processo_id IN ($in) AND " . $like('l.texto') . ' ORDER BY i.processo_id, i.ordem, l.ini LIMIT 80');
    $st->execute($args());
    $porVideo = [];
    foreach ($st as $l) {
        if (($porVideo[(int)$l['item_id']] = ($porVideo[(int)$l['item_id']] ?? 0) + 1) > 5) continue;      // no máximo 5 falas por vídeo
        $p = $procs[(int)$l['processo_id']];
        $res[] = ['peso' => 3, 'tag' => 'No vídeo · ' . uc_tempo((float)$l['ini']), 'onde' => uc_caminho_area((int)$p['area_id']) . ' › ' . $p['titulo'], 'tit' => $l['titulo'],
                  'trecho' => $trecho($l['texto'], $pal), 'url' => 'processo.php?id=' . (int)$p['id'] . '&i=' . (int)$l['item_id'] . '&t=' . max(0, (int)$l['ini'] - 2) . '#videos'];
    }
    usort($res, fn($a, $b) => $a['peso'] <=> $b['peso']);
}

uc_abrir($u, 'Busca', $q !== '' ? count($res) . ' resultado' . (count($res) === 1 ? '' : 's') . ' para “' . $q . '”' : 'Procure por um assunto, uma tela ou uma palavra dita num vídeo.', ['Busca' => ''], '', $q);
if ($q !== '' && !$pal) echo '<div class="uc-vazio">Digite ao menos 2 letras.</div>';
elseif ($q !== '' && !$res) echo '<div class="uc-vazio">Nada encontrado para “' . h($q) . '”. Tente outra palavra — a busca olha títulos, POPs, instruções e as falas dos vídeos que já têm legenda.</div>';
foreach ($res as $r) {
    echo '<a class="uc-res" href="' . h($r['url']) . '"><div class="onde"><span class="tag">' . h($r['tag']) . '</span>' . h($r['onde']) . '</div><div class="tit">' . h($r['tit']) . '</div>'
       . ($r['trecho'] !== '' ? '<div class="trecho">' . $r['trecho'] . '</div>' : '') . '</a>';
}
uc_fechar();
