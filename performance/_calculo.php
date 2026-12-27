<?php
/* =====================================================================
   performance/_calculo.php — indicadores do atendimento (funções puras,
   sem banco nem sessão).

   Mesmas definições do painel "Campanha Gazola: anúncios e atendimento":
     atendido    = o corretor mandou mensagem ou registrou ligação depois
                   da entrada do lead;
     espera      = da entrada à primeira resposta, em horas corridas. Quem
                   ainda não foi respondido conta até a hora da coleta, então
                   a mediana leva em conta TODOS os leads;
     avançou     = estágio 1 ou mais no Robust; agendou = 2 ou mais.
   ===================================================================== */
declare(strict_types=1);

const PF_SITUACOES = [
    'conversa_cliente'  => 'Em conversa, aguardando o cliente',
    'conversa_corretor' => 'Em conversa, aguardando o corretor',
    'abordado'          => 'Abordado, cliente não respondeu',
    'sem_atendimento'   => 'Sem atendimento',
];
const PF_FAIXAS = [
    'ate_1h'  => 'Até 1 h',
    'ate_4h'  => '1 a 4 h',
    'ate_24h' => '4 a 24 h',
    'mais'    => 'Mais de 24 h',
    'sem'     => 'Sem resposta',
];

function pf_horas(string $de, string $ate): float
{
    return max(0, (strtotime($ate) - strtotime($de)) / 3600);
}

/** Acrescenta ao lead os campos derivados usados por todos os blocos da tela. */
function pf_derivar(array $l): array
{
    $l['atendido'] = !empty($l['primeira_resposta_em']);
    $l['espera_h'] = pf_horas($l['entrou_em'], $l['atendido'] ? $l['primeira_resposta_em'] : $l['coletado_em']);
    $l['cliente_respondeu'] = (int)$l['cliente_respondeu'] === 1;
    if (!$l['atendido']) $l['situacao'] = 'sem_atendimento';
    elseif (!$l['cliente_respondeu']) $l['situacao'] = 'abordado';
    else $l['situacao'] = $l['aguardando'] === 'corretor' ? 'conversa_corretor' : 'conversa_cliente';
    if (!$l['atendido']) $l['faixa'] = 'sem';
    elseif ($l['espera_h'] <= 1) $l['faixa'] = 'ate_1h';
    elseif ($l['espera_h'] <= 4) $l['faixa'] = 'ate_4h';
    elseif ($l['espera_h'] <= 24) $l['faixa'] = 'ate_24h';
    else $l['faixa'] = 'mais';
    return $l;
}

function pf_mediana(array $v): ?float
{
    if (!$v) return null;
    sort($v);
    $n = count($v); $m = intdiv($n, 2);
    return $n % 2 ? (float)$v[$m] : ($v[$m - 1] + $v[$m]) / 2;
}

/** Totais de um conjunto de leads já derivados. */
function pf_totais(array $leads): array
{
    $t = ['leads' => count($leads), 'atendidos' => 0, 'pct_atendidos' => null, 'sem_resposta' => 0, 'sem_resposta_24h' => 0,
          'mediana_h' => null, 'ate_1h' => 0, 'cliente_respondeu' => 0, 'aguardando_corretor' => 0,
          'avancaram' => 0, 'agendados' => 0, 'avaliados' => 0, 'com_interesse' => 0,
          'situacao' => array_fill_keys(array_keys(PF_SITUACOES), 0), 'faixa' => array_fill_keys(array_keys(PF_FAIXAS), 0)];
    foreach ($leads as $l) {
        if ($l['atendido']) $t['atendidos']++;
        else {
            $t['sem_resposta']++;
            if ($l['espera_h'] > 24) $t['sem_resposta_24h']++;
        }
        if ($l['faixa'] === 'ate_1h') $t['ate_1h']++;
        if ($l['cliente_respondeu']) $t['cliente_respondeu']++;
        if ($l['situacao'] === 'conversa_corretor') $t['aguardando_corretor']++;
        if ((int)$l['estagio_robust'] >= 1) $t['avancaram']++;
        if ((int)$l['estagio_robust'] >= 2) $t['agendados']++;
        if ($l['interesse'] !== null) { $t['avaliados']++; $t['com_interesse'] += (int)$l['interesse']; }
        $t['situacao'][$l['situacao']]++;
        $t['faixa'][$l['faixa']]++;
    }
    $t['mediana_h'] = pf_mediana(array_column($leads, 'espera_h'));
    if ($leads) $t['pct_atendidos'] = 100 * $t['atendidos'] / count($leads);
    return $t;
}

/** Agrupa leads pela chave devolvida por $chave (preserva a ordem de aparição). */
function pf_agrupar(array $leads, callable $chave): array
{
    $g = [];
    foreach ($leads as $l) $g[(string)$chave($l)][] = $l;
    return $g;
}
