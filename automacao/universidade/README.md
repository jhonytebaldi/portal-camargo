# Universidade Camargo — preparo automático dos vídeos (runbook da tarefa agendada)

Todo vídeo enviado na Universidade entra numa fila. Esta rotina pega cada
vídeo, gera a **legenda com tempos** e os **capítulos** (que entram direto e
liberam o vídeo para quem treina) e escreve os **rascunhos** de instrução de
trabalho com telas e GIFs, de POP e de questões de prova (que ficam
esperando a aprovação de quem edita a área).

## Passos (sessão agendada do Claude)

1. `git clone --depth 1 https://github.com/jhonytebaldi/portal-camargo && cd portal-camargo/automacao/universidade`
2. `export UC_TOKEN=...` (a chave vem no texto da tarefa agendada; nunca gravar em arquivo).
3. `python3 processar.py fila` — se `na_fila` for 0, encerrar sem relatório.
4. Para cada vídeo da fila (um por vez; até 6 por rodada, os mais antigos primeiro):
   1. `python3 processar.py baixar ID`
   2. `python3 processar.py transcrever ID` (modelo `medium`; cai para `small` sozinho se não carregar).
   3. Ler `trabalho/ID/transcricao.txt` e `trabalho/ID/contexto.json` (processo, área, POP atual, outros itens).
      **Corrigir a legenda** em `trabalho/ID/legenda.vtt`: nomes de sistemas, bancos e pessoas que a
      transcrição errou (ex.: "o nome" → "Omie", "secretário" → "Sicredi"), pontuação e palavras
      claramente trocadas. Não reescrever a fala, não resumir, não mexer nos tempos.
   4. `python3 processar.py quadros ID` e **olhar as telas** (Read em cada `.jpg`) para entender o que
      aparece em cada momento.
   5. Escrever em `trabalho/ID/`:
      - `capitulos.txt` — obrigatório. Uma linha por capítulo, `mm:ss Título`. O primeiro em `00:00`.
        Um capítulo por mudança real de assunto ou de tela (em geral 1 a cada 40–90 s; vídeo curto pode ter 2 ou 3).
      - `instrucao.md` — primeira linha `# Título da instrução`; depois o passo a passo numerado, um
        passo por ação de tela, com o nome exato de menus e botões em **negrito**. Só o que foi
        mostrado ou dito no vídeo. Onde o vídeo não deixa claro, escrever `> CONFIRMAR: ...` em vez de inventar.
      - Imagens: para cada passo em que a tela ajuda, `python3 processar.py quadro ID mm:ss nome` e
        `python3 processar.py imagem ID trabalho/ID/imagens/nome.png "Descrição da tela"`; colar no passo
        o código que o comando imprime. Para sequências de cliques, um GIF curto (3 a 8 s):
        `python3 processar.py gif ID mm:ss mm:ss nome` e depois `imagem` do mesmo jeito. No máximo 8 imagens e 3 GIFs por vídeo.
        **Dados sensíveis:** não usar tela em que apareçam saldo, extrato com valores, CPF, senha ou token
        se outra tela explicar o mesmo passo; quando for inevitável, avisar em `nota.txt`.
      - `questoes.txt` — 3 a 5 questões por vídeo, no formato abaixo, sobre o que a pessoa precisa
        saber FAZER ou DECIDIR (não sobre detalhes da fala). Distratores plausíveis, uma correta.
      - `pop.md` — só quando o processo ainda não tem POP (`tem_pop` falso) ou quando o vídeo muda
        algo do POP atual. Estrutura: Objetivo · Quem faz · Quando · O que precisa ter em mãos ·
        Passo a passo resumido · Regras e exceções · Erros comuns · O que entregar no fim.
        Quando já existir POP, partir do texto atual e incorporar o que o vídeo acrescenta.
      - `resumo.txt` — uma frase sobre o processo (só é usada se o processo ainda não tiver resumo).
      - `nota.txt` — opcional, até 400 caracteres, para quem edita: dúvidas, trechos inaudíveis, telas sensíveis.
   6. `python3 processar.py entregar ID`
   7. Se qualquer passo falhar de forma definitiva: `python3 processar.py erro ID "o que houve"` e seguir para o próximo.
5. Relatar ao Jhony em 2 a 4 linhas: vídeos processados (processo e título), o que ficou para revisão e qualquer erro.

Formato de `questoes.txt` (uma linha em branco entre as questões, asterisco na correta):

```
Q: Com que frequência a conciliação é feita?
A) Uma vez por mês
*B) Toda semana
C) Só no fechamento
E: A rotina é semanal, para pegar diferenças cedo.
```

## Regras

- A legenda e os capítulos publicam sozinhos; **instrução, POP e questões são sempre rascunho** — nunca
  aprovar nada pelo portal nesta rotina.
- Não inventar passo, valor, prazo ou regra que não esteja no vídeo ou no POP atual.
- Vídeo sem fala reconhecível: `erro ID "vídeo sem narração"` (quem edita pode liberar manualmente).
- Os vídeos e as telas baixados ficam só em `trabalho/` (fora do Git) e somem com a sessão.
- A marcação aceita: `#`/`##` títulos, listas `-` e `1.`, `**negrito**`, `*itálico*`, `` `código` ``,
  `[link](https://...)`, `> aviso`, tabelas com `|` e imagens `![descrição](midia.php?i=N)`.
