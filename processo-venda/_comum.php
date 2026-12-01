<?php
/* =====================================================================
   processo-venda/_comum.php — acesso, dados e arquivos do Processo de Venda.

   Nível 1: ferramenta 'processo-venda'.
   Nível 2: cada usuário vê os processos que abriu, os em que participa
            (equipe da venda) e os dos corretores das equipes que enxerga;
            admin vê todos.
   O cliente NÃO tem login: entra pelo link com token (c.php), que só dá
   acesso ao próprio roteiro e aos próprios documentos.
   Documentos ficam FORA da web (pv_data_dir) e só saem por arquivo.php.
   ===================================================================== */
declare(strict_types=1);
require_once __DIR__ . '/../lib/layout.php';
require_once __DIR__ . '/../admin/comum.php';     // csrf_token() / csrf_check()
require_once __DIR__ . '/lib/Roteiro.php';
require_once __DIR__ . '/lib/DriveCopia.php';
require_once __DIR__ . '/lib/OmieCadastro.php';
require_once __DIR__ . '/lib/Contrato.php';

const PV_TOKEN_DIAS = 30;                          // validade do link do cliente
const PV_MAX_ARQUIVO = 15 * 1024 * 1024;           // 15 MB por arquivo
const PV_MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];   // HEIC fica de fora: o navegador do corretor não consegue abrir para conferir

/** Pasta de dados do módulo (fora da web). */
function pv_data_dir(): string
{
    portal_load_config();
    $dir = defined('PV_DATA_DIR') ? PV_DATA_DIR : dirname(__DIR__, 2) . '/processo-dados';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    if (!is_dir($dir) || !is_writable($dir)) {
        // último recurso: dentro do módulo, protegido por .htaccess
        $dir = __DIR__ . '/dados';
        if (!is_dir($dir)) { @mkdir($dir, 0750, true); @file_put_contents($dir . '/.htaccess', "Require all denied\n"); }
    }
    return $dir;
}

function pv_agora(): string { return date('Y-m-d H:i:s'); }

/** "8M" / "2G" do php.ini em bytes */
function pv_ini_bytes(string $v): int
{
    $v = trim($v); if ($v === '' || $v === '0' || $v === '-1') return PHP_INT_MAX;
    $n = (float)$v; $u = strtolower(substr($v, -1));
    return (int)($n * ($u === 'g' ? 1073741824 : ($u === 'm' ? 1048576 : ($u === 'k' ? 1024 : 1))));
}

/** Maior arquivo que este servidor aceita de verdade (o menor entre o limite do módulo e os do PHP, com folga para o resto do formulário). */
function pv_limite_upload(): int
{
    return (int)min(PV_MAX_ARQUIVO, pv_ini_bytes((string)ini_get('upload_max_filesize')), max(0, pv_ini_bytes((string)ini_get('post_max_size')) - 65536));
}

/**
 * Quando o envio passa do limite do PHP, o servidor descarta TUDO (formulário e arquivo) sem erro:
 * o pedido chega vazio. Sem esta checagem a tela mostraria "recebido" para um arquivo que não foi gravado.
 */
function pv_checar_envio_descartado(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $_POST || $_FILES) return;
    if (!str_starts_with((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data') || (int)($_SERVER['CONTENT_LENGTH'] ?? 0) <= 0) return;
    pv_json(['ok' => false, 'erro' => 'Este arquivo é grande demais para enviar (o limite é de ' . max(1, (int)floor(pv_limite_upload() / 1048576)) . ' MB). Tire a foto de novo com menos zoom ou envie um arquivo menor.'], 413);
}

function pv_json(array $d, int $http = 200): never
{
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Endereço público do portal (para montar o link do cliente). */
function pv_base_url(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'portal.imobcamargo.com.br');
}

function pv_link_cliente(string $token): string { return pv_base_url() . '/processo-venda/c.php?t=' . $token; }

/* ---------------------------------------------------------------- acesso */

/** O usuário pode ver/editar este processo? */
function pv_pode(array $u, array $proc): bool
{
    if (is_admin($u)) return true;
    if ((int)$proc['criado_por'] === (int)$u['id']) return true;
    foreach ((array)($proc['dados']['A7'] ?? []) as $p) if ((int)($p['user_id'] ?? 0) === (int)$u['id']) return true;
    // gestor: processos abertos por corretores das equipes que ele enxerga
    $ids = allowed_broker_ids($u);
    if (!$ids) return false;
    $st = db()->prepare('SELECT broker_id FROM users WHERE id = ?'); $st->execute([(int)$proc['criado_por']]);
    $b = $st->fetchColumn();
    return $b && in_array($b, $ids, false);
}

/** Carrega o processo (com 'dados' decodificado) ou null. */
function pv_carregar(int $id): ?array
{
    $st = db()->prepare('SELECT p.*, u.nome AS criado_nome FROM pv_processos p LEFT JOIN users u ON u.id = p.criado_por WHERE p.id = ?');
    $st->execute([$id]);
    $p = $st->fetch();
    if (!$p) return null;
    $p['dados'] = json_decode((string)($p['dados'] ?? ''), true) ?: [];
    return $p;
}

/** Guarda das telas logadas: ferramenta + permissão no processo. Devolve [usuário, processo]. */
function pv_guard(int $id): array
{
    $u = require_tool('processo-venda');
    $p = pv_carregar($id);
    if (!$p) { http_response_code(404); exit('Processo não encontrado.'); }
    if (!pv_pode($u, $p)) { http_response_code(403); exit('Você não tem acesso a este processo.'); }
    return [$u, $p];
}

function pv_compradores(int $procId): array
{
    $st = db()->prepare('SELECT * FROM pv_compradores WHERE processo_id = ? ORDER BY ordem, id');
    $st->execute([$procId]);
    return array_map(function ($c) { $c['resp'] = Roteiro::migrar(json_decode((string)($c['respostas'] ?? ''), true) ?: []); return $c; }, $st->fetchAll());
}

/** Comprador pelo token do link (null se inválido ou vencido). */
function pv_comprador_por_token(string $t): ?array
{
    if (!preg_match('/^[a-f0-9]{40}$/', $t)) return null;
    $st = db()->prepare('SELECT * FROM pv_compradores WHERE token = ?'); $st->execute([$t]);
    $c = $st->fetch();
    if (!$c || strtotime((string)$c['token_expira']) < time()) return null;
    $c['resp'] = Roteiro::migrar(json_decode((string)($c['respostas'] ?? ''), true) ?: []);
    return $c;
}

function pv_novo_token(): string { return bin2hex(random_bytes(20)); }

/** Nome do comprador na abertura: pessoa precisa de nome e sobrenome; empresa (LTDA, S.A., ME…) passa como digitada. Devolve [nome, erro|null]. */
function pv_nome_comprador(string $s): array
{
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    if (preg_match('/(^|\s)(LTDA|S\.?A\.?|EIRELI|ME|EPP|SPE|INCORPORADORA|CONSTRUTORA|EMPREENDIMENTOS|PARTICIPA[CÇ][OÕ]ES)\.?(\s|$)/iu', $s)) return [mb_substr($s, 0, 160), null];
    [$n, $e] = Roteiro::nomePessoa($s);
    return [$n, $e && preg_match('/\d/', $s) ? $e . ' Se o comprador for empresa, digite a razão social completa (com LTDA, S.A., ME…).' : $e];
}

/**
 * Respostas que já entram preenchidas no roteiro quando o corretor escolheu um cadastro existente do Omie
 * (o cliente confere no resumo). Só o corretor, logado, consulta o Omie: o link do cliente nunca busca dados lá.
 */
function pv_pre_respostas(mixed $o, string $nome): array
{
    if (!is_array($o)) return [];
    $r = []; $doc = Roteiro::digitos((string)($o['doc'] ?? ''));
    if ((strlen($doc) === 11 && Roteiro::cpfValido($doc)) || (strlen($doc) === 14 && Roteiro::cnpjValido($doc))) $r['C1'] = $doc;
    if (strlen($doc) === 14) $r['J2'] = mb_substr(trim((string)($o['nome'] ?? $nome)), 0, 200); elseif ($doc !== '') { [$n, $e] = Roteiro::nomePessoa((string)($o['nome'] ?? $nome)); if (!$e) $r['C2'] = $n; }
    if (filter_var((string)($o['email'] ?? ''), FILTER_VALIDATE_EMAIL)) $r['C14'] = mb_strtolower((string)$o['email']);
    $cep = Roteiro::digitos((string)($o['cep'] ?? ''));
    if (strlen($cep) === 8 && trim((string)($o['rua'] ?? '')) !== '') {
        $r['C15'] = $cep;
        foreach (['rua' => 'C15_rua', 'bairro' => 'C15_bairro', 'cidade' => 'C15_cidade', 'uf' => 'C15_uf'] as $k => $c) if (trim((string)($o[$k] ?? '')) !== '') $r[$c] = mb_substr(trim((string)$o[$k]), 0, 160);
        if (trim((string)($o['numero'] ?? '')) !== '') $r['C15_numero'] = mb_substr(trim((string)$o['numero']), 0, 20);
        if (trim((string)($o['complemento'] ?? '')) !== '') $r['C15_compl'] = mb_substr(trim((string)$o['complemento']), 0, 60);
    }
    if ($r && (int)($o['codigo'] ?? 0) > 0) { $r['X_omie_codigo'] = (int)$o['codigo']; $r['X_omie_doc'] = $doc; $r['X_omie_msg'] = 'já era cadastrado no Omie'; }
    return $r;
}

function pv_add_comprador(int $procId, string $nome, string $celular, int $ordem, array $pre = []): int
{
    $resp = $pre + ['C13' => Roteiro::digitos($celular)];
    db()->prepare('INSERT INTO pv_compradores (processo_id, ordem, nome, celular, token, token_expira, respostas, atualizado_em) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$procId, $ordem, $nome, Roteiro::digitos($celular), pv_novo_token(), date('Y-m-d H:i:s', time() + PV_TOKEN_DIAS * 86400), json_encode($resp), pv_agora()]);
    return (int)db()->lastInsertId();
}

/* ----------------------------------------------------------------- dados */

function pv_hist(int $procId, string $acao, ?string $detalhe, ?array $u, string $nome = ''): void
{
    db()->prepare('INSERT INTO pv_historico (processo_id, acao, detalhe, user_id, user_nome, quando) VALUES (?,?,?,?,?,?)')
        ->execute([$procId, $acao, $detalhe, $u ? (int)$u['id'] : null, $u ? (string)$u['nome'] : $nome, pv_agora()]);
}

function pv_historico(int $procId, int $limite = 200): array
{
    $st = db()->prepare('SELECT * FROM pv_historico WHERE processo_id = ? ORDER BY id DESC LIMIT ' . $limite);
    $st->execute([$procId]);
    return $st->fetchAll();
}

/**
 * Grava 'dados' do processo com trava otimista. $mudar recebe os dados atuais e devolve os novos.
 * Devolve a nova rev. Lança RuntimeException('rev') se outra pessoa gravou antes.
 */
function pv_gravar(array $proc, int $rev, array $dados, array $u, array $colunas = []): int
{
    $set = 'dados = ?, rev = rev + 1, atualizado_por = ?, atualizado_em = ?'; $args = [json_encode($dados, JSON_UNESCAPED_UNICODE), (int)$u['id'], pv_agora()];
    foreach ($colunas as $k => $v) {
        if (!in_array($k, ['status', 'versao', 'obra', 'unidade', 'construtora', 'pagamento'], true)) continue;
        $set .= ", $k = ?"; $args[] = $v;
    }
    $args[] = (int)$proc['id']; $args[] = $rev;
    $st = db()->prepare("UPDATE pv_processos SET $set WHERE id = ? AND rev = ?");
    $st->execute($args);
    if ($st->rowCount() !== 1) throw new RuntimeException('rev');
    return $rev + 1;
}

/** Pessoas da equipe para a abertura: cadastro de Pessoas da Capa Financeira (quando existir) + usuários do portal. */
function pv_pessoas(): array
{
    $out = [];
    try { foreach (db()->query('SELECT nome FROM cf_pessoas WHERE ativo = 1 ORDER BY nome') as $r) $out[mb_strtoupper(trim((string)$r['nome']))] = trim((string)$r['nome']); }
    catch (Throwable $e) { /* módulo da capa ainda não migrado */ }
    try { foreach (db()->query('SELECT nome FROM users WHERE ativo = 1 ORDER BY nome') as $r) $out[mb_strtoupper(trim((string)$r['nome']))] ??= trim((string)$r['nome']); }
    catch (Throwable $e) {}
    ksort($out);
    return array_values($out);
}

/** Construtoras já conhecidas pelo formulário da capa (para o autocompletar do vendedor). */
function pv_construtoras(): array
{
    $out = [];
    try { foreach (db()->query("SELECT nome FROM cv_construtoras WHERE nome <> '' ORDER BY nome") as $r) $out[] = (string)$r['nome']; } catch (Throwable $e) {}
    try { foreach (db()->query("SELECT DISTINCT construtora FROM pv_processos WHERE construtora <> ''") as $r) $out[] = (string)$r['construtora']; } catch (Throwable $e) {}
    $out = array_values(array_unique(array_map('trim', $out))); sort($out);
    return $out;
}

/** Nomes de obra já usados (os mais recentes primeiro), para o autocompletar seguir o mesmo padrão. */
function pv_obras_nomes(): array
{
    $out = [];
    try { foreach (db()->query("SELECT obra FROM pv_processos WHERE obra <> '' AND status <> 'cancelado' ORDER BY id DESC LIMIT 600") as $r) $out[mb_strtoupper(trim((string)$r['obra']))] ??= trim((string)$r['obra']); } catch (Throwable $e) {}
    return array_slice(array_values($out), 0, 300);
}

/**
 * Nome padrão da obra: CONSTRUTOR (nome curto, em maiúsculas) + rua + bairro. Ex.: "ROCHA Rua Xaxim - Iririú".
 * O nome curto é a razão social sem "Construtora", "Incorporadora", "Ltda" etc. e sem o que vem entre parênteses.
 */
function pv_nome_obra(string $vendedor, string $rua, string $bairro): string
{
    $v = trim((string)preg_replace('/\([^)]*\)/u', ' ', $vendedor));
    $v = (string)preg_replace('/\b(CONSTRUTORA|CONSTRU[CÇ][OÕ]ES|INCORPORADORA|INCORPORA[CÇ][OÕ]ES|EMPREENDIMENTOS?|IMOBILI[AÁ]RI[AO]S?|IMOBILIARIA|IM[OÓ]VEIS|PARTICIPA[CÇ][OÕ]ES|ADMINISTRADORA|ENGENHARIA|EIRELI|LTDA|S\/?A|ME|EPP|SPE|E|DE|DA|DO)\b\.?/iu', ' ', $v);
    $v = mb_strtoupper(trim((string)preg_replace('/[\s.,&-]+/u', ' ', $v)));
    if ($v === '') $v = mb_strtoupper(trim((string)preg_replace('/\([^)]*\)/u', '', $vendedor)));
    $tit = function (string $s): string {
        $s = trim((string)preg_replace('/\s+/u', ' ', $s));
        if ($s === '' || ($s !== mb_strtoupper($s) && $s !== mb_strtolower($s))) return $s;      // já veio com maiúsculas e minúsculas: respeita
        $out = [];
        foreach (explode(' ', mb_strtolower($s)) as $i => $w) {
            if ($i > 0 && in_array($w, ['de', 'da', 'do', 'dos', 'das', 'e'], true)) $out[] = $w;
            elseif (preg_match('/^(?=[ivxlc]{2,})x{0,3}(ix|iv|v?i{0,3})$/', $w)) $out[] = strtoupper($w);   // XV de Novembro
            else $out[] = mb_strtoupper(mb_substr($w, 0, 1)) . mb_substr($w, 1);
        }
        return implode(' ', $out);
    };
    $rua = $tit($rua); $bairro = $tit($bairro);
    if ($rua !== '' && !preg_match('/^(rua|r\.|avenida|av\.?|estrada|rodovia|travessa|servid[aã]o|alameda|pra[cç]a)\b/iu', $rua)) $rua = 'Rua ' . $rua;
    $local = implode(' - ', array_filter([$rua, $bairro], fn($x) => $x !== ''));
    return mb_substr(trim($v . ' ' . $local), 0, 160);
}

function pv_chave_obra(string $nome): string
{
    $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtoupper($nome)) ?: '';
    return trim(preg_replace('/[^A-Z0-9]+/', ' ', $s) ?? '');
}

/** Características salvas da obra (R2–R7), para sugerir na próxima venda. */
function pv_obra(string $nome): ?array
{
    $k = pv_chave_obra($nome); if ($k === '') return null;
    $st = db()->prepare('SELECT dados FROM pv_obras WHERE chave = ?'); $st->execute([$k]);
    $d = $st->fetchColumn();
    return $d ? (json_decode((string)$d, true) ?: null) : null;
}

function pv_obra_salvar(string $nome, array $R): void
{
    $k = pv_chave_obra($nome); if ($k === '') return;
    $guardar = array_intersect_key($R, array_flip(['m2', 'vagas', 'cozinha', 'lavabo', 'sala', 'quartos', 'suite', 'banheiro', 'outros', 'paredes', 'piso1', 'piso2', 'rebaixo', 'entrega']));
    if (!array_filter($guardar, fn($v) => $v !== '' && $v !== null)) return;
    $st = db()->prepare('SELECT COUNT(*) FROM pv_obras WHERE chave = ?'); $st->execute([$k]);
    if ((int)$st->fetchColumn()) db()->prepare('UPDATE pv_obras SET nome = ?, dados = ?, atualizado_em = ? WHERE chave = ?')->execute([$nome, json_encode($guardar, JSON_UNESCAPED_UNICODE), pv_agora(), $k]);
    else db()->prepare('INSERT INTO pv_obras (chave, nome, dados, atualizado_em) VALUES (?,?,?,?)')->execute([$k, $nome, json_encode($guardar, JSON_UNESCAPED_UNICODE), pv_agora()]);
}

/* -------------------------------------------------------------- arquivos */

/** Documentos enviados do processo, agrupados: [comprador_id|0][tipo] => [linhas]. */
function pv_documentos(int $procId): array
{
    $st = db()->prepare('SELECT * FROM pv_documentos WHERE processo_id = ? ORDER BY id');
    $st->execute([$procId]);
    $out = [];
    foreach ($st->fetchAll() as $d) $out[(int)($d['comprador_id'] ?? 0)][$d['tipo']][] = $d;
    return $out;
}

/** [comprador_id|0 => [tipos enviados]] */
function pv_docs_tipos(array $docs): array
{
    return array_map(fn($t) => array_keys(pv_docs_validos($t)), $docs);
}

/** de [tipo => [linhas]] deixa só os tipos que têm ao menos um arquivo NÃO recusado */
function pv_docs_validos(array $porTipo): array
{
    return array_filter(array_map(fn($ls) => array_values(array_filter($ls, fn($d) => ($d['conferencia'] ?? null) !== 'recusado')), $porTipo));
}

/** quantos arquivos ainda não foram olhados pelo corretor (os gerados/assinados pela ZapSign já entram conferidos) */
function pv_docs_sem_conferir(array $docs): int
{
    $n = 0;
    foreach ($docs as $porTipo) foreach ($porTipo as $ls) foreach ($ls as $d) if (($d['conferencia'] ?? null) === null) $n++;
    return $n;
}

/* --------------------------------------------------------- configurações */
const PV_CONFIG_CHAVES = ['juridico_email', 'juridico_whatsapp', 'interno_email', 'interno_whatsapp', 'zapsign_token', 'diretor1', 'diretor2', 'drive_pasta', 'email_remetente', 'imob_assina_nome', 'imob_assina_email'];

function pv_config(string $k, string $padrao = ''): string
{
    static $cache = null;
    if ($cache === null) { $cache = []; try { foreach (db()->query('SELECT k, v FROM pv_config') as $r) $cache[$r['k']] = (string)$r['v']; } catch (Throwable $e) {} }
    return ($cache[$k] ?? '') !== '' ? $cache[$k] : $padrao;
}

function pv_config_set(string $k, string $v): void
{
    if (!in_array($k, PV_CONFIG_CHAVES, true)) return;
    $st = db()->prepare('SELECT COUNT(*) FROM pv_config WHERE k = ?'); $st->execute([$k]);
    if ((int)$st->fetchColumn()) db()->prepare('UPDATE pv_config SET v = ?, atualizado_em = ? WHERE k = ?')->execute([$v, pv_agora(), $k]);
    else db()->prepare('INSERT INTO pv_config (k, v, atualizado_em) VALUES (?,?,?)')->execute([$k, $v, pv_agora()]);
}

/** Registro dos processos excluídos por admin (quem, quando, qual): fica em pv_config porque o histórico some junto com o processo. */
function pv_excluidos(): array
{
    $st = db()->prepare("SELECT v FROM pv_config WHERE k = 'excluidos'"); $st->execute();
    return json_decode((string)$st->fetchColumn(), true) ?: [];
}
function pv_excluidos_registrar(string $detalhe, array $u): void
{
    $l = pv_excluidos(); array_unshift($l, ['quem' => (string)$u['nome'], 'quando' => pv_agora(), 'detalhe' => $detalhe]);
    $v = json_encode(array_slice($l, 0, 100), JSON_UNESCAPED_UNICODE);
    $st = db()->prepare("SELECT COUNT(*) FROM pv_config WHERE k = 'excluidos'"); $st->execute();
    if ((int)$st->fetchColumn()) db()->prepare("UPDATE pv_config SET v = ?, atualizado_em = ? WHERE k = 'excluidos'")->execute([$v, pv_agora()]);
    else db()->prepare("INSERT INTO pv_config (k, v, atualizado_em) VALUES ('excluidos', ?, ?)")->execute([$v, pv_agora()]);
}

/** Diretores que entram preenchidos em todo processo novo (o admin troca em Configurações). */
function pv_diretores(): array
{
    return [pv_config('diretor1') ?: pv_nome_no_cadastro('Jhony Tebaldi'), pv_config('diretor2') ?: pv_nome_no_cadastro('Guilherme Rodrigues Souza')];
}

/** Grafia do cadastro de Pessoas para um nome aproximado: a pessoa cujo nome tem todas as palavras pedidas ("de", "da"… não contam). */
function pv_nome_no_cadastro(string $aprox): string
{
    $norm = fn(string $s) => array_values(array_diff(preg_split('/\s+/', pv_chave_obra($s)) ?: [], ['DE', 'DA', 'DO', 'DOS', 'DAS', 'E', '']));
    $quer = $norm($aprox); $achados = [];
    foreach (pv_pessoas() as $nome) if (!array_diff($quer, $norm($nome))) $achados[] = $nome;
    usort($achados, fn($a, $b) => mb_strlen($a) <=> mb_strlen($b));
    return $achados[0] ?? $aprox;
}

/**
 * Guarda um arquivo enviado ($_FILES[...]) fora da web e registra em pv_documentos.
 * Confere o tipo real do arquivo (não a extensão). Devolve a linha gravada.
 */
function pv_guardar_upload(int $procId, ?int $compradorId, string $tipo, array $f, string $por, ?string $conferencia = null): array
{
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException(in_array($f['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'Arquivo grande demais (máximo de 15 MB).' : 'O envio do arquivo falhou. Tente de novo.');
    }
    if ((int)$f['size'] <= 0) throw new RuntimeException('O arquivo chegou vazio. Tente enviar de novo.');
    if ((int)$f['size'] > PV_MAX_ARQUIVO) throw new RuntimeException('Arquivo grande demais (máximo de 15 MB).');
    if (!is_uploaded_file((string)$f['tmp_name']) && empty($GLOBALS['PV_TESTE'])) throw new RuntimeException('Envio inválido.');
    $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file((string)$f['tmp_name']);
    if (in_array($mime, ['image/heic', 'image/heif'], true)) throw new RuntimeException('Esta foto está no formato HEIC, que não abre aqui. Tire a foto pelo próprio botão de enviar, ou mande em JPG ou PDF.');
    if (!isset(PV_MIMES[$mime])) throw new RuntimeException('Envie uma foto (JPG ou PNG) ou um PDF.');
    $dir = pv_data_dir() . '/' . $procId;
    if (!is_dir($dir) && !@mkdir($dir, 0750, true)) throw new RuntimeException('Não foi possível guardar o arquivo.');
    // o mesmo arquivo duas vezes no mesmo item (clique repetido, ou escolheu o arquivo errado de novo)
    $sha = sha1_file((string)$f['tmp_name']);
    $st = db()->prepare('SELECT arquivo, tamanho, conferencia FROM pv_documentos WHERE processo_id = ? AND tipo = ? AND ' . ($compradorId ? 'comprador_id = ' . (int)$compradorId : 'comprador_id IS NULL'));
    $st->execute([$procId, $tipo]);
    foreach ($st->fetchAll() as $ja) if ((int)$ja['tamanho'] === (int)$f['size'] && ($ja['conferencia'] ?? null) !== 'recusado' && is_file($dir . '/' . basename((string)$ja['arquivo'])) && sha1_file($dir . '/' . basename((string)$ja['arquivo'])) === $sha)
        throw new RuntimeException('Este mesmo arquivo já foi enviado neste item.');
    $nome = bin2hex(random_bytes(16)) . '.' . PV_MIMES[$mime];
    $ok = empty($GLOBALS['PV_TESTE']) ? move_uploaded_file((string)$f['tmp_name'], "$dir/$nome") : copy((string)$f['tmp_name'], "$dir/$nome");
    if (!$ok) throw new RuntimeException('Não foi possível guardar o arquivo.');
    @chmod("$dir/$nome", 0640);
    $orig = mb_substr(preg_replace('/[^\p{L}\p{N} ._()-]+/u', '_', (string)($f['name'] ?? 'arquivo')) ?? 'arquivo', 0, 180);
    db()->prepare('INSERT INTO pv_documentos (processo_id, comprador_id, tipo, arquivo, nome_original, mime, tamanho, enviado_por, criado_em, conferencia, conferido_por) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$procId, $compradorId, $tipo, $nome, $orig, $mime, (int)$f['size'], mb_substr($por, 0, 60), pv_agora(), $conferencia, $conferencia ? mb_substr($por, 0, 120) : null]);
    return ['id' => (int)db()->lastInsertId(), 'tipo' => $tipo, 'nome_original' => $orig, 'mime' => $mime, 'tamanho' => (int)$f['size']];
}

/**
 * Troca de imóvel: leva para o processo novo os compradores (respostas, conclusão e conferência) e todos os documentos
 * deles, inclusive pré-análise e termos assinados, que valem para qualquer imóvel. Proposta, protocolo e contrato NÃO vão.
 * Arquivo recusado ("pedido de novo") fica para trás.
 */
function pv_trocar_imovel_copiar(array $origem, array $origComps, int $novoId, array $u): void
{
    $pdo = db(); $mapa = []; $docs = pv_documentos((int)$origem['id']);
    $dirDe = pv_data_dir() . '/' . (int)$origem['id']; $dirPara = pv_data_dir() . '/' . $novoId;
    foreach ($origComps as $c) {
        $pdo->prepare('INSERT INTO pv_compradores (processo_id, ordem, nome, celular, token, token_expira, respostas, concluido_em, aceite_em, digitado_por, atualizado_em) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$novoId, (int)$c['ordem'], (string)$c['nome'], (string)$c['celular'], pv_novo_token(), date('Y-m-d H:i:s', time() + PV_TOKEN_DIAS * 86400),
                       json_encode($c['resp'], JSON_UNESCAPED_UNICODE), $c['concluido_em'] ?? null, $c['aceite_em'] ?? null, $c['digitado_por'] ?? null, pv_agora()]);
        $nid = (int)$pdo->lastInsertId(); $mapa[(int)$c['id']] = $nid;
        foreach ($docs[(int)$c['id']] ?? [] as $tipo => $ls) foreach ($ls as $dc) {
            if (($dc['conferencia'] ?? null) === 'recusado') continue;
            $de = $dirDe . '/' . basename((string)$dc['arquivo']); if (!is_file($de)) continue;
            if (!is_dir($dirPara) && !@mkdir($dirPara, 0750, true)) throw new RuntimeException('Não foi possível guardar os arquivos.');
            $nome = bin2hex(random_bytes(16)) . '.' . pathinfo((string)$dc['arquivo'], PATHINFO_EXTENSION);
            if (!@copy($de, "$dirPara/$nome")) throw new RuntimeException('Não foi possível copiar os documentos do comprador.');
            @chmod("$dirPara/$nome", 0640);
            $pdo->prepare('INSERT INTO pv_documentos (processo_id, comprador_id, tipo, arquivo, nome_original, mime, tamanho, enviado_por, criado_em, conferencia, conferido_por) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$novoId, $nid, $tipo, $nome, $dc['nome_original'], $dc['mime'], (int)$dc['tamanho'], $dc['enviado_por'], $dc['criado_em'], $dc['conferencia'] ?? null, $dc['conferido_por'] ?? null]);
        }
    }
    // "Está certo" dos dados de cada comprador acompanha (as respostas são as mesmas)
    $v11 = []; foreach ((array)($origem['dados']['V11'] ?? []) as $old => $val) if (isset($mapa[(int)$old]) && $val) $v11[$mapa[(int)$old]] = $val;
    $st = $pdo->prepare('SELECT dados FROM pv_processos WHERE id = ?'); $st->execute([$novoId]);
    $d = json_decode((string)$st->fetchColumn(), true) ?: [];
    if ($v11) $d['V11'] = $v11;
    // a pré-análise assinada cita as custas de documentação da proposta antiga: guarda para avisar se a nova for diferente
    $temPre = false; foreach ($docs as $cidO => $porTipo) if ($cidO && !empty($porTipo['pre_analise'])) $temPre = true;
    if ($temPre) $d['pre_origem'] = ['valor' => (float)($origem['dados']['V5_valor'] ?? 0), 'quem' => (string)($origem['dados']['V6'] ?? ''), 'processo' => (int)$origem['id']];
    $pdo->prepare('UPDATE pv_processos SET dados = ? WHERE id = ?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $novoId]);
}

/** O processo antigo fica no histórico: cancelado (ou recusado, se já estava), apontando para o novo; envios pendentes na ZapSign caem. */
function pv_trocar_imovel_encerrar(array $origem, int $novoId, array $u): void
{
    $d = $origem['dados']; $d['trocado_por'] = $novoId; $avisos = [];
    foreach ((array)($d['zapsign'] ?? []) as $ch => $z) if (!empty($z['token']) && ($z['status'] ?? '') !== 'signed') {
        try { ZapSign::doConfig()->excluir((string)$z['token']); $d['zapsign'][$ch]['status'] = 'cancelado'; } catch (Throwable $e) { $avisos[] = $ch; }
    }
    $col = [];
    if (!in_array($origem['status'], ['recusado', 'cancelado'], true)) { $d['cancelado'] = ['motivo' => 'Troca de imóvel: segue no processo #' . $novoId, 'antes' => $origem['status']]; $col['status'] = 'cancelado'; }
    try { pv_gravar($origem, (int)$origem['rev'], $d, $u, $col); } catch (Throwable $e) { error_log('processo-venda/troca: ' . $e->getMessage()); }
    if ($col) pv_drive_marcar_cancelada((int)$origem['id'], true);
    pv_hist((int)$origem['id'], 'trocou_imovel', 'Troca de imóvel: o cliente segue no processo #' . $novoId . ($avisos ? ' (não consegui cancelar na ZapSign: ' . implode(', ', $avisos) . ')' : ''), $u);
}

/** Processo cancelado ou recusado: os arquivos ficam como estão (só consulta). */
function pv_docs_fechados(array $proc): bool { return in_array($proc['status'], ['cancelado', 'recusado'], true); }

function pv_apagar_documento(array $doc): void
{
    $arq = pv_data_dir() . '/' . (int)$doc['processo_id'] . '/' . basename((string)$doc['arquivo']);
    if (is_file($arq)) @unlink($arq);
    db()->prepare('DELETE FROM pv_documentos WHERE id = ?')->execute([(int)$doc['id']]);
}

/** Entrega um documento guardado (já autorizado por quem chamou). */
function pv_enviar_arquivo(array $doc, bool $baixar = false): never
{
    $arq = pv_data_dir() . '/' . (int)$doc['processo_id'] . '/' . basename((string)$doc['arquivo']);
    if (!is_file($arq)) { http_response_code(404); exit('Arquivo não encontrado.'); }
    header('Content-Type: ' . (isset(PV_MIMES[$doc['mime']]) ? $doc['mime'] : 'application/octet-stream'));
    header('Content-Length: ' . filesize($arq));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Content-Disposition: ' . ($baixar ? 'attachment' : 'inline') . '; filename="' . str_replace(['"', "\r", "\n"], '', (string)$doc['nome_original']) . '"');
    readfile($arq);
    exit;
}

/* ------------------------------------------------------------- aparência */

function pv_css(): string
{
    $f = __DIR__ . '/pv.css';
    return '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@500;700&family=Ubuntu:wght@400;500;700&display=swap" rel="stylesheet">'
         . '<link rel="stylesheet" href="/processo-venda/pv.css?v=' . (@filemtime($f) ?: 1) . '">';
}

function pv_status_rotulo(string $s): string
{
    return ['aberto' => 'Em preenchimento', 'aceito' => 'Aceita pelo construtor', 'recusado' => 'Recusada', 'juridico' => 'Contrato pedido', 'concluido' => 'Concluído', 'cancelado' => 'Cancelado'][$s] ?? $s;
}

/** Resumo de um comprador para as telas: nome, progresso e documentos pendentes. */
function pv_resumo_comprador(array $proc, array $c, array $docsDoComprador, bool $temFgts): array
{
    [$ok, $tot] = Roteiro::progresso($proc, $c['resp']);
    $lista = Roteiro::documentosComprador($proc, $c['resp'], $temFgts);
    $validos = pv_docs_validos($docsDoComprador);
    $faltam = array_values(array_filter($lista, fn($d) => $d['obrig'] && empty($validos[$d['tipo']])));
    return ['nome' => Roteiro::nomeComprador($c['resp'], (string)$c['nome']), 'ok' => $ok, 'total' => $tot, 'docs' => $lista, 'faltam' => $faltam];
}

/** Registro do envio da proposta ATUAL para assinatura (null se não foi enviada ou se o signatário recusou). */
/**
 * O que vai junto com a proposta num envio só para assinatura: a pré-análise de quem já respondeu tudo
 * e ainda não a assinou, e a ficha de visita (se há imóvel visitado e ela ainda não foi assinada).
 * Devolve ['pre' => [ids de comprador], 'ficha' => bool].
 */
function pv_pacote(array $proc, array $comps, array $docs): array
{
    $z = (array)($proc['dados']['zapsign'] ?? []);
    $ativo = fn(string $k) => isset($z[$k]) && ($z[$k]['status'] ?? '') !== 'refused';
    $pre = [];
    foreach ($comps as $c) {
        $cid = (int)$c['id'];
        if (!Roteiro::contexto($proc, $c['resp'])['_pre']) continue;
        [$ok, $tot] = Roteiro::progresso($proc, $c['resp']);
        if ($ok < $tot || !empty(pv_docs_validos($docs[$cid] ?? [])['pre_analise']) || $ativo('pre_analise_' . $cid)) continue;
        $pre[] = $cid;
    }
    $ficha = (bool)Roteiro::visitas($proc['dados']) && empty(pv_docs_validos($docs[0] ?? [])['ficha_visita']) && !$ativo('ficha_visita_0');
    return ['pre' => $pre, 'ficha' => $ficha];
}
function pv_proposta_enviada(array $proc): ?array
{
    $z = $proc['dados']['zapsign']['proposta_v' . (int)$proc['versao']] ?? null;
    return is_array($z) && ($z['status'] ?? '') !== 'refused' && empty($z['cancelado']) ? $z : null;
}

const PV_MSG_TRAVADA = 'A proposta já foi enviada para assinatura. Para alterar, cancele o envio na aba Proposta (ou registre uma contraproposta, se já foi assinada).';

/** Desfaz o "Está certo" de um comprador (as respostas dele mudaram depois de conferidas). */
function pv_desconferir(int $procId, int $compradorId, string $porque): void
{
    $proc = pv_carregar($procId);
    if (!$proc || empty($proc['dados']['V11'][$compradorId])) return;
    $d = $proc['dados']; unset($d['V11'][$compradorId]);
    db()->prepare('UPDATE pv_processos SET dados = ?, rev = rev + 1, atualizado_em = ? WHERE id = ?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), pv_agora(), $procId]);
    pv_hist($procId, 'conferencia_desfeita', $porque, null, 'portal');
}

function pv_tem_fgts(array $dados): bool
{
    foreach (Roteiro::linhasParcelas($dados) as $l) if ($l['tipo'] === 'fgts' && $l['total'] > 0) return true;
    return false;
}
