<?php
/* =====================================================================
   capa-financeira/vendas/schema.php — tabelas do formulário da capa de
   venda (preenchimento em etapas). Chamado por admin/migrar.php
   (idempotente). Retorna a lista do que aplicou.

   cv_vendas       uma venda (capa) — dados da etapa 1 + status das 4 etapas
   cv_compradores  compradores da venda (CPF/CNPJ, e-mail, nascimento, vínculo Omie)
   cv_historico    toda alteração: quem, quando, etapa, campo, antes → depois
   ===================================================================== */
declare(strict_types=1);

/** comissão negociada em valor fixo (no lugar do % do VGV): NULL = usa o percentual */
function cv_migrar_valor_fixo(PDO $pdo): array
{
    $feitos = [];
    $tabela = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cv_vendas'")->fetchColumn() > 0;
    if (!$tabela) return $feitos;
    foreach (['comissao_fixa' => 'pct_corretores', 'fundo_fixo' => 'pct_fundo'] as $col => $depois) {
        $ja = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cv_vendas' AND COLUMN_NAME = " . $pdo->quote($col))->fetchColumn() > 0;
        if ($ja) continue;
        $pdo->exec("ALTER TABLE cv_vendas ADD COLUMN $col DECIMAL(14,2) NULL AFTER $depois");
        $feitos[] = "coluna cv_vendas.$col (comissão em valor fixo)";
    }
    return $feitos;
}

function cv_migrar(PDO $pdo): array
{
    $feitos = [];
    $tem = fn(string $t) => (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = " . $pdo->quote($t))->fetchColumn() > 0;

    if (!$tem('cv_vendas')) {
        $etapa = fn(int $n) => "e{$n}_status ENUM('rascunho','concluida','conferida') NOT NULL DEFAULT 'rascunho',
            e{$n}_em DATETIME NULL, e{$n}_por INT UNSIGNED NULL,";
        $pdo->exec("CREATE TABLE cv_vendas (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            empresa VARCHAR(20) NOT NULL DEFAULT '',          -- camargo | vertical (contas da venda)
            status ENUM('andamento','concluida','cancelada') NOT NULL DEFAULT 'andamento',
            " . $etapa(1) . $etapa(2) . $etapa(3) . $etapa(4) . "
            construtora VARCHAR(160) NOT NULL DEFAULT '',
            endereco VARCHAR(200) NOT NULL DEFAULT '',
            bairro VARCHAR(100) NOT NULL DEFAULT '',
            unidade VARCHAR(80) NOT NULL DEFAULT '',
            cod_imovel VARCHAR(20) NOT NULL DEFAULT '',
            status_imovel ENUM('PLANTA','PRONTO') NULL,
            data_venda DATE NULL,
            valor_contrato DECIMAL(14,2) NULL,
            valor_bonus DECIMAL(14,2) NULL,                    -- \"venda maior\": sai do contrato e vira o bônus
            documentacao DECIMAL(14,2) NULL,
            descontos DECIMAL(14,2) NULL,                      -- descontos adicionais
            pct_corretores DECIMAL(8,5) NOT NULL DEFAULT 0.05000,
            pct_fundo DECIMAL(8,5) NOT NULL DEFAULT 0.00500,
            pct_nf DECIMAL(8,5) NOT NULL DEFAULT 0.14000,
            pct_nf_bonus DECIMAL(8,5) NOT NULL DEFAULT 0.14000,
            brinde DECIMAL(10,2) NOT NULL DEFAULT 300.00,
            cesta DECIMAL(10,2) NOT NULL DEFAULT 120.00,
            obs TEXT NULL,
            capa_id INT UNSIGNED NULL,                          -- capa gerada em cf_capas (fases seguintes)
            rev INT UNSIGNED NOT NULL DEFAULT 1,                -- trava otimista: muda a cada gravação
            criado_por INT UNSIGNED NULL,
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            atualizado_por INT UNSIGNED NULL,
            atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY ix_cvv_cod (cod_imovel), KEY ix_cvv_status (status), KEY ix_cvv_construtora (construtora)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $feitos[] = 'tabela cv_vendas';
    }
    if (!$tem('cv_compradores')) {
        $pdo->exec("CREATE TABLE cv_compradores (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            venda_id INT UNSIGNED NOT NULL,
            ordem TINYINT UNSIGNED NOT NULL DEFAULT 1,
            nome VARCHAR(160) NOT NULL DEFAULT '',
            documento VARCHAR(14) NOT NULL DEFAULT '',         -- CPF (11) ou CNPJ (14), sem pontuação
            email VARCHAR(160) NOT NULL DEFAULT '',
            nascimento DATE NULL,
            omie_codigo BIGINT UNSIGNED NULL,                  -- codigo_cliente_omie na VERTICAL
            omie_nome VARCHAR(160) NULL,
            omie_status VARCHAR(20) NULL,                      -- ok | cadastrado (pelo portal)
            omie_em DATETIME NULL,
            PRIMARY KEY (id),
            KEY ix_cvc_venda (venda_id), KEY ix_cvc_doc (documento),
            CONSTRAINT fk_cvc_venda FOREIGN KEY (venda_id) REFERENCES cv_vendas(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $feitos[] = 'tabela cv_compradores';
    }
    if (!$tem('cv_historico')) {
        $pdo->exec("CREATE TABLE cv_historico (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            venda_id INT UNSIGNED NOT NULL,
            etapa TINYINT UNSIGNED NOT NULL DEFAULT 1,
            acao VARCHAR(30) NOT NULL,                         -- criar | alterar | concluir | omie_cadastro | xlsx ...
            campo VARCHAR(80) NULL,
            antes TEXT NULL,
            depois TEXT NULL,
            user_id INT UNSIGNED NULL,
            user_nome VARCHAR(120) NOT NULL DEFAULT '',
            quando DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY ix_cvh_venda (venda_id, id),
            CONSTRAINT fk_cvh_venda FOREIGN KEY (venda_id) REFERENCES cv_vendas(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $feitos[] = 'tabela cv_historico';
    }
    if (!$tem('cv_construtoras')) {
        // quem paga as parcelas, por construtora: aprende só com decisões confirmadas (tela de construtoras, formulário, conferência das capas)
        $pdo->exec("CREATE TABLE cv_construtoras (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            chave VARCHAR(190) NOT NULL,                       -- nome normalizado (sem LTDA/S.A./pontuação)
            nome VARCHAR(200) NOT NULL DEFAULT '',
            modo VARCHAR(12) NULL,                             -- cliente | construtora | varia (NULL = não marcada)
            sinal VARCHAR(12) NULL,                            -- quando a construtora repassa: sinal veio do cliente | construtora
            omie JSON NULL,                                    -- cadastro usado por empresa: {vertical:{codigo,nome,doc}, camargo:{…}}
            n_cliente INT UNSIGNED NOT NULL DEFAULT 0,         -- confirmações: cliente pagou
            n_construtora INT UNSIGNED NOT NULL DEFAULT 0,     -- confirmações: construtora repassou
            atualizado_por INT UNSIGNED NULL,
            atualizado_em DATETIME NULL,
            PRIMARY KEY (id), UNIQUE KEY uq_cvco_chave (chave)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $feitos[] = 'tabela cv_construtoras (quem paga as parcelas)';
    }
    foreach (cv_migrar_valor_fixo($pdo) as $f) $feitos[] = $f;
    // COD já usado liberado por administrador (trava de COD): {cod, chaves, usos, por, em, motivo}
    if ($tem('cv_vendas') && !(int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cv_vendas' AND COLUMN_NAME = 'cod_liberacao'")->fetchColumn()) {
        $pdo->exec("ALTER TABLE cv_vendas ADD COLUMN cod_liberacao TEXT NULL AFTER cod_imovel");
        $feitos[] = 'coluna cv_vendas.cod_liberacao (trava de COD já usado)';
    }
    // capas geradas pelo formulário antes da pergunta "quem pagou as parcelas": a resposta é a da etapa 3 (não vira pendência nem entra na lista das antigas)
    $temQP = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cf_capas' AND COLUMN_NAME = 'quem_paga'")->fetchColumn() > 0;
    if ($temQP && $tem('cv_vendas')) {
        $n = 0; $get = $pdo->prepare('SELECT capa_anterior_id, quem_paga FROM cf_capas WHERE id = ?'); $set = $pdo->prepare('UPDATE cf_capas SET quem_paga = ? WHERE id = ?');
        foreach ($pdo->query('SELECT capa_id FROM cv_vendas WHERE capa_id IS NOT NULL')->fetchAll() as $v) {
            $cid = (int)$v['capa_id']; $vistos = [];
            while ($cid && !isset($vistos[$cid])) {
                $vistos[$cid] = true; $get->execute([$cid]); $c = $get->fetch(); if (!$c) break;
                if ($c['quem_paga'] === null) { $set->execute([json_encode(['modo' => 'cliente', 'origem' => 'formulario', 'cad' => null, 'sinal_ids' => [], 'por' => 'migração', 'em' => date('Y-m-d H:i:s'), 'contado' => true]), $cid]); $n++; }
                $cid = (int)$c['capa_anterior_id'];
            }
        }
        if ($n) $feitos[] = "cf_capas.quem_paga: $n capa(s) do formulário marcadas (resposta da etapa 3)";
    }
    // colunas acrescentadas depois da 1ª versão
    $col = function (string $t, string $c) use ($pdo): bool {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $st->execute([$t, $c]); return (int)$st->fetchColumn() > 0;
    };
    if (!$col('cv_vendas', 'cep')) { $pdo->exec("ALTER TABLE cv_vendas ADD COLUMN cep VARCHAR(9) NOT NULL DEFAULT '' AFTER bairro"); $feitos[] = 'cv_vendas.cep'; }
    if (!$col('cv_vendas', 'e2_dados')) { $pdo->exec('ALTER TABLE cv_vendas ADD COLUMN e2_dados JSON NULL AFTER obs'); $feitos[] = 'cv_vendas.e2_dados (distribuição)'; }
    if (!$col('cv_vendas', 'e3_dados')) { $pdo->exec('ALTER TABLE cv_vendas ADD COLUMN e3_dados JSON NULL AFTER e2_dados'); $feitos[] = 'cv_vendas.e3_dados (fluxo do cliente)'; }
    if (!$col('cv_vendas', 'metodo')) { $pdo->exec("ALTER TABLE cv_vendas ADD COLUMN metodo VARCHAR(10) NOT NULL DEFAULT 'atual' AFTER empresa"); $feitos[] = 'cv_vendas.metodo (método de cálculo dos pagamentos)'; }
    if (!$col('cv_vendas', 'e4_dados')) { $pdo->exec('ALTER TABLE cv_vendas ADD COLUMN e4_dados JSON NULL AFTER e3_dados'); $feitos[] = 'cv_vendas.e4_dados (pagamentos)'; }
    // feriados (data de pagamento: quinta feriado → quarta) e quem pode liberar pagamentos (além dos admins)
    if (!(int)$pdo->query("SELECT COUNT(*) FROM cf_config WHERE chave = 'feriados'")->fetchColumn()) {
        require_once __DIR__ . '/lib/Pagamentos.php';
        $f = Pagamentos::feriadosPadrao((int)date('Y'), (int)date('Y') + 4);
        $pdo->prepare("INSERT INTO cf_config (chave, valor) VALUES ('feriados', ?)")->execute([json_encode($f, JSON_UNESCAPED_UNICODE)]);
        $feitos[] = 'config:feriados (' . count($f) . ')';
    }
    if (!(int)$pdo->query("SELECT COUNT(*) FROM cf_config WHERE chave = 'cv_liberadores'")->fetchColumn()) {
        $pdo->exec("INSERT INTO cf_config (chave, valor) VALUES ('cv_liberadores', '[]')");
        $feitos[] = 'config:cv_liberadores';
    }
    if (!$col('cv_vendas', 'cancelada_de')) { $pdo->exec("ALTER TABLE cv_vendas ADD COLUMN cancelada_de VARCHAR(20) NULL AFTER status"); $feitos[] = 'cv_vendas.cancelada_de'; }

    // lista de bairros (validação da etapa 1) — lista do Jhony (03/11/2026) + os que a Busca já reconhece
    $tem = (int)$pdo->query("SELECT COUNT(*) FROM cf_config WHERE chave = 'bairros'")->fetchColumn();
    if (!$tem) {
        $lista = [];
        $add = function (string $regiao, array $nomes) use (&$lista) { foreach ($nomes as $n) $lista[] = ['nome' => $n, 'regiao' => $regiao, 'cidade' => 'Joinville']; };
        $add('Norte', ['América', 'Atiradores', 'Glória', 'Costa e Silva', 'Santo Antônio', 'Bom Retiro', 'Saguaçu', 'Dona Francisca', 'Jardim Sofia', 'Jardim Paraíso', 'Rio Bonito', 'Zona Industrial Norte']);
        $add('Sul', ['Anita Garibaldi', 'Floresta', 'Guanabara', 'Itaum', 'Bucarein', 'Fátima', 'Adhemar Garcia', 'Jarivatuba', 'Parque Guarani', 'Petrópolis', 'Boehmerwald', 'Itinga', 'Profipo', 'Santa Catarina', 'Ulysses Guimarães', 'Paranaguamirim', 'João Costa']);
        $add('Leste', ['Aventureiro', 'Iririú', 'Boa Vista', 'Comasa', 'Espinheiros', 'Jardim Iririú', 'Vila Cubatão', 'Zona Industrial Tupy', 'Morro do Amaral']);
        $add('Oeste', ['Vila Nova', 'Morro do Meio', 'Nova Brasília', 'São Marcos']);
        $add('Centro', ['Centro']);
        $add('Distrito', ['Pirabeiraba']);
        $pdo->prepare("INSERT INTO cf_config (chave, valor) VALUES ('bairros', ?)")->execute([json_encode($lista, JSON_UNESCAPED_UNICODE)]);
        $feitos[] = 'config:bairros (' . count($lista) . ')';
    }
    return $feitos;
}
