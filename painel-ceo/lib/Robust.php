<?php
/* painel-ceo/lib/Robust.php — funil do mês a partir do Robust (só leitura).
   Usa a mesma chave do Robust que o módulo Listas 3C (tela "Configurar integrações").
   O filtro de data da API não funciona, então lê as ÚLTIMAS páginas de /atendimentos
   (ids crescentes = mais novos no fim) até passar do início do mês, e guarda o
   resultado em cache por 3 horas para a página não esperar o Robust a cada visita. */
declare(strict_types=1);

final class PcRobust
{
    /** etapa do funil = número do stage no Robust (conferir com o relatório "Atendentes evolução") */
    public const ETAPAS = [0 => 'Leads', 1 => 'Atendimento', 2 => 'Agendamento', 3 => 'Visita', 4 => 'Proposta', 5 => 'Venda'];
    private const VALIDADE = 3 * 3600;
    private const MAX_PAGINAS = 6;
    private static ?string $erro = null;

    public static function erro(): ?string { return self::$erro; }

    private static function cliente(): ?object
    {
        $lib = dirname(__DIR__, 2) . '/listas-3c/lib/Apis.php';
        if (!is_file($lib)) { self::$erro = 'módulo Listas 3C não encontrado'; return null; }
        require_once $lib;
        try { return L3cRobust::doConfig(); } catch (Throwable $e) { self::$erro = $e->getMessage(); return null; }
    }

    private static function arq(string $ym): string
    {
        $d = (defined('CF_DATA_DIR') ? CF_DATA_DIR : dirname(__DIR__, 3) . '/capa-dados') . '/painel-ceo';
        if (!is_dir($d)) @mkdir($d, 0750, true);
        return "$d/robust-funil-$ym.json";
    }

    /**
     * Funil de um mês: quantos atendimentos criados no mês estão (hoje) em cada etapa, e quantos
     * chegaram pelo menos até cada etapa. null se o Robust não respondeu e não há cache.
     * @return ?array{etapas: array<int,array{nome:string,n:int,chegaram:int}>, total:int, lido_em:int}
     */
    public static function funil(string $ym): ?array
    {
        $f = self::arq($ym);
        $mesFechado = $ym < date('Y-m');
        if (is_file($f) && ($mesFechado || time() - filemtime($f) < self::VALIDADE)) {
            $j = json_decode((string)file_get_contents($f), true);
            if (is_array($j)) return $j;
        }
        $novo = self::buscar($ym);
        if ($novo === null) {
            if (is_file($f)) { $j = json_decode((string)file_get_contents($f), true); if (is_array($j)) return $j; }
            return null;
        }
        @file_put_contents($f, json_encode($novo), LOCK_EX);
        return $novo;
    }

    private static function buscar(string $ym): ?array
    {
        $r = self::cliente();
        if (!$r) return null;
        $ini = $ym . '-01'; $fim = date('Y-m-t', strtotime($ini));
        try {
            $meta = $r->get('/atendimentos', ['per_page' => 500, 'page' => 1]);
            $ult = (int)($meta['meta']['last_page'] ?? 0);
            if ($ult < 1) $ult = (int)ceil(((int)($meta['meta']['total'] ?? 0)) / 500);
            $porStage = []; $total = 0;
            for ($pg = $ult, $lidas = 0; $pg >= 1 && $lidas < self::MAX_PAGINAS; $pg--, $lidas++) {
                $j = $pg === 1 ? $meta : $r->get('/atendimentos', ['per_page' => 500, 'page' => $pg]);
                $velho = false;
                foreach (($j['data'] ?? []) as $a) {
                    $d = substr((string)($a['created_at'] ?? ''), 0, 10);
                    if ($d === '') continue;
                    if ($d < $ini) { $velho = true; continue; }
                    if ($d > $fim) continue;
                    $s = (int)($a['stage'] ?? 0);
                    $porStage[$s] = ($porStage[$s] ?? 0) + 1; $total++;
                }
                if ($velho) break;
            }
        } catch (Throwable $e) { self::$erro = $e->getMessage(); return null; }
        $etapas = [];
        $maxS = max(array_keys(self::ETAPAS));
        foreach (self::ETAPAS as $s => $nome) {
            $n = $s === $maxS ? array_sum(array_filter($porStage, fn($k) => $k >= $s, ARRAY_FILTER_USE_KEY)) : ($porStage[$s] ?? 0);
            $chegaram = array_sum(array_filter($porStage, fn($k) => $k >= $s, ARRAY_FILTER_USE_KEY));
            $etapas[$s] = ['nome' => $nome, 'n' => $n, 'chegaram' => $chegaram];
        }
        return ['etapas' => $etapas, 'total' => $total, 'lido_em' => time()];
    }
}
