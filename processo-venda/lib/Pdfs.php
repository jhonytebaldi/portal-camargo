<?php
/* =====================================================================
   processo-venda/lib/Pdfs.php — os documentos que o portal monta sozinho:
   proposta, pré-análise (uma por comprador), protocolo de contrato,
   termo de quitação de restrição, termo de ciência do IR e capa CPV.
   Usa o gerador de PDF sem dependências da Capa Financeira (lib/Pdf.php).
   Os textos das cláusulas são os dos modelos em papel da Camargo.
   ===================================================================== */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/capa-financeira/lib/Pdf.php';
require_once __DIR__ . '/Roteiro.php';

final class Pdfs
{
    private const N = 'Helvetica', B = 'Helvetica-Bold';
    private const CINZA = [0.93, 0.93, 0.95];
    /** Cor de fundo de cada documento (tons claros, que imprimem bem em preto e branco). */
    public const CORES = ['proposta' => [0.84, 0.90, 0.98], 'pre_analise' => [0.84, 0.94, 0.85], 'protocolo' => [0.91, 0.86, 0.97], 'capa' => [1.00, 0.95, 0.55],
                          'termo_ir' => [0.99, 0.83, 0.64], 'termo_quitacao' => [0.86, 0.86, 0.88], 'ficha_visita' => [0.98, 0.84, 0.92]];   // azul, verde, lilás, amarelo, laranja, cinza: uma cor por documento, sem vermelho e sem dois tons parecidos (Jhony)
    /** '' = tudo cinza (como era) · 'A' = faixa colorida no título · 'B' = etiquetas e cabeçalhos de tabela coloridos · 'C' = os dois */
    public static string $tema = 'C';
    private static string $doc = '';
    private static function corAreas(): array { return in_array(self::$tema, ['B', 'C'], true) && isset(self::CORES[self::$doc]) ? self::CORES[self::$doc] : self::CINZA; }

    /** quando preenchido, os documentos são desenhados um atrás do outro no mesmo PDF (pacote para uma assinatura só) */
    private static ?Pdf $alvo = null;
    private static bool $alvoUsado = false;

    private static function novo(): Pdf
    {
        if (self::$alvo) { $p = self::$alvo; if (self::$alvoUsado) $p->novaPagina(); self::$alvoUsado = true; }
        else $p = new Pdf();
        $p->margemEsq = 42.5; $p->margemDir = 42.5; $p->margemTopo = 34; $p->margemBase = 48;
        $p->setY($p->margemTopo);
        return $p;
    }

    private static function cabecalho(Pdf $p, string $titulo, string $sub = '', bool $rascunho = false): void
    {
        $logo = dirname(__DIR__) . '/logo.jpg'; $y0 = $p->y();
        if (in_array(self::$tema, ['A', 'C'], true) && isset(self::CORES[self::$doc])) $p->retangulo($p->margemEsq + 126, $y0, $p->larguraUtil() - 126, $sub !== '' ? 40 : 30, self::CORES[self::$doc], 0);
        if (is_file($logo)) { $p->imagemJpeg($logo, 118, 'E'); }
        $p->setY($y0 + 6);
        $x = $p->margemEsq + 130; $w = $p->larguraUtil() - 130;
        foreach (self::quebra($p, $titulo, self::B, 12.5, $w) as $l) { $p->textoEm($x + ($w - $p->largura($l, self::B, 12.5)) / 2, $p->y(), $l, self::B, 12.5); $p->espaco(16); }
        if ($sub !== '') { $p->textoEm($x + ($w - $p->largura($sub, self::N, 9)) / 2, $p->y(), $sub, self::N, 9); $p->espaco(12); }
        $p->setY(max($p->y(), $y0 + 40) + 6);
        if ($rascunho) {
            $p->retangulo($p->margemEsq, $p->y(), $p->larguraUtil(), 18, [1, 0.93, 0.75], 0);
            $p->textoEm($p->margemEsq + 6, $p->y() + 4, 'RASCUNHO — ainda há pendências na conferência. Não enviar para assinatura.', self::B, 9);
            $p->espaco(24);
        }
    }

    /** quebra um texto em linhas que cabem em $w */
    private static function quebra(Pdf $p, string $txt, string $f, float $t, float $w): array
    {
        $out = []; $atual = '';
        foreach (preg_split('/\s+/u', trim($txt)) ?: [] as $pal) {
            $tenta = $atual === '' ? $pal : $atual . ' ' . $pal;
            if ($atual !== '' && $p->largura($tenta, $f, $t) > $w) { $out[] = $atual; $atual = $pal; } else $atual = $tenta;
        }
        if ($atual !== '') $out[] = $atual;
        return $out ?: [''];
    }

    /** corta o texto para caber em $w (com reticências) */
    private static function cabe(Pdf $p, string $txt, string $f, float $t, float $w): string
    {
        if ($p->largura($txt, $f, $t) <= $w) return $txt;
        while (mb_strlen($txt) > 1 && $p->largura($txt . '…', $f, $t) > $w) $txt = mb_substr($txt, 0, -1);
        return rtrim($txt) . '…';
    }

    /**
     * Uma linha de formulário: células [rótulo, valor, fração da largura]. Rótulo em negrito, valor ao lado.
     * $rotLado: largura da faixa lateral já desenhada por blocoLateral().
     */
    private static function linhaForm(Pdf $p, array $cels, float $x0, float $w, float $alt = 15.5, float $t = 8.5): void
    {
        // nome de pessoa, construtora ou obra nunca é cortado: o valor quebra em mais linhas e a linha do formulário cresce
        $soma = array_sum(array_column($cels, 2)) ?: 1; $prep = []; $maxLin = 1; $entre = $t + 2.2;
        foreach ($cels as [$rot, $val, $fr]) {
            $cw = $w * $fr / $soma; $rw = $rot === '' ? 0 : $p->largura($rot . ' ', self::B, $t);
            $disp = max(30, $cw - 8 - $rw);
            $ls = (string)$val === '' ? [''] : self::quebra($p, (string)$val, self::N, $t, $disp);
            foreach ($ls as &$l) $l = self::cabe($p, $l, self::N, $t, $disp);          // palavra única maior que a célula
            unset($l);
            if (count($ls) > 4) { $ls = array_slice($ls, 0, 4); $ls[3] = self::cabe($p, $ls[3] . ' …', self::N, $t, $disp); }
            $maxLin = max($maxLin, count($ls)); $prep[] = [$rot, $ls, $cw, $rw];
        }
        $h = $alt + ($maxLin - 1) * $entre;
        $p->garantir($h);
        $y = $p->y(); $x = $x0;
        $p->retangulo($x0, $y, $w, $h);
        foreach ($prep as $i => [$rot, $ls, $cw, $rw]) {
            if ($i > 0) $p->reta($x, $y, $x, $y + $h, 0.4);
            if ($rot !== '') $p->textoEm($x + 4, $y + 4, $rot, self::B, $t);
            foreach ($ls as $k => $l) $p->textoEm($x + 4 + $rw, $y + 4 + $k * $entre, $l, self::N, $t);
            $x += $cw;
        }
        $p->setY($y + $h);
    }

    /** faixa lateral com o nome do bloco (COMPRADOR, VENDEDOR…) ao lado das linhas desenhadas por $f */
    private static function bloco(Pdf $p, string $nome, callable $f, int $linhas, float $alt = 15.5): void
    {
        $p->garantir($linhas * $alt + 30);
        $y0 = $p->y(); $lado = 52;
        $f($p->margemEsq + $lado, $p->larguraUtil() - $lado);
        $h = $p->y() - $y0;
        $p->retangulo($p->margemEsq, $y0, $lado, $h, self::corAreas());
        $ls = self::quebra($p, $nome, self::B, 7.5, $lado - 6); $yy = $y0 + ($h - count($ls) * 9) / 2;
        foreach ($ls as $l) { $p->textoEm($p->margemEsq + ($lado - $p->largura($l, self::B, 7.5)) / 2, $yy, $l, self::B, 7.5); $yy += 9; }
        $p->espaco(7);
    }

    /** tabela simples: $cols = [[título, fração, alinhamento E|C|D], …] */
    private static function tabela(Pdf $p, array $cols, array $linhas, float $t = 8.5, float $alt = 14.5): void
    {
        $x0 = $p->margemEsq; $w = $p->larguraUtil(); $soma = array_sum(array_column($cols, 1));
        $desenha = function (array $vals, bool $cab) use ($p, $cols, $x0, $w, $soma, $t, $alt) {
            $p->garantir($alt); $y = $p->y(); $x = $x0;
            $p->retangulo($x0, $y, $w, $alt, $cab ? self::corAreas() : null);
            foreach ($cols as $i => [$tit, $fr, $al]) {
                $cw = $w * $fr / $soma; if ($i > 0) $p->reta($x, $y, $x, $y + $alt, 0.4);
                $f = $cab ? self::B : self::N; $txt = self::cabe($p, (string)($vals[$i] ?? ''), $f, $t, $cw - 8); $tw = $p->largura($txt, $f, $t);
                $tx = ($cab || $al === 'C') ? $x + ($cw - $tw) / 2 : ($al === 'D' ? $x + $cw - 4 - $tw : $x + 4);
                $p->textoEm($tx, $y + 3.8, $txt, $f, $t);
                $x += $cw;
            }
            $p->setY($y + $alt);
        };
        $desenha(array_column($cols, 0), true);
        foreach ($linhas as $l) $desenha($l, false);
    }

    /** linhas de assinatura lado a lado: [[rótulo, linha2], …] */
    private static function assinaturas(Pdf $p, array $quem, int $porLinha = 2): void
    {
        foreach (array_chunk($quem, $porLinha) as $grupo) {
            $p->garantir(58); $p->espaco(30);
            $w = $p->larguraUtil() / $porLinha; $y = $p->y();
            foreach ($grupo as $i => [$rot, $sub]) {
                $x = $p->margemEsq + $i * $w;
                $p->reta($x + 8, $y, $x + $w - 8, $y, 0.6);
                $p->textoEm($x + 8, $y + 3, self::cabe($p, $rot, self::B, 8.5, $w - 16), self::B, 8.5);
                if ($sub !== '') $p->textoEm($x + 8, $y + 14, self::cabe($p, $sub, self::N, 8, $w - 16), self::N, 8);
            }
            $p->setY($y + 26);
        }
    }

    private static function par(Pdf $p, string $txt, float $t = 8.6, bool $negrito = false): void
    {
        $p->paragrafo([[$txt, $negrito]], $t, 1.32); $p->espaco(4.5);
    }

    private static function endereco(array $r): string
    {
        return trim(($r['C15_rua'] ?? '') . ' ' . ($r['C15_numero'] ?? '') . (!empty($r['C15_compl']) ? ' - ' . $r['C15_compl'] : ''));
    }

    private static function rot(string $id, mixed $v): string
    {
        static $defs = null;
        if ($defs === null) foreach (Roteiro::perguntas() as $q) $defs[$q['id']] = $q;
        return isset($defs[$id]) ? Roteiro::rotulo($defs[$id], $v) : (string)$v;
    }

    /* ------------------------------------------------------------ proposta */
    public static function proposta(array $proc, array $comps, bool $rascunho): string
    {
        self::$doc = 'proposta';
        $d = $proc['dados']; $p = self::novo();
        self::cabecalho($p, 'INSTRUMENTO PARTICULAR DE PRÉ CONTRATO PARA COMPRA E VENDA DE BEM IMÓVEL', 'Proposta nº ' . $proc['id'] . ((int)$proc['versao'] > 1 ? ' — versão ' . $proc['versao'] : ''), $rascunho);

        foreach ($comps as $i => $c) {
            $r = $c['resp']; $pj = strlen((string)($r['C1'] ?? '')) === 14;
            self::bloco($p, count($comps) > 1 ? 'COMPRADOR ' . ($i + 1) : 'COMPRADOR', function ($x, $w) use ($p, $r, $c, $pj) {
                self::linhaForm($p, [['Nome:', mb_strtoupper(Roteiro::nomeComprador($r, (string)$c['nome'])), 1]], $x, $w);
                if ($pj) {
                    self::linhaForm($p, [['CNPJ:', Roteiro::fmtDoc((string)($r['C1'] ?? '')), 1], ['Representante:', mb_strtoupper((string)($r['J3'] ?? '')), 1.4], ['CPF:', Roteiro::fmtDoc((string)($r['J4'] ?? '')), 0.9]], $x, $w);
                    self::linhaForm($p, [['E-mail:', (string)($r['C14'] ?? ''), 1.6], ['Celular:', Roteiro::fmtFone((string)($r['C13'] ?? '')), 1]], $x, $w);
                } else {
                    self::linhaForm($p, [['CPF:', Roteiro::fmtDoc((string)($r['C1'] ?? '')), 1], ['Nacionalidade:', mb_strtoupper(($r['C5'] ?? '') === 'outra' ? (string)($r['C5_qual'] ?? '') : 'Brasileira'), 1.1]], $x, $w);
                    self::linhaForm($p, [['Profissão:', mb_strtoupper((string)($r['C10'] ?? '')), 1.3], ['Renda bruta:', Roteiro::brl($r['C12'] ?? ''), 0.9], ['Celular:', Roteiro::fmtFone((string)($r['C13'] ?? '')), 0.9]], $x, $w);
                    self::linhaForm($p, [['E-mail:', (string)($r['C14'] ?? ''), 1.6], ['Nascimento:', Roteiro::dataBr((string)($r['C3'] ?? '')), 0.8]], $x, $w);
                    self::linhaForm($p, [['Estado civil:', mb_strtoupper(self::rot('C6', $r['C6'] ?? '')), 1], ['Regime:', mb_strtoupper(($r['C6'] ?? '') === 'casado' ? self::rot('C7', $r['C7'] ?? '') : ''), 1.5]], $x, $w);
                }
                self::linhaForm($p, [['Endereço:', mb_strtoupper(self::endereco($r)), 1.7], ['Bairro:', mb_strtoupper((string)($r['C15_bairro'] ?? '')), 1]], $x, $w);
                self::linhaForm($p, [['Cidade:', mb_strtoupper((string)($r['C15_cidade'] ?? '')), 1.3], ['Estado:', mb_strtoupper((string)($r['C15_uf'] ?? '')), 0.5], ['CEP:', self::rot('C15', $r['C15'] ?? ''), 0.8]], $x, $w);
            }, $pj ? 5 : 7);
        }
        $v = (array)($d['V1'] ?? []);
        self::bloco($p, 'VENDEDOR', function ($x, $w) use ($p, $v) {
            self::linhaForm($p, [['Nome:', mb_strtoupper((string)($v['nome'] ?? '')), 1.8], ['CPF/CNPJ:', Roteiro::fmtDoc((string)($v['cnpj'] ?? '')), 1]], $x, $w);
            self::linhaForm($p, [['E-mail:', (string)($v['email'] ?? ''), 1.8], ['Celular:', Roteiro::fmtFone((string)($v['celular'] ?? '')), 1]], $x, $w);
            self::linhaForm($p, [['Endereço:', mb_strtoupper(trim((string)($v['endereco'] ?? '') . ((string)($v['numero'] ?? '') !== '' ? ', ' . $v['numero'] : ''))), 1.8], ['Bairro:', mb_strtoupper((string)($v['bairro'] ?? '')), 1]], $x, $w);
            self::linhaForm($p, [['Cidade:', mb_strtoupper((string)($v['cidade'] ?? '')), 1.3], ['Estado:', mb_strtoupper((string)($v['uf'] ?? '')), 0.5], ['CEP:', preg_replace('/(\d{5})(\d{3})/', '$1-$2', (string)($v['cep'] ?? '')), 0.8]], $x, $w);
        }, 4);
        $im = (array)($d['V2'] ?? []); $v3 = (array)($d['V3'] ?? []);
        self::bloco($p, 'DADOS DO IMÓVEL', function ($x, $w) use ($p, $proc, $d, $im, $v3) {
            self::linhaForm($p, [['Imóvel:', mb_strtoupper(trim($proc['obra'] . ($proc['unidade'] !== '' ? ' — UNIDADE ' . $proc['unidade'] : '')) . ' (' . (Roteiro::TIPOS_IMOVEL[$d['A3'] ?? ''] ?? '') . ', ' . (Roteiro::SITUACOES[$d['A4'] ?? ''] ?? '') . ')'), 1]], $x, $w);
            self::linhaForm($p, [['Endereço:', mb_strtoupper(trim(($im['rua'] ?? '') . ' ' . ($im['numero'] ?? ''))), 1]], $x, $w);
            self::linhaForm($p, [['Bairro:', mb_strtoupper((string)($im['bairro'] ?? '')), 1.2], ['Cidade:', mb_strtoupper((string)($im['cidade'] ?? '')), 1], ['CEP:', preg_replace('/(\d{5})(\d{3})/', '$1-$2', (string)($im['cep'] ?? '')), 0.8]], $x, $w);
            if (array_filter($v3)) self::linhaForm($p, [['IPTU:', (string)($v3['iptu'] ?? ''), 1], ['Matrícula:', (string)($v3['matricula'] ?? ''), 1], ['Cartório:', (string)($v3['cartorio'] ?? ''), 1.2]], $x, $w);
        }, 4);

        $linhas = [];
        foreach (Roteiro::linhasParcelas($d) as $l) $linhas[] = [str_pad((string)$l['qtd'], 2, '0', STR_PAD_LEFT), number_format($l['valor'], 2, ',', '.'), number_format($l['total'], 2, ',', '.'), Roteiro::dataBr($l['venc']), $l['obs']];
        $p->garantir(min(15 * (count($linhas) + 3), 140));    // tabela longa pode começar aqui e seguir na outra página
        self::tabela($p, [['PARCELA', 0.7, 'C'], ['PARCELA (R$)', 1.1, 'D'], ['TOTAL (R$)', 1.1, 'D'], ['VENCIMENTO', 1, 'C'], ['OBSERVAÇÃO', 1.9, 'C']], $linhas);
        $total = (float)($d['V4'] ?? 0); $doc = ($d['V5'] ?? '') === 'sim' ? (float)($d['V5_valor'] ?? 0) : 0;
        self::linhaForm($p, [['TOTAL: ' . Roteiro::brl($total) . ($doc > 0 ? ' (SENDO ' . Roteiro::brl($doc) . ' PARA DOCUMENTAÇÃO)' : ''), '', 1]], $p->margemEsq, $p->larguraUtil());
        $forma = Roteiro::FORMAS_ARRAS[$d['V7_forma'] ?? ''] ?? '';
        if (($d['V7_forma'] ?? '') === 'cartao' && (int)($d['V7_cartao_x'] ?? 0) > 0) $forma .= ' em ' . (int)$d['V7_cartao_x'] . 'x (' . Roteiro::brl($d['V7_cartao_juros'] ?? '') . ' com juros)';
        self::linhaForm($p, [['CORRETOR:', mb_strtoupper((string)($d['A7']['corretor1']['nome'] ?? $proc['criado_nome'] ?? '')), 1.6], ['Sinal pago por:', $forma, 1.5], ['CRECI:', '', 0.6]], $p->margemEsq, $p->larguraUtil());
        if (Roteiro::correcaoTexto($d) !== '') self::linhaForm($p, [['CORREÇÃO DAS PARCELAS:', Roteiro::correcaoTexto($d), 1]], $p->margemEsq, $p->larguraUtil());
        if (trim((string)($d['obs'] ?? '')) !== '') { $p->espaco(4); self::par($p, 'Observações: ' . $d['obs']); }
        $p->espaco(8);

        self::par($p, '1. A validade do presente documento resta condicionada a aceitação expressa de ambas as partes, sendo, portanto, imprescindível a assinatura de todos os envolvidos ao final desta, assim como a apresentação das certidões negativas das partes e seus respectivos cônjuges.');
        self::par($p, '2. As partes declaram que a descrição do imóvel constante na presente é meramente enunciativa, sendo a compra e venda realizada nesta de caráter “ad corpus”.');
        self::par($p, '3. As partes autorizam desde já a imobiliária a qual veio a lhes aproximar, a reter em seu poder a NP/Cheque, no valor de R$ 5.000,00 (Cinco mil reais), dada a título de Arras, a qual perdurará até a celebração do contrato principal.', 8.6, true);
        self::par($p, '4. Ocorrendo escorreitamente o firmar e consolidar do Instrumento Particular de Compra e Venda do imóvel, o valor dado como Arras Penitenciais, poderá ser deduzido do valor total final contratado pelo imóvel.');
        self::par($p, '5. Ocorrendo desistência por uma das partes nesta transação, fica desde já ajustado que a imobiliária poderá repassar a NP/Cheque para a parte inocente.');
        $ciente = array_filter(array_map(fn($c) => ($c['resp']['X_cl6'] ?? '') === 'sim' ? Roteiro::nomeComprador($c['resp'], (string)$c['nome']) . ' em ' . date('d/m/Y H:i', strtotime((string)($c['concluido_em'] ?? 'now'))) : null, $comps));
        self::par($p, '6. As partes contratantes possuem ciência e anuem que havendo arrependimento por qualquer das partes, estas não poderão exigir da imobiliária intermediadora do presente negócio, o valor dado a título de arras, bem como quaisquer tipos de indenizações ou compensações, pois não cabe a ela a execução do citado negócio jurídico entabulado. A imobiliária presta mero serviço de aproximação das partes interessadas, sendo devido o recebimento de honorários, independentemente de sua efetivação, nos termos do art. 725 do Código Civil.'
            . ($ciente ? ' Ciência específica registrada no portal: ' . implode('; ', $ciente) . '.' : ' Assinatura específica: ______________________________'));
        self::par($p, '7. A parte vendedora, se compromete neste ato a apresentar todos os documentos inerentes ao imóvel transacionado de sua propriedade, incluindo matrícula, certidões, negativas, projetos, plantas e mesmo obter quaisquer assinaturas necessárias à viabilizar o negócio e estabelecer segurança legal e jurídica aos compradores.');
        self::par($p, '8. Os dados do proponente principal no anexo fazem parte desta proposta e as informações fornecidas pelo comprador são de sua inteira responsabilidade para a aprovação do crédito imobiliário.');
        $sim = []; $nao = [];
        foreach ($comps as $c) { $n = Roteiro::nomeComprador($c['resp'], (string)$c['nome']); if (($c['resp']['X_cl9'] ?? '') === 'sim') $sim[] = $n; elseif (($c['resp']['X_cl9'] ?? '') === 'nao') $nao[] = $n; }
        $cl9 = '9. O(s) COMPRADOR(ES)' . ($sim && $nao ? ' ' . implode(' e ', $sim) : '') . ', ' . ($sim || !$nao ? 'autorizam' : 'NÃO AUTORIZAM') . ' à IMOBILIÁRIA CAMARGO – CRECI 4996 J, devidamente inscrito no CNPJ 28.987.418/0001-53, à vincular as fotos/imagens retiradas durante os atendimentos, em suas redes sociais – Facebook, Instagram, WhatsApp, entre outras – sem nenhum tipo de cobrança, e livre de qualquer ônus e em caráter definitivo.';
        if ($sim && $nao) $cl9 .= ' ' . implode(' e ', $nao) . ' NÃO AUTORIZA(M) o uso de sua imagem.';
        if (!$sim && !$nao) $cl9 .= ' Assinatura específica: ______________________________';
        self::par($p, $cl9, 8.6, true);
        if ($exp = Roteiro::correcaoExplica($d)) {
            $ja = array_filter(array_map(fn($c) => ($c['resp']['X_corr'] ?? '') === Roteiro::correcaoTexto($d) ? Roteiro::nomeComprador($c['resp'], (string)$c['nome']) . (!empty($c['resp']['X_corr_em']) ? ' em ' . date('d/m/Y H:i', strtotime((string)$c['resp']['X_corr_em'])) : '') : null, $comps));
            self::par($p, '10. CORREÇÃO DAS PARCELAS — ' . implode(' ', $exp) . ' O(s) COMPRADOR(ES) declara(m) que o corretor explicou como funciona ' . (count($exp) > 1 ? 'o CUB e o seguro de obra' : (($d['correcao'] ?? '') === 'seguro' ? 'o seguro de obra' : 'o CUB')) . ' e que compreendeu(ram) a explicação.' . ($ja ? ' Ciência registrada no portal: ' . implode('; ', $ja) . '.' : ''), 8.6, true);
        }
        self::par($p, 'A presente Proposta de Compra e Venda substitui qualquer negociação ou acerto que possa ter ocorrido entre as partes, portanto, qualquer alteração ou aditamento aos seus termos só terão validade se forem realizados por escrito.');
        self::par($p, 'Na falta de cumprimento, ou desistência do(a) comprador(a), o(a) mesmo(a) perderá os valores pagos a título de sinal de negócio e princípio de pagamento – ARRAS PENITENCIAIS.');
        self::par($p, 'As partes declaram que conferiram todos os itens e observações apontadas no presente instrumento, razão pela qual firmam suas assinaturas sem ressalvas ou restrições, pois a mesma representa exatamente o desejo das partes das quais firmam a negociação.');
        $p->espaco(4); $p->linha('Joinville, ' . Roteiro::dataExtenso() . '.', self::N, 9, 'D');

        $ass = [];
        foreach ($comps as $c) $ass[] = ['Comprador(a): ' . Roteiro::nomeComprador($c['resp'], (string)$c['nome']), 'CPF/CNPJ ' . Roteiro::fmtDoc((string)($c['resp']['C1'] ?? ''))];
        $ass[] = ['Vendedor: ' . (string)($v['nome'] ?? ''), 'CPF/CNPJ ' . Roteiro::fmtDoc((string)($v['cnpj'] ?? ''))];
        $ass[] = ['Corretor: ' . (string)($d['A7']['corretor1']['nome'] ?? $proc['criado_nome'] ?? ''), 'CRECI'];
        self::assinaturas($p, $ass);
        return self::$alvo ? '' : $p->bytes();
    }

    /* --------------------------------------------------------- pré-análise */
    public static function preAnalise(array $proc, array $c): string
    {
        self::$doc = 'pre_analise';
        $d = $proc['dados']; $r = $c['resp']; $p = self::novo();
        $nome = Roteiro::nomeComprador($r, (string)$c['nome']);
        self::cabecalho($p, 'FICHA DE PRÉ-ANÁLISE DE CRÉDITO', '', empty($c['concluido_em']));   // não cita a obra: vale para qualquer imóvel (acompanha o cliente na troca de imóvel)
        $x = $p->margemEsq; $w = $p->larguraUtil();
        self::linhaForm($p, [['Comprador:', mb_strtoupper($nome), 1.8], ['CPF:', Roteiro::fmtDoc((string)($r['C1'] ?? '')), 1]], $x, $w);
        self::linhaForm($p, [['Estado civil:', self::rot('C6', $r['C6'] ?? ''), 1], ['Regime de casamento:', ($r['C6'] ?? '') === 'casado' ? self::rot('C7', $r['C7'] ?? '') : '—', 1.4]], $x, $w);
        self::linhaForm($p, [['Trabalho:', self::rot('C11', $r['C11'] ?? ''), 1.2], ['Renda bruta:', Roteiro::brl($r['C12'] ?? ''), 1], ['Dependentes:', ($r['C17'] ?? '') === 'sim' ? (string)($r['C17_qtd'] ?? '') : 'Não', 0.8]], $x, $w);
        $p->espaco(3);
        $p->linha('* Em caso de regime especial de casamento é necessário ter escritura de pacto antenupcial averbada no Registro de Imóveis.', self::N, 7.5);
        $p->espaco(6);

        $parc = fn(string $id) => ($r[$id] ?? '') === 'sim' ? trim(Roteiro::brl($r[$id . '_parcela'] ?? '') . ' por mês, faltam ' . ($r[$id . '_faltam'] ?? '?') . ' parcelas') : '';
        $val = fn(string $id) => ($r[$id] ?? '') === 'sim' ? Roteiro::brl($r[$id . '_valor'] ?? '') . ' por mês' : '';
        $sn = fn(string $id) => ['sim' => 'Sim', 'nao' => 'Não', 'naosei' => 'Não sei', 'futuro' => 'Vai declarar'][$r[$id] ?? ''] ?? '—';
        $linhas = [
            ['Financiamento de veículo', $sn('P1'), $parc('P1')],
            ['Financiamento de imóvel', $sn('P2'), $parc('P2')],
            ['Empréstimo pessoal ou consignado', $sn('P3'), $parc('P3')],
            ['Possui imóvel registrado no nome', $sn('P4'), ($r['P4'] ?? '') === 'sim' ? 'Cidade: ' . ($r['P4_cidade'] ?? '') : ''],
            ['Mora de aluguel', $sn('P5'), $val('P5')],
            ['FIES (financiamento estudantil)', $sn('P6'), $parc('P6')],
            ['Paga pensão alimentícia', $sn('P7'), $val('P7')],
            ['Possui ConstruCard', $sn('P8'), $parc('P8')],
            ['Já foi beneficiado pelo MCMV ou PCVA', $sn('P9'), ''],
            ['Possui conta corrente', $sn('P10'), ($r['P10'] ?? '') === 'sim' ? 'Banco: ' . ($r['P10_banco'] ?? '') : ''],
            ['Possui cartão de crédito', $sn('P11'), ($r['P11'] ?? '') === 'sim' ? 'Banco: ' . ($r['P11_banco'] ?? '') . (($r['P11_limite'] ?? '') !== '' ? ' — limite ' . Roteiro::brl($r['P11_limite']) : '') : ''],
            ['Declara Imposto de Renda', $sn('P12'), ($r['P12'] ?? '') === 'sim' ? 'Anexar a declaração e o recibo' : (($r['P12'] ?? '') === 'futuro' ? 'Assina o termo de ciência de IR' : '')],
            ['Restrição cadastral (SPC/Serasa/CONRES)', $sn('P13'), ($r['P13'] ?? '') === 'sim' ? (($r['P13_quitou'] ?? '') === 'sim' ? 'Já quitou — anexar o comprovante' : 'Assina o termo de quitação') : ''],
            ['Mais de 36 meses (3 anos) de registro na CTPS', $sn('P14'), ''],
            ['Forma de renda para o financiamento', self::rot('P15', $r['P15'] ?? ''), ''],
            ['Escolaridade', self::rot('P16', $r['P16'] ?? ''), ['completo' => 'Completo', 'incompleto' => 'Incompleto'][$r['P16_situacao'] ?? ''] ?? ''],
        ];
        $p->linha('COMPROMETIMENTOS FINANCEIROS E PERFIL', self::B, 9); $p->espaco(2);
        self::tabela($p, [['Pergunta', 2.2, 'E'], ['Resposta', 1.45, 'E'], ['Detalhe', 1.9, 'E']], $linhas);
        $p->espaco(8);
        $doc = (float)($d['V5_valor'] ?? 0);
        if ($doc > 0) self::par($p, 'Custas de documentação: ' . (($d['V6'] ?? '') === 'construtor'
            ? 'as custas de documentação do imóvel, de ' . Roteiro::brl($doc) . ', serão pagas pelo construtor.'
            : 'possuirei o valor de ' . Roteiro::brl($doc) . ' para as custas de documentação do imóvel, até o dia do financiamento bancário.')
            . ' Esse valor pode ter reajuste, para mais ou para menos, de acordo com o ITBI, o FRJ e o valor financiado pela instituição financeira.' . (($r['X_custas'] ?? '') === 'sim' ? ' (Ciência registrada no portal.)' : ''), 9);
        self::par($p, 'Eu, ' . mb_strtoupper($nome) . ', tenho ciência de todos os detalhes acima citados sobre o processo de aprovação do financiamento e afirmo que a presente ficha foi preenchida de forma idônea e correta, visto que informações incorretas poderão gerar dificuldades na aprovação de crédito e serão devidamente verificadas pela construtora e pelo órgão credenciado.', 9);
        if (!empty($c['concluido_em'])) $p->linha('Preenchida ' . (!empty($c['digitado_por']) ? 'pelo corretor, com o cliente, ' : 'pelo próprio cliente ') . 'em ' . date('d/m/Y \à\s H:i', strtotime((string)$c['concluido_em'])) . '.', self::N, 7.5);
        $p->espaco(4); $p->linha('Joinville, ' . Roteiro::dataExtenso() . '.', self::N, 9, 'D');
        $ass = [['Comprador(a): ' . $nome, 'CPF ' . Roteiro::fmtDoc((string)($r['C1'] ?? ''))], ['Corretor: ' . (string)($d['A7']['corretor1']['nome'] ?? $proc['criado_nome'] ?? ''), 'CRECI']];
        self::assinaturas($p, $ass);
        return self::$alvo ? '' : $p->bytes();
    }

    /* ------------------------------------------------------ ficha de visita */
    public static function fichaVisita(array $proc, array $comps): string
    {
        self::$doc = 'ficha_visita';
        $d = $proc['dados']; $p = self::novo(); $vis = Roteiro::visitas($d);
        $corretor = (string)($d['A7']['corretor1']['nome'] ?? $proc['criado_nome'] ?? '');
        self::cabecalho($p, 'FICHA DE ATENDIMENTO E VISITA', 'Processo nº ' . $proc['id'], !$vis);
        foreach ($comps as $i => $c) {
            $r = $c['resp']; $pj = strlen((string)($r['C1'] ?? '')) === 14;
            self::bloco($p, count($comps) > 1 ? 'CLIENTE ' . ($i + 1) : 'CLIENTE', function ($x, $w) use ($p, $r, $c, $pj) {
                self::linhaForm($p, [['Nome:', mb_strtoupper(Roteiro::nomeComprador($r, (string)$c['nome'])), 1.8], [$pj ? 'CNPJ:' : 'CPF:', Roteiro::fmtDoc((string)($r['C1'] ?? '')), 1]], $x, $w);
                self::linhaForm($p, [['E-mail:', (string)($r['C14'] ?? ''), 1.8], ['Celular:', Roteiro::fmtFone((string)($r['C13'] ?? $c['celular'] ?? '')), 1]], $x, $w);
            }, 2);
        }
        self::linhaForm($p, [['Corretor(a) que atendeu:', mb_strtoupper($corretor), 1.6], ['CRECI:', '', 0.6]], $p->margemEsq, $p->larguraUtil());
        $p->espaco(8);
        $p->linha('IMÓVEIS APRESENTADOS', self::B, 9); $p->espaco(2);
        $linhas = array_map(fn($v) => [(string)($v['cod'] ?? ''), mb_strtoupper((string)($v['desc'] ?? '')), Roteiro::atendimento($v), Roteiro::dataBr((string)($v['data'] ?? ''))], $vis);
        self::tabela($p, [['CÓD.', 0.5, 'C'], ['IMÓVEL', 2.6, 'E'], ['COMO FOI APRESENTADO', 2.5, 'E'], ['DATA', 0.8, 'C']], $linhas ?: [['', '', '', '']], 8);
        $temProjeto = (bool)array_filter($vis, fn($v) => in_array($v['tipo'] ?? '', ['projeto', 'terreno'], true));
        $p->espaco(10);
        $pl = count($comps) > 1;
        self::par($p, ($pl ? 'Declaramos que fomos atendidos' : 'Declaro que fui atendido(a)') . ' pela IMOBILIÁRIA CAMARGO – CRECI 4996 J, inscrita no CNPJ 28.987.418/0001-53, por meio do(a) corretor(a) ' . mb_strtoupper($corretor) . ', que ' . ($pl ? 'nos' : 'me') . ' apresentou o(s) imóvel(is) relacionado(s) acima, na forma e na data indicadas em cada linha, e prestou as informações sobre ele(s).', 9.5);
        if ($temProjeto) self::par($p, ($pl ? 'Estamos cientes' : 'Estou ciente') . ' de que o imóvel apresentado por projeto ou em visita ao terreno ou à obra ainda está em construção ou será construído, e de que plantas, imagens e vídeos são ilustrativos: valem as características do memorial descritivo e do contrato.', 9.5);
        self::par($p, ($pl ? 'Estamos cientes' : 'Estou ciente') . ' de que, vindo a adquirir qualquer dos imóveis apresentados, a negociação será feita por intermédio da Imobiliária Camargo, a quem são devidos os honorários de corretagem pela aproximação das partes, nos termos dos arts. 725 e 727 do Código Civil.', 9.5);
        $conf = array_filter(array_map(fn($c) => ($c['resp']['X_visita'] ?? '') === 'sim' ? Roteiro::nomeComprador($c['resp'], (string)$c['nome']) . (!empty($c['resp']['X_visita_em']) ? ' em ' . date('d/m/Y H:i', strtotime((string)$c['resp']['X_visita_em'])) : '') : null, $comps));
        if ($conf) $p->linha('Atendimento confirmado no portal por: ' . implode('; ', $conf) . '.', self::N, 7.5);
        $p->espaco(4); $p->linha('Joinville, ' . Roteiro::dataExtenso() . '.', self::N, 9, 'D');
        $ass = [];
        foreach ($comps as $c) $ass[] = ['Cliente: ' . Roteiro::nomeComprador($c['resp'], (string)$c['nome']), 'CPF/CNPJ ' . Roteiro::fmtDoc((string)($c['resp']['C1'] ?? ''))];
        $ass[] = ['Corretor: ' . $corretor, 'CRECI'];
        self::assinaturas($p, $ass);
        return self::$alvo ? '' : $p->bytes();
    }

    /**
     * Um PDF só com a proposta, a pré-análise dos compradores em $preIds e a ficha de visita:
     * é o que vai para a ZapSign, para o cliente assinar tudo de uma vez.
     */
    public static function pacote(array $proc, array $comps, array $preIds, bool $comFicha, bool $rascunho): string
    {
        self::$alvo = new Pdf(); self::$alvoUsado = false;
        try {
            self::proposta($proc, $comps, $rascunho);
            foreach ($comps as $c) if (in_array((int)$c['id'], $preIds, true)) self::preAnalise($proc, $c);
            if ($comFicha) self::fichaVisita($proc, $comps);
            return self::$alvo->bytes();
        } finally { self::$alvo = null; self::$alvoUsado = false; }
    }

    /* ----------------------------------------------------------- protocolo */
    public static function protocolo(array $proc, array $comps, bool $rascunho): string
    {
        self::$doc = 'protocolo';
        $d = $proc['dados']; $R = (array)($d['R'] ?? []); $im = (array)($d['V2'] ?? []); $p = self::novo();
        self::cabecalho($p, 'PROTOCOLO DE PEDIDO DE CONTRATO', 'Processo nº ' . $proc['id'], $rascunho);
        $x = $p->margemEsq; $w = $p->larguraUtil(); $a = 17; $t = 9;
        $nomes = implode(' e ', array_map(fn($c) => Roteiro::nomeComprador($c['resp'], (string)$c['nome']), $comps));
        $marca = fn(array $ops, string $v) => implode('   ', array_map(fn($k, $r) => '(' . ($k === $v ? ' X ' : '   ') . ') ' . mb_strtoupper($r), array_keys($ops), $ops));
        $n = fn(string $k) => ($R[$k] ?? '') === '' ? '—' : str_pad((string)$R[$k], 2, '0', STR_PAD_LEFT);
        self::linhaForm($p, [['Comprador(es):', $nomes, 1]], $x, $w, $a, $t);
        self::linhaForm($p, [['Vendedor:', (string)($d['V1']['nome'] ?? ''), 1]], $x, $w, $a, $t);
        self::linhaForm($p, [['Proposta digitalizada (todos os dados):', '( X ) anexo', 1], ['RG e CPF:', '( X ) anexo', 0.7]], $x, $w, $a, $t);
        self::linhaForm($p, [['Documentos do imóvel:', 'CÓDIGO Nº ' . ($R['cod'] ?? ''), 1], ['Documentos do construtor:', 'CÓDIGO Nº ' . ($R['cod'] ?? ''), 1]], $x, $w, $a, $t);
        self::linhaForm($p, [['TIPO DE CONTRATO:', $marca(['pre' => 'Pré-contrato', 'planta' => 'Padrão planta', 'pronto' => 'Padrão pronto', 'minuta' => 'Minuta do construtor'], (string)($R['contrato'] ?? '')), 1]], $x, $w, $a, 8);
        if (($R['contrato'] ?? '') === 'minuta') self::linhaForm($p, [['Minuta do construtor:', (string)($R['minuta'] ?? ''), 1]], $x, $w, $a, $t);
        self::linhaForm($p, [['Obra:', $proc['obra'], 1.6], ['Unidade:', $proc['unidade'], 0.6]], $x, $w, $a, $t);
        self::linhaForm($p, [['Endereço:', trim(($im['rua'] ?? '') . ' ' . ($im['numero'] ?? '')), 1.6], ['Bairro:', (string)($im['bairro'] ?? ''), 1]], $x, $w, $a, $t);
        self::linhaForm($p, [['TIPO:', $marca(Roteiro::TIPOS_IMOVEL, (string)($d['A3'] ?? '')), 1.7], ['Situação:', Roteiro::SITUACOES[$d['A4'] ?? ''] ?? '', 0.7]], $x, $w, $a, 8);
        self::linhaForm($p, [['Metragem:', ($R['m2'] ?? '') === '' ? '' : number_format((float)$R['m2'], 2, ',', '.') . ' m2', 0.9], ['Vagas:', $n('vagas'), 0.6], ['Prazo de entrega:', Roteiro::mesAno((string)($R['entrega'] ?? '')), 1.3]], $x, $w, $a, $t);
        self::linhaForm($p, [['Cozinha:', $n('cozinha'), 1], ['Lavabo:', $n('lavabo'), 1], ['Sala:', $n('sala'), 1], ['Quartos:', $n('quartos'), 1], ['Suíte:', ['sim' => 'Sim', 'nao' => 'Não'][$R['suite'] ?? ''] ?? '—', 1], ['Banheiro social:', $n('banheiro'), 1.4]], $x, $w, $a, $t);
        self::linhaForm($p, [['Outros ambientes:', (string)($R['outros'] ?? ''), 1]], $x, $w, $a, $t);
        self::linhaForm($p, [['PAREDES:', $marca(Roteiro::PAREDES, (string)($R['paredes'] ?? '')), 1]], $x, $w, $a, 8);
        self::linhaForm($p, [['PRIMEIRO PISO:', $marca(Roteiro::PISOS, (string)($R['piso1'] ?? '')), 1]], $x, $w, $a, 8);
        self::linhaForm($p, [['SEGUNDO PISO:', ($R['piso2'] ?? '') === 'nao' ? 'NÃO TEM' : $marca(Roteiro::PISOS, (string)($R['piso2'] ?? '')), 1]], $x, $w, $a, 8);
        self::linhaForm($p, [['REBAIXO EM GESSO:', $marca(Roteiro::REBAIXO, (string)($R['rebaixo'] ?? '')), 1]], $x, $w, $a, 8);
        $pct = ($R['comissao_pct'] ?? '') === '' ? '' : rtrim(rtrim(number_format((float)$R['comissao_pct'], 2, ',', '.'), '0'), ',') . '% de ' . Roteiro::brl($R['comissao_base'] ?? '');
        $valor = ($R['comissao_pct'] ?? '') !== '' && ($R['comissao_base'] ?? '') !== '' ? Roteiro::brl((float)$R['comissao_pct'] / 100 * (float)$R['comissao_base']) : '';
        self::linhaForm($p, [['Comissão:', $pct, 1.2], ['Valor:', $valor, 0.8]], $x, $w, $a, $t);
        self::linhaForm($p, [['Forma de recebimento:', (Roteiro::RECEBIMENTO[$R['recebimento'] ?? ''] ?? '') . (($R['recebimento'] ?? '') === 'outro' ? ': ' . ($R['recebimento_outro'] ?? '') : ''), 1]], $x, $w, $a, $t);
        self::linhaForm($p, [['Correção das parcelas:', Roteiro::correcaoTexto($d), 1]], $x, $w, $a, $t);
        $eq = (array)($d['A7'] ?? []);
        self::linhaForm($p, [['Corretor:', (string)($eq['corretor1']['nome'] ?? ''), 1], ['Captador:', (string)($eq['captador']['nome'] ?? ''), 1]], $x, $w, $a, $t);
        $ec = (string)($R['entrega_contrato'] ?? ''); $dt = $ec !== '' ? DateTime::createFromFormat('Y-m-d\TH:i', $ec) : null;
        self::linhaForm($p, [['Data e horário da ENTREGA:', $dt ? $dt->format('d/m/Y H:i') . 'h' : '', 1]], $x, $w, $a, $t);
        if (trim((string)($R['obs'] ?? '')) !== '') { $p->espaco(5); self::par($p, 'Observações: ' . $R['obs'], 9); }
        $p->espaco(4);
        self::par($p, 'Este é o horário em que o contrato será enviado por e-mail. Programar uns 30 minutos antes da ASSINATURA no cartório.', 8.5);
        self::assinaturas($p, [['CAPTADOR', (string)($eq['captador']['nome'] ?? '')], ['CORRETOR', (string)($eq['corretor1']['nome'] ?? '')], ['COORDENADOR', (string)($eq['coordenador']['nome'] ?? '')]], 3);
        return self::$alvo ? '' : $p->bytes();
    }

    /* -------------------------------------------------------------- termos */
    private static function termo(string $titulo, array $paragrafos, string $nome, string $cpf): string
    {
        $p = self::novo(); $p->margemEsq = 62; $p->margemDir = 62;
        self::cabecalho($p, $titulo);
        $p->espaco(26);
        foreach ($paragrafos as $par) { $p->paragrafo($par, 11.5, 1.6); $p->espaco(12); }
        $p->espaco(6); $p->linha('Joinville, ' . Roteiro::dataExtenso() . '.', self::N, 11.5); $p->espaco(8); $p->linha('Sem mais,', self::N, 11.5);
        self::assinaturas($p, [['NOME: ' . $nome, 'CPF: ' . $cpf]], 1);
        return self::$alvo ? '' : $p->bytes();
    }

    public static function termoQuitacao(array $proc, array $c): string
    {
        self::$doc = 'termo_quitacao';
        $r = $c['resp']; $nome = mb_strtoupper(Roteiro::nomeComprador($r, (string)$c['nome'])); $cpf = Roteiro::fmtDoc((string)($r['C1'] ?? ''));
        return self::termo('TERMO DE QUITAÇÃO DE RESTRIÇÃO', [[
            ['Eu, ', false], [$nome, true], [', devidamente inscrito(a) no CPF sob nº ', false], [$cpf, true],
            [', declaro para os devidos fins que me comprometo a quitar todas as restrições atuais constantes em meu nome, nos órgãos SPC e SERASA, em até 30 dias da assinatura do Contrato de Compra e Venda, para estar de acordo com o financiamento habitacional referente ao contrato de compra e venda de imóvel.', false],
        ]], $nome, $cpf);
    }

    public static function termoIr(array $proc, array $c): string
    {
        self::$doc = 'termo_ir';
        $r = $c['resp']; $nome = mb_strtoupper(Roteiro::nomeComprador($r, (string)$c['nome'])); $cpf = Roteiro::fmtDoc((string)($r['C1'] ?? ''));
        $ym = (string)($proc['dados']['termo_ir'][(int)$c['id']] ?? '');
        $periodo = $ym !== '' ? Roteiro::mesAno($ym) : '____________/______';
        $forma = in_array($r['C11'] ?? '', ['autonomo', 'empresario'], true) ? ', que desenvolvo de forma autônoma,' : '';
        return self::termo('TERMO DE CIÊNCIA — DECLARAÇÃO DE IMPOSTO DE RENDA', [
            [['Eu, ', false], [$nome, true], [', devidamente inscrito(a) no CPF sob nº ', false], [$cpf, true],
             [', declaro para os devidos fins que me comprometo a regularizar minha renda' . $forma . ' com valor de ', false], [Roteiro::brl($r['C12'] ?? '') ?: 'R$ __________', true],
             [', no período de ', false], [$periodo, true], [', referente aos serviços prestados no ano anterior.', false]],
            [['Fico ciente que:', false]],
            [['a) Deverei movimentar os valores pertinentes a essa renda em minha CONTA CORRENTE, preferencialmente no banco em que irei fazer o financiamento habitacional, sendo indicado que seja feito pelo período de 1 ano antes do financiamento;', false]],
            [['b) Os valores gerados pela declaração de Imposto de Renda (DARFs e contador) são de responsabilidade individual e deverão ser quitados pelo CLIENTE.', false]],
        ], $nome, $cpf);
    }

    /* ------------------------------------------------------------ capa CPV */
    public static function capa(array $proc, array $comps, array $docs): string
    {
        self::$doc = 'capa';
        $d = $proc['dados']; $eq = (array)($d['A7'] ?? []); $R = (array)($d['R'] ?? []); $p = self::novo();
        self::cabecalho($p, 'CPV — CONTROLE PROCESSO DE VENDA', 'Processo nº ' . $proc['id']);
        $x = $p->margemEsq; $w = $p->larguraUtil(); $a = 16; $t = 8.8;
        $marca = fn(array $ops, string $v) => implode('   ', array_map(fn($k, $r) => '(' . ($k === $v ? ' X ' : '   ') . ') ' . mb_strtoupper($r), array_keys($ops), $ops));
        $nomes = implode(' e ', array_map(fn($c) => Roteiro::nomeComprador($c['resp'], (string)$c['nome']), $comps));
        self::linhaForm($p, [['TIPO:', $marca(Roteiro::PAGAMENTOS, (string)$proc['pagamento']), 1]], $x, $w, $a, 8.2);
        self::linhaForm($p, [['COMPRADOR:', mb_strtoupper($nomes), 1]], $x, $w, $a, $t);
        self::linhaForm($p, [['VENDEDOR:', mb_strtoupper((string)($d['V1']['nome'] ?? '')), 1.7], ['CÓD:', (string)($R['cod'] ?? ''), 0.5], ['UNIDADE:', $proc['unidade'], 0.6]], $x, $w, $a, $t);
        self::linhaForm($p, [['OBRA/BAIRRO:', mb_strtoupper(trim($proc['obra'] . ' / ' . ($d['V2']['bairro'] ?? ''), ' /')), 1]], $x, $w, $a, $t);
        self::linhaForm($p, [['CORRETOR (01):', (string)($eq['corretor1']['nome'] ?? ''), 1], ['CORRETOR (02):', (string)($eq['corretor2']['nome'] ?? ''), 1]], $x, $w, $a, $t);
        self::linhaForm($p, [['CAPTADOR:', (string)($eq['captador']['nome'] ?? ''), 1], ['COORDENADOR:', (string)($eq['coordenador']['nome'] ?? ''), 1]], $x, $w, $a, $t);
        self::linhaForm($p, [['PRÉ-VENDA:', (string)($eq['prevenda']['nome'] ?? ''), 1], ['DIRETORES:', implode(' / ', array_filter([(string)($eq['diretor1']['nome'] ?? ''), (string)($eq['diretor2']['nome'] ?? '')])), 1.6]], $x, $w, $a, $t);
        self::linhaForm($p, [[$marca(Roteiro::TIPOS_IMOVEL, (string)($d['A3'] ?? '')), '', 1.4], [$marca(Roteiro::SITUACOES, (string)($d['A4'] ?? '')), '', 1]], $x, $w, $a, 7.6);
        self::linhaForm($p, [['CARRO EM NEGOCIAÇÃO:', ($d['A8'] ?? '') === 'sim' ? 'SIM — revenda: ' . ($d['A8_revenda'] ?? '') : 'NÃO', 1.4], ['DATA:', date('d/m/Y', strtotime((string)$proc['criado_em'])), 0.6]], $x, $w, $a, $t);
        $p->espaco(10);

        // um item por linha, uma coluna de marcação por comprador
        $cols = [['ITEM', 3.2, 'E']];
        foreach ($comps as $i => $c) $cols[] = [($i + 1) . 'º', 0.45, 'C'];
        $cols[] = ['OBSERVAÇÃO', 1.6, 'E'];
        $itens = []; $temFgts = false;
        foreach (Roteiro::linhasParcelas($d) as $l) if ($l['tipo'] === 'fgts' && $l['total'] > 0) $temFgts = true;
        $porComp = [];
        foreach ($comps as $c) foreach (Roteiro::documentosComprador($proc, $c['resp'], $temFgts) as $doc) { $itens[$doc['tipo']] ??= $doc['nome']; $porComp[$doc['tipo']][(int)$c['id']] = $doc; }
        $linhas = [];
        foreach ($itens as $tipo => $nomeItem) {
            $l = [mb_strtoupper($nomeItem)]; $obs = [];
            foreach ($comps as $c) {
                $precisa = isset($porComp[$tipo][(int)$c['id']]); $tem = !empty($docs[(int)$c['id']][$tipo]);
                $l[] = !$precisa ? '—' : ($tem ? 'X' : '');
                if ($precisa && !$tem && !$porComp[$tipo][(int)$c['id']]['obrig']) $obs['opcional'] = 'opcional';
            }
            $l[] = implode(', ', $obs); $linhas[] = $l;
        }
        foreach (Roteiro::documentosProcesso($proc, $d) as $doc) {
            if ($doc['tipo'] === 'contrato_minuta') continue;         // rascunho de trabalho, não entra na capa
            $tem = !empty($docs[0][$doc['tipo']]);
            $l = [mb_strtoupper($doc['nome'])]; foreach ($comps as $i => $c) $l[] = $i === 0 ? ($tem ? 'X' : '') : '';
            $l[] = $tem ? '' : (!$doc['obrig'] ? 'quando houver' : (!empty($doc['depois']) ? 'depois do aceite' : '')); $linhas[] = $l;
        }
        self::tabela($p, $cols, $linhas, 8, 13.8);
        $p->espaco(6); $p->linha('X = arquivo recebido no portal.   — = não se aplica a este comprador.   Gerado em ' . date('d/m/Y H:i') . '.', self::N, 7.5);
        self::assinaturas($p, [['COORDENADOR', ''], ['RECEPÇÃO', ''], ['QUALIDADE', ''], ['PROCESSOS', '']], 4);
        return self::$alvo ? '' : $p->bytes();
    }
}
