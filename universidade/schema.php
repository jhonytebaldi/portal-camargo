<?php
/* universidade/schema.php — migração idempotente da Universidade Camargo
   (chamada por admin/migrar.php e, na primeira visita de um admin, pela home).

   Estrutura:
     uc_areas       árvore de áreas (Administrativo > Financeiro ...)
     uc_user_areas  nível 2: quem vê / quem edita cada área (herda para as subáreas)
     uc_processos   a unidade de tudo: um processo = POP + itens + prova
     uc_itens       vídeos, ITs, documentos e links de um processo
     uc_legendas    transcrição do vídeo com tempo (busca leva ao minuto)
     uc_progresso   quanto cada usuário assistiu de cada vídeo / leu de cada item
     uc_ciencias    "li e estou ciente" do POP, por versão
     uc_questoes    banco de questões da prova
     uc_tentativas  provas feitas (nota, versão)
     uc_praticas    prática assistida, marcada por quem edita a área
     uc_avisos      "isto está desatualizado", enviado por qualquer usuário
   Os ARQUIVOS (vídeos, documentos) ficam fora da web — ver uc_data_dir(). */
declare(strict_types=1);

const UC_SCHEMA_VERSAO = 2;

/** Instala sozinho na primeira visita de um admin (mesmo padrão da Busca Bancos). */
function uc_instalar_se_preciso(): bool
{
    if (PHP_SAPI !== 'cli') {
        if (!is_admin()) return false;
        if (($_SESSION['uc_schema'] ?? 0) === UC_SCHEMA_VERSAO) return false;
    }
    try { $feitos = uc_migrar(db()); }
    catch (Throwable $e) { error_log('universidade: instalação automática falhou: ' . $e->getMessage()); return false; }
    if (PHP_SAPI !== 'cli') $_SESSION['uc_schema'] = UC_SCHEMA_VERSAO;
    return (bool)$feitos;
}

function uc_migrar(PDO $pdo): array
{
    $feitos = [];
    $tem = fn(string $t) => (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = " . $pdo->quote($t))->fetchColumn() > 0;
    $fim = ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

    $tabelas = [
        'uc_areas' => "CREATE TABLE uc_areas (
            id        INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            parent_id INT UNSIGNED NULL,
            nome      VARCHAR(120) NOT NULL,
            descricao VARCHAR(255) NOT NULL DEFAULT '',
            ordem     INT NOT NULL DEFAULT 0,
            ativo     TINYINT(1) NOT NULL DEFAULT 1,
            KEY ix_uc_areas_pai (parent_id)
        $fim",
        'uc_user_areas' => "CREATE TABLE uc_user_areas (
            user_id INT UNSIGNED NOT NULL,
            area_id INT UNSIGNED NOT NULL,
            nivel   VARCHAR(10) NOT NULL DEFAULT 'ver',      -- ver | editar
            PRIMARY KEY (user_id, area_id)
        $fim",
        'uc_processos' => "CREATE TABLE uc_processos (
            id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            area_id       INT UNSIGNED NOT NULL,
            titulo        VARCHAR(160) NOT NULL,
            resumo        VARCHAR(400) NOT NULL DEFAULT '',
            pop           MEDIUMTEXT NULL,                    -- POP em texto simples com marcação (ver uc_md)
            status        VARCHAR(12) NOT NULL DEFAULT 'rascunho',   -- rascunho | publicado
            versao        INT UNSIGNED NOT NULL DEFAULT 1,
            nota_versao   VARCHAR(400) NOT NULL DEFAULT '',  -- o que mudou na versão atual
            dono_user_id  INT UNSIGNED NULL,
            nota_minima   TINYINT UNSIGNED NOT NULL DEFAULT 70,
            n_questoes    TINYINT UNSIGNED NOT NULL DEFAULT 10,       -- quantas questões sorteia por prova
            exige_pratica TINYINT(1) NOT NULL DEFAULT 0,
            revisar_em    DATE NULL,
            ordem         INT NOT NULL DEFAULT 0,
            criado_em     DATETIME NOT NULL,
            atualizado_em DATETIME NOT NULL,
            atualizado_por INT UNSIGNED NULL,
            publicado_em  DATETIME NULL,
            KEY ix_uc_proc_area (area_id)
        $fim",
        'uc_itens' => "CREATE TABLE uc_itens (
            id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            processo_id INT UNSIGNED NOT NULL,
            tipo        VARCHAR(10) NOT NULL,                -- video | it | doc | link
            titulo      VARCHAR(160) NOT NULL,
            corpo       MEDIUMTEXT NULL,                     -- it: texto; link: URL; video: capítulos (\"mm:ss Título\" por linha)
            arquivo     VARCHAR(80) NOT NULL DEFAULT '',     -- nome gravado em uc_data_dir()
            nome_orig   VARCHAR(200) NOT NULL DEFAULT '',
            mime        VARCHAR(80) NOT NULL DEFAULT '',
            tamanho     BIGINT UNSIGNED NOT NULL DEFAULT 0,
            duracao     DECIMAL(9,2) NOT NULL DEFAULT 0,     -- segundos (vídeo)
            obrigatorio TINYINT(1) NOT NULL DEFAULT 1,
            ordem       INT NOT NULL DEFAULT 0,
            criado_em   DATETIME NOT NULL,
            criado_por  INT UNSIGNED NULL,
            KEY ix_uc_itens_proc (processo_id)
        $fim",
        'uc_legendas' => "CREATE TABLE uc_legendas (
            id      INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            item_id INT UNSIGNED NOT NULL,
            ini     DECIMAL(9,2) NOT NULL,
            fim     DECIMAL(9,2) NOT NULL,
            texto   VARCHAR(600) NOT NULL,
            KEY ix_uc_leg_item (item_id, ini)
        $fim",
        'uc_progresso' => "CREATE TABLE uc_progresso (
            user_id       INT UNSIGNED NOT NULL,
            item_id       INT UNSIGNED NOT NULL,
            posicao       DECIMAL(9,2) NOT NULL DEFAULT 0,   -- onde parou (retomar entre sessões)
            mapa          MEDIUMTEXT NULL,                   -- '0'/'1' por trecho de 5 s realmente assistido
            pct           TINYINT UNSIGNED NOT NULL DEFAULT 0,
            concluido_em  DATETIME NULL,
            atualizado_em DATETIME NOT NULL,
            PRIMARY KEY (user_id, item_id)
        $fim",
        'uc_ciencias' => "CREATE TABLE uc_ciencias (
            user_id     INT UNSIGNED NOT NULL,
            processo_id INT UNSIGNED NOT NULL,
            versao      INT UNSIGNED NOT NULL,
            em          DATETIME NOT NULL,
            PRIMARY KEY (user_id, processo_id, versao)
        $fim",
        'uc_questoes' => "CREATE TABLE uc_questoes (
            id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            processo_id INT UNSIGNED NOT NULL,
            enunciado   TEXT NOT NULL,
            opcoes      TEXT NOT NULL,                       -- JSON: lista de textos
            correta     TINYINT UNSIGNED NOT NULL DEFAULT 0, -- índice em opcoes
            explicacao  TEXT NULL,
            ativo       TINYINT(1) NOT NULL DEFAULT 1,
            KEY ix_uc_q_proc (processo_id)
        $fim",
        'uc_tentativas' => "CREATE TABLE uc_tentativas (
            id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id     INT UNSIGNED NOT NULL,
            processo_id INT UNSIGNED NOT NULL,
            versao      INT UNSIGNED NOT NULL,
            acertos     SMALLINT UNSIGNED NOT NULL,
            total       SMALLINT UNSIGNED NOT NULL,
            nota        TINYINT UNSIGNED NOT NULL,
            aprovado    TINYINT(1) NOT NULL,
            respostas   TEXT NULL,                           -- JSON: [{q, marcada, certa}]
            em          DATETIME NOT NULL,
            KEY ix_uc_tent (processo_id, user_id)
        $fim",
        'uc_praticas' => "CREATE TABLE uc_praticas (
            user_id      INT UNSIGNED NOT NULL,
            processo_id  INT UNSIGNED NOT NULL,
            versao       INT UNSIGNED NOT NULL,
            aprovado     TINYINT(1) NOT NULL,
            obs          VARCHAR(400) NOT NULL DEFAULT '',
            avaliador_id INT UNSIGNED NOT NULL,
            em           DATETIME NOT NULL,
            PRIMARY KEY (user_id, processo_id, versao)
        $fim",
        'uc_avisos' => "CREATE TABLE uc_avisos (
            id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            processo_id INT UNSIGNED NOT NULL,
            user_id     INT UNSIGNED NOT NULL,
            texto       VARCHAR(600) NOT NULL,
            em          DATETIME NOT NULL,
            resolvido_em DATETIME NULL,
            resolvido_por INT UNSIGNED NULL,
            KEY ix_uc_avisos (processo_id, resolvido_em)
        $fim",
    ];
    foreach ($tabelas as $nome => $sql) {
        if (!$tem($nome)) { $pdo->exec($sql); $feitos[] = 'tabela ' . $nome; }
    }

    // ---- v2: processamento automático dos vídeos (legenda, capítulos, tutorial) ----
    $col = function (string $tb, string $c) use ($pdo): bool {
        $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
        $st->execute([$tb, $c]); return (int)$st->fetchColumn() > 0;
    };
    if (!$col('uc_itens', 'proc_estado')) {
        // proc_estado (vídeo): '' sem processamento | fila | processando | pronto | erro
        // rascunho: IT gerada automaticamente, só quem edita vê até aprovar
        // embutido: imagem/GIF usado dentro de uma IT (não aparece na lista de documentos)
        $pdo->exec("ALTER TABLE uc_itens ADD COLUMN proc_estado VARCHAR(12) NOT NULL DEFAULT '', ADD COLUMN proc_info VARCHAR(400) NOT NULL DEFAULT '', ADD COLUMN proc_em DATETIME NULL,
                    ADD COLUMN rascunho TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN embutido TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN origem_item_id INT UNSIGNED NULL");
        $feitos[] = 'uc_itens: processamento automático';
    }
    if (!$col('uc_processos', 'pop_sugerido')) {
        $pdo->exec("ALTER TABLE uc_processos ADD COLUMN pop_sugerido MEDIUMTEXT NULL, ADD COLUMN pop_sugerido_em DATETIME NULL");
        $feitos[] = 'uc_processos.pop_sugerido';
    }
    if (!$col('uc_questoes', 'sugerida')) {
        $pdo->exec("ALTER TABLE uc_questoes ADD COLUMN sugerida TINYINT(1) NOT NULL DEFAULT 0");
        $feitos[] = 'uc_questoes.sugerida';
    }
    if (!$tem('uc_config')) {
        $pdo->exec("CREATE TABLE uc_config (k VARCHAR(60) NOT NULL PRIMARY KEY, v TEXT NOT NULL, atualizado_em DATETIME NOT NULL $fim");
        $feitos[] = 'tabela uc_config';
    }

    // Áreas e processos iniciais (só quando a árvore está vazia).
    if (!(int)$pdo->query('SELECT COUNT(*) FROM uc_areas')->fetchColumn()) {
        $area = $pdo->prepare('INSERT INTO uc_areas (parent_id,nome,descricao,ordem) VALUES (?,?,?,?)');
        $area->execute([null, 'Administrativo', 'Financeiro, SAC e processos de venda', 10]); $adm = (int)$pdo->lastInsertId();
        $area->execute([$adm, 'Financeiro', 'Rotinas do financeiro: do envio do processo ao fluxo de caixa', 10]); $fin = (int)$pdo->lastInsertId();
        $area->execute([$adm, 'SAC', '', 20]);
        $area->execute([$adm, 'Processos de Venda', '', 30]);
        $area->execute([null, 'Gestão', '', 20]);
        $area->execute([null, 'Corretores', '', 30]);
        $proc = $pdo->prepare("INSERT INTO uc_processos (area_id,titulo,status,ordem,criado_em,atualizado_em) VALUES (?,?,'rascunho',?,NOW(),NOW())");
        $lista = ['Conciliação Bancária', 'Cadastro de contas do cartão de crédito', 'Conferência do cartão de crédito', 'Fluxo de Caixa Semanal', 'Relatórios',
                  'Contas a Pagar', 'Conferência de NFs Recebidas', 'Adiantamentos', 'Descontos de dívidas', 'Prestação de contas',
                  'Envio de novos processos', 'Contas a Receber', 'Emissão de boletos para clientes', 'Emissão de boletos para construtores', 'Emissão de NFs',
                  'Distratos'];
        foreach ($lista as $i => $t) $proc->execute([$fin, $t, ($i + 1) * 10]);
        $feitos[] = 'áreas iniciais e ' . count($lista) . ' processos do Financeiro (rascunho)';
    }

    if (!(int)$pdo->query("SELECT COUNT(*) FROM tools WHERE slug='universidade'")->fetchColumn()) {
        $pdo->prepare("INSERT INTO tools (slug,nome,descricao,icone,caminho,ativo,ordem)
            VALUES ('universidade','Universidade Camargo','Treinamentos e processos padrão de cada área: POPs, instruções, vídeos e provas','🎓','/universidade/',1,5)")
            ->execute();
        $feitos[] = 'tool:universidade';
    }
    return $feitos;
}
