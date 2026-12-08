<?php
/* universidade/editar.php — montagem de um processo por quem edita a área:
   dados, POP, vídeos (envio em partes, capítulos, legenda), instruções,
   documentos e links, prova, publicação/versão e avisos de desatualizado. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
[$u, $p] = uc_guard_processo((int)($_GET['id'] ?? 0), true);
$pid = (int)$p['id'];
$pdo = db();
$itens = uc_itens($pid);
$porTipo = ['video' => [], 'it' => [], 'doc' => [], 'link' => []];
foreach ($itens as $it) if ((int)$it['embutido'] === 0) $porTipo[$it['tipo']][] = $it;
$nFalas = $pdo->query('SELECT l.item_id, COUNT(*) FROM uc_legendas l JOIN uc_itens i ON i.id=l.item_id WHERE i.processo_id=' . $pid . ' GROUP BY l.item_id')->fetchAll(PDO::FETCH_KEY_PAIR);
$questoes = $pdo->query('SELECT * FROM uc_questoes WHERE sugerida=0 AND processo_id=' . $pid . ' ORDER BY id')->fetchAll();
$sugeridas = $pdo->query('SELECT * FROM uc_questoes WHERE sugerida=1 AND processo_id=' . $pid . ' ORDER BY id')->fetchAll();
$popSug = trim((string)($p['pop_sugerido'] ?? ''));
$nRevisar = count($sugeridas) + ($popSug !== '' ? 1 : 0) + count(array_filter($itens, fn($x) => (int)$x['rascunho'] === 1));
$avisos = $pdo->query('SELECT a.*, us.nome FROM uc_avisos a JOIN users us ON us.id=a.user_id WHERE a.resolvido_em IS NULL AND a.processo_id=' . $pid . ' ORDER BY a.em DESC')->fetchAll();
$usuarios = $pdo->query('SELECT id, nome FROM users WHERE ativo=1 ORDER BY nome')->fetchAll();
$areasEdit = array_filter(uc_areas(), fn($a) => uc_edita($u, (int)$a['id']));
$concluiram = (int)$pdo->query('SELECT COUNT(DISTINCT user_id) FROM uc_ciencias WHERE processo_id=' . $pid)->fetchColumn();

uc_abrir($u, 'Editar · ' . $p['titulo'], 'Tudo o que você salvar aqui aparece na hora para quem tem acesso' . ($p['status'] === 'publicado' ? '.' : ' — depois de publicar.'),
    [uc_caminho_area((int)$p['area_id']) => '/universidade/', $p['titulo'] => 'processo.php?id=' . $pid, 'Editar' => ''],
    '<a class="btn" href="processo.php?id=' . $pid . '">Ver como fica</a>');

$marcacao = '<details class="uc-mini" style="margin-top:4px"><summary style="cursor:pointer">Como formatar o texto</summary><div style="padding:8px 0;line-height:1.7">'
    . '<code># Título</code> · <code>## Subtítulo</code> · <code>- item de lista</code> · <code>1. passo numerado</code> · <code>**negrito**</code> · <code>*itálico*</code><br>'
    . '<code>[texto do link](https://...)</code> · <code>&gt; aviso em destaque</code> · <code>---</code> linha separadora<br>'
    . 'Tabela: <code>| Quem | Quando |</code> na primeira linha, <code>|---|---|</code> na segunda e uma linha por registro.<br>'
    . 'Imagem ou GIF: envie em “Documentos e links” e use o código <code>![descrição](midia.php?i=N)</code> que aparece ao lado do arquivo.</div></details>';

/** Formulário de uma questão (nova ou existente). */
$formQuestao = function (?array $q) use ($pid): string {
    $ops = $q ? (json_decode((string)$q['opcoes'], true) ?: []) : [];
    $id = $q ? (int)$q['id'] : 0;
    $h = '<form class="uc-form uc-f-questao" data-qid="' . $id . '"><label>Pergunta<textarea name="enunciado" maxlength="2000" required style="min-height:70px;font-family:inherit">' . h((string)($q['enunciado'] ?? '')) . '</textarea></label>'
       . '<fieldset style="border:0;padding:0;margin:0"><legend style="font-size:13.5px;font-weight:500;padding:0">Opções — marque a correta</legend>';
    for ($i = 0; $i < 5; $i++) {
        $h .= '<div style="display:flex;gap:8px;align-items:center;margin-top:6px"><input type="radio" name="correta" value="' . $i . '" aria-label="Opção ' . ($i + 1) . ' é a correta"' . ($q && (int)$q['correta'] === $i ? ' checked' : '') . ' required style="width:20px;height:20px;accent-color:var(--moss)">'
            . '<input type="text" name="opcao' . $i . '" maxlength="500" aria-label="Texto da opção ' . ($i + 1) . '" value="' . h((string)($ops[$i] ?? '')) . '" style="margin:0"' . ($i < 2 ? ' required' : '') . '></div>';
    }
    $h .= '</fieldset><label>Explicação (aparece depois da resposta)<input type="text" name="explicacao" maxlength="2000" value="' . h((string)($q['explicacao'] ?? '')) . '"></label>'
        . '<div class="uc-linha-acoes"><button class="btn peq" type="submit">' . ($id ? 'Salvar questão' : 'Adicionar questão') . '</button>'
        . ($id ? '<button class="btn perigo peq" type="button" data-excluir-questao>Excluir</button>' : '') . '<span class="uc-msg" role="status"></span></div></form>';
    return $h;
};
$acoesItem = '<div class="uc-linha-acoes"><button class="btn sec peq" type="button" data-mover="cima" aria-label="Mover para cima">↑</button><button class="btn sec peq" type="button" data-mover="baixo" aria-label="Mover para baixo">↓</button><button class="btn perigo peq" type="button" data-excluir-item>Excluir</button></div>';
?>
<?php if ($nRevisar): ?><div class="uc-nota" style="margin-bottom:14px"><b><?= $nRevisar ?> <?= $nRevisar === 1 ? 'rascunho gerado automaticamente espera' : 'rascunhos gerados automaticamente esperam' ?> a sua revisão.</b> Procure as faixas “Rascunho automático” nas abas abaixo: nada disso aparece para quem treina antes de você aprovar.</div><?php endif; ?>
<div class="uc-abas" role="tablist">
  <button type="button" role="tab" data-aba="dados">Dados e POP</button>
  <button type="button" role="tab" data-aba="videos">Vídeos (<?= count($porTipo['video']) ?>)</button>
  <button type="button" role="tab" data-aba="instrucoes">Instruções (<?= count($porTipo['it']) ?>)</button>
  <button type="button" role="tab" data-aba="documentos">Documentos e links (<?= count($porTipo['doc']) + count($porTipo['link']) ?>)</button>
  <button type="button" role="tab" data-aba="prova">Prova (<?= count($questoes) ?>)</button>
  <button type="button" role="tab" data-aba="publicacao">Publicação</button>
  <?php if ($avisos): ?><button type="button" role="tab" data-aba="avisos">Avisos (<?= count($avisos) ?>)</button><?php endif; ?>
</div>

<section id="aba-dados" role="tabpanel">
  <form class="uc-form uc-card" id="formProc">
    <h2>Dados do processo</h2>
    <div class="uc-g2">
      <label>Nome do processo<input type="text" name="titulo" maxlength="160" required value="<?= h($p['titulo']) ?>"></label>
      <label>Área<select name="area_id"><?php foreach ($areasEdit as $a): ?><option value="<?= (int)$a['id'] ?>" <?= (int)$a['id'] === (int)$p['area_id'] ? 'selected' : '' ?>><?= h(uc_caminho_area((int)$a['id'])) ?></option><?php endforeach; ?></select></label>
    </div>
    <label>Resumo em uma frase<input type="text" name="resumo" maxlength="400" value="<?= h($p['resumo']) ?>"><span class="ex">ex: Conferir toda semana se o que está no Omie bate com o extrato de cada banco</span></label>
    <div class="uc-g3">
      <label>Responsável pelo processo<select name="dono_user_id"><option value="">(ninguém)</option><?php foreach ($usuarios as $us): ?><option value="<?= (int)$us['id'] ?>" <?= (int)$us['id'] === (int)$p['dono_user_id'] ? 'selected' : '' ?>><?= h($us['nome']) ?></option><?php endforeach; ?></select></label>
      <label>Revisar o conteúdo em<input type="date" name="revisar_em" value="<?= h((string)$p['revisar_em']) ?>"></label>
      <label style="display:flex;gap:10px;align-items:center;align-self:end;min-height:44px"><input type="checkbox" name="exige_pratica" value="1" <?= $p['exige_pratica'] ? 'checked' : '' ?> style="width:20px;height:20px;accent-color:var(--moss)">Exige prática assistida</label>
    </div>
    <label>POP — procedimento operacional padrão
      <textarea name="pop" style="min-height:380px"><?= h((string)$p['pop']) ?></textarea>
      <span class="ex">Estrutura sugerida: Objetivo · Quem faz · Quando · O que precisa ter em mãos · Passo a passo resumido · Regras e exceções · Erros comuns · O que entregar no fim</span>
    </label>
    <?= $marcacao ?>
    <div class="uc-linha-acoes"><button class="btn" type="submit">Salvar dados e POP</button><span class="uc-msg" role="status"></span></div>
  </form>
  <?php if ($popSug !== ''): ?>
  <div class="uc-card" id="popSugerido" style="border-color:var(--acc)">
    <h2>Sugestão de POP <small>rascunho automático de <?= h(date('d/m/Y H:i', strtotime((string)$p['pop_sugerido_em']))) ?>, escrito a partir dos vídeos</small></h2>
    <p class="uc-mini">Confira com calma: foi escrito a partir do que foi dito e mostrado nos vídeos. “Usar” copia o texto para o campo do POP acima (substituindo o que estiver lá) para você ajustar e salvar.</p>
    <details class="uc-it" open><summary>Ver a sugestão</summary><div class="corpo"><?= uc_md($p['pop_sugerido']) ?></div></details>
    <textarea id="popSugTexto" hidden><?= h((string)$p['pop_sugerido']) ?></textarea>
    <div class="uc-linha-acoes"><button class="btn" type="button" id="popSugUsar">Usar esta sugestão</button><button class="btn perigo" type="button" id="popSugDescartar">Descartar</button><span class="uc-msg" id="popSugMsg" role="status"></span></div>
  </div>
  <?php endif; ?>
</section>

<section id="aba-videos" role="tabpanel" hidden>
  <div class="uc-card">
    <h2>Enviar vídeo</h2>
    <div class="uc-envio" id="envioVideo" data-tipo="video">
      <div class="uc-form">
        <label>Título do vídeo<input type="text" class="e-titulo" maxlength="160"><span class="ex">ex: 2 — Importando o extrato do Sicredi no Omie</span></label>
        <label>Arquivo (MP4 ou WebM)<input type="file" class="e-arq" accept="video/mp4,video/webm,.mp4,.m4v,.webm" style="display:block;margin-top:6px"></label>
        <div class="uc-linha-acoes"><button class="btn e-btn" type="button">Enviar vídeo</button><span class="uc-msg e-msg" role="status"></span></div>
        <progress class="e-prog" max="100" value="0" hidden></progress>
      </div>
      <p class="uc-mini" style="margin-top:10px">Grave um vídeo curto por etapa (3 a 8 minutos): quando uma tela mudar, você regrava só aquele trecho. Em MP4 (H.264), 1080p, um vídeo de tela de 5 minutos costuma ficar entre 30 e 80 MB. O envio é feito em partes e continua sozinho se a conexão cair. Limite de <?= h(uc_bytes(UC_MAX_ARQUIVO)) ?> por arquivo.</p>
    </div>
  </div>
  <?php if (!$porTipo['video']): ?><div class="uc-vazio">Nenhum vídeo ainda.</div><?php endif; ?>
  <?php foreach ($porTipo['video'] as $v): $vid = (int)$v['id']; ?>
    <div class="uc-item-ed" data-item="<?= $vid ?>">
      <?php if ($v['proc_estado'] !== ''): $pe = $v['proc_estado']; ?>
      <div class="uc-nota" style="<?= $pe === 'pronto' ? 'background:var(--ok-bg);border-left-color:#1fa874' : ($pe === 'erro' ? 'background:#fdecec;border-left-color:var(--clay)' : '') ?>">
        <b><?= h(UC_PROC[$pe] ?? $pe) ?></b><?= $v['proc_em'] ? ' · ' . h(date('d/m H:i', strtotime((string)$v['proc_em']))) : '' ?><?= $v['proc_info'] !== '' ? ' — ' . h($v['proc_info']) : '' ?>
        <?php if ($pe === 'fila' || $pe === 'processando'): ?><br><span class="uc-mini">Quem treina ainda não vê este vídeo. A legenda, os capítulos e o rascunho do tutorial são gerados na próxima rodada automática.</span><?php endif; ?>
        <div class="uc-linha-acoes" style="margin-top:8px">
          <?php if ($pe === 'fila' || $pe === 'processando' || $pe === 'erro'): ?><button class="btn sec peq" type="button" data-proc="item_liberar">Liberar agora, sem legenda</button><?php endif; ?>
          <?php if ($pe === 'pronto' || $pe === 'erro'): ?><button class="btn sec peq" type="button" data-proc="item_reprocessar">Processar de novo</button><?php endif; ?>
        </div>
      </div>
      <?php elseif (uc_automacao_ligada()): ?>
      <div class="uc-linha-acoes" style="margin-bottom:8px"><button class="btn sec peq" type="button" data-proc="item_reprocessar">Gerar legenda, capítulos e tutorial automaticamente</button></div>
      <?php endif; ?>
      <div class="cab"><b><?= h($v['titulo']) ?></b><span class="uc-mini"><?= (float)$v['duracao'] > 0 ? h(uc_tempo((float)$v['duracao'])) . ' · ' : '' ?><?= h(uc_bytes((int)$v['tamanho'])) ?> · <?= (int)($nFalas[$vid] ?? 0) ? (int)$nFalas[$vid] . ' falas na legenda' : 'sem legenda' ?></span><?= $acoesItem ?></div>
      <form class="uc-form uc-f-item">
        <div class="uc-g2">
          <label>Título<input type="text" name="titulo" maxlength="160" required value="<?= h($v['titulo']) ?>"></label>
          <label style="display:flex;gap:10px;align-items:center;align-self:end;min-height:44px"><input type="checkbox" name="obrigatorio" value="1" <?= $v['obrigatorio'] ? 'checked' : '' ?> style="width:20px;height:20px;accent-color:var(--moss)">Obrigatório para concluir o treinamento</label>
        </div>
        <label>Capítulos — um por linha, tempo e título<textarea name="corpo" style="min-height:110px"><?= h((string)$v['corpo']) ?></textarea><span class="ex">ex: 00:00 Onde baixar o extrato — 01:35 Importando no Omie — 03:10 Conferindo o saldo final (um em cada linha)</span></label>
        <div class="uc-linha-acoes"><button class="btn peq" type="submit">Salvar</button><span class="uc-msg" role="status"></span></div>
      </form>
      <div class="uc-g2" style="margin-top:12px;padding-top:12px;border-top:1px solid var(--line)">
        <form class="uc-form uc-f-legenda"><label>Legenda / transcrição (.vtt ou .srt)<input type="file" name="arquivo" accept=".vtt,.srt,text/vtt" style="display:block;margin-top:6px"></label>
          <span class="uc-mini">É a legenda que liga o botão “Legendas” do player e deixa a fala do vídeo buscável. Enviar de novo substitui a anterior.</span>
          <div class="uc-linha-acoes"><button class="btn sec peq" type="submit">Enviar legenda</button><span class="uc-msg" role="status"></span></div></form>
        <div class="uc-envio uc-form" data-tipo="video" data-item-id="<?= $vid ?>"><label>Trocar o arquivo deste vídeo<input type="file" class="e-arq" accept="video/mp4,video/webm,.mp4,.m4v,.webm" style="display:block;margin-top:6px"></label>
          <span class="uc-mini">Use quando regravar. O progresso de quem já assistiu e a legenda deste vídeo são zerados.</span>
          <div class="uc-linha-acoes"><button class="btn sec peq e-btn" type="button">Trocar vídeo</button><span class="uc-msg e-msg" role="status"></span></div><progress class="e-prog" max="100" value="0" hidden></progress></div>
      </div>
    </div>
  <?php endforeach; ?>
</section>

<section id="aba-instrucoes" role="tabpanel" hidden>
  <p class="home-sub">Instrução de trabalho (IT) é o passo a passo de tela: “clique aqui, preencha isto”. Uma IT por tarefa — é o que a pessoa abre no dia a dia para tirar dúvida.</p>
  <?php foreach ($porTipo['it'] as $it): ?>
    <div class="uc-item-ed" data-item="<?= (int)$it['id'] ?>"<?= $it['rascunho'] ? ' style="border-color:var(--acc)"' : '' ?>>
      <?php if ($it['rascunho']): ?><div class="uc-nota"><b>Rascunho automático.</b> Escrito a partir do vídeo; só quem edita vê. Confira cada passo e as imagens, ajuste o que precisar, salve e aprove.
        <div class="uc-linha-acoes" style="margin-top:8px"><button class="btn peq" type="button" data-proc="item_aprovar">Aprovar e liberar para todos</button><a class="btn sec peq" href="processo.php?id=<?= $pid ?>&amp;i=<?= (int)$it['id'] ?>" target="_blank" rel="noopener">Ver como fica</a></div></div><?php endif; ?>
      <div class="cab"><b><?= h($it['titulo']) ?></b><?= $acoesItem ?></div>
      <form class="uc-form uc-f-item">
        <label>Título<input type="text" name="titulo" maxlength="160" required value="<?= h($it['titulo']) ?>"></label>
        <label>Passo a passo<textarea name="corpo" style="min-height:220px"><?= h((string)$it['corpo']) ?></textarea></label>
        <div class="uc-linha-acoes"><button class="btn peq" type="submit">Salvar</button><span class="uc-msg" role="status"></span></div>
      </form>
    </div>
  <?php endforeach; ?>
  <div class="uc-card"><h2>Nova instrução</h2>
    <form class="uc-form uc-f-item" data-tipo="it">
      <label>Título<input type="text" name="titulo" maxlength="160" required><span class="ex">ex: Como importar o extrato OFX no Omie</span></label>
      <label>Passo a passo<textarea name="corpo" style="min-height:200px"></textarea><span class="ex">ex: 1. Abra Finanças &gt; Extrato — 2. Escolha a conta — 3. Clique em Importar OFX (um passo em cada linha)</span></label>
      <?= $marcacao ?>
      <div class="uc-linha-acoes"><button class="btn" type="submit">Adicionar instrução</button><span class="uc-msg" role="status"></span></div>
    </form>
  </div>
</section>

<section id="aba-documentos" role="tabpanel" hidden>
  <?php if ($porTipo['doc'] || $porTipo['link']): ?>
  <?php foreach (array_merge($porTipo['doc'], $porTipo['link']) as $it): $ehImg = str_starts_with((string)$it['mime'], 'image/'); ?>
    <div class="uc-item-ed" data-item="<?= (int)$it['id'] ?>">
      <div class="cab"><b><?= $it['tipo'] === 'doc' ? '📄' : '🔗' ?> <?= h($it['titulo']) ?></b>
        <span class="uc-mini"><?= $it['tipo'] === 'doc' ? h($it['nome_orig']) . ' · ' . h(uc_bytes((int)$it['tamanho'])) : '' ?></span><?= $acoesItem ?></div>
      <form class="uc-form uc-f-item">
        <div class="uc-g2"><label>Título<input type="text" name="titulo" maxlength="160" required value="<?= h($it['titulo']) ?>"></label>
        <?php if ($it['tipo'] === 'link'): ?><label>Endereço<input type="url" name="corpo" required value="<?= h((string)$it['corpo']) ?>"></label>
        <?php else: ?><div class="uc-mini" style="align-self:end"><?php if ($ehImg): ?>Para usar dentro de um POP ou IT: <code>![<?= h($it['titulo']) ?>](midia.php?i=<?= (int)$it['id'] ?>)</code><?php else: ?><a href="midia.php?i=<?= (int)$it['id'] ?>" target="_blank" rel="noopener">Abrir o arquivo</a><?php endif; ?></div><?php endif; ?></div>
        <div class="uc-linha-acoes"><button class="btn peq" type="submit">Salvar</button><span class="uc-msg" role="status"></span></div>
      </form>
    </div>
  <?php endforeach; ?>
  <?php else: ?><div class="uc-vazio" style="margin-bottom:16px">Nenhum documento ou link ainda.</div><?php endif; ?>
  <div class="uc-g2">
    <div class="uc-card"><h2>Enviar documento</h2>
      <div class="uc-envio uc-form" data-tipo="doc">
        <label>Título<input type="text" class="e-titulo" maxlength="160"><span class="ex">ex: Planilha modelo do fluxo de caixa semanal</span></label>
        <label>Arquivo<input type="file" class="e-arq" accept=".pdf,.xlsx,.xls,.docx,.doc,.csv,.txt,.png,.jpg,.jpeg,.gif,.webp,.pptx,.zip" style="display:block;margin-top:6px"></label>
        <span class="uc-mini">PDF, planilhas, documentos, imagens e GIFs (para usar nas instruções).</span>
        <div class="uc-linha-acoes"><button class="btn e-btn" type="button">Enviar</button><span class="uc-msg e-msg" role="status"></span></div><progress class="e-prog" max="100" value="0" hidden></progress>
      </div>
    </div>
    <div class="uc-card"><h2>Adicionar link útil</h2>
      <form class="uc-form uc-f-item" data-tipo="link">
        <label>Título<input type="text" name="titulo" maxlength="160" required><span class="ex">ex: Busca Bancos no Portal</span></label>
        <label>Endereço<input type="url" name="corpo" required><span class="ex">ex: https://portal.imobcamargo.com.br/busca-bancos/</span></label>
        <div class="uc-linha-acoes"><button class="btn" type="submit">Adicionar link</button><span class="uc-msg" role="status"></span></div>
      </form>
    </div>
  </div>
</section>

<section id="aba-prova" role="tabpanel" hidden>
  <form class="uc-form uc-card" id="formProva">
    <h2>Regras da prova</h2>
    <div class="uc-g2">
      <label>Nota mínima para passar (%)<input type="number" name="nota_minima" min="1" max="100" value="<?= (int)$p['nota_minima'] ?>"></label>
      <label>Questões sorteadas por tentativa<input type="number" name="n_questoes" min="1" max="50" value="<?= (int)$p['n_questoes'] ?>"></label>
    </div>
    <span class="uc-mini">O banco tem <?= count($questoes) ?> quest<?= count($questoes) === 1 ? 'ão' : 'ões' ?>. Com mais questões no banco do que as sorteadas, cada tentativa sai diferente. Sem nenhuma questão, o processo não tem prova.</span>
    <div class="uc-linha-acoes"><button class="btn peq" type="submit">Salvar regras</button><span class="uc-msg" role="status"></span></div>
  </form>
  <?php if ($sugeridas): ?>
  <div class="uc-card" style="border-color:var(--acc)"><h2>Questões sugeridas <small><?= count($sugeridas) ?> rascunho(s) automático(s) — ainda fora da prova</small></h2>
    <p class="uc-mini">Abra cada uma, confira a resposta marcada como correta e aprove. Só as aprovadas entram no sorteio.</p>
    <?php foreach ($sugeridas as $q): ?>
      <details class="uc-it"><summary><?= h(mb_strimwidth((string)$q['enunciado'], 0, 110, '…')) ?></summary><div class="corpo"><?= $formQuestao($q) ?>
        <div class="uc-linha-acoes" style="margin-top:8px"><button class="btn peq" type="button" data-aprovar-questao="<?= (int)$q['id'] ?>">Aprovar esta questão</button></div></div></details>
    <?php endforeach; ?>
    <div class="uc-linha-acoes"><button class="btn sec" type="button" data-aprovar-questao="0">Aprovar todas</button></div>
  </div>
  <?php endif; ?>
  <?php foreach ($questoes as $n => $q): ?>
    <details class="uc-it"><summary><?= $n + 1 ?>. <?= h(mb_strimwidth((string)$q['enunciado'], 0, 110, '…')) ?></summary><div class="corpo"><?= $formQuestao($q) ?></div></details>
  <?php endforeach; ?>
  <div class="uc-g2" style="margin-top:16px">
    <div class="uc-card"><h2>Nova questão</h2><?= $formQuestao(null) ?></div>
    <div class="uc-card"><h2>Colar várias de uma vez</h2>
      <form class="uc-form" id="formImportar">
        <label>Questões<textarea name="texto" style="min-height:260px" required></textarea></label>
        <span class="uc-mini">Uma questão por bloco, com uma linha em branco entre elas. Asterisco na opção correta:<br><code>Q: Com que frequência a conciliação é feita?</code><br><code>A) Uma vez por mês</code><br><code>*B) Toda semana</code><br><code>C) Só no fechamento</code><br><code>E: A rotina é semanal, para pegar diferenças cedo.</code></span>
        <div class="uc-linha-acoes"><button class="btn" type="submit">Importar questões</button><span class="uc-msg" role="status"></span></div>
      </form>
    </div>
  </div>
</section>

<section id="aba-publicacao" role="tabpanel" hidden>
  <div class="uc-card"><h2>Situação <small><?= $p['status'] === 'publicado' ? 'publicado' : 'rascunho' ?> · versão <?= (int)$p['versao'] ?></small></h2>
    <?php if ($p['status'] === 'publicado'): ?>
      <p>Este processo está no ar para quem tem a área liberada. <?= $concluiram ?> pessoa(s) já deram ciência do POP.</p>
      <div class="uc-linha-acoes"><button class="btn sec" type="button" id="btnStatus" data-status="rascunho">Voltar para rascunho</button><span class="uc-msg" id="statusMsg" role="status"></span></div>
    <?php else: ?>
      <p>Enquanto for rascunho, só quem edita a área enxerga. Antes de publicar, confira em “Ver como fica”.</p>
      <ul class="uc-passos" style="margin-bottom:12px">
        <li class="<?= $porTipo['video'] ? 'feito' : '' ?>"><span class="bol"><?= $porTipo['video'] ? '✓' : '' ?></span><span>Vídeos enviados (<?= count($porTipo['video']) ?>)</span></li>
        <li class="<?= trim((string)$p['pop']) !== '' ? 'feito' : '' ?>"><span class="bol"><?= trim((string)$p['pop']) !== '' ? '✓' : '' ?></span><span>POP escrito</span></li>
        <li class="<?= $porTipo['it'] ? 'feito' : '' ?>"><span class="bol"><?= $porTipo['it'] ? '✓' : '' ?></span><span>Instruções de trabalho (<?= count($porTipo['it']) ?>)</span></li>
        <li class="<?= $questoes ? 'feito' : '' ?>"><span class="bol"><?= $questoes ? '✓' : '' ?></span><span>Prova montada (<?= count($questoes) ?> questões)</span></li>
      </ul>
      <div class="uc-linha-acoes"><button class="btn" type="button" id="btnStatus" data-status="publicado">Publicar processo</button><span class="uc-msg" id="statusMsg" role="status"></span></div>
    <?php endif; ?>
  </div>
  <div class="uc-card"><h2>Nova versão <small>quando o processo muda de verdade</small></h2>
    <p>Correções pequenas (texto, um vídeo regravado igual) não precisam de nova versão — é só salvar. Abra uma nova versão quando o <b>jeito de fazer</b> mudou: quem já concluiu volta a aparecer como “Refazer” e precisa dar ciência e passar na prova de novo.</p>
    <form class="uc-form" id="formVersao">
      <label>O que mudou<input type="text" name="nota" maxlength="400" required><span class="ex">ex: a conferência do cartão passou a ser feita antes do fechamento da fatura</span></label>
      <div class="uc-linha-acoes"><button class="btn sec" type="submit">Abrir versão <?= (int)$p['versao'] + 1 ?></button><span class="uc-msg" role="status"></span></div>
    </form>
  </div>
  <?php if (is_admin($u) && $p['status'] !== 'publicado'): ?>
  <div class="uc-card"><h2>Excluir processo</h2><p>Apaga o rascunho com todos os vídeos, documentos e questões. Não dá para desfazer.</p>
    <div class="uc-linha-acoes"><button class="btn perigo" type="button" id="btnExcluirProc">Excluir este processo</button><span class="uc-msg" id="excluirMsg" role="status"></span></div></div>
  <?php endif; ?>
</section>

<?php if ($avisos): ?>
<section id="aba-avisos" role="tabpanel" hidden>
  <p class="home-sub">Avisos de quem está usando o material. Depois de ajustar, marque como resolvido.</p>
  <?php foreach ($avisos as $a): ?>
    <div class="uc-aviso-item"><span><?= h($a['texto']) ?><br><span class="uc-mini"><?= h($a['nome']) ?> · <?= h(date('d/m/Y H:i', strtotime($a['em']))) ?></span></span><button class="btn sec peq" type="button" data-resolver="<?= (int)$a['id'] ?>">Resolvido</button></div>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<script>window.UC_PID=<?= $pid ?>;window.UC_PARTE=<?= uc_tamanho_parte() ?>;window.UC_MAX=<?= UC_MAX_ARQUIVO ?>;</script>
<?= uc_js('uc.js') ?>
<?= uc_js('uc-editor.js') ?>
<?php uc_fechar();
