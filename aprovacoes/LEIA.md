# Aprovação de Pagamentos (`/aprovacoes/`)

Mostra as contas a pagar em aprovação no Omie (todas as empresas de `OMIE_CONTAS`) com o detalhe de cada
título e grava a decisão no próprio Omie. Ferramenta `aprovacoes-omie`; decide quem é admin ou está marcado
na aba "Quem decide" (`ap_decisores`). Os outros só visualizam.

- **Leitura**: `ListarContasPagar` com `filtrar_pendente_aprovacao: "S"` (+ `status_aprovacao` em cada título:
  PENDENTE, APROVADO, REPROVADO, SEM_APROVACAO). Lista vazia volta como resposta normal.
- **Decisão**: `AprovarPagamento` / `ReprovarPagamento` com `codigo_lancamento_omie`. O Omie não recebe motivo:
  ele fica em `ap_decisoes`, com o título inteiro como estava na hora.
- **Antes de enviar**, o título é relido. Se saiu da aprovação ou mudou (valor, vencimento, fornecedor, Pix,
  boleto, categoria, observação), nada é enviado. **Depois**, confere pelo `ConsultarContaPagar`.
- Em lote, os títulos vão um por vez e a fila para no primeiro que não der certo.
- No Omie a decisão aparece como feita pela API; quem decidiu está na aba Decisões.
- O Omie identifica quem lançou só por código interno (P00…), sem método que traduza para nome.
- **Aprovar não é pagar**: a documentação da API não fala do código (Token de Aprovação) do Omie.CASH. A aba
  "Falta pagar" acompanha os aprovados pelo portal até o Omie mostrar PAGO (`ap_decisoes.desfecho`).
- **Voltou para aprovação**: título já decidido aqui reaparece com quem decidiu, o motivo e o que mudou (`anteriores`).
- **Omie.CASH pode não usar o status APROVADO**: se o Omie aceitou e o título saiu dos pendentes, a decisão vale.
- **Limites do Omie**: a leitura da lista varia tamanho e ordem (`variacao`) para nunca vir do cache; cada método
  tem uma fila por empresa (`omie`), porque duas telas abertas juntas fariam a mesma consulta e bloqueariam a chave.
