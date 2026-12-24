<?php
/* aprovacoes/_comum.php — includes e permissões da Aprovação de Pagamentos.
   Abrir a tela: ferramenta 'aprovacoes-omie'. Decidir: admin ou quem estiver em ap_decisores. */
declare(strict_types=1);
require_once __DIR__ . '/../alterador-omie/_comum.php';   // OmieApi, AoCache, csrf, ao_json, ao_empresa(s)
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/lib/Aprovacao.php';

function ap_guard(): array
{
    require_login();
    ap_instalar_se_preciso();
    $u = require_tool('aprovacoes-omie');
    ap_instalar_se_preciso(true);
    return $u;
}

function ap_pode_decidir(array $u): bool
{
    if (is_admin($u)) return true;
    $st = db()->prepare('SELECT COUNT(*) FROM ap_decisores WHERE user_id = ?'); $st->execute([$u['id']]);
    return (int)$st->fetchColumn() > 0;
}

/** quem abre a ferramenta sem ser admin, e se pode decidir */
function ap_usuarios(): array
{
    return db()->query("SELECT u.id, u.nome, (d.user_id IS NOT NULL) AS decide FROM users u JOIN user_tools ut ON ut.user_id = u.id JOIN tools t ON t.id = ut.tool_id AND t.slug = 'aprovacoes-omie'
        LEFT JOIN ap_decisores d ON d.user_id = u.id WHERE u.ativo = 1 AND u.papel <> 'admin' ORDER BY u.nome")->fetchAll();
}
