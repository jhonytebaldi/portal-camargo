<?php
/* index.php — porta de entrada do portal.
   Sem login → login.php. Com login → home com os botões das ferramentas
   que o usuário pode abrir. */
declare(strict_types=1);
require_once __DIR__ . '/lib/layout.php';

$u = require_login();
// Listas 3C se instala sozinho na primeira visita de um admin à home, para
// o botão aparecer sem ninguém abrir admin/migrar.php. Na mesma sessão,
// as visitas seguintes não consultam nada (ver listas-3c/schema.php).
if (is_admin($u) && is_file(__DIR__ . '/listas-3c/schema.php')) {
    require_once __DIR__ . '/listas-3c/schema.php';
    l3c_instalar_se_preciso();
}
// Imóveis da campanha (Bianca), mesmo jeito: o botão nasce na primeira visita de um admin.
if (is_admin($u) && is_file(__DIR__ . '/imoveis-campanha/schema.php')) {
    require_once __DIR__ . '/imoveis-campanha/schema.php';
    imc_instalar_se_preciso();
}
// Busca Bancos, mesmo jeito: tabelas e botão nascem na primeira visita de um admin.
if (is_admin($u) && is_file(__DIR__ . '/busca-bancos/schema.php')) {
    require_once __DIR__ . '/busca-bancos/schema.php';
    bb_instalar_se_preciso();
}
// Universidade Camargo, mesmo jeito: tabelas, áreas iniciais e botão nascem na primeira visita de um admin.
if (is_admin($u) && is_file(__DIR__ . '/universidade/schema.php')) {
    require_once __DIR__ . '/universidade/schema.php';
    uc_instalar_se_preciso();
}
// Painel do CEO, mesmo jeito: o botão nasce na primeira visita de um admin (sem tabela própria).
if (is_admin($u) && is_file(__DIR__ . '/painel-ceo/schema.php')) {
    require_once __DIR__ . '/painel-ceo/schema.php';
    pc_instalar_se_preciso();
}
// Aprovação de Pagamentos (Omie), mesmo jeito: tabelas e botão nascem na primeira visita de um admin.
if (is_admin($u) && is_file(__DIR__ . '/aprovacoes/schema.php')) {
    require_once __DIR__ . '/aprovacoes/schema.php';
    ap_instalar_se_preciso();
}
// Performance (campanhas e atendimento), mesmo jeito: tabelas e botão nascem na primeira visita de um admin.
if (is_admin($u) && is_file(__DIR__ . '/performance/schema.php')) {
    require_once __DIR__ . '/performance/schema.php';
    pf_instalar_se_preciso();
}
$tools = array_values(array_filter(user_tools($u), static fn(array $t): bool => $t['slug'] !== 'raid-logs'));

portal_header('Início', $u);
?>
<h1 class="home-titulo">Ferramentas</h1>
<p class="home-sub">Escolha uma ferramenta abaixo.</p>

<?php if (!$tools): ?>
  <div class="aviso">Você ainda não tem nenhuma ferramenta liberada. Fale com o administrador.</div>
<?php else: ?>
  <div class="grade">
    <?php foreach ($tools as $t): ?>
      <a class="card-ferramenta" href="<?= h($t['caminho']) ?>">
        <span class="ic"><?= h($t['icone'] ?: '▦') ?></span>
        <span class="nm"><?= h($t['nome']) ?></span>
        <span class="ds"><?= h($t['descricao']) ?></span>
      </a>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php
// WCLogs: ferramenta pessoal, fora da grade. Link discreto só para quem pode abrir (raid-logs/_acesso.php).
if (is_file(__DIR__ . '/raid-logs/_acesso.php')) {
    require_once __DIR__ . '/raid-logs/_acesso.php';
    if (rl_pode($u)) {
        rl_esconder_botao();
        echo '<p style="margin-top:32px;font-size:12px;text-align:right"><a href="/raid-logs/index.php" style="color:inherit;opacity:.55;text-decoration:none">WCLogs</a></p>';
    }
}
portal_footer();
