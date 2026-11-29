<?php
/* processo-venda/schema.php — migração idempotente do módulo Processo de Venda
   (chamada por admin/migrar.php). As respostas dos roteiros ficam em JSON:
   o roteiro muda com frequência e não vale uma coluna por pergunta. */
declare(strict_types=1);

function pv_migrar(PDO $pdo): array
{
    $feitos = [];
    $tem = fn(string $t) => (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = " . $pdo->quote($t))->fetchColumn() > 0;

    if (!$tem('pv_processos')) {
        $pdo->exec("CREATE TABLE pv_processos (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            status VARCHAR(20) NOT NULL DEFAULT 'aberto',       -- aberto | aceito | recusado | juridico | concluido | cancelado
            versao INT UNSIGNED NOT NULL DEFAULT 1,             -- versão da proposta (contraproposta abre a próxima)
            obra VARCHAR(160) NOT NULL DEFAULT '',
            unidade VARCHAR(80) NOT NULL DEFAULT '',
            construtora VARCHAR(160) NOT NULL DEFAULT '',
            pagamento VARCHAR(20) NOT NULL DEFAULT '',          -- financiamento | avista | direto
            dados LONGTEXT NULL,                                -- JSON: abertura, proposta, protocolo, aceite
            rev INT UNSIGNED NOT NULL DEFAULT 1,                -- trava otimista
            criado_por INT UNSIGNED NULL,
            criado_em DATETIME NOT NULL,
            atualizado_por INT UNSIGNED NULL,
            atualizado_em DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY ix_pvp_status (status), KEY ix_pvp_criado (criado_por)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $feitos[] = 'tabela pv_processos';
    }
    if (!$tem('pv_compradores')) {
        $pdo->exec("CREATE TABLE pv_compradores (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            processo_id INT UNSIGNED NOT NULL,
            ordem TINYINT UNSIGNED NOT NULL DEFAULT 1,
            nome VARCHAR(160) NOT NULL DEFAULT '',
            celular VARCHAR(20) NOT NULL DEFAULT '',
            token VARCHAR(64) NOT NULL,                         -- link do roteiro do cliente (QR code)
            token_expira DATETIME NOT NULL,
            respostas LONGTEXT NULL,                            -- JSON: C1…, P1…
            concluido_em DATETIME NULL,
            aceite_em DATETIME NULL,                            -- 'Concordo e quero começar'
            ultimo_ip VARCHAR(45) NULL,
            digitado_por INT UNSIGNED NULL,                     -- usuário do portal, quando o corretor preencheu pelo cliente
            atualizado_em DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_pvc_token (token),
            KEY ix_pvc_proc (processo_id),
            CONSTRAINT fk_pvc_proc FOREIGN KEY (processo_id) REFERENCES pv_processos(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $feitos[] = 'tabela pv_compradores';
    }
    if (!$tem('pv_documentos')) {
        $pdo->exec("CREATE TABLE pv_documentos (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            processo_id INT UNSIGNED NOT NULL,
            comprador_id INT UNSIGNED NULL,                     -- NULL = documento do processo
            tipo VARCHAR(40) NOT NULL,                          -- chave da matriz de documentos
            arquivo VARCHAR(120) NOT NULL,                      -- nome gravado na pasta de dados (fora da web)
            nome_original VARCHAR(200) NOT NULL DEFAULT '',
            mime VARCHAR(80) NOT NULL DEFAULT '',
            tamanho INT UNSIGNED NOT NULL DEFAULT 0,
            enviado_por VARCHAR(60) NOT NULL DEFAULT '',        -- 'cliente' ou nome do usuário
            conferencia VARCHAR(10) NULL,                       -- NULL = aguardando | ok | recusado (o corretor olha o arquivo)
            conferido_por VARCHAR(120) NULL,
            motivo VARCHAR(200) NULL,                           -- por que foi recusado (o cliente lê)
            criado_em DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY ix_pvd_proc (processo_id, comprador_id, tipo),
            CONSTRAINT fk_pvd_proc FOREIGN KEY (processo_id) REFERENCES pv_processos(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $feitos[] = 'tabela pv_documentos';
    }
    if (!$tem('pv_historico')) {
        $pdo->exec("CREATE TABLE pv_historico (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            processo_id INT UNSIGNED NOT NULL,
            acao VARCHAR(40) NOT NULL,
            detalhe TEXT NULL,
            user_id INT UNSIGNED NULL,
            user_nome VARCHAR(120) NOT NULL DEFAULT '',
            quando DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY ix_pvh_proc (processo_id, id),
            CONSTRAINT fk_pvh_proc FOREIGN KEY (processo_id) REFERENCES pv_processos(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $feitos[] = 'tabela pv_historico';
    }
    if (!$tem('pv_obras')) {
        // características da obra (metragem, cômodos, acabamento, entrega): confirmadas numa venda, sugeridas na próxima
        $pdo->exec("CREATE TABLE pv_obras (
            chave VARCHAR(190) NOT NULL,
            nome VARCHAR(200) NOT NULL DEFAULT '',
            dados LONGTEXT NULL,
            atualizado_em DATETIME NOT NULL,
            PRIMARY KEY (chave)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $feitos[] = 'tabela pv_obras';
    }
    $col = function (string $tb, string $c) use ($pdo): bool {
        $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
        $st->execute([$tb, $c]); return (int)$st->fetchColumn() > 0;
    };
    if (!$col('pv_documentos', 'conferencia')) {
        $pdo->exec("ALTER TABLE pv_documentos ADD COLUMN conferencia VARCHAR(10) NULL, ADD COLUMN conferido_por VARCHAR(120) NULL, ADD COLUMN motivo VARCHAR(200) NULL");
        $feitos[] = 'pv_documentos.conferencia';
    }
    if (!$tem('pv_config')) {
        // configurações do módulo (contatos do jurídico/interno, token da ZapSign, diretores padrão) — só admin edita
        $pdo->exec("CREATE TABLE pv_config (
            k VARCHAR(60) NOT NULL,
            v TEXT NULL,
            atualizado_em DATETIME NOT NULL,
            PRIMARY KEY (k)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $feitos[] = 'tabela pv_config';
    }
    if (!$tem('pv_drive')) {
        // cópia do processo no Google Drive: fica fora de pv_processos.dados para não mexer na rev enquanto o corretor edita
        $pdo->exec("CREATE TABLE pv_drive (
            processo_id INT UNSIGNED NOT NULL,
            dados LONGTEXT NULL,                                -- JSON: pasta, arquivos {chave: id no Drive}
            pendente TINYINT(1) NOT NULL DEFAULT 0,
            erro VARCHAR(500) NULL,
            tentativa_em DATETIME NULL,
            copiado_em DATETIME NULL,
            PRIMARY KEY (processo_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $feitos[] = 'tabela pv_drive';
    }
    $existe = (int)$pdo->query("SELECT COUNT(*) FROM tools WHERE slug='processo-venda'")->fetchColumn();
    if (!$existe) {
        $pdo->prepare("INSERT INTO tools (slug,nome,descricao,icone,caminho,ativo,ordem)
            VALUES ('processo-venda','Processo de Venda','Proposta, pré-análise, documentos e protocolo de contrato num lugar só','📝','/processo-venda/',1,32)")
            ->execute();
        $feitos[] = 'tool:processo-venda';
    }
    return $feitos;
}
