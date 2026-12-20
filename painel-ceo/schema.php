<?php
/* =====================================================================
   painel-ceo/schema.php — registra a ferramenta "Painel do CEO".
   O painel só LÊ dados de outros módulos (capa de venda, plano de ação,
   Omie); não tem tabela própria. Idempotente. Roda sozinho na primeira
   visita de um admin à home do portal (pc_instalar_se_preciso) e também
   por admin/migrar.php. Única tabela: pc_config (URL e senha da ponte com a
   planilha VENDAS CAMARGO, preenchidas na tela Configurar planilha). Nasce liberado só para admin: o admin libera para
   o CEO em Admin → Usuários.
   ===================================================================== */
declare(strict_types=1);

const PC_SCHEMA_VERSAO = 2;   // 2: pc_config (ligação com a planilha VENDAS CAMARGO)

function pc_instalar_se_preciso(): bool
{
    if (PHP_SAPI !== 'cli') {
        if (!is_admin()) return false;
        if (($_SESSION['pc_schema'] ?? 0) === PC_SCHEMA_VERSAO) return false;
    }
    try {
        $feitos = pc_migrar(db());
    } catch (Throwable $e) {
        error_log('painel-ceo: instalação automática falhou: ' . $e->getMessage());
        return false;
    }
    if (PHP_SAPI !== 'cli') $_SESSION['pc_schema'] = PC_SCHEMA_VERSAO;
    return (bool)$feitos;
}

function pc_migrar(PDO $pdo): array
{
    $feitos = [];
    $tem = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pc_config'")->fetchColumn() > 0;
    if (!$tem) {
        $pdo->exec("CREATE TABLE pc_config (
            chave VARCHAR(60) NOT NULL,
            valor TEXT NULL,
            atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (chave)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $feitos[] = 'tabela pc_config';
    }
    if (!(int)$pdo->query("SELECT COUNT(*) FROM tools WHERE slug='painel-ceo'")->fetchColumn()) {
        $pdo->prepare("INSERT INTO tools (slug,nome,descricao,icone,caminho,ativo,ordem) VALUES ('painel-ceo','Painel do CEO','Vendas, VGV, financeiro e corretores num painel só (só visualização)','📊','/painel-ceo/',1,5)")->execute();
        $feitos[] = 'tool:painel-ceo';
    }
    return $feitos;
}
