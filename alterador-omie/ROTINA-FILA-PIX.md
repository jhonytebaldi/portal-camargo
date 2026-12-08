# Tarefa "Fila do Pix — execução no Chrome"

**Como roda (desde 08/12/2026):** tarefa agendada do Claude, presa ao computador do Jhony (usa o Claude in
Chrome dele, logado no portal e no Omie), **de segunda a sexta, de hora em hora, das 8h às 19h** (minuto 7,
horário de Brasília). Com a fila vazia ela termina em segundos. Também pode ser rodada à mão em
Agendados → "Fila do Pix — execução no Chrome" → Executar agora. O prompt em vigor é o da própria tarefa
(o texto abaixo é a versão original, para referência).

O disparo pelo portal (webhook / API trigger de uma rotina de nuvem) foi **desativado**: a rotina de nuvem
não tem acesso ao Chrome do Jhony, e a tarefa que tem Chrome não aceita webhook. `AoFila::disparar()` hoje
só apaga o token salvo e não chama nada.

Desde 08/12/2026 a Capa Financeira inclui as contas a pagar sem o Pix e aplica o Pix logo depois por
alteração — assim o "Valor do Pagamento" nasce zerado e esses títulos não precisam da fila. A fila só recebe
títulos antigos (incluídos já com Pix, valor cheio) que levaram desconto.

Por que existe: depois de um desconto, o campo **"Valor do Pagamento"** (aba *Integração Bancária e
CNAB* do contas a pagar) continua com o valor cheio, e a API do Omie não altera esse campo (`valor_pag`
é só leitura). Com ele **zerado**, o Omie usa o valor a pagar da conta (o saldo), como diz a própria
tela. Zerar uma vez resolve também os próximos descontos do título.

## Instrução da rotina (prompt)

```
Processe a fila "zerar o Valor do Pagamento do Pix" do Alterador Omie, no meu Chrome (Claude in Chrome).
Leia antes a skill chrome-browser. Use o Chrome que estiver conectado (se houver dois, o que estiver em uso).

1. Abra uma aba em https://portal.imobcamargo.com.br/alterador-omie/ e, nela, rode com javascript_tool:
   await fetch('api.php?a=fila',{credentials:'same-origin'}).then(r=>r.json())
   Se pedir login (página de login ou erro), pare e me avise: "portal deslogado no Chrome".
   Se "itens" vier vazio, pare: nada a fazer.
2. Para cada item (campos: id, empresa, empresa_nome, doc, p_id, fornecedor, saldo, valor_pagamento_atual):
   a. Abra o Omie da empresa em outra aba. Vertical: https://app.omie.com.br/gestao/vertical-g5haw6d8/#FIN
      Outras empresas: https://app.omie.com.br/ e escolha a empresa pelo nome (empresa_nome).
      Se o Omie pedir login, pare e me avise.
   b. Na Home de Finanças, clique em "Listar todas as contas a pagar". Clique em "limpar os filtros"
      (rodapé da lista). No filtro da coluna "Número do Documento" digite exatamente o doc e Enter.
      Tem que sobrar UMA linha, com o fornecedor do item. Se não for exatamente uma, não mexa em nada:
      marque erro (passo e) e siga para o próximo.
   c. Dê duplo clique na linha. Abra a aba "Integração Bancária e CNAB". No campo "Valor do Pagamento"
      selecione tudo (ctrl+a), digite 0,00 e Tab. Confira por javascript que o input junto do rótulo
      "Valor do Pagamento" ficou "0,00" e que "Valor da Conta" bate com o título. NÃO altere nenhum outro
      campo; nunca clique em Pagar, Agendar, Excluir ou Cancelar.
   d. Clique no link visível "Salvar" (javascript: o único <a> com texto "Salvar" e offsetParent).
      Espere 3 s. Na aba do portal rode:
      await fetch('api.php?a=fila_conferir&id=<id>',{credentials:'same-origin'}).then(r=>r.json())
      "ok" (ou "cancelado") = feito. Se vier "pendente", espere 10 s e confira de novo uma vez;
      se continuar, repita c–d uma vez. Se ainda assim não der, passo e.
   e. Erro: await fetch('api.php?a=fila_erro&id=<id>&msg='+encodeURIComponent('<motivo curto>'),{credentials:'same-origin'})
3. No fim, busque a fila de novo (passo 1): se entraram itens novos, processe-os (no máximo 3 rodadas).
4. Feche as abas que você abriu. Responda com um resumo curto: quantos zerados, quantos com erro e por quê.
```

## Como ligar o disparo automático

1. Em claude.ai/code/routines, abra esta rotina → **Add trigger → API** → copie a URL e gere o token.
2. Na aba **Descontos** do Alterador (admin), em "Configurar a rotina do Claude", cole a URL e o token. (Alternativa: no `portal-config/config.php`)
   `define('AO_ROTINA_URL', '<url>');` e `define('AO_ROTINA_TOKEN', '<token>');`
3. Pronto: cada desconto que deixar título na fila dispara a rotina (no máximo 1 disparo a cada 2 min;
   a rotina processa a fila inteira). A aba Descontos mostra o último disparo e tem "disparar agora".
