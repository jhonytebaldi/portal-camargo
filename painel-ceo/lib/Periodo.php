<?php
/* painel-ceo/lib/Periodo.php — período escolhido no topo de toda tela.
   ?p=mes&ref=2026-12 · ?p=tri&ref=2026-4 · ?p=ano&ref=2026 · ?p=custom&de=2026-01-10&ate=2026-02-20
   Sem parâmetro: mês corrente. Cada período sabe qual é o anterior (comparação). */
declare(strict_types=1);

final class Periodo
{
    public const MESES = ['', 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
    public const MES3 = ['', 'jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];

    public function __construct(
        public readonly string $tipo,     // mes | tri | ano | custom
        public readonly string $de,       // Y-m-d
        public readonly string $ate,      // Y-m-d
        public readonly string $rotulo,
        public readonly string $ref = '',
    ) {}

    public static function doPedido(array $q, ?string $hoje = null): self
    {
        $hoje = $hoje ?? date('Y-m-d');
        [$ay, $am] = array_map('intval', explode('-', substr($hoje, 0, 7)));
        $p = (string)($q['p'] ?? 'mes');
        $ref = (string)($q['ref'] ?? '');
        if ($p === 'ano') {
            $y = preg_match('/^\d{4}$/', $ref) ? (int)$ref : $ay;
            return self::ano($y);
        }
        if ($p === 'tri') {
            if (preg_match('/^(\d{4})-([1-4])$/', $ref, $m)) return self::tri((int)$m[1], (int)$m[2]);
            return self::tri($ay, intdiv($am - 1, 3) + 1);
        }
        if ($p === 'custom') {
            $de = self::dataOk((string)($q['de'] ?? '')) ?? sprintf('%04d-%02d-01', $ay, $am);
            $ate = self::dataOk((string)($q['ate'] ?? '')) ?? $hoje;
            if ($ate < $de) [$de, $ate] = [$ate, $de];
            return new self('custom', $de, $ate, self::br($de) . ' a ' . self::br($ate));
        }
        if (preg_match('/^(\d{4})-(\d{2})$/', $ref, $m) && (int)$m[2] >= 1 && (int)$m[2] <= 12) return self::mes((int)$m[1], (int)$m[2]);
        return self::mes($ay, $am);
    }

    public static function mes(int $y, int $m): self
    {
        $de = sprintf('%04d-%02d-01', $y, $m);
        return new self('mes', $de, date('Y-m-t', strtotime($de)), ucfirst(self::MESES[$m]) . ' de ' . $y, sprintf('%04d-%02d', $y, $m));
    }
    public static function tri(int $y, int $t): self
    {
        $m1 = ($t - 1) * 3 + 1;
        $de = sprintf('%04d-%02d-01', $y, $m1);
        return new self('tri', $de, date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $y, $m1 + 2))), "{$t}º trimestre de $y", "$y-$t");
    }
    public static function ano(int $y): self
    {
        return new self('ano', "$y-01-01", "$y-12-31", "Ano de $y", (string)$y);
    }

    /** período anterior de mesmo tamanho (mês anterior, trimestre anterior, ano anterior, ou janela igual antes) */
    public function anterior(): self
    {
        $y = (int)substr($this->de, 0, 4); $m = (int)substr($this->de, 5, 2);
        return match ($this->tipo) {
            'mes' => $m === 1 ? self::mes($y - 1, 12) : self::mes($y, $m - 1),
            'tri' => ($t = intdiv($m - 1, 3) + 1) === 1 ? self::tri($y - 1, 4) : self::tri($y, $t - 1),
            'ano' => self::ano($y - 1),
            default => (function () {
                $dias = (int)round((strtotime($this->ate) - strtotime($this->de)) / 86400) + 1;
                $ate = date('Y-m-d', strtotime($this->de . ' -1 day'));
                $de = date('Y-m-d', strtotime($ate . ' -' . ($dias - 1) . ' days'));
                return new self('custom', $de, $ate, self::br($de) . ' a ' . self::br($ate));
            })(),
        };
    }

    /** nome curto para "vs ..." */
    public function curto(): string
    {
        $y = (int)substr($this->de, 0, 4); $m = (int)substr($this->de, 5, 2);
        return match ($this->tipo) {
            'mes' => self::MES3[$m] . '/' . substr((string)$y, 2),
            'tri' => (intdiv($m - 1, 3) + 1) . 'º tri/' . substr((string)$y, 2),
            'ano' => (string)$y,
            default => 'período anterior',
        };
    }

    /** parâmetros de URL deste período (para links que preservam o período) */
    public function query(): array
    {
        return $this->tipo === 'custom' ? ['p' => 'custom', 'de' => $this->de, 'ate' => $this->ate] : ['p' => $this->tipo, 'ref' => $this->ref];
    }

    public function contem(?string $data): bool { return $data !== null && $data !== '' && $data >= $this->de && $data <= $this->ate; }

    public static function dataOk(string $s): ?string { return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && strtotime($s) ? $s : null; }
    public static function br(?string $iso): string { return $iso && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m) ? "$m[3]/$m[2]/$m[1]" : ''; }

    /** quantos meses (fração) o período cobre, para proporcionalizar metas mensais */
    public function meses(): float
    {
        $d = (strtotime($this->ate) - strtotime($this->de)) / 86400 + 1;
        return max(1 / 30, round($d / 30.4375, 2));
    }
}
