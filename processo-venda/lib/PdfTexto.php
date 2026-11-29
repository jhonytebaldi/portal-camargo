<?php
/* =====================================================================
   processo-venda/lib/PdfTexto.php — tira o TEXTO de um PDF digital, sem dependências.

   Serve para conferir o contrato que volta do jurídico contra os dados do processo (nomes, CPF,
   valores). Não é um leitor completo de PDF: lê os fluxos de conteúdo (FlateDecode ou sem
   compressão), os fluxos de objetos (PDF 1.5+) e os mapas ToUnicode das fontes. A ordem do texto
   pode não ser a da página, e isso não importa: a conferência só procura se cada dado APARECE.
   PDF escaneado (só imagem) devolve texto vazio — quem chama trata como "não dá para conferir".
   ===================================================================== */
declare(strict_types=1);

final class PdfTexto
{
    /** @var array<int,string> corpo de cada objeto (sem o fluxo) */
    private array $objs = [];
    /** @var array<int,string> fluxo já descomprimido de cada objeto */
    private array $fluxos = [];
    /** @var array<int,array<string,string>> objeto da fonte → mapa código(hex) → texto */
    private array $cmaps = [];
    /** @var array<string,int> nome do recurso (/F1) → objeto da fonte */
    private array $fontes = [];

    public static function deArquivo(string $arq): string
    {
        $b = @file_get_contents($arq);
        return $b === false ? '' : self::deBytes($b);
    }

    public static function deBytes(string $pdf): string
    {
        if (!str_starts_with(ltrim($pdf), '%PDF')) return '';
        try { return (new self())->ler($pdf); } catch (Throwable $e) { error_log('PdfTexto: ' . $e->getMessage()); return ''; }
    }

    private function ler(string $pdf): string
    {
        // 1) objetos do arquivo
        if (preg_match_all('/(?<![0-9])(\d{1,8})\s+(\d{1,5})\s+obj\b/', $pdf, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as $i => $achado) {
                $id = (int)$m[1][$i][0]; $ini = $achado[1] + strlen($achado[0]);
                $fim = strpos($pdf, 'endobj', $ini); if ($fim === false) continue;
                $this->guardar($id, substr($pdf, $ini, $fim - $ini));
            }
        }
        // 2) objetos guardados dentro de fluxos de objetos
        foreach ($this->objs as $id => $corpo) {
            if (!str_contains($corpo, '/ObjStm') || !isset($this->fluxos[$id])) continue;
            $n = preg_match('/\/N\s+(\d+)/', $corpo, $a) ? (int)$a[1] : 0; $first = preg_match('/\/First\s+(\d+)/', $corpo, $a) ? (int)$a[1] : 0;
            $s = $this->fluxos[$id]; $cab = preg_split('/\s+/', trim(substr($s, 0, $first))) ?: [];
            for ($i = 0; $i < $n && isset($cab[2 * $i + 1]); $i++) {
                $oid = (int)$cab[2 * $i]; $off = $first + (int)$cab[2 * $i + 1];
                $prox = isset($cab[2 * $i + 3]) ? $first + (int)$cab[2 * $i + 3] : strlen($s);
                if (!isset($this->objs[$oid])) $this->objs[$oid] = substr($s, $off, $prox - $off);
            }
        }
        // 3) fontes: mapas ToUnicode e nomes de recurso
        foreach ($this->objs as $id => $corpo) {
            if (preg_match('/\/ToUnicode\s+(\d+)\s+\d+\s+R/', $corpo, $a) && isset($this->fluxos[(int)$a[1]])) $this->cmaps[$id] = self::cmap($this->fluxos[(int)$a[1]]);
            if (preg_match_all('/\/Font\s*<<(.*?)>>/s', $corpo, $fs)) foreach ($fs[1] as $dic) {
                if (preg_match_all('/\/([^\s\/<>\[\]()]+)\s+(\d+)\s+\d+\s+R/', $dic, $ps, PREG_SET_ORDER)) foreach ($ps as $p) $this->fontes[$p[1]] = (int)$p[2];
            }
            // dicionário de fontes como objeto à parte (/Font 12 0 R)
            if (preg_match_all('/\/Font\s+(\d+)\s+\d+\s+R/', $corpo, $fr)) foreach ($fr[1] as $ref) {
                $dic = $this->objs[(int)$ref] ?? '';
                if (preg_match_all('/\/([^\s\/<>\[\]()]+)\s+(\d+)\s+\d+\s+R/', $dic, $ps, PREG_SET_ORDER)) foreach ($ps as $p) $this->fontes[$p[1]] = (int)$p[2];
            }
        }
        // 4) texto de cada fluxo de conteúdo
        $out = '';
        foreach ($this->fluxos as $id => $s) {
            if (!preg_match('/\bBT\b/', $s) || !preg_match('/\bT[jJ]\b|[\'"]\s/', $s)) continue;
            if (str_contains($s, 'begincmap')) continue;
            $out .= $this->conteudo($s) . "\n";
        }
        return trim((string)preg_replace('/[ \t]+/', ' ', $out));
    }

    private function guardar(int $id, string $bruto): void
    {
        $p = strpos($bruto, 'stream');
        if ($p === false) { $this->objs[$id] = $bruto; return; }
        $dic = substr($bruto, 0, $p); $this->objs[$id] = $dic;
        $ini = $p + 6; if (substr($bruto, $ini, 2) === "\r\n") $ini += 2; elseif (isset($bruto[$ini]) && ($bruto[$ini] === "\n" || $bruto[$ini] === "\r")) $ini++;
        $fim = strrpos($bruto, 'endstream'); if ($fim === false || $fim < $ini) return;
        $dados = substr($bruto, $ini, $fim - $ini);
        if (preg_match('/\/Filter\s*(\[[^\]]*\]|\/\w+)/', $dic, $f)) {
            if (preg_match('/DCTDecode|JPXDecode|CCITTFax|JBIG2|LZW|RunLength/', $f[1])) return;                    // imagem ou filtro que não lemos
            if (preg_match('/\/Predictor\s+(\d+)/', $dic, $pr) && (int)$pr[1] >= 10) return;                       // tabela de referências comprimida: não é texto
            preg_match_all('/\/(\w+)/', $f[1], $fl);
            foreach ($fl[1] as $filtro) {                                                                           // aplica os filtros na ordem em que foram declarados
                if ($filtro === 'ASCII85Decode') $dados = self::ascii85($dados);
                elseif ($filtro === 'ASCIIHexDecode') $dados = (string)@hex2bin(preg_replace('/[^0-9A-Fa-f]/', '', $dados) ?? '');
                elseif ($filtro === 'FlateDecode') {
                    $d = @gzuncompress($dados); if ($d === false) $d = @gzinflate(substr($dados, 2)); if ($d === false) $d = @gzdecode($dados);
                    if ($d === false) return;
                    $dados = $d;
                }
            }
        }
        if (strlen($dados) > 30_000_000) return;
        $this->fluxos[$id] = $dados;
    }

    private static function ascii85(string $s): string
    {
        $s = (string)preg_replace('/\s+/', '', $s); if (str_starts_with($s, '<~')) $s = substr($s, 2);
        $f = strpos($s, '~>'); if ($f !== false) $s = substr($s, 0, $f);
        $out = ''; $g = []; $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $c = $s[$i];
            if ($c === 'z' && !$g) { $out .= "\0\0\0\0"; continue; }
            $v = ord($c) - 33; if ($v < 0 || $v > 84) continue;
            $g[] = $v;
            if (count($g) === 5) { $x = 0; foreach ($g as $d) $x = $x * 85 + $d; $out .= pack('N', $x & 0xFFFFFFFF); $g = []; }
        }
        if ($g) { $k = count($g); while (count($g) < 5) $g[] = 84; $x = 0; foreach ($g as $d) $x = $x * 85 + $d; $out .= substr(pack('N', $x & 0xFFFFFFFF), 0, $k - 1); }
        return $out;
    }

    /** mapa ToUnicode: código em hex (maiúsculas) → texto UTF-8 */
    private static function cmap(string $s): array
    {
        $u = function (string $hex): string { $hex = preg_replace('/\s+/', '', $hex) ?? ''; if ($hex === '' || strlen($hex) % 2) return ''; $t = @mb_convert_encoding((string)hex2bin($hex), 'UTF-8', 'UTF-16BE'); return $t === false ? '' : $t; };
        $map = ['_n' => 2];
        if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $s, $bl)) foreach ($bl[1] as $b) {
            if (preg_match_all('/<([0-9A-Fa-f\s]+)>\s*<([0-9A-Fa-f\s]*)>/', $b, $ps, PREG_SET_ORDER)) foreach ($ps as $p) { $k = strtoupper(preg_replace('/\s+/', '', $p[1])); $map[$k] = $u($p[2]); $map['_n'] = strlen($k); }
        }
        if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $s, $bl)) foreach ($bl[1] as $b) {
            if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*(<([0-9A-Fa-f]+)>|\[([^\]]*)\])/', $b, $ps, PREG_SET_ORDER)) foreach ($ps as $p) {
                $a = hexdec($p[1]); $z = hexdec($p[2]); $n = strlen($p[1]); $map['_n'] = $n;
                if ($z - $a > 70000) continue;
                if (($p[4] ?? '') !== '') {
                    $base = $p[4]; $ult = hexdec(substr($base, -4)); $pre = substr($base, 0, -4);
                    for ($c = $a; $c <= $z; $c++) $map[strtoupper(str_pad(dechex($c), $n, '0', STR_PAD_LEFT))] = $u($pre . str_pad(dechex(($ult + $c - $a) & 0xFFFF), 4, '0', STR_PAD_LEFT));
                } elseif (preg_match_all('/<([0-9A-Fa-f]+)>/', (string)($p[5] ?? ''), $ds)) {
                    foreach ($ds[1] as $i => $d) if ($a + $i <= $z) $map[strtoupper(str_pad(dechex($a + $i), $n, '0', STR_PAD_LEFT))] = $u($d);
                }
            }
        }
        return $map;
    }

    /** bytes de uma string do PDF → UTF-8, conforme a fonte em uso */
    private function decodificar(string $bytes, ?array $cmap): string
    {
        if ($cmap) {
            $n = max(2, (int)$cmap['_n']) / 2; $hex = strtoupper(bin2hex($bytes)); $out = '';
            for ($i = 0; $i + $n * 2 <= strlen($hex); $i += (int)($n * 2)) { $k = substr($hex, $i, (int)($n * 2)); $out .= $cmap[$k] ?? ''; }
            if ($out !== '' || $bytes === '') return $out;
        }
        if (str_starts_with($bytes, "\xFE\xFF")) { $t = @mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE'); return $t === false ? '' : $t; }
        $t = @mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        return $t === false ? '' : $t;
    }

    /** percorre um fluxo de conteúdo e devolve o texto mostrado */
    private function conteudo(string $s): string
    {
        $out = ''; $n = strlen($s); $i = 0; $cmap = null; $pilha = []; $emArray = false;
        $emite = function (string $bytes) use (&$out, &$cmap) { $out .= $this->decodificar($bytes, $cmap); };
        while ($i < $n) {
            $c = $s[$i];
            if ($c === '(') {                                   // string literal
                $prof = 1; $i++; $b = '';
                while ($i < $n && $prof > 0) {
                    $ch = $s[$i];
                    if ($ch === '\\') {
                        $i++; $e = $s[$i] ?? '';
                        if ($e === 'n') $b .= "\n"; elseif ($e === 'r') $b .= "\r"; elseif ($e === 't') $b .= "\t"; elseif ($e === 'b') $b .= "\x08"; elseif ($e === 'f') $b .= "\x0C";
                        elseif ($e >= '0' && $e <= '7') { $o = $e; for ($k = 0; $k < 2 && isset($s[$i + 1]) && $s[$i + 1] >= '0' && $s[$i + 1] <= '7'; $k++) $o .= $s[++$i]; $b .= chr(octdec($o) & 0xFF); }
                        elseif ($e === "\n" || $e === "\r") { if ($e === "\r" && ($s[$i + 1] ?? '') === "\n") $i++; }
                        else $b .= $e;
                    } elseif ($ch === '(') { $prof++; $b .= $ch; }
                    elseif ($ch === ')') { $prof--; if ($prof > 0) $b .= $ch; }
                    else $b .= $ch;
                    $i++;
                }
                $pilha[] = ['s', $b]; if ($emArray) { $emite($b); array_pop($pilha); }
                continue;
            }
            if ($c === '<' && ($s[$i + 1] ?? '') !== '<') {     // string em hexadecimal
                $f = strpos($s, '>', $i); if ($f === false) break;
                $hex = preg_replace('/[^0-9A-Fa-f]/', '', substr($s, $i + 1, $f - $i - 1)) ?? ''; if (strlen($hex) % 2) $hex .= '0';
                $b = (string)hex2bin($hex); $i = $f + 1;
                $pilha[] = ['s', $b]; if ($emArray) { $emite($b); array_pop($pilha); }
                continue;
            }
            if ($c === '[') { $emArray = true; $i++; continue; }
            if ($c === ']') { $emArray = false; $i++; continue; }
            if ($c === '%') { $f = strpos($s, "\n", $i); $i = $f === false ? $n : $f + 1; continue; }
            if ($c === '/') { preg_match('/\G\/([^\s\/<>\[\]()%]*)/', $s, $a, 0, $i); $pilha[] = ['n', $a[1] ?? '']; $i += strlen($a[0] ?? '/'); continue; }
            if (ctype_space($c) || $c === '<' || $c === '>') { $i += ($c === '<' || $c === '>') ? 2 : 1; continue; }
            if (!preg_match('/\G[^\s\/<>\[\]()%]+/', $s, $a, 0, $i)) { $i++; continue; }
            $tok = $a[0]; $i += strlen($tok);
            if (is_numeric($tok)) { if ($emArray) { if ((float)$tok < -180) $out .= ' '; } else $pilha[] = ['x', $tok]; continue; }
            switch ($tok) {
                case 'Tf':
                    for ($k = count($pilha) - 1; $k >= 0; $k--) if ($pilha[$k][0] === 'n') { $fid = $this->fontes[$pilha[$k][1]] ?? 0; $cmap = $this->cmaps[$fid] ?? null; break; }
                    break;
                case 'Tj': case "'": case '"':
                    if ($tok !== 'Tj') $out .= "\n";
                    for ($k = count($pilha) - 1; $k >= 0; $k--) if ($pilha[$k][0] === 's') { $emite($pilha[$k][1]); break; }
                    break;
                case 'TJ': break;                               // o texto do array já saiu
                case 'Td': case 'TD': case 'T*': case 'Tm': $out .= "\n"; break;
                case 'ET': $out .= "\n"; break;
            }
            $pilha = [];
        }
        return $out;
    }
}
