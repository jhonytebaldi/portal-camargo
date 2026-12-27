<?php
/* =====================================================================
   performance/_comum.php — acesso aos dados e permissões do módulo.

   Os dados são coletados FORA do portal (revisão agendada no Claude, que lê
   Meta, WeSales e Robust e transcreve os áudios) e entram por
   api-importar.php com o PERFORMANCE_TOKEN. Aqui só se lê e exibe.
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/_calculo.php';

/** Corretores que o usuário vê; null = sem restrição (admin, inclusive leads sem corretor). */
function pf_escopo(array $u): ?array
{
    return is_admin($u) ? null : array_map('strval', allowed_broker_ids($u));
}

/** Investimento e custo por conversa: só admin e gestor. */
function pf_ve_investimento(array $u): bool
{
    return in_array($u['papel'], ['admin', 'gestor'], true);
}

/** Período pedido na URL → [chave, de, até]. */
function pf_periodo(array $get, string $hoje): array
{
    $p = (string)($get['periodo'] ?? '30');
    if ($p === '7')   return ['7', date('Y-m-d', strtotime("$hoje -6 days")), $hoje];
    if ($p === 'mes') return ['mes', substr($hoje, 0, 8) . '01', $hoje];
    if ($p === 'mes_passado') {
        $ini = date('Y-m-d', strtotime(substr($hoje, 0, 8) . '01 -1 month'));
        return ['mes_passado', $ini, date('Y-m-t', strtotime($ini))];
    }
    if ($p === 'datas') {
        $de = pf_data($get['de'] ?? null); $ate = pf_data($get['ate'] ?? null);
        if ($de && $ate) return ['datas', min($de, $ate), max($de, $ate)];
    }
    return ['30', date('Y-m-d', strtotime("$hoje -29 days")), $hoje];
}

/** Data AAAA-MM-DD existente no calendário, ou null. */
function pf_data($v): ?string
{
    if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) return null;
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $v : null;
}

/** Trecho "IN (?,?)" seguro para lista vazia. */
function pf_in(string $coluna, array $ids): string
{
    return $ids ? "$coluna IN (" . implode(',', array_fill(0, count($ids), '?')) . ')' : '1=0';
}

/** Leads do período já derivados. $brokers null = todos. */
function pf_leads(string $de, string $ate, string $campanha, ?array $brokers): array
{
    $sql = 'SELECT l.*, c.nome AS campanha_nome, COALESCE(b.nome, NULLIF(l.corretor_nome, \'\'), \'Sem corretor\') AS corretor
              FROM pf_leads l JOIN pf_campanhas c ON c.id = l.campanha_id LEFT JOIN brokers b ON b.id = l.broker_id
             WHERE l.entrou_em >= ? AND l.entrou_em < DATE_ADD(?, INTERVAL 1 DAY)';
    $a = [$de, $ate];
    if ($campanha !== '') { $sql .= ' AND l.campanha_id = ?'; $a[] = $campanha; }
    if ($brokers !== null) { $sql .= ' AND ' . pf_in('l.broker_id', $brokers); $a = array_merge($a, $brokers); }
    $st = db()->prepare($sql . ' ORDER BY l.entrou_em');
    $st->execute($a);
    return array_map('pf_derivar', $st->fetchAll());
}

/** Números do Meta por anúncio no período. */
function pf_anuncios(string $de, string $ate, string $campanha): array
{
    $sql = 'SELECT a.campanha_id, a.id, a.nome, a.frequencia, c.nome AS campanha_nome,
                   SUM(d.gasto) AS gasto, SUM(d.conversas) AS conversas, SUM(d.impressoes) AS impressoes, SUM(d.cliques) AS cliques
              FROM pf_anuncio_dias d JOIN pf_anuncios a ON a.campanha_id = d.campanha_id AND a.id = d.anuncio_id
              JOIN pf_campanhas c ON c.id = a.campanha_id
             WHERE d.data BETWEEN ? AND ?';
    $a = [$de, $ate];
    if ($campanha !== '') { $sql .= ' AND d.campanha_id = ?'; $a[] = $campanha; }
    $st = db()->prepare($sql . ' GROUP BY a.campanha_id, a.id, a.nome, a.frequencia, c.nome ORDER BY gasto DESC');
    $st->execute($a);
    return $st->fetchAll();
}

/** Avaliação mais recente (até o fim do período) de cada corretor em cada campanha. */
function pf_avaliacoes(string $ate, string $campanha, ?array $brokers): array
{
    $sql = 'SELECT v.*, c.nome AS campanha_nome, b.nome AS corretor
              FROM pf_avaliacoes v
              JOIN (SELECT campanha_id, broker_id, MAX(data) AS data FROM pf_avaliacoes WHERE data <= ? GROUP BY campanha_id, broker_id) u
                ON u.campanha_id = v.campanha_id AND u.broker_id = v.broker_id AND u.data = v.data
              JOIN pf_campanhas c ON c.id = v.campanha_id LEFT JOIN brokers b ON b.id = v.broker_id
             WHERE 1=1';
    $a = [$ate];
    if ($campanha !== '') { $sql .= ' AND v.campanha_id = ?'; $a[] = $campanha; }
    if ($brokers !== null) { $sql .= ' AND ' . pf_in('v.broker_id', $brokers); $a = array_merge($a, $brokers); }
    $st = db()->prepare($sql . " ORDER BY v.broker_id = '', b.nome, c.nome");
    $st->execute($a);
    return $st->fetchAll();
}

/* ---- formatação ---- */
function pf_n($v): string { return number_format((float)$v, 0, ',', '.'); }
function pf_rs($v): string { return 'R$ ' . number_format((float)$v, 2, ',', '.'); }
function pf_pct(?float $v): string { return $v === null ? '—' : number_format($v, 0, ',', '.') . '%'; }
function pf_h(?float $h): string
{
    if ($h === null) return '—';
    if ($h < 1) return round($h * 60) . ' min';
    return $h < 48 ? number_format($h, 1, ',', '.') . ' h' : number_format($h / 24, 1, ',', '.') . ' dias';
}
