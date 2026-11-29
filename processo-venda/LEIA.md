# Processo de Venda (`/processo-venda/`)

Proposta, pré-análise, documentos, aceite do construtor e protocolo de contrato num só processo.
Roteiro completo das perguntas e decisões: doc "Processo de Venda — Roteiro de perguntas".

## Arquivos
- `lib/Roteiro.php` — **todas as regras**: perguntas do cliente e quando aparecem, matriz de documentos,
  conferências automáticas, pendências do protocolo. Sem banco e sem HTML. Mudou regra? É aqui.
- `lib/Pdfs.php` — proposta, pré-análise, protocolo, termos (quitação de restrição e ciência de IR), capa CPV.
- `index.php` — lista e abertura. `processo.php` + `pv.js` — painel do corretor. `api.php` — gravações (login + CSRF).
- `c.php` + `c.js` — roteiro do cliente no celular, **sem login**, pelo token do link/QR code. `api-cliente.php` — só alcança o próprio comprador.
- `arquivo.php` / `pdf.php` — entregam documento guardado / PDF montado na hora, só para quem tem acesso ao processo.
- `schema.php` — tabelas `pv_*` e a ferramenta `processo-venda` (roda em `/admin/migrar.php`).

## Dados sensíveis
Documentos dos clientes ficam **fora da web** (`PV_DATA_DIR`, padrão `~/processo-dados`), com nome aleatório,
e só saem por `arquivo.php`. O link do cliente vale 30 dias e pode ser trocado em "gerar novo link".

## Ainda não feito
Webhook da ZapSign (hoje o retorno é pelo botão Atualizar), envio automático do e-mail ao jurídico com anexos, PDF único do processo,
passagem dos dados para o formulário da capa de venda, ficha de visita digital, lembretes pelo GHL.
