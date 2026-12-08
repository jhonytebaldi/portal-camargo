#!/usr/bin/env python3
"""Universidade Camargo — preparo automático dos vídeos de treinamento.

Parte MECÂNICA da rotina (a parte de escrever capítulos, tutorial, POP e
questões é do Claude, seguindo o README.md desta pasta):

  python3 processar.py fila                       lista os vídeos esperando
  python3 processar.py baixar ID                  marca "em processamento" e baixa o vídeo
  python3 processar.py transcrever ID [modelo]    legenda.vtt + transcricao.txt (modelo: medium | small | base)
  python3 processar.py quadros ID                 telas candidatas (mudanças de tela) em trabalho/ID/quadros/
  python3 processar.py quadro ID TEMPO NOME       uma tela em tamanho real  (TEMPO em segundos ou mm:ss)
  python3 processar.py gif ID INICIO FIM NOME     um GIF curto do trecho (máx. 10 s)
  python3 processar.py imagem ID ARQUIVO "Título" envia a imagem/GIF e imprime o código de marcação
  python3 processar.py entregar ID                envia legenda, capítulos e os rascunhos de trabalho/ID/
  python3 processar.py erro ID "mensagem"         devolve o vídeo com erro

Credenciais só por variável de ambiente: UC_TOKEN (obrigatória) e UC_BASE
(padrão https://portal.imobcamargo.com.br). Nada de segredo neste arquivo.
"""
import json, os, re, subprocess, sys, time

BASE = os.environ.get("UC_BASE", "https://portal.imobcamargo.com.br").rstrip("/")
TOKEN = os.environ.get("UC_TOKEN", "")
API = BASE + "/universidade/api.php"
AQUI = os.path.dirname(os.path.abspath(__file__))
TRAB = os.path.join(AQUI, "trabalho")
GLOSSARIO_BASE = ("Imobiliária Camargo, Portal Camargo, Omie, Omie Cash, Sicredi, Sicoob, Caixa Econômica, Asaas, Inter, OFX, PDF, "
                  "Busca Bancos, Alterador Omie, conciliação bancária, contas a pagar, contas a receber, boleto, nota fiscal, NF, "
                  "construtora, corretor, comissão, distrato, repasse, Vertical, MZ7, Robust, ZapSign")


def log(*a):
    print(*a, file=sys.stderr, flush=True)


def sair(msg, cod=1):
    log("ERRO:", msg); sys.exit(cod)


def http():
    import requests
    if not TOKEN:
        sair("defina UC_TOKEN (chave gerada em Universidade › Áreas).")
    s = requests.Session(); s.headers["X-Portal-Token"] = TOKEN
    return s


def api_get(acao, **params):
    r = http().get(API, params={"acao": acao, **params}, timeout=60)
    try:
        j = r.json()
    except Exception:
        sair(f"resposta inesperada do portal ({r.status_code}): {r.text[:200]}")
    if not j.get("ok"):
        sair(f"portal recusou '{acao}': {j.get('msg')}")
    return j


def api_post(acao, dados=None, arquivos=None, tolerar=False):
    r = http().post(API, data={"acao": acao, **(dados or {})}, files=arquivos, timeout=300)
    try:
        j = r.json()
    except Exception:
        sair(f"resposta inesperada do portal ({r.status_code}): {r.text[:200]}")
    if not j.get("ok") and not tolerar:
        sair(f"portal recusou '{acao}': {j.get('msg')}")
    return j


def pasta(item):
    d = os.path.join(TRAB, str(int(item))); os.makedirs(d, exist_ok=True); return d


def video_de(item):
    d = pasta(item)
    for n in sorted(os.listdir(d)):
        if n.startswith("video."):
            return os.path.join(d, n)
    sair(f"vídeo {item} ainda não foi baixado (rode: baixar {item}).")


def seg(t):
    """'83', '1:23', '01:23.5' → segundos"""
    s = 0.0
    for p in str(t).replace(",", ".").split(":"):
        s = s * 60 + float(p)
    return s


def hhmmss(s, sep="."):
    ms = int(round(s * 1000)); h, ms = divmod(ms, 3600000); m, ms = divmod(ms, 60000); x, ms = divmod(ms, 1000)
    return f"{h:02d}:{m:02d}:{x:02d}{sep}{ms:03d}"


def mmss(s):
    s = int(s); return f"{s // 60:02d}:{s % 60:02d}"


def duracao(arq):
    r = subprocess.run(["ffprobe", "-v", "error", "-show_entries", "format=duration", "-of", "csv=p=0", arq], capture_output=True, text=True)
    try:
        return float(r.stdout.strip())
    except ValueError:
        return 0.0


# ------------------------------------------------------------------ comandos

def cmd_fila():
    j = api_get("fila")
    os.makedirs(TRAB, exist_ok=True)
    json.dump(j, open(os.path.join(TRAB, "fila.json"), "w", encoding="utf-8"), ensure_ascii=False, indent=1)
    print(json.dumps({"na_fila": len(j["fila"]), "itens": [{k: i[k] for k in ("item_id", "titulo", "duracao", "tamanho")} | {"processo": i["processo"]["titulo"], "area": i["processo"]["area"]} for i in j["fila"]]}, ensure_ascii=False, indent=1))


def contexto(item):
    f = os.path.join(TRAB, "fila.json")
    if os.path.exists(f):
        j = json.load(open(f, encoding="utf-8"))
        for i in j.get("fila", []):
            if int(i["item_id"]) == int(item):
                return i, j.get("glossario", "")
    return None, ""


def cmd_baixar(item):
    ctx, _ = contexto(item)
    if not ctx:
        sair("rode 'fila' antes (o vídeo precisa estar na fila).")
    api_post("pegar", {"item_id": item})
    ext = os.path.splitext(ctx["arquivo"])[1].lower() or ".mp4"
    dest = os.path.join(pasta(item), "video" + ext)
    total = int(ctx["tamanho"])
    for tentativa in range(8):
        tem = os.path.getsize(dest) if os.path.exists(dest) else 0
        if tem >= total:
            break
        try:
            with http().get(API, params={"acao": "video", "i": item}, headers={"Range": f"bytes={tem}-"}, stream=True, timeout=120) as r:
                if r.status_code not in (200, 206):
                    sair(f"download recusado ({r.status_code}): {r.text[:200]}")
                with open(dest, "ab" if r.status_code == 206 else "wb") as f:
                    for bloco in r.iter_content(1 << 20):
                        f.write(bloco)
        except Exception as e:           # conexão caiu: retoma de onde parou
            log(f"download interrompido ({type(e).__name__}); retomando…"); time.sleep(3 * (tentativa + 1))
    tem = os.path.getsize(dest) if os.path.exists(dest) else 0
    if tem != total:
        sair(f"download incompleto: {tem} de {total} bytes")
    json.dump(ctx, open(os.path.join(pasta(item), "contexto.json"), "w", encoding="utf-8"), ensure_ascii=False, indent=1)
    print(json.dumps({"ok": True, "arquivo": dest, "bytes": tem, "duracao": round(duracao(dest), 1)}))


def cmd_transcrever(item, modelo="medium"):
    import numpy as np
    arq = video_de(item); d = pasta(item)
    _, gloss = contexto(item)
    try:
        from faster_whisper import WhisperModel
    except ImportError:
        subprocess.run([sys.executable, "-m", "pip", "install", "-q", "faster-whisper", "--break-system-packages"], timeout=900)
        from faster_whisper import WhisperModel
    # o áudio é decodificado pelo ffmpeg (o PyAV pré-instalado nas rodadas é incompatível com o faster-whisper)
    bruto = subprocess.run(["ffmpeg", "-loglevel", "error", "-i", arq, "-vn", "-f", "f32le", "-ac", "1", "-ar", "16000", "-"], capture_output=True).stdout
    audio = np.frombuffer(bruto, np.float32)
    if len(audio) < 16000:
        sair("o vídeo não tem áudio (ou tem menos de 1 segundo).")
    m = None
    for nome in [modelo, "small", "base"]:
        try:
            m = WhisperModel(nome, device="cpu", compute_type="int8"); modelo = nome; break
        except Exception as e:
            log(f"modelo {nome} indisponível ({type(e).__name__}); tentando o próximo…")
    if m is None:
        sair("nenhum modelo de transcrição pôde ser carregado.")
    t0 = time.time()
    prompt = "Treinamento interno da Imobiliária Camargo. Termos: " + GLOSSARIO_BASE + (", " + gloss if gloss else "") + "."
    segs, _ = m.transcribe(audio, language="pt", vad_filter=True, initial_prompt=prompt[:900], condition_on_previous_text=False)
    falas = []
    for s in segs:
        txt = s.text.strip()
        if txt:
            falas.append((float(s.start), float(s.end), txt))
    if not falas:
        sair("nenhuma fala reconhecida no vídeo (vídeo mudo?).")
    with open(os.path.join(d, "legenda.vtt"), "w", encoding="utf-8") as f:
        f.write("WEBVTT\n\n")
        for a, b, t in falas:
            f.write(f"{hhmmss(a)} --> {hhmmss(max(b, a + 0.5))}\n{t}\n\n")
    with open(os.path.join(d, "transcricao.txt"), "w", encoding="utf-8") as f:
        for a, b, t in falas:
            f.write(f"[{mmss(a)}] {t}\n")
    print(json.dumps({"ok": True, "modelo": modelo, "falas": len(falas), "audio_s": round(len(audio) / 16000), "levou_s": round(time.time() - t0),
                      "legenda": os.path.join(d, "legenda.vtt"), "transcricao": os.path.join(d, "transcricao.txt")}))


def cmd_quadros(item, maximo=36):
    """Telas candidatas: uma a cada mudança de tela (detecção de cena) + uma a cada 30 s como rede de segurança."""
    arq = video_de(item); d = os.path.join(pasta(item), "quadros"); os.makedirs(d, exist_ok=True)
    for n in os.listdir(d):
        os.remove(os.path.join(d, n))
    dur = duracao(arq)
    r = subprocess.run(["ffmpeg", "-hide_banner", "-i", arq, "-vf", "select='gt(scene,0.06)',showinfo", "-an", "-f", "null", "-"], capture_output=True, text=True)
    tempos = sorted(float(x) for x in re.findall(r"pts_time:([0-9.]+)", r.stderr))
    tempos += [t for t in range(0, int(dur), 30)]
    escolhidos = []
    for t in sorted(tempos):
        t = min(max(0.0, t + 0.6), max(0.0, dur - 0.2))          # um pouco depois da troca: a tela nova já assentou
        if not escolhidos or t - escolhidos[-1] >= 2.5:
            escolhidos.append(t)
    if len(escolhidos) > maximo:                                  # vídeo muito movimentado: espalha
        passo = len(escolhidos) / maximo
        escolhidos = [escolhidos[int(i * passo)] for i in range(maximo)]
    saida = []
    for t in escolhidos:
        nome = f"t_{int(t):05d}.jpg"
        subprocess.run(["ffmpeg", "-loglevel", "error", "-y", "-ss", f"{t:.2f}", "-i", arq, "-frames:v", "1", "-vf", "scale='min(1280,iw)':-2", "-q:v", "4", os.path.join(d, nome)])
        if os.path.exists(os.path.join(d, nome)):
            saida.append({"t": round(t, 1), "mmss": mmss(t), "arquivo": os.path.join(d, nome)})
    print(json.dumps({"ok": True, "duracao": round(dur, 1), "quadros": saida}, ensure_ascii=False, indent=1))


def cmd_quadro(item, tempo, nome):
    arq = video_de(item); d = os.path.join(pasta(item), "imagens"); os.makedirs(d, exist_ok=True)
    dest = os.path.join(d, re.sub(r"[^a-z0-9_-]", "-", nome.lower()) + ".png")
    subprocess.run(["ffmpeg", "-loglevel", "error", "-y", "-ss", f"{seg(tempo):.2f}", "-i", arq, "-frames:v", "1", "-vf", "scale='min(1600,iw)':-2", dest])
    if not os.path.exists(dest):
        sair("não consegui extrair a tela nesse tempo.")
    print(json.dumps({"ok": True, "arquivo": dest, "kb": os.path.getsize(dest) // 1024}))


def cmd_gif(item, ini, fim, nome):
    arq = video_de(item); d = os.path.join(pasta(item), "imagens"); os.makedirs(d, exist_ok=True)
    a, b = seg(ini), seg(fim)
    if b <= a:
        sair("FIM precisa ser depois de INICIO.")
    b = min(b, a + 10)
    dest = os.path.join(d, re.sub(r"[^a-z0-9_-]", "-", nome.lower()) + ".gif")
    for largura, fps in ((960, 8), (800, 6), (640, 5)):               # encolhe até caber em ~3,5 MB
        filtro = f"fps={fps},scale='min({largura},iw)':-2:flags=lanczos,split[a][b];[a]palettegen=max_colors=96[p];[b][p]paletteuse=dither=bayer:bayer_scale=4"
        subprocess.run(["ffmpeg", "-loglevel", "error", "-y", "-ss", f"{a:.2f}", "-t", f"{b - a:.2f}", "-i", arq, "-filter_complex", filtro, dest])
        if os.path.exists(dest) and os.path.getsize(dest) <= 3_500_000:
            break
    if not os.path.exists(dest):
        sair("não consegui gerar o GIF.")
    print(json.dumps({"ok": True, "arquivo": dest, "kb": os.path.getsize(dest) // 1024, "segundos": round(b - a, 1)}))


def cmd_imagem(item, arquivo, titulo):
    if not os.path.exists(arquivo):
        sair("arquivo não encontrado: " + arquivo)
    with open(arquivo, "rb") as f:
        j = api_post("imagem", {"item_id": item, "titulo": titulo}, {"arquivo": (os.path.basename(arquivo), f)})
    print(j["marcacao"])


def ler(d, nome):
    p = os.path.join(d, nome)
    return open(p, encoding="utf-8").read().strip() if os.path.exists(p) else ""


def cmd_entregar(item):
    d = pasta(item)
    legenda = ler(d, "legenda.vtt")
    if not legenda:
        sair("falta legenda.vtt (rode: transcrever).")
    caps = ler(d, "capitulos.txt")
    if not caps:
        sair("falta capitulos.txt (uma linha por capítulo: 'mm:ss Título').")
    it = ler(d, "instrucao.md"); it_titulo = ""; it_corpo = ""
    if it:
        linhas = it.splitlines()
        it_titulo = linhas[0].lstrip("# ").strip(); it_corpo = "\n".join(linhas[1:]).strip()
        if re.search(r"!\[[^\]]*\]\((?!midia\.php\?i=\d+\))", it_corpo):
            sair("instrucao.md tem imagem que não foi enviada: use o código devolvido por 'imagem' (midia.php?i=N).")
    dados = {"item_id": item, "legenda": legenda, "capitulos": caps, "it_titulo": it_titulo, "it_corpo": it_corpo,
             "pop": ler(d, "pop.md"), "questoes": ler(d, "questoes.txt"), "resumo": ler(d, "resumo.txt"), "nota": ler(d, "nota.txt")}
    j = api_post("entregar", dados)
    print(json.dumps(j, ensure_ascii=False))


def cmd_erro(item, msg):
    api_post("erro", {"item_id": item, "msg": msg})
    print(json.dumps({"ok": True}))


if __name__ == "__main__":
    a = sys.argv[1:]
    cmds = {"fila": (cmd_fila, 0, 0), "baixar": (cmd_baixar, 1, 1), "transcrever": (cmd_transcrever, 1, 2), "quadros": (cmd_quadros, 1, 1), "quadro": (cmd_quadro, 3, 3),
            "gif": (cmd_gif, 4, 4), "imagem": (cmd_imagem, 3, 3), "entregar": (cmd_entregar, 1, 1), "erro": (cmd_erro, 2, 2)}
    if not a or a[0] not in cmds or not (cmds[a[0]][1] <= len(a) - 1 <= cmds[a[0]][2]):
        print(__doc__); sys.exit(2)
    cmds[a[0]][0](*a[1:])
