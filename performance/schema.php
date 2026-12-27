<?php
/* =====================================================================
   performance/schema.php — tabelas da ferramenta "Performance".
   Idempotente. Roda sozinho na primeira visita de um admin à home do
   portal (pf_instalar_se_preciso) e também por admin/migrar.php.
   Nasce liberada só para admin; os demais, em Admin → Usuários.

   Os horários ficam BRUTOS (entrada, primeira resposta, hora da coleta) e
   os indicadores são calculados na tela (performance/_calculo.php): mudar
   uma regra não exige reimportar nada.
   ===================================================================== */
declare(strict_types=1);

const PF_SCHEMA_VERSAO = 1;

function pf_instalar_se_preciso(): bool
{
    if (PHP_SAPI !== 'cli') {
        if (!is_admin()) return false;
        if (($_SESSION['pf_schema'] ?? 0) === PF_SCHEMA_VERSAO) return false;
    }
    try {
        $feitos = pf_migrar(db());
    } catch (Throwable $e) {
        error_log('performance: instalação automática falhou: ' . $e->getMessage());
        return false;
    }
    if (PHP_SAPI !== 'cli') $_SESSION['pf_schema'] = PF_SCHEMA_VERSAO;
    return (bool)$feitos;
}

function pf_migrar(PDO $pdo): array
{
    $feitos = [];
    $tem = fn(string $t) => (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = " . $pdo->quote($t))->fetchColumn() > 0;
    $tabelas = [
        'pf_campanhas' => "CREATE TABLE pf_campanhas (
            id            VARCHAR(40)  NOT NULL,          -- id da campanha no Meta
            nome          VARCHAR(160) NOT NULL,
            conta         VARCHAR(80)  NOT NULL DEFAULT '',
            orcamento_dia DECIMAL(10,2) NULL,
            inicio        DATE NULL,
            fim           DATE NULL,
            coletado_em   DATETIME NOT NULL,              -- hora da última coleta
            atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'pf_anuncios' => "CREATE TABLE pf_anuncios (
            campanha_id VARCHAR(40)  NOT NULL,
            id          VARCHAR(40)  NOT NULL,            -- id do anúncio no Meta
            nome        VARCHAR(190) NOT NULL,
            frequencia  DECIMAL(6,2) NULL,                -- acumulada desde o início (não se soma por dia)
            PRIMARY KEY (campanha_id, id),
            CONSTRAINT fk_pfa_camp FOREIGN KEY (campanha_id) REFERENCES pf_campanhas(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'pf_anuncio_dias' => "CREATE TABLE pf_anuncio_dias (
            campanha_id VARCHAR(40) NOT NULL,
            anuncio_id  VARCHAR(40) NOT NULL,
            data        DATE NOT NULL,
            gasto       DECIMAL(10,2) NOT NULL DEFAULT 0,
            conversas   INT UNSIGNED NOT NULL DEFAULT 0,
            impressoes  INT UNSIGNED NOT NULL DEFAULT 0,
            cliques     INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (campanha_id, anuncio_id, data),
            CONSTRAINT fk_pfd_anuncio FOREIGN KEY (campanha_id, anuncio_id) REFERENCES pf_anuncios(campanha_id, id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'pf_leads' => "CREATE TABLE pf_leads (
            campanha_id      VARCHAR(40)  NOT NULL,
            contato_id       VARCHAR(40)  NOT NULL,       -- id do contato no WeSales
            nome             VARCHAR(160) NOT NULL DEFAULT '',
            broker_id        VARCHAR(40)  NULL,           -- dono do lead (brokers.id)
            corretor_nome    VARCHAR(160) NOT NULL DEFAULT '',
            anuncio_id       VARCHAR(40)  NULL,           -- NULL = chegou sem o id do anúncio
            entrou_em        DATETIME NOT NULL,
            primeira_resposta_em DATETIME NULL,           -- mensagem ou ligação do corretor; NULL = sem atendimento
            cliente_respondeu TINYINT(1) NOT NULL DEFAULT 0,
            aguardando       ENUM('corretor','cliente') NOT NULL DEFAULT 'corretor',
            aguardando_desde DATETIME NULL,
            estagio_robust   TINYINT NULL,
            interesse        TINYINT(1) NULL,             -- leitura da conversa: 1 interesse real, 0 não, NULL não avaliado
            prioridade       ENUM('alta','media','baixa') NULL,
            resumo           TEXT NULL,
            coletado_em      DATETIME NOT NULL,           -- a espera em aberto conta só até aqui
            PRIMARY KEY (campanha_id, contato_id),
            KEY ix_pfl_entrou (entrou_em),
            KEY ix_pfl_broker (broker_id, entrou_em),
            CONSTRAINT fk_pfl_camp FOREIGN KEY (campanha_id) REFERENCES pf_campanhas(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'pf_avaliacoes' => "CREATE TABLE pf_avaliacoes (
            campanha_id VARCHAR(40)  NOT NULL,
            broker_id   VARCHAR(40)  NOT NULL DEFAULT '', -- '' = avaliação do conjunto
            data        DATE NOT NULL,
            titulo      VARCHAR(190) NOT NULL DEFAULT '',
            pontos      TEXT NOT NULL,                    -- lista JSON de frases
            PRIMARY KEY (campanha_id, broker_id, data),
            CONSTRAINT fk_pfav_camp FOREIGN KEY (campanha_id) REFERENCES pf_campanhas(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    foreach ($tabelas as $nome => $ddl) {
        if ($tem($nome)) continue;
        $pdo->exec($ddl);
        $feitos[] = 'tabela ' . $nome;
    }
    if (!(int)$pdo->query("SELECT COUNT(*) FROM tools WHERE slug='performance'")->fetchColumn()) {
        $pdo->exec("INSERT INTO tools (slug,nome,descricao,icone,caminho,ativo,ordem) VALUES ('performance','Performance','Resultado das campanhas e atendimento dos leads por corretor','🎯','/performance/',1,22)");
        $feitos[] = 'tool:performance';
    }
    return $feitos;
}
