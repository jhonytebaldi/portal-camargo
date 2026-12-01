<?php
/* processo-venda/pdf.php?id=<processo>&doc=<qual>[&c=<comprador>] — monta na hora os PDFs do processo:
   proposta | pre_analise | protocolo | termo_quitacao | termo_ir | capa.
   Nada é guardado: o arquivo assinado é que sobe depois na aba Documentos. */
declare(strict_types=1);
require_once __DIR__ . '/_comum.php';
require_once __DIR__ . '/lib/Pdfs.php';
[$u, $proc] = pv_guard((int)($_GET['id'] ?? 0));
$doc = (string)($_GET['doc'] ?? '');
$comps = pv_compradores((int)$proc['id']);
$comp = null;
foreach ($comps as $c) if ((int)$c['id'] === (int)($_GET['c'] ?? 0)) $comp = $c;
$docs = pv_documentos((int)$proc['id']);

try {
    switch ($doc) {
        case 'proposta':
            $conf = Roteiro::conferencias($proc, $proc['dados'], array_map(fn($c) => ['id' => (int)$c['id'], 'nome' => (string)$c['nome'], 'resp' => $c['resp'], 'concluido' => !empty($c['concluido_em'])], $comps), pv_docs_tipos($docs), pv_docs_sem_conferir($docs));
            $bytes = Pdfs::proposta($proc, $comps, !Roteiro::liberado($conf)); $nome = 'Proposta'; break;
        case 'pacote':                                  // exatamente o que vai para a ZapSign: proposta + pré-análises + ficha de visita
            $conf = Roteiro::conferencias($proc, $proc['dados'], array_map(fn($c) => ['id' => (int)$c['id'], 'nome' => (string)$c['nome'], 'resp' => $c['resp'], 'concluido' => !empty($c['concluido_em'])], $comps), pv_docs_tipos($docs), pv_docs_sem_conferir($docs));
            $pk = pv_pacote($proc, $comps, $docs);
            $bytes = Pdfs::pacote($proc, $comps, $pk['pre'], $pk['ficha'], !Roteiro::liberado($conf)); $nome = 'Proposta e anexos para assinatura'; break;
        case 'ficha_visita':
            $bytes = Pdfs::fichaVisita($proc, $comps); $nome = 'Ficha de visita'; break;
        case 'protocolo':
            $bytes = Pdfs::protocolo($proc, $comps, (bool)Roteiro::pendenciasProtocolo($proc['dados'])); $nome = 'Protocolo de contrato'; break;
        case 'capa':
            $bytes = Pdfs::capa($proc, $comps, $docs); $nome = 'Capa CPV'; break;
        case 'pre_analise': case 'termo_quitacao': case 'termo_ir':
            if (!$comp) { http_response_code(404); exit('Comprador não encontrado.'); }
            $bytes = match ($doc) { 'pre_analise' => Pdfs::preAnalise($proc, $comp), 'termo_quitacao' => Pdfs::termoQuitacao($proc, $comp), default => Pdfs::termoIr($proc, $comp) };
            $nome = ['pre_analise' => 'Pre-analise', 'termo_quitacao' => 'Termo de quitacao', 'termo_ir' => 'Termo de IR'][$doc] . ' - ' . Roteiro::nomeComprador($comp['resp'], (string)$comp['nome']);
            break;
        default:
            http_response_code(404); exit('Documento desconhecido.');
    }
} catch (Throwable $e) {
    error_log('processo-venda/pdf: ' . $e->getMessage());
    http_response_code(500); exit('Não foi possível montar o PDF: ' . h($e->getMessage()));
}
$nomes = implode(' e ', array_map(fn($c) => Roteiro::nomeComprador($c['resp'], (string)$c['nome']), $comps));
$arquivo = preg_replace('/[^\p{L}\p{N} ._()-]+/u', '_', $nome . ($comp ? '' : ' - ' . $nomes)) . '.pdf';
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="' . $arquivo . '"');
header('Content-Length: ' . strlen($bytes));
header('Cache-Control: private, no-store');
echo $bytes;
