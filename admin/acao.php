<?php
/* admin/acao.php — endpoint JSON para ações do admin (AJAX). Só admin + CSRF. */
declare(strict_types=1);
require_once __DIR__ . '/comum.php';
$u = admin_guard();
csrf_check();
header('Content-Type: application/json; charset=utf-8');
$pdo = db();
$action = $_POST['action'] ?? '';
function jout($x){ echo json_encode($x); exit; }

try {
    switch ($action) {
        case 'team_create':
            $nome = trim($_POST['nome'] ?? '');
            if ($nome === '') jout(['ok'=>false,'msg'=>'Informe um nome.']);
            $st = $pdo->prepare('INSERT INTO teams (nome) VALUES (?)');
            $st->execute([$nome]);
            jout(['ok'=>true, 'id'=>(int)$pdo->lastInsertId(), 'nome'=>$nome]);

        case 'team_rename':
            $pdo->prepare('UPDATE teams SET nome=? WHERE id=?')
                ->execute([trim($_POST['nome'] ?? ''), (int)($_POST['team_id'] ?? 0)]);
            jout(['ok'=>true]);

        case 'team_delete':
            $pdo->prepare('DELETE FROM teams WHERE id=?')->execute([(int)($_POST['team_id'] ?? 0)]);
            jout(['ok'=>true]);

        case 'tb_add':
            $pdo->prepare('INSERT IGNORE INTO team_brokers (team_id, broker_id) VALUES (?,?)')
                ->execute([(int)($_POST['team_id'] ?? 0), (string)($_POST['broker_id'] ?? '')]);
            jout(['ok'=>true]);

        case 'tb_remove':
            $pdo->prepare('DELETE FROM team_brokers WHERE team_id=? AND broker_id=?')
                ->execute([(int)($_POST['team_id'] ?? 0), (string)($_POST['broker_id'] ?? '')]);
            jout(['ok'=>true]);

        case 'user_tool':
            $on = ($_POST['on'] ?? '') === '1';
            if ($on) $pdo->prepare('INSERT IGNORE INTO user_tools (user_id, tool_id) VALUES (?,?)')
                        ->execute([(int)$_POST['user_id'], (int)$_POST['tool_id']]);
            else     $pdo->prepare('DELETE FROM user_tools WHERE user_id=? AND tool_id=?')
                        ->execute([(int)$_POST['user_id'], (int)$_POST['tool_id']]);
            // Universidade Camargo: ao liberar a ferramenta, o usuário já entra com "ver e treinar" em todas as
            // áreas (uma linha por área, para dar para tirar uma a uma). Quem já tem nível marcado numa área não muda.
            $ucPadrao = 0;
            if ($on) {
                $st = $pdo->prepare("SELECT slug FROM tools WHERE id=?"); $st->execute([(int)$_POST['tool_id']]);
                if ($st->fetchColumn() === 'universidade') {
                    try {
                        $st = $pdo->prepare("INSERT IGNORE INTO uc_user_areas (user_id, area_id, nivel) SELECT ?, id, 'ver' FROM uc_areas WHERE ativo=1");
                        $st->execute([(int)$_POST['user_id']]); $ucPadrao = $st->rowCount();
                    } catch (Throwable $e) { /* tabelas da Universidade ainda não instaladas */ }
                }
            }
            jout(['ok'=>true, 'uc_padrao'=>$ucPadrao]);

        case 'user_team':
            $on = ($_POST['on'] ?? '') === '1';
            if ($on) $pdo->prepare('INSERT IGNORE INTO user_teams (user_id, team_id) VALUES (?,?)')
                        ->execute([(int)$_POST['user_id'], (int)$_POST['team_id']]);
            else     $pdo->prepare('DELETE FROM user_teams WHERE user_id=? AND team_id=?')
                        ->execute([(int)$_POST['user_id'], (int)$_POST['team_id']]);
            jout(['ok'=>true]);

        case 'user_construtor':
            $on = ($_POST['on'] ?? '') === '1';
            $slug = (string)($_POST['slug'] ?? '');
            if (!preg_match('/^[a-z0-9-]{1,40}$/', $slug)) jout(['ok'=>false,'msg'=>'Página inválida.']);
            if ($on) $pdo->prepare('INSERT IGNORE INTO co_user_paginas (user_id, slug) VALUES (?,?)')
                        ->execute([(int)$_POST['user_id'], $slug]);
            else     $pdo->prepare('DELETE FROM co_user_paginas WHERE user_id=? AND slug=?')
                        ->execute([(int)$_POST['user_id'], $slug]);
            jout(['ok'=>true]);

        case 'user_uc_area':     // Universidade Camargo: nível do usuário numa área ('' tira o acesso)
            $nivel = (string)($_POST['nivel'] ?? '');
            $uid = (int)($_POST['user_id'] ?? 0); $aid = (int)($_POST['area_id'] ?? 0);
            if (!$uid || !$aid || !in_array($nivel, ['', 'ver', 'editar'], true)) jout(['ok'=>false,'msg'=>'Dados inválidos.']);
            if ($nivel === '') $pdo->prepare('DELETE FROM uc_user_areas WHERE user_id=? AND area_id=?')->execute([$uid, $aid]);
            else $pdo->prepare('INSERT INTO uc_user_areas (user_id, area_id, nivel) VALUES (?,?,?) ON DUPLICATE KEY UPDATE nivel=VALUES(nivel)')->execute([$uid, $aid, $nivel]);
            jout(['ok'=>true]);

        case 'broker_deactivate':
            // Marca a data do desligamento: o coletor congela os dados dele
            // nessa data e para de acumular atividade nova.
            $pdo->prepare('UPDATE brokers SET ativo=0, desligado_em=NOW() WHERE id=?')->execute([(string)($_POST['broker_id'] ?? '')]);
            jout(['ok'=>true]);

        case 'broker_activate':
            $pdo->prepare('UPDATE brokers SET ativo=1, desligado_em=NULL WHERE id=?')->execute([(string)($_POST['broker_id'] ?? '')]);
            jout(['ok'=>true]);

        case 'ghl_sync':
            require_once __DIR__ . '/../lib/ghl.php';
            jout(ghl_sync_brokers());

        default:
            jout(['ok'=>false, 'msg'=>'Ação desconhecida.']);
    }
} catch (Throwable $e) {
    jout(['ok'=>false, 'msg'=>$e->getMessage()]);
}
