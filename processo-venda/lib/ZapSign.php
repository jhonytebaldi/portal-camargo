<?php
/* =====================================================================
   processo-venda/lib/ZapSign.php — assinatura eletrônica pela ZapSign.
   Cria o documento a partir do PDF que o portal monta, com um signatário
   por comprador, e consulta depois se já foi assinado.
   Documentação: https://docs.zapsign.com.br (POST /api/v1/docs/ ,
   GET /api/v1/docs/{token}/ , Authorization: Bearer <token>).
   O token fica nas Configurações do módulo (banco), nunca no repositório.
   PV_ZAPSIGN_URL no config.php troca o endereço (testes).
   ===================================================================== */
declare(strict_types=1);

final class ZapSign
{
    public function __construct(private string $token, private string $base = 'https://api.zapsign.com.br/api/v1') {}

    public static function doConfig(): self
    {
        $t = pv_config('zapsign_token');
        if ($t === '') throw new RuntimeException('A chave da ZapSign ainda não foi cadastrada. Um admin abre Processo de Venda → Configurações.');
        return new self($t, defined('PV_ZAPSIGN_URL') ? rtrim((string)PV_ZAPSIGN_URL, '/') : 'https://api.zapsign.com.br/api/v1');
    }

    private function req(string $metodo, string $caminho, ?array $corpo = null): array
    {
        $ch = curl_init($this->base . $caminho);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_TIMEOUT => 40, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->token, 'Content-Type: application/json', 'Accept: application/json']]);
        if ($corpo !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($corpo, JSON_UNESCAPED_UNICODE));
        $r = curl_exec($ch); $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
        if ($r === false) throw new RuntimeException('Sem resposta da ZapSign: ' . $err);
        $j = json_decode((string)$r, true);
        if ($http === 401 || $http === 403) throw new RuntimeException('A ZapSign recusou a chave cadastrada. Confira em Configurações.');
        if ($http < 200 || $http >= 300 || !is_array($j)) throw new RuntimeException('A ZapSign respondeu com erro (HTTP ' . $http . '): ' . mb_substr(is_array($j) ? json_encode($j, JSON_UNESCAPED_UNICODE) : (string)$r, 0, 300));
        return $j;
    }

    /**
     * Cria o documento. $signatarios: [['nome','email','celular' (só dígitos, com DDD),'cpf'], …].
     * Cada um recebe o link por e-mail; a identidade é confirmada por código no e-mail (como nos documentos atuais).
     */
    public function criar(string $nome, string $pdf, array $signatarios, string $idExterno): array
    {
        $signers = [];
        foreach ($signatarios as $s) {
            $x = ['name' => (string)$s['nome'], 'email' => (string)$s['email'], 'auth_mode' => 'assinaturaTela-tokenEmail', 'send_automatic_email' => true, 'lock_name' => true, 'lock_email' => true];
            if (!empty($s['celular'])) { $x['phone_country'] = '55'; $x['phone_number'] = (string)$s['celular']; }
            if (!empty($s['cpf'])) $x['cpf'] = (string)$s['cpf'];
            $signers[] = $x;
        }
        return $this->req('POST', '/docs/', ['name' => mb_substr($nome, 0, 255), 'base64_pdf' => base64_encode($pdf), 'lang' => 'pt-br', 'external_id' => $idExterno, 'brand_name' => 'Imobiliária Camargo', 'signers' => $signers]);
    }

    /** Exclui o documento (DELETE /docs/{token}/): usado quando o corretor cancela o envio para corrigir a proposta. */
    public function excluir(string $docToken): void
    {
        if (!preg_match('/^[a-f0-9-]{20,60}$/i', $docToken)) throw new RuntimeException('Identificador da ZapSign inválido.');
        $ch = curl_init($this->base . '/docs/' . $docToken . '/');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->token]]);
        $r = curl_exec($ch); $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($r === false || $http < 200 || $http >= 300) throw new RuntimeException('A ZapSign não excluiu o documento (HTTP ' . $http . ').');
    }

    public function detalhar(string $docToken): array
    {
        if (!preg_match('/^[a-f0-9-]{20,60}$/i', $docToken)) throw new RuntimeException('Identificador da ZapSign inválido.');
        return $this->req('GET', '/docs/' . $docToken . '/');
    }

    /** Baixa o PDF assinado (o link devolvido pela ZapSign vale 60 minutos). Só aceita https. */
    public static function baixar(string $url): string
    {
        if (!preg_match('#^https://#i', $url) && !defined('PV_ZAPSIGN_URL')) throw new RuntimeException('Link do arquivo assinado inválido.');
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 60, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | (defined('PV_ZAPSIGN_URL') ? CURLPROTO_HTTP : 0)]);
        $r = curl_exec($ch); $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($r === false || $http !== 200 || !str_starts_with((string)$r, '%PDF')) throw new RuntimeException('Não foi possível baixar o arquivo assinado da ZapSign.');
        if (strlen((string)$r) > 25 * 1024 * 1024) throw new RuntimeException('Arquivo assinado grande demais.');
        return (string)$r;
    }
}
