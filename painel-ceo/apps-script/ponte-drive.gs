/**
 * Portal Camargo — ponte de LEITURA do Google Drive do Jhony para o portal.
 *
 * É um projeto Apps Script AVULSO (script.google.com), publicado como app da
 * Web que roda com a conta do Jhony. Com a senha certa, o portal lê qualquer
 * planilha do Drive dele pelo ID (o trecho entre /d/ e /edit no link).
 * Só leitura: o manifesto (appsscript.json) pede apenas os escopos
 * spreadsheets.readonly e drive.readonly (mais script.external_request para
 * chamar a API do Sheets), então nada pode ser alterado.
 *
 * Instalação (uma vez):
 *  1. script.google.com → Novo projeto → nome "Ponte Drive do Portal".
 *  2. Cole este arquivo em Código.gs. Em Configurações do projeto, marque
 *     "Mostrar arquivo de manifesto appsscript.json" e cole o appsscript.json.
 *  3. Troque SENHA abaixo pela senha mostrada no portal (Painel do CEO →
 *     Configurar planilha). A senha só fica aqui e no portal, nunca no GitHub.
 *  4. Implantar → Nova implantação → App da Web · Executar como: Eu ·
 *     Quem pode acessar: Qualquer pessoa → Implantar → autorizar.
 *  5. Cole a URL (termina em /exec) no portal.
 *
 * Chamadas (GET):
 *   ?senha=…&id=<ID da planilha>[&abas=Aba 1,Aba 2]  → abas como texto
 *   ?senha=…&acao=listar[&q=trecho do nome]           → planilhas do Drive
 */
var SENHA = 'TROQUE-PELA-SENHA-DO-PORTAL';

function doGet(e) {
  var p = (e && e.parameter) || {};
  if (!p.senha || SENHA.indexOf('TROQUE') === 0 || p.senha !== SENHA) return json_({ ok: false, erro: 'senha inválida' });
  try {
    if (p.acao === 'listar') return json_(listar_(p.q || ''));
    if (!p.id) return json_({ ok: false, erro: 'informe o id da planilha' });
    var meta = api_(p.id + '?fields=properties.title,sheets.properties.title');
    var nomes = p.abas ? p.abas.split(',').map(function (s) { return s.trim(); }) : meta.sheets.map(function (s) { return s.properties.title; });
    var existe = {}; meta.sheets.forEach(function (s) { existe[s.properties.title] = true; });
    var pedir = nomes.filter(function (n) { return existe[n]; });
    var out = { ok: true, id: p.id, planilha: meta.properties.title, gerado_em: new Date().toISOString(), abas: {} };
    nomes.forEach(function (n) { out.abas[n] = null; });
    if (pedir.length) {
      var q = pedir.map(function (n) { return 'ranges=' + encodeURIComponent("'" + n.replace(/'/g, "''") + "'"); }).join('&');
      var vals = api_(p.id + '/values:batchGet?valueRenderOption=FORMATTED_VALUE&' + q).valueRanges || [];
      vals.forEach(function (vr, k) {
        var v = vr.values || [];
        while (v.length && v[v.length - 1].join('') === '') v.pop();  // tira linhas vazias do fim
        out.abas[pedir[k]] = v;
      });
    }
    return json_(out);
  } catch (err) {
    return json_({ ok: false, erro: String(err && err.message || err) });
  }
}

function listar_(q) {
  var busca = "mimeType = 'application/vnd.google-apps.spreadsheet' and trashed = false";
  if (q) busca += " and title contains '" + q.replace(/['\\]/g, '') + "'";
  var it = DriveApp.searchFiles(busca), out = [];
  while (it.hasNext() && out.length < 200) {
    var f = it.next();
    out.push({ id: f.getId(), nome: f.getName(), alterada_em: f.getLastUpdated().toISOString() });
  }
  return { ok: true, planilhas: out };
}

/** Sheets API só leitura, com o token da própria conta (escopo spreadsheets.readonly) */
function api_(caminho) {
  var r = UrlFetchApp.fetch('https://sheets.googleapis.com/v4/spreadsheets/' + caminho, {
    headers: { Authorization: 'Bearer ' + ScriptApp.getOAuthToken() }, muteHttpExceptions: true });
  var j = JSON.parse(r.getContentText());
  if (r.getResponseCode() !== 200) throw new Error((j.error && j.error.message) || ('HTTP ' + r.getResponseCode()));
  return j;
}

function json_(o) {
  return ContentService.createTextOutput(JSON.stringify(o)).setMimeType(ContentService.MimeType.JSON);
}
