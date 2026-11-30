<?php
/* processo-venda/configuracoes.php — configurações do módulo (só admin): contatos do jurídico e do
   setor interno que recebe cópia, chave da ZapSign e diretores que entram em todo processo novo.
   A chave da ZapSign fica no banco e nunca é mostrada de volta inteira. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
$u = require_tool('processo-venda');
if (!is_admin($u)) { http_response_code(403); exit('Apenas administradores.'); }
$ok = false; $erro = ''; $teste = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    if (!empty($_POST['drive_teste'])) {
        // cria uma pasta e um arquivo de teste na pasta dos processos e apaga em seguida: mostra se a conta do portal consegue gravar lá
        try {
            require_once dirname(__DIR__) . '/capa-financeira/_comum.php';
            if (pv_config('drive_pasta') === '') throw new RuntimeException('Cadastre e salve a pasta antes de testar.');
            $n = count(CfDrive::subpastas(pv_config('drive_pasta')));
            $pasta = CfDrive::garantirPasta(pv_config('drive_pasta'), 'TESTE DO PORTAL (pode apagar)');
            try {
                $arq = CfDrive::enviarArquivo($pasta, 'teste.txt', 'text/plain', 'Teste de gravação do Portal Camargo em ' . date('d/m/Y H:i'));
                CfDrive::apagar($arq);
                $teste = "ok|A conta do portal enxerga a pasta ($n subpastas), criou uma pasta, gravou um arquivo e apagou os dois. A cópia automática pode funcionar.";
            } catch (Throwable $e) {
                $teste = "erro|A conta do portal enxerga a pasta ($n subpastas) e consegue CRIAR PASTAS, mas não consegue gravar arquivos: " . $e->getMessage();
            } finally { try { CfDrive::apagar($pasta); } catch (Throwable $e2) {} }   // não deixa a pasta de teste para trás
        } catch (Throwable $e) { $teste = 'erro|' . $e->getMessage(); }
    }
    $v = fn(string $k) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, 300);
    if (!empty($_POST['email_teste'])) {
        // manda um e-mail de teste só para o admin logado: mostra se o servidor consegue enviar, sem incomodar o jurídico
        try {
            $dest = $v('email_teste_para');
            if (!filter_var($dest, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Digite um e-mail válido no campo "Enviar teste para".');
            pv_email_enviar([$dest], [], 'Teste de e-mail do Portal Camargo', "Este é um teste do envio de e-mails do módulo Processo de Venda.\r\n\r\nSe você recebeu, o pedido de contrato ao jurídico vai sair por este mesmo caminho.\r\nConfira também se caiu na caixa de entrada ou no spam.", [['nome' => 'anexo de teste.txt', 'mime' => 'text/plain', 'bytes' => 'Anexo de teste do Portal Camargo.']], pv_email_do_usuario($u));
            $teste = 'ok|E-mail de teste enviado para ' . $dest . '. Confira se chegou (olhe também o spam).';
        } catch (Throwable $e) { $teste = 'erro|' . $e->getMessage(); }
    }
    foreach (['email_remetente', 'imob_assina_email'] as $k) if ($erro === '' && $v($k) !== '' && !filter_var($v($k), FILTER_VALIDATE_EMAIL)) $erro = 'E-mail inválido: ' . $v($k);
    foreach (['juridico_email', 'interno_email'] as $k) foreach (array_filter(array_map('trim', explode(',', $v($k)))) as $e) if (!filter_var($e, FILTER_VALIDATE_EMAIL)) $erro = "E-mail inválido: $e";
    if ($erro === '' && $teste === '') {
        foreach (['juridico_email', 'interno_email', 'diretor1', 'diretor2', 'email_remetente', 'imob_assina_nome', 'imob_assina_email'] as $k) pv_config_set($k, $v($k));
        $pasta = $v('drive_pasta'); if (preg_match('#/folders/([A-Za-z0-9_-]{10,})#', $pasta, $m)) $pasta = $m[1];
        pv_config_set('drive_pasta', preg_match('/^[A-Za-z0-9_-]{10,}$/', $pasta) ? $pasta : '');
        foreach (['juridico_whatsapp', 'interno_whatsapp'] as $k) pv_config_set($k, Roteiro::digitos($v($k)));
        if ($v('zapsign_token') !== '') pv_config_set('zapsign_token', $v('zapsign_token'));
        if (!empty($_POST['zapsign_apagar'])) pv_config_set('zapsign_token', '');
        header('Location: configuracoes.php?ok=1'); exit;
    }
}
$tok = pv_config('zapsign_token');
$val = fn(string $k, string $pad = '') => h((string)($_POST[$k] ?? pv_config($k, $pad)));
portal_header('Processo de Venda — Configurações', $u);
echo pv_css();
?>
<div class="pv-top"><div><nav class="pv-trilha"><a href="/">Portal</a> › <a href="/processo-venda/">Processo de Venda</a> › <b>Configurações</b></nav>
<h1 class="home-titulo">Configurações</h1></div></div>
<?php if (isset($_GET['ok'])): ?><div class="ok-box" role="status">Configurações salvas.</div><?php endif; ?>
<?php if ($teste !== ''): [$tk, $tm] = explode('|', $teste, 2); ?><div class="<?= $tk === 'ok' ? 'ok-box' : 'erro' ?>" role="status"><?= !empty($_POST['email_teste']) ? 'Teste de e-mail' : 'Teste do Drive' ?>: <?= h($tm) ?></div><?php endif; ?>
<?php if ($erro !== ''): ?><div class="erro" role="alert"><?= h($erro) ?></div><?php endif; ?>
<form method="post" class="pv-card pv-form" autocomplete="off">
  <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
  <h2>Pedido de contrato</h2>
  <p class="pv-mini">Para onde vai o pedido quando o corretor clica em pedir o contrato. Mais de um e-mail: separe por vírgula.</p>
  <div class="pv-linha"><label>E-mail do jurídico<input name="juridico_email" value="<?= $val('juridico_email') ?>"></label><label class="curto">WhatsApp do jurídico<input name="juridico_whatsapp" inputmode="tel" value="<?= $val('juridico_whatsapp') ?>"><small class="pv-ex">ex.: 47999990000</small></label></div>
  <div class="pv-linha"><label>E-mail em cópia (processos / financeiro)<input name="interno_email" value="<?= $val('interno_email') ?>"></label><label class="curto">WhatsApp interno<input name="interno_whatsapp" inputmode="tel" value="<?= $val('interno_whatsapp') ?>"><small class="pv-ex">ex.: 47999990000</small></label></div>
  <div class="pv-linha"><label>E-mail remetente do portal<input name="email_remetente" value="<?= $val('email_remetente') ?>"><small class="pv-ex">ex.: portal@imobcamargo.com.br · precisa ser uma caixa que existe no domínio do site, senão o e-mail cai no spam</small></label>
  </div>
  <?php if (pv_config('email_remetente') !== ''): ?><div class="pv-linha"><label>Enviar teste para<input name="email_teste_para" type="email" value="<?= h((string)($_POST['email_teste_para'] ?? pv_email_do_usuario($u))) ?>"><small class="pv-ex">o seu e-mail, para conferir se chega e se não cai no spam</small></label>
  <button class="btn sec" name="email_teste" value="1" formnovalidate>Enviar e-mail de teste</button></div><?php endif; ?>
  <p class="pv-mini">Com o remetente cadastrado, o pedido de contrato sai do portal já com o protocolo, a proposta e os documentos anexados. As respostas do jurídico vão para o e-mail de quem pediu.</p>
  <h2>Assinatura do contrato</h2>
  <p class="pv-mini">O contrato é assinado pelos compradores, pelo vendedor e pela Imobiliária Camargo. Diga quem assina pela imobiliária: essa pessoa recebe o link de cada contrato.</p>
  <div class="pv-linha"><label>Quem assina pela Imobiliária Camargo<input name="imob_assina_nome" value="<?= $val('imob_assina_nome') ?>"></label><label>E-mail de quem assina<input name="imob_assina_email" value="<?= $val('imob_assina_email') ?>"></label></div>
  <h2>Assinatura eletrônica (ZapSign)</h2>
  <p class="pv-mini"><?= $tok !== '' ? 'Chave cadastrada, terminando em <b>…' . h(substr($tok, -4)) . '</b>. Para trocar, cole a nova.' : 'Nenhuma chave cadastrada: os botões de enviar para assinatura ficam desligados.' ?></p>
  <div class="pv-linha"><label>Chave da API<input name="zapsign_token" type="password" autocomplete="new-password"><small class="pv-ex"><?= $tok !== '' ? 'deixe em branco para manter a chave atual' : 'cole a chave aqui' ?></small></label>
  <?php if ($tok !== ''): ?><label class="pv-marca-l"><input type="checkbox" name="zapsign_apagar" value="1"> remover a chave</label><?php endif; ?></div>
  <h2>Cópia no Google Drive</h2>
  <p class="pv-mini">Pasta onde ficam os processos. O portal usa a pasta do ano e a do mês que já existem (cria se faltarem) e, dentro do mês, a pasta “COMPRADORES X CONSTRUTORA”. A cópia é automática a partir do contrato assinado (depois de conferido). Cole o link ou o ID da pasta e compartilhe-a como editor com a conta do portal<?php
    try { require_once dirname(__DIR__) . '/capa-financeira/_comum.php'; $em = CfDrive::email(); echo $em ? ' (<b>' . h($em) . '</b>)' : ' (a conta ainda não foi configurada em Capa Financeira › Configurações › Google Drive)'; } catch (Throwable $e) {} ?>.</p>
  <div class="pv-linha"><label>Pasta dos processos no Drive<input name="drive_pasta" value="<?= $val('drive_pasta') ?>"><small class="pv-ex">ex.: https://drive.google.com/drive/folders/…</small></label>
  <?php if (pv_config('drive_pasta') !== ''): ?><button class="btn sec" name="drive_teste" value="1" formnovalidate>Testar gravação no Drive</button><?php endif; ?></div>
  <h2>Envio de arquivos</h2>
  <p class="pv-mini">Este servidor aceita arquivos de até <b><?= max(1, (int)floor(pv_limite_upload() / 1048576)) ?> MB</b> (php.ini: upload_max_filesize = <?= h((string)ini_get('upload_max_filesize')) ?>, post_max_size = <?= h((string)ini_get('post_max_size')) ?>). As fotos são reduzidas no celular antes do envio; o limite pesa mais para PDFs grandes.</p>
  <h2>Diretores</h2>
  <p class="pv-mini">Entram preenchidos em todo processo novo; dá para trocar dentro de cada processo.</p>
  <div class="pv-linha"><label>Diretor 1<input name="diretor1" value="<?= $val('diretor1', pv_diretores()[0]) ?>"></label><label>Diretor 2<input name="diretor2" value="<?= $val('diretor2', pv_diretores()[1]) ?>"></label></div>
  <div class="pv-acoes"><a class="btn sec" href="/processo-venda/">Voltar</a><button class="btn">Salvar</button></div>
</form>
<?php $exc = pv_excluidos(); if ($exc): ?>
<section class="pv-card"><h2>Processos excluídos</h2><p class="pv-mini">Registro de quem excluiu o quê. O conteúdo do processo não fica guardado.</p>
<ul class="pv-hist"><?php foreach ($exc as $e): ?><li><b><?= h((string)$e['quem']) ?></b>, <?= h(date('d/m/Y H:i', strtotime((string)$e['quando']))) ?><br><span class="pv-mini"><?= h((string)$e['detalhe']) ?></span></li><?php endforeach; ?></ul></section>
<?php endif; ?>
<?php portal_footer();
