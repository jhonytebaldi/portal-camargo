<?php
/* =====================================================================
   config.example.php — MODELO. Copie para a pasta de configuração FORA
   da área pública e renomeie para config.php:

       ~/portal-config/config.php     (recomendado — fora do public_html)

   Este arquivo guarda segredos (senha do banco, token do GHL) e por isso
   NUNCA entra no Git (veja o .gitignore) nem fica em pasta acessível pela
   web. Preencha os valores e não o exponha.
   ===================================================================== */

// --- Banco de dados (MySQL da Hostinger) ---
define('DB_HOST', 'localhost');
define('DB_NAME', 'COLE_O_NOME_DO_BANCO');
define('DB_USER', 'COLE_O_USUARIO');
define('DB_PASS', 'COLE_A_SENHA');

// --- Módulo Painel dos Corretores (GHL) ---
// Token de integração privada do GHL (Private Integration Token).
define('GHL_TOKEN',    'COLE_O_TOKEN_GHL');
define('GHL_LOCATION', '9o1WOaGvZNxhcdSgqAaG');
// Endereço do CRM para abrir a conversa direto (botão na Fila de atendimento).
// Use o domínio do WeSales que você acessa. Se não souber, deixe o padrão do
// GoHighLevel. Sem barra no final.
define('GHL_APP_URL',  'https://app.wesalescrm.com');

// --- Módulo Plano de Ação Diário ---
// Token de serviço que a tarefa agendada (Claude) usa para importar o plano
// (plano-acao/api-importar.php) e ler o estado (api-estado.php).
// Gere um valor longo e aleatório, ex.: bin2hex(random_bytes(32)).
define('PLANO_ACAO_TOKEN', 'COLE_UM_TOKEN_LONGO_ALEATORIO');
// Área do Construtor: token da carga automática (construtor/api-importar.php)
define('CONSTRUTOR_TOKEN', 'COLE_UM_TOKEN_LONGO_ALEATORIO');
// Performance: token da coleta das campanhas (performance/api-importar.php), com 32 caracteres ou mais
define('PERFORMANCE_TOKEN', 'COLE_UM_TOKEN_LONGO_ALEATORIO');

// --- Caminhos de dados (fora da área pública) ---
// Onde o coletor do painel grava o agregado diário.
define('PAINEL_DATA_DIR', dirname(__DIR__) . '/painel-dados');

// --- Sessão ---
// Nome do cookie de sessão compartilhado por todo o portal.
define('PORTAL_SESSION_NAME', 'camargo_portal');

// --- Segurança do login ---
define('MAX_TENTATIVAS', 6);
define('BLOQUEIO_MINUTOS', 15);

// --- Módulo Processo de Venda ---
// Pasta (fora da área pública) onde ficam os documentos dos clientes: RG, IR, FGTS, holerites.
// Se não for definida, o módulo usa ~/processo-dados (ao lado do public_html).
// define('PV_DATA_DIR', dirname(__DIR__) . '/processo-dados');

// --- Universidade Camargo ---
// Pasta (fora da área pública) onde ficam os vídeos e documentos dos treinamentos.
// Se não for definida, o módulo usa ~/universidade-dados (ao lado do public_html).
// define('UC_DATA_DIR', dirname(__DIR__) . '/universidade-dados');

// ---- Alterador Omie: rotina do Claude que zera o "Valor do Pagamento" do Pix (fila da aba Descontos) ----
// URL e token do "API trigger" da rotina em claude.ai/code/routines. Sem isso, a fila só é processada
// quando alguém roda a rotina manualmente.
// define('AO_ROTINA_URL', 'https://api.anthropic.com/v1/claude_code/routines/<id>/fire');
// define('AO_ROTINA_TOKEN', 'sk-ant-oat01-...');
