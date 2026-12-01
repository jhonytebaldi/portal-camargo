<?php
/* =====================================================================
   processo-venda/lib/Roteiro.php — o roteiro em forma de dados.

   Tudo que é REGRA do processo mora aqui, sem banco e sem HTML, para
   poder ser testado sozinho e mudado sem mexer nas telas:
     - perguntas do cliente (dados pessoais + pré-análise) e quando aparecem
     - matriz de documentos (qual resposta pede qual documento)
     - conferências automáticas entre proposta, pré-análise e simulação
   A mesma lista de perguntas vai em JSON para o celular do cliente
   (c.php) e é revalidada aqui a cada gravação.

   Regras ainda não fechadas com a equipe estão marcadas com "A DEFINIR".
   ===================================================================== */
declare(strict_types=1);

final class Roteiro
{
    public const PAGAMENTOS = ['financiamento' => 'Financiamento', 'avista' => 'À vista', 'direto' => 'Parcelamento direto'];
    public const TIPOS_IMOVEL = ['apartamento' => 'Apartamento', 'geminado' => 'Geminado', 'casa' => 'Casa', 'terreno' => 'Terreno'];
    public const SITUACOES = ['planta' => 'Planta', 'pronto' => 'Novo pronto', 'usado' => 'Usado'];
    public const EQUIPE = ['corretor1' => 'Corretor 1', 'corretor2' => 'Corretor 2', 'captador' => 'Captador', 'coordenador' => 'Coordenador', 'prevenda' => 'Pré-venda', 'diretor1' => 'Diretor 1', 'diretor2' => 'Diretor 2'];
    public const CIDADES = ['Joinville', 'Araquari'];
    public const ESTADO_CIVIL = ['solteiro' => 'Solteiro(a)', 'casado' => 'Casado(a)', 'uniao' => 'União estável', 'divorciado' => 'Divorciado(a)', 'viuvo' => 'Viúvo(a)'];
    public const REGIMES = ['parcial' => 'Comunhão parcial', 'universal' => 'Comunhão universal', 'separacao' => 'Separação total', 'obrigatoria' => 'Separação obrigatória', 'naosei' => 'Não sei'];
    public const TRABALHO = ['clt' => 'Registrado(a) em carteira', 'servidor' => 'Servidor(a) público(a)', 'autonomo' => 'Autônomo(a)', 'empresario' => 'Empresário(a) ou MEI', 'aposentado' => 'Aposentado(a) ou pensionista', 'semrenda' => 'Sem renda'];
    public const COMPROVA = ['holerite' => 'Holerite', 'ir' => 'Imposto de Renda', 'holerite_ir' => 'Holerite e Imposto de Renda', 'semrenda' => 'Não tenho renda (dependente)'];
    public const ESCOLARIDADE = ['basico' => 'Básico', 'fundamental' => 'Fundamental', 'medio' => 'Médio', 'tecnico' => 'Técnico', 'graduacao' => 'Graduação', 'pos' => 'Pós-graduação'];
    public const FORMAS_ARRAS = ['pix' => 'PIX', 'dinheiro' => 'Dinheiro', 'boleto' => 'Boleto', 'cartao' => 'Cartão'];
    public const TIPOS_PARCELA = ['sinal' => 'Sinal / assinatura do contrato', 'fgts' => 'FGTS', 'parcelamento' => 'Parcelamento', 'reforco' => 'Reforço', 'financiamento' => 'Financiamento', 'bem' => 'Carro ou outro bem', 'outro' => 'Outro'];
    public const CONTRATOS = ['pre' => 'Pré-contrato', 'planta' => 'Contrato padrão planta', 'pronto' => 'Contrato padrão pronto', 'minuta' => 'Minuta do construtor'];
    public const PAREDES = ['massa' => 'Massa corrida', 'reboco' => 'Reboco', 'gesso' => 'Gesso', 'cal' => 'Cal fino'];
    public const PISOS = ['retificado' => 'Retificado', 'porcelanato' => 'Porcelanato', 'laminado' => 'Laminado'];
    public const REBAIXO = ['nao' => 'Não tem', 'inferior' => 'Piso inferior', 'banheiro' => 'Banheiro', 'todos' => 'Todos os ambientes'];
    public const RECEBIMENTO = ['conforme' => 'Tudo conforme entrar', 'intercalado_imob' => 'Intercalado (primeira da imobiliária)', 'intercalado_constr' => 'Intercalado (primeira do construtor)', 'financiamento' => 'No financiamento', 'outro' => 'Outro'];
    /** Correção das parcelas: só CUB ou seguro de obra (Jhony, 01/12/2026). É definida na proposta, porque o cliente dá ciência dela. */
    public const CORRECAO = ['sem' => 'Sem correção', 'cub' => 'CUB (SINDUSCON)', 'seguro' => 'Seguro de obra', 'cub_seguro' => 'CUB e seguro de obra'];
    /** Onde o CUB incide: o comum é sobre o saldo devedor, cobrado acumulado no financiamento; às vezes é nas parcelas (Jhony, 01/12/2026). */
    public const CUB_BASE = ['saldo' => 'Sobre o saldo devedor (cobrado acumulado no financiamento)', 'parcelas' => 'Nas parcelas da entrada, mês a mês'];
    public const CUB_PCT = ['25' => '25%', '50' => '50%', '75' => '75%', '100' => '100%', 'outro' => 'Outro'];
    /** Como o imóvel foi apresentado ao cliente (ficha de visita): na planta não há imóvel para visitar. */
    public const ATENDIMENTOS = ['imovel' => 'Visita ao imóvel', 'terreno' => 'Visita ao terreno ou à obra', 'projeto' => 'Apresentação do projeto (plantas, imagens ou vídeo)'];
    public const ACEITE = ['aceita' => 'Aceita', 'recusada' => 'Recusada', 'contraproposta' => 'Contraproposta'];

    /* ------------------------------------------------------------------
       Perguntas do cliente. Campos:
         id, bloco (pessoal | analise), tipo, titulo, ajuda, opcoes, obrig,
         se   => condições (todas precisam valer): 'C6' => ['casado'] ;
                 'C7!' => ['parcial'] (diferente de) ; '_pj' => [true] ;
                 '_pag' => ['financiamento']
         sub  => campos pedidos quando a resposta é 'sim'
       Tipos: doc (CPF/CNPJ), texto, data, escolha, simnao, simnaosei,
              dinheiro, numero, email, fone, cep
       ------------------------------------------------------------------ */
    public static function perguntas(): array
    {
        $pf = ['_pj' => [false]];
        $fin = ['_pj' => [false], '_pre' => [true]];   // pré-análise: só financiamento, e só enquanto o corretor não a dispensou (X_sem_pre)
        $parcela = [['id' => 'parcela', 'rotulo' => 'Valor da parcela', 'tipo' => 'dinheiro'], ['id' => 'faltam', 'rotulo' => 'Parcelas que faltam', 'tipo' => 'numero']];
        $op = fn(array $m) => array_map(fn($k, $v) => [$k, $v], array_keys($m), $m);
        return [
            // ---------- dados pessoais ----------
            ['id' => 'C1', 'bloco' => 'pessoal', 'tipo' => 'doc', 'titulo' => 'Qual é o seu CPF ou CNPJ?', 'ajuda' => 'Se a compra for no nome de uma empresa, digite o CNPJ.', 'obrig' => true],
            ['id' => 'C2', 'bloco' => 'pessoal', 'tipo' => 'nome', 'titulo' => 'Qual é o seu nome completo?', 'ajuda' => 'Escreva igual ao seu documento, sem abreviar.', 'obrig' => true, 'se' => $pf],
            ['id' => 'J2', 'bloco' => 'pessoal', 'tipo' => 'texto', 'titulo' => 'Qual é a razão social da empresa?', 'ajuda' => 'Como está no cartão do CNPJ.', 'obrig' => true, 'se' => ['_pj' => [true]]],
            ['id' => 'J3', 'bloco' => 'pessoal', 'tipo' => 'nome', 'titulo' => 'Quem assina pela empresa?', 'ajuda' => 'Nome completo do sócio ou representante que vai assinar.', 'obrig' => true, 'se' => ['_pj' => [true]]],
            ['id' => 'J4', 'bloco' => 'pessoal', 'tipo' => 'doc', 'so' => 'cpf', 'titulo' => 'Qual é o CPF de quem assina?', 'obrig' => true, 'se' => ['_pj' => [true]]],
            ['id' => 'C3', 'bloco' => 'pessoal', 'tipo' => 'data', 'titulo' => 'Qual é a sua data de nascimento?', 'obrig' => true, 'se' => $pf],
            ['id' => 'C5', 'bloco' => 'pessoal', 'tipo' => 'escolha', 'titulo' => 'Qual é a sua nacionalidade?', 'opcoes' => [['brasileira', 'Brasileira'], ['outra', 'Outra']], 'padrao' => 'brasileira', 'obrig' => true, 'se' => $pf,
                'quando' => ['outra' => [['id' => 'qual', 'rotulo' => 'Qual?', 'tipo' => 'texto']]]],
            ['id' => 'C6', 'bloco' => 'pessoal', 'tipo' => 'escolha', 'titulo' => 'Qual é o seu estado civil?', 'ajuda' => 'Responda como está no cartório hoje. Se mora junto sem papel, marque Solteiro(a) e avise o corretor.', 'opcoes' => $op(self::ESTADO_CIVIL), 'obrig' => true, 'se' => $pf],
            ['id' => 'C7', 'bloco' => 'pessoal', 'tipo' => 'escolha', 'titulo' => 'Qual é o regime de casamento?', 'ajuda' => 'Está escrito na sua certidão de casamento. Se não souber, marque Não sei e a gente confere na certidão.', 'opcoes' => $op(self::REGIMES), 'obrig' => true, 'se' => $pf + ['C6' => ['casado']]],
            ['id' => 'C8', 'bloco' => 'pessoal', 'tipo' => 'simnaosei', 'titulo' => 'Você tem pacto antenupcial?', 'ajuda' => 'É um contrato feito em cartório antes do casamento. Só existe em regimes diferentes da comunhão parcial.', 'obrig' => true, 'se' => $pf + ['C6' => ['casado'], 'C7!' => ['parcial']]],
            ['id' => 'C9', 'bloco' => 'pessoal', 'tipo' => 'simnao', 'titulo' => 'A união estável está registrada em cartório?', 'obrig' => true, 'se' => $pf + ['C6' => ['uniao']]],
            ['id' => 'C10', 'bloco' => 'pessoal', 'tipo' => 'texto', 'titulo' => 'Qual é a sua profissão?', 'ajuda' => 'Como está na carteira de trabalho ou como você se apresenta.', 'obrig' => true, 'se' => $pf],
            ['id' => 'C11', 'bloco' => 'pessoal', 'tipo' => 'escolha', 'titulo' => 'Como você trabalha hoje?', 'ajuda' => 'Se tem mais de uma fonte de renda, marque a principal. Você informa as outras ao corretor.', 'opcoes' => $op(self::TRABALHO), 'obrig' => true, 'se' => $pf],
            ['id' => 'C12', 'bloco' => 'pessoal', 'tipo' => 'dinheiro', 'titulo' => 'Qual é a sua renda bruta por mês?', 'ajuda' => 'Renda bruta é o valor antes dos descontos. No holerite, é o total de vencimentos.', 'obrig' => true, 'se' => $pf + ['C11!' => ['semrenda']]],
            ['id' => 'C13', 'bloco' => 'pessoal', 'tipo' => 'fone', 'titulo' => 'Qual é o seu celular?', 'obrig' => true],
            ['id' => 'C14', 'bloco' => 'pessoal', 'tipo' => 'email', 'titulo' => 'Qual é o seu e-mail?', 'ajuda' => 'Você vai receber aqui o link para assinar os documentos, assim como avisos e boletos.', 'obrig' => true],
            // endereço inteiro numa pergunta só: CEP primeiro, depois rua, número, complemento, bairro, cidade e UF (C15_rua, C15_numero…)
            ['id' => 'C15', 'bloco' => 'pessoal', 'tipo' => 'cep', 'titulo' => 'Qual é o seu endereço?', 'ajuda' => 'Comece pelo CEP: a rua, o bairro e a cidade vêm preenchidos. Depois complete o número. Não sabe o CEP? Preencha tudo à mão.', 'obrig' => true],
            ['id' => 'C17', 'bloco' => 'pessoal', 'tipo' => 'simnao', 'titulo' => 'Você tem filhos ou outros dependentes?', 'ajuda' => 'Dependente é quem você sustenta: filhos menores, por exemplo.', 'obrig' => true, 'se' => $pf,
                'sub' => [['id' => 'qtd', 'rotulo' => 'Quantos?', 'tipo' => 'numero']]],

            // ---------- pré-análise (só financiamento) ----------
            ['id' => 'P1', 'bloco' => 'analise', 'tipo' => 'simnao', 'titulo' => 'Você paga financiamento de veículo?', 'ajuda' => 'Carro ou moto financiados no seu nome, mesmo que outra pessoa use.', 'obrig' => true, 'se' => $fin, 'sub' => $parcela],
            ['id' => 'P2', 'bloco' => 'analise', 'tipo' => 'simnao', 'titulo' => 'Você paga financiamento de imóvel?', 'obrig' => true, 'se' => $fin, 'sub' => $parcela],
            ['id' => 'P3', 'bloco' => 'analise', 'tipo' => 'simnao', 'titulo' => 'Você tem empréstimo pessoal ou consignado?', 'ajuda' => 'Consignado é o que desconta direto do salário ou do benefício.', 'obrig' => true, 'se' => $fin, 'sub' => $parcela],
            ['id' => 'P4', 'bloco' => 'analise', 'tipo' => 'simnao', 'titulo' => 'Você tem algum imóvel registrado no seu nome?', 'ajuda' => 'Casa, apartamento ou terreno com escritura ou financiamento no seu nome. Isso muda as condições do programa e do uso do FGTS.', 'obrig' => true, 'se' => $fin,
                'sub' => [['id' => 'cidade', 'rotulo' => 'Em qual cidade?', 'tipo' => 'texto']]],
            ['id' => 'P5', 'bloco' => 'analise', 'tipo' => 'simnao', 'titulo' => 'Você mora de aluguel?', 'obrig' => true, 'se' => $fin,
                'sub' => [['id' => 'valor', 'rotulo' => 'Valor do aluguel por mês', 'tipo' => 'dinheiro']]],
            ['id' => 'P6', 'bloco' => 'analise', 'tipo' => 'simnao', 'titulo' => 'Você paga FIES?', 'ajuda' => 'FIES é o financiamento estudantil do governo.', 'obrig' => true, 'se' => $fin, 'sub' => $parcela],
            ['id' => 'P7', 'bloco' => 'analise', 'tipo' => 'simnao', 'titulo' => 'Você paga pensão alimentícia?', 'ajuda' => 'Só se você paga. Se você recebe, avise o corretor.', 'obrig' => true, 'se' => $fin,
                'sub' => [['id' => 'valor', 'rotulo' => 'Valor por mês', 'tipo' => 'dinheiro']]],
            ['id' => 'P8', 'bloco' => 'analise', 'tipo' => 'simnao', 'titulo' => 'Você tem ConstruCard?', 'ajuda' => 'É um crédito da Caixa para comprar material de construção.', 'obrig' => true, 'se' => $fin, 'sub' => $parcela],
            ['id' => 'P9', 'bloco' => 'analise', 'tipo' => 'simnao', 'titulo' => 'Você já comprou imóvel pelo Minha Casa Minha Vida ou Casa Verde e Amarela?', 'ajuda' => 'Vale também se você já vendeu ou devolveu o imóvel. Quem já recebeu o desconto do programa pode não ter direito de novo.', 'obrig' => true, 'se' => $fin],
            ['id' => 'P10', 'bloco' => 'analise', 'tipo' => 'simnao', 'titulo' => 'Você tem conta corrente?', 'obrig' => true, 'se' => $fin,
                'sub' => [['id' => 'banco', 'rotulo' => 'Em qual banco?', 'tipo' => 'texto']]],
            ['id' => 'P11', 'bloco' => 'analise', 'tipo' => 'simnao', 'titulo' => 'Você tem cartão de crédito?', 'ajuda' => 'Se tiver mais de um, informe o principal.', 'obrig' => true, 'se' => $fin,
                'sub' => [['id' => 'banco', 'rotulo' => 'De qual banco?', 'tipo' => 'texto'], ['id' => 'limite', 'rotulo' => 'Limite', 'tipo' => 'dinheiro', 'opc' => true]]],
            ['id' => 'P12', 'bloco' => 'analise', 'tipo' => 'escolha', 'titulo' => 'Você declara Imposto de Renda?', 'ajuda' => 'Se declarou no último ano, marque Sim, mesmo que não tenha pago imposto.', 'obrig' => true, 'se' => $fin,
                'opcoes' => [['sim', 'Sim'], ['nao', 'Não'], ['futuro', 'Ainda não, mas vou declarar']]],
            ['id' => 'P13', 'bloco' => 'analise', 'tipo' => 'simnaosei', 'titulo' => 'Você tem o nome negativado (SPC, Serasa)?', 'ajuda' => 'Na dúvida, marque Não sei. O corretor consulta com você.', 'obrig' => true, 'se' => $fin,
                'sub' => [['id' => 'quitou', 'rotulo' => 'Você já pagou essa dívida?', 'tipo' => 'simnao']]],
            ['id' => 'P14', 'bloco' => 'analise', 'tipo' => 'simnao', 'titulo' => 'Somando todos os seus empregos, você tem mais de 3 anos de carteira assinada?', 'ajuda' => 'Não precisa ser no mesmo emprego nem seguido. Isso define se você pode usar o FGTS.', 'obrig' => true, 'se' => $fin],
            ['id' => 'P15', 'bloco' => 'analise', 'tipo' => 'escolha', 'titulo' => 'Como você vai comprovar a renda?', 'ajuda' => 'Já deixamos marcada a opção que combina com as suas respostas. Confira e siga.', 'opcoes' => $op(self::COMPROVA), 'obrig' => true, 'se' => $fin],
            ['id' => 'P16', 'bloco' => 'analise', 'tipo' => 'escolha', 'titulo' => 'Até onde você estudou?', 'opcoes' => $op(self::ESCOLARIDADE), 'obrig' => true, 'se' => $fin,
                'sempre' => [['id' => 'situacao', 'rotulo' => 'Você concluiu?', 'tipo' => 'escolha', 'opcoes' => [['completo', 'Completo'], ['incompleto', 'Incompleto']]]]],
        ];
    }

    /** Contexto usado nas condições: tipo de pagamento do processo + pessoa jurídica (pelo C1). */
    public static function contexto(array $proc, array $resp): array
    {
        $pag = (string)($proc['pagamento'] ?? '');
        return ['_pag' => $pag, '_pj' => strlen(self::digitos((string)($resp['C1'] ?? ''))) === 14, '_pre' => $pag === 'financiamento' && ($resp['X_sem_pre'] ?? '') !== 'sim'];
    }

    public static function visivel(array $q, array $resp, array $ctx): bool
    {
        foreach (($q['se'] ?? []) as $campo => $valores) {
            $neg = str_ends_with((string)$campo, '!');
            $c = $neg ? substr((string)$campo, 0, -1) : (string)$campo;
            $v = array_key_exists($c, $ctx) ? $ctx[$c] : ($resp[$c] ?? null);
            $bate = in_array($v, $valores, true);
            if ($neg ? $bate : !$bate) return false;
        }
        return true;
    }

    /** subcampos que valem para a resposta atual de uma pergunta */
    public static function subcampos(array $q, mixed $valor): array
    {
        $subs = $q['sempre'] ?? [];
        if ($valor === 'sim') $subs = array_merge($subs, $q['sub'] ?? []);
        if (is_string($valor) && isset($q['quando'][$valor])) $subs = array_merge($subs, $q['quando'][$valor]);
        return $subs;
    }

    /** Perguntas visíveis para este comprador, na ordem. */
    public static function visiveis(array $proc, array $resp): array
    {
        $ctx = self::contexto($proc, $resp);
        return array_values(array_filter(self::perguntas(), fn($q) => self::visivel($q, $resp, $ctx)));
    }

    /** A pergunta está respondida por inteiro (com os subcampos obrigatórios)? */
    public static function respondida(array $q, array $resp): bool
    {
        $v = $resp[$q['id']] ?? null;
        if ($v === null || $v === '') return false;
        foreach (self::subcampos($q, $v) as $s) {
            if (!empty($s['opc'])) continue;
            $sv = $resp[$q['id'] . '_' . $s['id']] ?? null;
            if ($sv === null || $sv === '') return false;
        }
        if ($q['tipo'] === 'cep') foreach (['rua', 'numero', 'bairro', 'cidade', 'uf'] as $k) if (trim((string)($resp[$q['id'] . '_' . $k] ?? '')) === '') return false;
        return true;
    }

    /** [respondidas, total] só de um bloco (pessoal | analise) */
    public static function progressoBloco(array $proc, array $resp, string $bloco): array
    {
        $vis = array_values(array_filter(self::visiveis($proc, $resp), fn($q) => $q['bloco'] === $bloco));
        return [count(array_filter($vis, fn($q) => self::respondida($q, $resp))), count($vis)];
    }

    /** Imóveis visitados informados pelo corretor (ficha de visita): só as linhas com algo preenchido. */
    public static function visitas(array $dados): array
    {
        return array_values(array_filter((array)($dados['visitas'] ?? []), fn($v) => is_array($v) && (trim((string)($v['cod'] ?? '')) !== '' || trim((string)($v['desc'] ?? '')) !== '')));
    }

    /** [respondidas, total] das perguntas visíveis */
    public static function progresso(array $proc, array $resp): array
    {
        $vis = self::visiveis($proc, $resp);
        return [count(array_filter($vis, fn($q) => self::respondida($q, $resp))), count($vis)];
    }

    /**
     * Limpa e valida UM valor vindo do cliente. Devolve [valor normalizado, erro|null].
     * $tipo é o tipo da pergunta ou do subcampo.
     */
    public static function normalizar(string $tipo, mixed $bruto, array $def = []): array
    {
        $s = is_scalar($bruto) ? trim((string)$bruto) : '';
        if ($s === '') return ['', null];
        switch ($tipo) {
            case 'doc':
                $d = self::digitos($s);
                if (($def['so'] ?? '') === 'cpf' && strlen($d) !== 11) return ['', 'Digite um CPF com 11 números.'];
                if (strlen($d) === 11) return self::cpfValido($d) ? [$d, null] : ['', 'Esse CPF não confere. Veja se digitou certo.'];
                if (strlen($d) === 14) return self::cnpjValido($d) ? [$d, null] : ['', 'Esse CNPJ não confere. Veja se digitou certo.'];
                return ['', 'Digite os 11 números do CPF ou os 14 do CNPJ.'];
            case 'data':
                // checkdate: 31/02 não vira 03/03 em silêncio
                if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) [$a, $me, $di] = [(int)$m[1], (int)$m[2], (int)$m[3]];
                elseif (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $s, $m)) [$a, $me, $di] = [(int)$m[3], (int)$m[2], (int)$m[1]];
                else return ['', 'Digite a data assim: dia/mês/ano, por exemplo 05/03/1990.'];
                if (!checkdate($me, $di, $a)) return ['', 'Essa data não existe. Confira o dia e o mês.'];
                $dt = (new DateTime())->setDate($a, $me, $di)->setTime(0, 0);
                if ($a < 1900 || $dt > new DateTime('today')) return ['', 'Essa data não parece certa.'];
                return [$dt->format('Y-m-d'), null];
            case 'dinheiro':
                $n = self::dinheiro($s);
                return $n === null || $n < 0 ? ['', 'Digite só o valor, por exemplo 3.500,00.'] : [$n, null];
            case 'numero':
                $d = self::digitos($s);
                return $d === '' || (int)$d > 999 ? ['', 'Digite só o número.'] : [(int)$d, null];
            case 'email':
                return filter_var($s, FILTER_VALIDATE_EMAIL) ? [mb_strtolower($s), null] : ['', 'Esse e-mail não parece certo.'];
            case 'fone':
                $d = self::digitos($s); if (strlen($d) > 11 && str_starts_with($d, '55')) $d = substr($d, 2);
                return strlen($d) === 10 || strlen($d) === 11 ? [$d, null] : ['', 'Digite o celular com DDD.'];
            case 'cep':
                $d = self::digitos($s);
                return strlen($d) === 8 ? [$d, null] : ['', 'O CEP tem 8 números.'];
            case 'simnao':
                return in_array($s, ['sim', 'nao'], true) ? [$s, null] : ['', 'Escolha uma opção.'];
            case 'simnaosei':
                return in_array($s, ['sim', 'nao', 'naosei'], true) ? [$s, null] : ['', 'Escolha uma opção.'];
            case 'escolha':
                $ok = array_map(fn($o) => (string)$o[0], $def['opcoes'] ?? []);
                return in_array($s, $ok, true) ? [$s, null] : ['', 'Escolha uma opção.'];
            case 'nome':
                [$n, $e] = self::nomePessoa($s);
                return $e ? ['', $e] : [$n, null];
            default:
                $s = preg_replace('/\s+/u', ' ', $s);
                return [mb_substr($s, 0, 200), null];
        }
    }

    /**
     * Nome de pessoa: exige nome e sobrenome, só letras, e devolve com as iniciais maiúsculas
     * ("maria DA silva" → "Maria da Silva"). Devolve [nome, erro|null].
     */
    public static function nomePessoa(string $s): array
    {
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
        if ($s === '') return ['', 'Digite o nome completo.'];
        if (!preg_match("/^[\p{L}][\p{L} .'’-]*$/u", $s)) return ['', 'O nome deve ter só letras. Confira se não entrou número ou símbolo.'];
        $partes = array_values(array_filter(explode(' ', $s), fn($x) => mb_strlen(trim($x, ".'’-")) >= 2));
        if (count($partes) < 2) return ['', 'Digite o nome completo, com sobrenome, igual ao documento.'];
        $min = ['de', 'da', 'do', 'dos', 'das', 'e'];
        $out = [];
        foreach (explode(' ', mb_strtolower($s)) as $i => $w) {
            // inicial maiúscula no começo e depois de hífen ou apóstrofo (D'Ávila, Souza-Lima)
            $out[] = ($i > 0 && in_array($w, $min, true)) ? $w : preg_replace_callback("/(^|[-'’])(\\p{L})/u", fn($m) => $m[1] . mb_strtoupper($m[2]), $w);
        }
        return [mb_substr(implode(' ', $out), 0, 160), null];
    }

    /** Respostas antigas tinham o número e o complemento numa pergunta à parte (C16): passam para o endereço (C15). */
    public static function migrar(array $r): array
    {
        if (isset($r['C16']) && !isset($r['C15_numero'])) $r['C15_numero'] = $r['C16'];
        if (isset($r['C16_compl']) && !isset($r['C15_compl'])) $r['C15_compl'] = $r['C16_compl'];
        unset($r['C16'], $r['C16_compl']);
        return $r;
    }

    /** Aplica um lote {campo: valor} nas respostas, validando contra o roteiro. Devolve [respostas, erros]. */
    public static function aplicar(array $resp, array $lote): array
    {
        $erros = []; $defs = [];
        foreach (self::perguntas() as $q) {
            $defs[$q['id']] = $q;
            foreach (array_merge($q['sempre'] ?? [], $q['sub'] ?? [], ...array_values($q['quando'] ?? [])) as $s) $defs[$q['id'] . '_' . $s['id']] = $s;
            if ($q['tipo'] === 'cep') foreach (['rua', 'numero', 'compl', 'bairro', 'cidade', 'uf'] as $k) $defs[$q['id'] . '_' . $k] = ['tipo' => 'texto'];
        }
        foreach ($lote as $campo => $bruto) {
            if (!isset($defs[$campo])) continue;                      // campo desconhecido: ignora
            [$v, $e] = self::normalizar($defs[$campo]['tipo'], $bruto, $defs[$campo]);
            if ($e !== null) { $erros[$campo] = $e; continue; }
            if ($v === '') unset($resp[$campo]); else $resp[$campo] = $v;
        }
        if (isset($resp['C3']) && self::idade((string)$resp['C3']) < 18) $erros['C3'] = 'Pela data, você tem menos de 18 anos. Confira ou fale com o corretor.';
        return [$resp, $erros];
    }

    /** Sugestão para a P15 a partir de C11 e P12. */
    public static function sugestaoComprovacao(array $resp): ?string
    {
        $t = $resp['C11'] ?? null; $ir = ($resp['P12'] ?? null) === 'sim';
        if ($t === 'semrenda') return 'semrenda';
        if (in_array($t, ['clt', 'servidor', 'aposentado'], true)) return $ir ? 'holerite_ir' : 'holerite';
        if (in_array($t, ['autonomo', 'empresario'], true)) return 'ir';
        return null;
    }

    public static function nomeComprador(array $resp, string $padrao = ''): string
    {
        return trim((string)($resp['J2'] ?? $resp['C2'] ?? '')) ?: $padrao;
    }

    /* ------------------------------------------------------------------
       Matriz de documentos
       ------------------------------------------------------------------ */

    /**
     * Documentos de UM comprador conforme as respostas dele.
     * Cada item: tipo, nome, dica, obrig, gerado (PDF que o portal monta para assinar).
     */
    public static function documentosComprador(array $proc, array $resp, bool $propostaTemFgts = false): array
    {
        $ctx = self::contexto($proc, $resp); $fin = $ctx['_pag'] === 'financiamento'; $d = [];
        $add = function (string $tipo, string $nome, string $dica = '', bool $obrig = true, string $gerado = '') use (&$d) {
            $d[] = ['tipo' => $tipo, 'nome' => $nome, 'dica' => $dica, 'obrig' => $obrig, 'gerado' => $gerado];
        };
        if ($ctx['_pj']) {
            // A DEFINIR com a equipe: documentos de comprador pessoa jurídica
            $add('pj_contrato', 'Contrato social (última alteração)');
            $add('pj_cnpj', 'Cartão do CNPJ');
            $add('rg_cnh', 'Documento com foto de quem assina pela empresa (RG e CPF, ou CNH)', 'Frente e verso, bem legível.');
            $add('residencia', 'Comprovante de endereço da empresa');
            return $d;
        }
        $add('rg_cnh', 'Documento com foto (RG e CPF, ou CNH)', 'Frente e verso, bem legível. Pode ser foto.');
        switch ($resp['C6'] ?? '') {
            case 'solteiro': $add('certidao', 'Certidão de nascimento'); break;
            case 'casado': $add('certidao', 'Certidão de casamento'); break;
            case 'divorciado': $add('certidao', 'Certidão de casamento com averbação do divórcio'); break;
            case 'viuvo': $add('certidao', 'Certidão de casamento e certidão de óbito'); break;
            case 'uniao': $add('certidao', 'Certidão de nascimento', 'Ou de casamento com averbação, se já foi casado(a).'); break;
        }
        if (($resp['C8'] ?? '') === 'sim') $add('pacto', 'Escritura de pacto antenupcial', 'Com a averbação no Registro de Imóveis.');
        if (($resp['C9'] ?? '') === 'sim') $add('uniao', 'Escritura ou declaração de união estável');
        if (($resp['C17'] ?? '') === 'sim') {
            $n = max(1, (int)($resp['C17_qtd'] ?? 1));
            $add('dependentes', 'Certidão de nascimento dos dependentes', $n > 1 ? "Uma para cada um dos $n dependentes." : '');
        }
        $add('residencia', 'Comprovante de residência', 'Conta de luz, água ou internet recente. Se mora com outro comprador, basta um.');
        if (!$fin) return $d;                                        // à vista / parcelamento direto: só os dados pessoais (A CONFIRMAR com a equipe)

        $trab = $resp['C11'] ?? '';
        if (in_array($trab, ['clt', 'servidor'], true)) $add('holerite', 'Holerites', 'Use um holerite comum, de um mês sem férias nem 13º.');
        if ($trab === 'aposentado') $add('inss', 'Extrato do INSS', 'Extrato de pagamento do benefício.');
        if (in_array($trab, ['autonomo', 'empresario'], true)) $add('renda_outros', 'Comprovante de renda', 'O corretor te orienta sobre o que serve no seu caso.', false);   // A DEFINIR: extratos? pró-labore? quantos meses?
        if (($resp['P12'] ?? '') === 'sim') $add('ir', 'Declaração de Imposto de Renda com recibo', 'A declaração completa e o recibo de entrega. Pode enviar depois.');
        if (($resp['P12'] ?? '') === 'futuro') $add('termo_ir', 'Termo de ciência — declaração de Imposto de Renda', 'O portal monta o termo; você só assina.', true, 'termo_ir');
        $add('ctps', 'Carteira de trabalho', 'A digital serve: exporte em PDF pelo aplicativo.');
        $add('fgts', 'Extrato do FGTS', 'Pelo aplicativo FGTS: extrato completo em PDF.', $propostaTemFgts);
        if (($resp['P13'] ?? '') === 'sim') {
            if (($resp['P13_quitou'] ?? '') === 'sim') $add('quitacao', 'Comprovante de quitação da restrição (SPC/Serasa)', 'A carta ou o comprovante de pagamento da dívida.');
            else $add('termo_quitacao', 'Termo de quitação de restrição', 'O portal monta o termo; você só assina.', true, 'termo_quitacao');
        }
        if ($ctx['_pre']) $add('pre_analise', 'Pré-análise assinada', 'O portal monta com as suas respostas; você assina junto com a proposta.', true, 'pre_analise');
        return $d;
    }

    /** Documentos do processo (corretor/equipe). $fase: tudo que vem depois do aceite fica 'depois' até lá. */
    public static function documentosProcesso(array $proc, array $dados): array
    {
        $fin = ($proc['pagamento'] ?? '') === 'financiamento'; $d = [];
        $add = function (string $tipo, string $nome, string $dica = '', bool $obrig = true, string $gerado = '', bool $depois = false) use (&$d) {
            $d[] = ['tipo' => $tipo, 'nome' => $nome, 'dica' => $dica, 'obrig' => $obrig, 'gerado' => $gerado, 'depois' => $depois];
        };
        $add('proposta', 'Proposta assinada', 'Gerada pelo portal.', true, 'proposta');
        if ($fin) {
            $add('sim_atual', 'Simulação com a renda atual, assinada');
            if (($dados['V10'] ?? '') === 'sim') $add('sim_futura', 'Simulação com a renda futura, assinada');
            $add('aprovacao', 'Aprovação de crédito', 'O e-mail ou a carta de aprovação.', true, '', true);
        }
        $add('arras', 'Comprovante do arras (sinal)');
        $add('ficha_visita', 'Ficha de visita assinada', 'O portal monta com os imóveis visitados; vai para assinatura junto com a proposta, ou imprima, assine e suba aqui.', true, 'ficha_visita');
        $add('posicao', 'Posição e andar da unidade, assinado');
        $add('reserva', 'Print da reserva da unidade');
        $add('projeto', 'Projeto arquitetônico da obra');
        $add('memorial', 'Memorial descritivo da obra');
        $add('protocolo', 'Protocolo de contrato', 'Gerado pelo portal depois do aceite.', true, 'protocolo', true);
        $add('contrato_minuta', 'Contrato para assinatura (vindo do jurídico)', 'O PDF que o jurídico devolveu, ainda sem assinatura. O portal confere com a proposta e envia para assinar.', false, '', true);
        $add('contrato', 'Contrato assinado', '', true, '', true);
        $add('honorarios', 'Termo de honorários assinado', '', true, '', true);
        $add('bonificacao', 'Termo de bonificação assinado', 'Só quando houver bônus.', false, '', true);
        return $d;
    }

    /* ------------------------------------------------------------------
       Proposta: parcelas e conferências
       ------------------------------------------------------------------ */

    /** Linhas da tabela de valores a partir das parcelas digitadas. Cada linha: qtd, valor, total, venc, obs, tipo. */
    public static function linhasParcelas(array $dados): array
    {
        $out = []; $ref = 0;
        foreach ((array)($dados['parcelas'] ?? []) as $p) {
            $tipo = (string)($p['tipo'] ?? ''); if (!isset(self::TIPOS_PARCELA[$tipo])) continue;
            $qtd = $tipo === 'parcelamento' ? max(1, (int)($p['qtd'] ?? 1)) : 1;
            $valor = round((float)($p['valor'] ?? 0), 2);
            $obs = match ($tipo) {
                'sinal' => 'ASSINATURA DE CONTRATO', 'fgts' => 'FGTS', 'parcelamento' => 'PARCELAMENTO', 'financiamento' => 'FINANCIAMENTO',
                'reforco' => 'REFORÇO ' . str_pad((string)++$ref, 2, '0', STR_PAD_LEFT),
                default => mb_strtoupper(trim((string)($p['desc'] ?? '')) ?: self::TIPOS_PARCELA[$tipo]),
            };
            $out[] = ['tipo' => $tipo, 'qtd' => $qtd, 'valor' => $valor, 'total' => round($qtd * $valor, 2), 'venc' => (string)($p['venc'] ?? ''), 'obs' => $obs];
        }
        return $out;
    }

    public static function somaParcelas(array $dados): float
    {
        return round(array_sum(array_column(self::linhasParcelas($dados), 'total')), 2);
    }

    /**
     * Conferências automáticas. Cada item: chave, nivel (bloqueia | avisa), msg.
     * 'avisa' deixa seguir se houver justificativa em $dados['justificativas'][chave].
     * $compradores: lista de ['id','nome','resp'=>[...]] ; $docs: tipos enviados por comprador [id => [tipo,…]] e 0 => processo.
     */
    public static function conferencias(array $proc, array $dados, array $compradores, array $docs = [], int $docsSemConferir = 0): array
    {
        $c = []; $fin = ($proc['pagamento'] ?? '') === 'financiamento';
        $add = function (string $chave, string $nivel, string $msg) use (&$c) { $c[] = ['chave' => $chave, 'nivel' => $nivel, 'msg' => $msg]; };
        $brl = fn(float $v) => 'R$ ' . number_format($v, 2, ',', '.');

        // --- bloqueios ---
        $total = (float)($dados['V4'] ?? 0); $soma = self::somaParcelas($dados);
        if ($total <= 0) $add('total', 'bloqueia', 'Falta o valor total da proposta.');
        elseif ((int)round($soma * 100) !== (int)round($total * 100)) $add('soma', 'bloqueia', $soma < $total
            ? 'Faltam ' . $brl($total - $soma) . ' nas parcelas para fechar o total de ' . $brl($total) . '.'
            : 'As parcelas passam ' . $brl($soma - $total) . ' do total de ' . $brl($total) . '.');
        if (trim((string)($dados['V1']['nome'] ?? '')) === '') $add('vendedor', 'bloqueia', 'Falta o vendedor (construtora).');
        foreach (['rua' => 'a rua', 'bairro' => 'o bairro', 'cidade' => 'a cidade'] as $k => $rot)
            if (trim((string)($dados['V2'][$k] ?? '')) === '') { $add('imovel', 'bloqueia', 'Falta ' . $rot . ' do imóvel.'); break; }
        if ((float)($dados['V7'] ?? 0) <= 0) $add('arras', 'bloqueia', 'Falta o valor do sinal (arras).');
        if (!isset(self::CORRECAO[$dados['correcao'] ?? ''])) $add('correcao', 'bloqueia', 'Falta escolher a correção: sem correção, CUB ou seguro de obra. Havendo correção, o cliente dá ciência dela na proposta.');
        elseif (self::correcaoTexto($dados) === '') $add('correcao', 'bloqueia', 'Correção pelo CUB: informe o percentual.');
        if (($dados['V7_forma'] ?? '') === 'cartao') {
            if ((int)($dados['V7_cartao_x'] ?? 0) < 1 || (float)($dados['V7_cartao_original'] ?? 0) <= 0 || (float)($dados['V7_cartao_juros'] ?? 0) <= 0) $add('cartao', 'bloqueia', 'Sinal no cartão: informe em quantas vezes, o valor original e o valor com juros.');
            elseif ((float)$dados['V7_cartao_juros'] < (float)$dados['V7_cartao_original']) $add('cartao', 'bloqueia', 'Sinal no cartão: o valor com juros está menor que o valor original.');
        }
        if (!empty($dados['pre_origem']) && $proc['pagamento'] === 'financiamento' && (float)($dados['V5_valor'] ?? 0) > 0) {
            $po = (array)$dados['pre_origem'];
            if (abs((float)$po['valor'] - (float)$dados['V5_valor']) >= 0.01 || (string)$po['quem'] !== (string)($dados['V6'] ?? ''))
                $add('pre_custas', 'avisa', 'A pré-análise assinada veio do processo #' . (int)$po['processo'] . ' e cita custas de documentação de ' . $brl((float)$po['valor']) . ((string)$po['quem'] === 'construtor' ? ' pagas pelo construtor' : ' pagas pelo cliente') . '; nesta proposta são ' . $brl((float)$dados['V5_valor']) . (($dados['V6'] ?? '') === 'construtor' ? ' pagas pelo construtor' : ' pagas pelo cliente') . '. Gere e assine a pré-análise de novo, ou justifique.');
        }
        $sinal = (float)($dados['V7'] ?? 0);
        if ($total > 0 && $sinal > $total) $add('sinal_maior', 'bloqueia', 'O sinal (' . $brl($sinal) . ') está maior que o valor total da proposta (' . $brl($total) . ').');
        if (($dados['V5'] ?? '') === 'sim') {
            $docv = (float)($dados['V5_valor'] ?? 0);
            if ($docv <= 0) $add('doc_valor', 'bloqueia', 'Você marcou que o total inclui documentação: informe quanto.');
            elseif ($total > 0 && $docv >= $total) $add('doc_maior', 'bloqueia', 'O valor de documentação (' . $brl($docv) . ') não pode ser igual ou maior que o total da proposta.');
        }
        foreach (self::linhasParcelas($dados) as $l) {
            if (in_array($l['tipo'], ['parcelamento', 'reforco'], true) && $l['venc'] === '') { $add('sem_venc', 'bloqueia', 'Há ' . ($l['tipo'] === 'reforco' ? 'reforço' : 'parcelamento') . ' sem data de vencimento.'); break; }
        }
        foreach (self::linhasParcelas($dados) as $l) if ($l['tipo'] !== 'sinal' && $l['total'] <= 0) { $add('linha_zero', 'bloqueia', 'Há linha de parcela sem valor. Preencha ou remova.'); break; }
        $vdoc = (string)($dados['V1']['cnpj'] ?? '');
        if ($vdoc !== '' && !((strlen($vdoc) === 14 && self::cnpjValido($vdoc)) || (strlen($vdoc) === 11 && self::cpfValido($vdoc)))) $add('vendedor_doc', 'bloqueia', 'O CNPJ/CPF do vendedor não confere. Veja se foi digitado certo.');
        $emails = [];
        foreach ($compradores as $cp) { $em = (string)($cp['resp']['C14'] ?? ''); if ($em === '') continue; if (isset($emails[$em])) { $add('email_rep', 'avisa', self::nomeComprador($cp['resp'], (string)$cp['nome']) . ' e ' . $emails[$em] . ' informaram o mesmo e-mail (' . $em . '). Cada um recebe o próprio link de assinatura: confirme se os dois têm acesso a essa caixa.'); break; } $emails[$em] = self::nomeComprador($cp['resp'], (string)$cp['nome']); }
        if ($total > 0 && $total < 30000) $add('total_baixo', 'avisa', 'O valor total da proposta está em ' . $brl($total) . '. Confira se não faltou um zero ou se a vírgula está no lugar certo.');
        if ($docsSemConferir > 0) $add('docs_conferir', 'bloqueia', $docsSemConferir === 1 ? 'Há 1 documento enviado aguardando a sua conferência (aba Documentos).' : "Há $docsSemConferir documentos enviados aguardando a sua conferência (aba Documentos).");
        $hoje = date('Y-m-d');
        foreach (self::linhasParcelas($dados) as $l)
            if ($l['venc'] !== '' && $l['venc'] < $hoje) { $add('venc', 'bloqueia', 'Há parcela com vencimento em data passada (' . self::dataBr($l['venc']) . ').'); break; }
        $vistos = [];
        foreach ($compradores as $cp) {
            $r = $cp['resp']; $nome = self::nomeComprador($r, (string)$cp['nome']);
            [$ok, $tot] = self::progresso($proc, $r); [$okP, $totP] = self::progressoBloco($proc, $r, 'pessoal');
            if ($okP < $totP) $add('incompleto_' . $cp['id'], 'bloqueia', "$nome ainda não terminou de responder ($ok de $tot).");
            elseif ($ok < $tot) $add('sem_pre_' . $cp['id'], 'avisa', "$nome ainda não terminou a pré-análise ($ok de $tot respostas). Peça para concluir pelo link. Se o cliente se negou a passar esses dados, justifique: a proposta segue sem a pré-análise dele e as perguntas saem do roteiro.");
            elseif ($fin && ($r['X_sem_pre'] ?? '') === 'sim') $add('sem_pre_' . $cp['id'], 'avisa', "A proposta segue sem a pré-análise de $nome. Para as perguntas voltarem ao roteiro dele, apague a justificativa.");
            $doc = (string)($r['C1'] ?? '');
            if ($doc !== '' && isset($vistos[$doc])) $add('cpf_rep', 'bloqueia', "O mesmo CPF/CNPJ está em dois compradores ($nome e {$vistos[$doc]}).");
            if ($doc !== '') $vistos[$doc] = $nome;
            if ($ok === $tot && isset($cp['concluido']) && !$cp['concluido']) $add('concluir_' . $cp['id'], 'bloqueia', "$nome respondeu tudo, mas falta confirmar as declarações da última tela do roteiro. Peça para abrir o link de novo, ou use \"preencher pelo cliente\".");
            elseif (empty(($dados['V11'] ?? [])[$cp['id']]) && $ok === $tot) $add('conferir_' . $cp['id'], 'bloqueia', "Confira os dados de $nome e marque \"Está certo\".");
            if (!in_array('rg_cnh', $docs[$cp['id']] ?? [], true)) $add('doc_id_' . $cp['id'], 'bloqueia', "Falta o documento com foto de $nome (RG e CPF, ou CNH). O cliente envia pelo link, ou suba na aba Documentos.");
        }
        // ficha de visita: assinada à mão (arquivo na aba Documentos), já enviada à parte para assinatura, ou montada aqui para ir junto com a proposta
        $zf = $dados['zapsign']['ficha_visita_0'] ?? null;
        if (!in_array('ficha_visita', $docs[0] ?? [], true) && !(is_array($zf) && ($zf['status'] ?? '') !== 'refused')) {
            $vis = self::visitas($dados);
            if (!$vis) $add('ficha_visita', 'bloqueia', 'Falta a ficha de visita: informe na aba Proposta o imóvel apresentado ao cliente e como foi (visita ao imóvel, ao terreno ou apresentação do projeto). Ela é assinada junto com a proposta. Se já foi assinada no papel, suba na aba Documentos.');
            else foreach ($vis as $v) {
                if (trim((string)($v['desc'] ?? '')) === '' || (string)($v['data'] ?? '') === '') { $add('ficha_visita', 'bloqueia', 'Ficha de visita: cada imóvel precisa da descrição e da data do atendimento.'); break; }
                if ((string)$v['data'] > date('Y-m-d')) { $add('ficha_visita', 'bloqueia', 'Ficha de visita: há atendimento com data no futuro (' . self::dataBr((string)$v['data']) . ').'); break; }
            }
        }
        if (!$compradores) $add('sem_comprador', 'bloqueia', 'O processo não tem comprador.');

        // --- avisos ---
        $temFgts = false; foreach (self::linhasParcelas($dados) as $l) if ($l['tipo'] === 'fgts' && $l['total'] > 0) $temFgts = true;
        $temConjuge = count($compradores) > 1;                       // simplificação: havendo 2+ compradores, considera que o cônjuge está no processo
        $rendaTotal = 0.0;
        foreach ($compradores as $cp) {
            $r = $cp['resp']; $nome = self::nomeComprador($r, (string)$cp['nome']); $rendaTotal += (float)($r['C12'] ?? 0);
            if (in_array($r['C6'] ?? '', ['casado', 'uniao'], true) && !$temConjuge) $add('conjuge_' . $cp['id'], 'avisa', "$nome é " . (($r['C6'] ?? '') === 'casado' ? 'casado(a)' : 'de união estável') . ' e o cônjuge não está no processo.');
            if (!$fin) continue;
            $renda = (float)($r['C12'] ?? 0);
            if (isset($r['C12']) && ($r['C11'] ?? '') !== 'semrenda' && ($renda < 500 || $renda > 100000)) $add('renda_' . $cp['id'], 'avisa', "$nome informou renda de " . $brl($renda) . ' por mês. Confira se o valor foi digitado certo.');
            if (($r['P4'] ?? '') === 'sim') $add('imovel_nome_' . $cp['id'], 'avisa', "$nome já tem imóvel no nome" . (!empty($r['P4_cidade']) ? ' (' . $r['P4_cidade'] . ')' : '') . '. Confira o enquadramento no programa e o uso do FGTS.');
            if (($r['P9'] ?? '') === 'sim') $add('mcmv_' . $cp['id'], 'avisa', "$nome já comprou pelo MCMV/CVA. Confira se ainda tem direito ao subsídio.");
            if (in_array($r['P13'] ?? '', ['sim', 'naosei'], true)) $add('restricao_' . $cp['id'], 'avisa', ($r['P13'] ?? '') === 'sim' ? "$nome informou restrição no nome (SPC/Serasa)." : "$nome não sabe se tem restrição. Consulte antes de enviar.");
            if ($temFgts && ($r['P14'] ?? '') === 'nao') $add('fgts36_' . $cp['id'], 'avisa', "A proposta usa FGTS, mas $nome informou menos de 3 anos de carteira.");
            if ($temFgts && !in_array('fgts', $docs[$cp['id']] ?? [], true)) $add('fgts_doc_' . $cp['id'], 'avisa', "A proposta usa FGTS e falta o extrato do FGTS de $nome.");
        }
        if ($fin) {
            $s = (array)($dados['V9'] ?? []);
            if (!array_filter($s)) $add('sim_falta', 'avisa', 'Faltam os números da simulação com a renda atual.');
            else {
                $financ = 0.0; foreach (self::linhasParcelas($dados) as $l) if ($l['tipo'] === 'financiamento') $financ += $l['total'];
                $base = $total - (($dados['V5'] ?? '') === 'sim' ? (float)($dados['V5_valor'] ?? 0) : 0);
                if (!empty($s['imovel']) && abs((float)$s['imovel'] - $total) >= 1 && abs((float)$s['imovel'] - $base) >= 1)
                    $add('sim_imovel', 'avisa', 'Valor do imóvel na simulação (' . $brl((float)$s['imovel']) . ') diferente da proposta (' . $brl($total) . ').');
                if (!empty($s['financiado']) && $financ - (float)$s['financiado'] >= 1)
                    $add('sim_financ', 'avisa', 'Financiamento na proposta (' . $brl($financ) . ') maior que o da simulação (' . $brl((float)$s['financiado']) . ').');
                if (!empty($s['renda']) && $rendaTotal > 0 && abs((float)$s['renda'] - $rendaTotal) > max(50, $rendaTotal * 0.02))
                    $add('sim_renda', 'avisa', 'Renda da simulação (' . $brl((float)$s['renda']) . ') diferente da soma das rendas declaradas (' . $brl($rendaTotal) . ').');
            }
        }
        $just = (array)($dados['justificativas'] ?? []);
        foreach ($c as &$i) $i['justificativa'] = $i['nivel'] === 'avisa' ? trim((string)($just[$i['chave']] ?? '')) : '';
        unset($i);
        return $c;
    }

    /** Pode seguir para assinatura? (nenhum bloqueio e todo aviso com justificativa) */
    public static function liberado(array $conf): bool
    {
        foreach ($conf as $i) if ($i['nivel'] === 'bloqueia' || ($i['nivel'] === 'avisa' && $i['justificativa'] === '')) return false;
        return true;
    }

    /** Campos "até o aceite" que faltam para emitir o protocolo. */
    public static function pendenciasProtocolo(array $dados): array
    {
        $f = [];
        $R = (array)($dados['R'] ?? []);
        // IPTU, matrícula e cartório (V3) saíram da tela por enquanto (Jhony, 29/11/2026): não são mais exigidos
        $obrig = ['contrato' => 'Tipo de contrato', 'm2' => 'Metragem', 'vagas' => 'Vagas', 'paredes' => 'Acabamento das paredes', 'piso1' => 'Piso', 'rebaixo' => 'Rebaixo em gesso',
                  'entrega' => 'Prazo de entrega', 'comissao_pct' => 'Percentual da comissão', 'comissao_base' => 'Valor-base da comissão', 'recebimento' => 'Forma de recebimento',
                  'cod' => 'COD definitivo da unidade no Robust', 'entrega_contrato' => 'Data e hora da entrega do contrato'];
        foreach ($obrig as $k => $rot) if (trim((string)($R[$k] ?? '')) === '') $f[] = $rot;
        if (!isset($R['quartos']) || $R['quartos'] === '') $f[] = 'Cômodos';
        if (self::correcaoTexto($dados) === '') $f[] = 'Correção (sem correção, CUB ou seguro de obra), na aba Proposta';
        return $f;
    }

    /* ------------------------------------------------------------------
       utilitários
       ------------------------------------------------------------------ */
    /** "CUB (SINDUSCON) — 100% do CUB e seguro de obra"… para a proposta, o protocolo e o e-mail ao jurídico. Vazio se faltar algo. */
    public static function correcaoTexto(array $dados): string
    {
        $c = (string)($dados['correcao'] ?? ''); if (!isset(self::CORRECAO[$c])) return '';
        if ($c === 'sem') return self::CORRECAO[$c];
        if ($c === 'seguro') return 'Seguro de obra sobre o valor financiado';
        $op = (string)($dados['cub_op'] ?? '100'); $n = $op === 'outro' ? (float)($dados['cub_outro'] ?? 0) : (float)$op;
        if ($n <= 0) return '';
        $pct = rtrim(rtrim(number_format($n, 2, ',', '.'), '0'), ',');
        return 'CUB (SINDUSCON) — ' . $pct . '% do CUB ' . (($dados['cub_base'] ?? 'saldo') === 'parcelas' ? 'nas parcelas da entrada' : 'sobre o saldo devedor') . ($c === 'cub_seguro' ? ' e seguro de obra sobre o valor financiado' : '');
    }

    /** Explicação da correção em linguagem simples: vai na proposta (cláusula que o cliente assina) e na última tela do roteiro. */
    public static function correcaoExplica(array $dados): array
    {
        $c = (string)($dados['correcao'] ?? ''); if (self::correcaoTexto($dados) === '' || $c === 'sem') return [];
        $t = [];
        if ($c !== 'seguro') {
            $op = (string)($dados['cub_op'] ?? '100'); $n = $op === 'outro' ? (float)($dados['cub_outro'] ?? 0) : (float)$op; $pct = rtrim(rtrim(number_format($n, 2, ',', '.'), '0'), ',');
            $cub = 'variação positiva do CUB/SC (Custo Unitário Básico da construção civil, divulgado pelo SINDUSCON), aplicada em ' . $pct . '% dessa variação';
            $t[] = ($dados['cub_base'] ?? 'saldo') === 'parcelas'
                ? 'CUB: as parcelas da entrada, pagas até a entrega das chaves, são corrigidas todo mês pela ' . $cub . '. Por isso o valor das parcelas pode aumentar durante a obra.'
                : 'CUB: o saldo devedor (o que ainda falta pagar do preço do imóvel) é corrigido pela ' . $cub . ', desde a assinatura do contrato. A correção acumulada no período é cobrada no financiamento. Por isso o valor final pode ficar maior que o desta proposta.';
        }
        if ($c !== 'cub') $t[] = 'Seguro de obra: incide sobre o valor financiado. Durante a construção, depois da assinatura do financiamento, o banco cobra todo mês os encargos da fase de obra (seguro e juros sobre o valor já liberado à construtora). Esse valor é pago pelo comprador além das parcelas desta proposta e não abate o saldo do financiamento.';
        return $t;
    }

    /** rótulo do tipo de atendimento de uma linha da ficha de visita */
    public static function atendimento(array $v): string { return self::ATENDIMENTOS[$v['tipo'] ?? ''] ?? self::ATENDIMENTOS['imovel']; }

    public static function digitos(string $s): string { return preg_replace('/\D+/', '', $s) ?? ''; }

    /** "3.500,00", "3500", "R$ 3.500" → 3500.0 ; null se não for número */
    public static function dinheiro(mixed $s): ?float
    {
        if (is_int($s) || is_float($s)) return round((float)$s, 2);
        $s = trim(str_replace(['R$', ' ', "\u{a0}"], '', (string)$s));
        if ($s === '') return null;
        if (str_contains($s, ',')) $s = str_replace(',', '.', str_replace('.', '', $s));
        elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $s)) $s = str_replace('.', '', $s);
        return is_numeric($s) ? round((float)$s, 2) : null;
    }

    public static function cpfValido(string $d): bool
    {
        if (strlen($d) !== 11 || preg_match('/^(\d)\1{10}$/', $d)) return false;
        for ($t = 9; $t < 11; $t++) {
            $s = 0; for ($i = 0; $i < $t; $i++) $s += (int)$d[$i] * (($t + 1) - $i);
            if ((int)$d[$t] !== ((10 * $s) % 11) % 10) return false;
        }
        return true;
    }

    public static function cnpjValido(string $d): bool
    {
        if (strlen($d) !== 14 || preg_match('/^(\d)\1{13}$/', $d)) return false;
        foreach ([12, 13] as $t) {
            $s = 0; $p = $t - 7;
            for ($i = 0; $i < $t; $i++) { $s += (int)$d[$i] * $p; $p = $p === 2 ? 9 : $p - 1; }
            $r = $s % 11; if ((int)$d[$t] !== ($r < 2 ? 0 : 11 - $r)) return false;
        }
        return true;
    }

    public static function idade(string $iso): int
    {
        $d = DateTime::createFromFormat('!Y-m-d', $iso);
        return $d ? (int)$d->diff(new DateTime('today'))->y : 0;
    }

    public static function dataBr(?string $iso): string
    {
        if (!$iso) return '';
        $d = DateTime::createFromFormat('!Y-m-d', substr($iso, 0, 10));
        return $d ? $d->format('d/m/Y') : (string)$iso;
    }

    public static function fmtDoc(string $d): string
    {
        $d = self::digitos($d);
        if (strlen($d) === 11) return preg_replace('/(\d{3})(\d{3})(\d{3})(\d{2})/', '$1.$2.$3-$4', $d);
        if (strlen($d) === 14) return preg_replace('/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/', '$1.$2.$3/$4-$5', $d);
        return $d;
    }

    public static function fmtFone(string $d): string
    {
        $d = self::digitos($d);
        if (strlen($d) === 11) return preg_replace('/(\d{2})(\d{5})(\d{4})/', '($1) $2-$3', $d);
        if (strlen($d) === 10) return preg_replace('/(\d{2})(\d{4})(\d{4})/', '($1) $2-$3', $d);
        return $d;
    }

    public static function brl(mixed $v): string
    {
        return $v === null || $v === '' ? '' : 'R$ ' . number_format((float)$v, 2, ',', '.');
    }

    /** Texto legível de uma resposta (para o resumo e os PDFs). */
    public static function rotulo(array $q, mixed $v): string
    {
        if ($v === null || $v === '') return '';
        switch ($q['tipo']) {
            case 'simnao': case 'simnaosei': return ['sim' => 'Sim', 'nao' => 'Não', 'naosei' => 'Não sei'][$v] ?? (string)$v;
            case 'escolha': foreach ($q['opcoes'] ?? [] as $o) if ((string)$o[0] === (string)$v) return (string)$o[1]; return (string)$v;
            case 'dinheiro': return self::brl($v);
            case 'data': return self::dataBr((string)$v);
            case 'doc': return self::fmtDoc((string)$v);
            case 'fone': return self::fmtFone((string)$v);
            case 'cep': return preg_replace('/(\d{5})(\d{3})/', '$1-$2', (string)$v);
        }
        return (string)$v;
    }

    /** Valor por extenso simplificado para os termos: "R$ 8.000,00". */
    public static function mesAno(?string $ym): string
    {
        $m = ['', 'JANEIRO', 'FEVEREIRO', 'MARÇO', 'ABRIL', 'MAIO', 'JUNHO', 'JULHO', 'AGOSTO', 'SETEMBRO', 'OUTUBRO', 'NOVEMBRO', 'DEZEMBRO'];
        if (!$ym || !preg_match('/^(\d{4})-(\d{2})/', $ym, $x)) return '';
        return ($m[(int)$x[2]] ?? '') . '/' . $x[1];
    }

    public static function dataExtenso(?string $iso = null): string
    {
        $m = ['', 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
        $d = $iso ? DateTime::createFromFormat('!Y-m-d', substr($iso, 0, 10)) : new DateTime('today');
        return $d ? (int)$d->format('d') . ' de ' . $m[(int)$d->format('n')] . ' de ' . $d->format('Y') : '';
    }
}
