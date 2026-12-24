<?php
/* =====================================================================
   aprovacoes/schema.php — tabelas da ferramenta "Aprovação de Pagamentos" +
   botão na home. Idempotente: roda na primeira visita de um admin à home e
   também por admin/migrar.php. Nasce liberada só para admin; o acesso dos
   outros é marcado em Admin → Usuários, e quem pode decidir, na própria tela.
   ===================================================================== */
declare(strict_types=1);

const AP_SCHEMA_VERSAO = 2;

/** $liberado: a página já conferiu que o usuário pode abrir a ferramenta */
function ap_instalar_se_preciso(bool $liberado = false): void
{
    if (PHP_SAPI !== 'cli') {
        if (!$liberado && !is_admin()) return;
        if (($_SESSION['ap_schema'] ?? 0) === AP_SCHEMA_VERSAO) return;
    }
    try { ap_migrar(db()); } catch (Throwable $e) { error_log('aprovacoes: instalação automática falhou: ' . $e->getMessage()); return; }
    if (PHP_SAPI !== 'cli') $_SESSION['ap_schema'] = AP_SCHEMA_VERSAO;
}

function ap_migrar(PDO $pdo): array
{
    $feitos = [];
    $tem = fn(string $t) => (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = " . $pdo->quote($t))->fetchColumn() > 0;
    if (!$tem('ap_decisoes')) {
        $pdo->exec("CREATE TABLE ap_decisoes (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            empresa VARCHAR(20) NOT NULL,
            omie_id BIGINT UNSIGNED NOT NULL,
            acao ENUM('aprovar','reprovar') NOT NULL,
            motivo VARCHAR(500) NOT NULL DEFAULT '',      -- obrigatório ao reprovar (o Omie não tem esse campo)
            fornecedor VARCHAR(200) NOT NULL DEFAULT '',
            valor DECIMAL(14,2) NOT NULL DEFAULT 0,
            vencimento VARCHAR(10) NOT NULL DEFAULT '',
            titulo MEDIUMTEXT NULL,                       -- o título como estava no Omie na hora da decisão (JSON)
            status ENUM('enviando','ok','sem_confirmacao','erro') NOT NULL DEFAULT 'enviando',
            msg TEXT NULL,
            por INT UNSIGNED NULL,
            por_nome VARCHAR(160) NOT NULL DEFAULT '',
            quando DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY ix_apd_tit (empresa, omie_id), KEY ix_apd_quando (quando)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $feitos[] = 'tabela ap_decisoes';
    }
    // o que aconteceu com o título depois de aprovado; vazio = ainda acompanhando
    if (!(int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ap_decisoes' AND COLUMN_NAME = 'desfecho'")->fetchColumn()) {
        $pdo->exec("ALTER TABLE ap_decisoes ADD COLUMN desfecho VARCHAR(20) NOT NULL DEFAULT ''");
        $feitos[] = 'coluna ap_decisoes.desfecho';
    }
    if (!$tem('ap_decisores')) {
        $pdo->exec("CREATE TABLE ap_decisores (
            user_id INT UNSIGNED NOT NULL PRIMARY KEY,
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $feitos[] = 'tabela ap_decisores';
    }
    if (!(int)$pdo->query("SELECT COUNT(*) FROM tools WHERE slug = 'aprovacoes-omie'")->fetchColumn()) {
        $pdo->prepare("INSERT INTO tools (slug, nome, descricao, icone, caminho, ativo, ordem) VALUES ('aprovacoes-omie', 'Aprovação de Pagamentos', 'Contas a pagar em aprovação no Omie, com todos os detalhes, para aprovar ou reprovar', '✅', '/aprovacoes/', 1, 6)")->execute();
        $feitos[] = 'ferramenta aprovacoes-omie';
    }
    return $feitos;
}
