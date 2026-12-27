# Design system da Imobiliária Camargo

Visual padrão das ferramentas novas do portal, extraído da **Área do
Construtor** (`construtor/paginas/gbrac.html`): abertura em marinho com
indicadores, faixa de filtros e seções alternando branco e azul-claro.
A primeira ferramenta a usar é a Performance (`performance/index.php`).

| Arquivo | O que é |
|---|---|
| `camargo.css` | cores, tipografia e componentes, tudo com prefixo `cg-` |
| `casco.php` | `cg_abrir()`, `cg_kpi()`, `cg_conteudo()`, `cg_fechar()` |
| `logo-branca.svg` | logo atual para fundo marinho |
| `logo-azul.svg` | logo atual para fundo claro |

## Uso

```php
require_once __DIR__ . '/../design-system/casco.php';
$u = require_tool('minha-ferramenta');
cg_abrir('Título', 'Nome da área', $u, 'Uma frase de apoio.', 'destaque em dourado');
echo '<div class="cg-kpis">'; cg_kpi('Vendas', '12', 'no mês'); echo '</div>';
cg_conteudo(); ?>
<section class="cg-secao"><div class="cg-largura"><h2>Seção</h2><p class="cg-apoio">Explicação curta.</p></div></section>
<section class="cg-secao suave"><div class="cg-largura">...</div></section>
<?php cg_fechar();
```

## Regras

- Marinho `#2A4797` é a cor principal. Dourado `#F2B705` destaca um item por
  vez: parte do título, primeiro indicador, prioridade média. Nunca é texto
  sobre branco, porque não dá leitura.
- Títulos em Barlow Condensed 700, maiúsculas; texto em Ubuntu 400, 500 e 700.
- Vermelho só para atraso ou falta de atendimento. Com texto por cima ou como
  texto, usar `--cg-atraso-texto`; `--cg-atraso` é só para áreas sem texto.
- Em gráfico, a cor vem sempre com legenda ou número.
- Logo: usar os SVG daqui, vindos do PDF oficial (azul `#294B9B`). Sem
  recolorir, esticar ou trocar pelo pino com texto usado nas telas antigas.
  Altura mínima de 44 px.
- Cor nova entra primeiro em `camargo.css`, não solta na tela.
