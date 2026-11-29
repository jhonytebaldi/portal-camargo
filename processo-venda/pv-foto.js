/* processo-venda/pv-foto.js — prepara a foto antes de enviar (cliente e corretor).
   Toda foto vira JPEG com no máximo 2200 px no lado maior: envia rápido, cabe no limite do servidor
   e abre em qualquer navegador na conferência (a foto HEIC do iPhone não abriria).
   Também olha se a foto parece pequena, escura ou borrada — só avisa, não impede.
   PVFoto.preparar(arquivo, limiteEmBytes) → Promise<{arquivo, aviso}> ; rejeita com Error(mensagem para a pessoa). */
(function () {
  'use strict';
  const MB = b => Math.max(1, Math.floor(b / 1048576));
  async function abrir(f) {
    if (window.createImageBitmap) { try { return await createImageBitmap(f, {imageOrientation: 'from-image'}); } catch (e) { try { return await createImageBitmap(f); } catch (e2) { /* tenta pelo <img> */ } } }
    return await new Promise((ok, erro) => { const u = URL.createObjectURL(f), im = new Image(); im.onload = () => { URL.revokeObjectURL(u); ok(im); }; im.onerror = () => { URL.revokeObjectURL(u); erro(new Error('x')); }; im.src = u; });
  }
  function qualidade(img, w0, h0) {
    if (Math.max(w0, h0) < 900) return 'Esta foto está pequena e pode ficar ilegível.';
    const e = 480 / Math.max(w0, h0), w = Math.round(w0 * e), h = Math.round(h0 * e);
    const cv = document.createElement('canvas'); cv.width = w; cv.height = h;
    const cx = cv.getContext('2d', {willReadFrequently: true}); cx.drawImage(img, 0, 0, w, h);
    const px = cx.getImageData(0, 0, w, h).data, g = new Float32Array(w * h);
    for (let i = 0; i < w * h; i++) g[i] = 0.299 * px[i * 4] + 0.587 * px[i * 4 + 1] + 0.114 * px[i * 4 + 2];
    let s = 0, s2 = 0, n = 0, luz = 0;
    for (let y = 1; y < h - 1; y++) for (let x = 1; x < w - 1; x++) { const i = y * w + x, l = g[i - 1] + g[i + 1] + g[i - w] + g[i + w] - 4 * g[i]; s += l; s2 += l * l; n++; luz += g[i]; }
    if (luz / n < 45) return 'Esta foto está muito escura.';
    if (s2 / n - (s / n) * (s / n) < 35) return 'Esta foto parece borrada.';
    return '';
  }
  function jpeg(img, w0, h0, lado, q) {
    const e = Math.min(1, lado / Math.max(w0, h0)), w = Math.round(w0 * e), h = Math.round(h0 * e);
    const cv = document.createElement('canvas'); cv.width = w; cv.height = h;
    const cx = cv.getContext('2d'); cx.fillStyle = '#fff'; cx.fillRect(0, 0, w, h); cx.drawImage(img, 0, 0, w, h);
    return new Promise(ok => cv.toBlob(ok, 'image/jpeg', q));
  }
  async function preparar(f, limite) {
    limite = limite || 15 * 1048576;
    const ehFoto = /^image\//.test(f.type) || /\.(jpe?g|png|webp|heic|heif)$/i.test(f.name);
    if (!ehFoto) {
      if (f.size > limite) throw new Error('Este arquivo tem ' + MB(f.size) + ' MB e o limite é de ' + MB(limite) + ' MB. Envie um arquivo menor ou divida em partes.');
      return {arquivo: f, aviso: ''};
    }
    let img;
    try { img = await abrir(f); }
    catch (e) {
      if (/hei[cf]/i.test(f.type) || /\.hei[cf]$/i.test(f.name)) throw new Error('Esta foto está no formato HEIC, que não abre aqui. Tire a foto pelo próprio botão de enviar, ou mande em JPG ou PDF.');
      if (f.size > limite) throw new Error('Esta foto tem ' + MB(f.size) + ' MB e o limite é de ' + MB(limite) + ' MB.');
      return {arquivo: f, aviso: ''};                       // formato que o navegador não abre mas o servidor pode aceitar
    }
    const w0 = img.width || img.naturalWidth, h0 = img.height || img.naturalHeight;
    let aviso = ''; try { aviso = qualidade(img, w0, h0); } catch (e) { /* segue sem a checagem */ }
    let b = await jpeg(img, w0, h0, 2200, 0.85);
    if (b && b.size > limite) b = await jpeg(img, w0, h0, 1600, 0.75);
    if (!b) { if (f.size > limite) throw new Error('Esta foto é grande demais para enviar.'); return {arquivo: f, aviso}; }
    if (b.size > limite) throw new Error('Esta foto é grande demais para enviar, mesmo reduzida. Tire de novo, mais de perto e sem zoom.');
    if (f.type === 'image/jpeg' && f.size <= b.size && f.size <= limite) return {arquivo: f, aviso};   // já estava pequena: manda a original
    return {arquivo: new File([b], f.name.replace(/\.[^.]+$/, '') + '.jpg', {type: 'image/jpeg'}), aviso};
  }
  window.PVFoto = {preparar};
})();
