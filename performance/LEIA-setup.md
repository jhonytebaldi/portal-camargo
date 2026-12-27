# Performance: instalação e formato da coleta

Resultado das campanhas do Meta e atendimento dos leads por corretor, para
qualquer número de campanhas e corretores. Path: `/performance/`. O visual vem
de `design-system/`.

## Instalação

1. As tabelas `pf_*` e o botão nascem na primeira visita de um admin à home
   (ou em `/admin/migrar.php`). A ferramenta começa visível só para admin.
2. Em `~/portal-config/config.php`, criar o token da coleta e informar o mesmo
   valor à tarefa agendada:
   `define('PERFORMANCE_TOKEN', '<bin2hex(random_bytes(32))>');`
3. Liberar em Admin → Usuários. O corretor vê só os próprios leads
   (`users.broker_id`), o gestor vê as equipes dele, o admin vê tudo.
   Investimento e anúncios aparecem só para admin e gestor.

## Envio da coleta

`POST /performance/api-importar.php`, header `X-Portal-Token`, um envio por
campanha. Reenviar atualiza pela chave e não apaga o que não veio. Qualquer
erro recusa o envio inteiro (HTTP 422, com a lista). Uma coleta mais antiga que
a já gravada é recusada (409).

```json
{
  "coletado_em": "2027-01-04T09:30:00-03:00",
  "campanha": {"id": "<id no Meta>", "nome": "Home Everest II", "conta": "Fernando",
               "orcamento_dia": 350, "inicio": "2026-12-16", "fim": "2027-03-31"},
  "anuncios": [{"id": "<id no Meta>", "nome": "E - Vídeo", "frequencia": 1.42,
    "dias": [{"data": "2027-01-04", "gasto": 120.5, "conversas": 14, "impressoes": 5200, "cliques": 88}]}],
  "leads": [{"contato_id": "<id no WeSales>", "nome": "Fulano",
    "broker_id": "<userId do WeSales>", "corretor_nome": "João Paulo", "anuncio_id": "<id ou null>",
    "entrou_em": "2027-01-04T08:00:00-03:00", "primeira_resposta_em": "2027-01-04T08:20:00-03:00",
    "cliente_respondeu": true, "aguardando": "corretor", "aguardando_desde": "2027-01-04T08:40:00-03:00",
    "estagio_robust": 1, "interesse": true, "prioridade": "alta", "resumo": "Pediu o valor da entrada."}],
  "avaliacoes": [{"broker_id": "<userId ou null para o conjunto>", "data": "2027-01-04",
    "titulo": "Boa cobertura", "pontos": ["Responde preço e planta na hora."]}]
}
```

Regras dos campos:

- Ids sempre em texto. Data e hora sempre com fuso.
- `primeira_resposta_em`: primeira mensagem manual ou ligação do corretor
  depois da entrada. Mensagem de fluxo automático não conta. `null` = sem
  atendimento.
- `cliente_respondeu`: o cliente escreveu depois dessa primeira resposta.
- `aguardando`: de quem é a vez. Se o cliente encerrou com "obrigado" ou
  "combinado" (inclusive em áudio, que precisa ser transcrito), a vez é do
  `cliente`.
- `estagio_robust`: 0 lead, 1 atendimento, 2 agendamento, 3 visita; `null` =
  sem atendimento com a origem da campanha.
- `interesse`: só para conversa de fato lida; `null` = não avaliada.
- `anuncio_id`: o "Source ID" da mensagem "AD MESSAGE" no WeSales, não o campo
  do contato, que é sobrescrito.
- Mandar todos os leads da campanha a cada coleta: a espera em aberto de cada
  lead conta até a coleta em que ele veio pela última vez.
- `corretores_desconhecidos` na resposta: ids fora de Admin → Corretores.
  Sincronize lá; até isso, esses leads aparecem só para o admin.

Os indicadores e suas definições estão em `performance/_calculo.php`.
