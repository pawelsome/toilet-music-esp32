"""Przygotowanie utworow dla wc-music: bezpieczne nazwy + MP3 128k CBR 44.1kHz stereo (ffmpeg), rownolegle."""
import os, re, sys, json, subprocess, unicodedata, time
from concurrent.futures import ThreadPoolExecutor, as_completed

SRC_ROOT = r"E:\Muzyka\muzyka"
OUT_ROOT = os.path.join(os.path.dirname(os.path.abspath(__file__)), "out")
FFMPEG = r"C:\Users\pawel\AppData\Local\Microsoft\WinGet\Links\ffmpeg.exe"
AUDIO_EXT = {".mp3", ".wav", ".wma", ".m4a", ".aac", ".aif", ".aiff", ".flac", ".ogg", ".oga", ".opus", ".mp4", ".webm", ".mka"}
WORKERS = 6

PLAYLISTS = {  # id -> folder zrodlowy
    "lata-60": "60's",
    "lata-70": "70's",
    "lata-80": "80's",
    "lata-90": "90's",
    "disco-polo": "disko polo",
    "rock-n-roll": "Rock N Roll",
}
if len(sys.argv) > 2 and sys.argv[1] == "--one":
    # uzycie: prepare.py --one <id> <folder zrodlowy (pelna sciezka)>
    PLAYLISTS = {sys.argv[2]: sys.argv[3]}
    SRC_ROOT = ""

L_STROKE = "\u0142"   # l
L_STROKE_UP = "\u0141"  # L

def safe_name(name: str) -> str:
    base = os.path.splitext(name)[0].lower()
    base = base.replace(L_STROKE, "l").replace(L_STROKE_UP, "l")  # brak dekompozycji NFD
    base = unicodedata.normalize("NFD", base)
    base = "".join(ch for ch in base if unicodedata.category(ch) != "Mn")
    base = re.sub(r"[^a-z0-9]+", "_", base).strip("_")
    return (base or "track") + ".mp3"

def build_jobs():
    jobs = []
    for pid, folder in PLAYLISTS.items():
        src_dir = os.path.join(SRC_ROOT, folder) if SRC_ROOT else folder
        out_dir = os.path.join(OUT_ROOT, pid)
        os.makedirs(out_dir, exist_ok=True)
        reserved = {}
        for f in sorted(os.listdir(src_dir), key=str.lower):
            p = os.path.join(src_dir, f)
            if f.startswith(".") or not os.path.isfile(p) or os.path.splitext(f)[1].lower() not in AUDIO_EXT:
                continue
            name = safe_name(f)
            stem, ext = os.path.splitext(name)
            cand, i = name, 2
            while cand in reserved:
                cand = f"{stem}_{i}{ext}"; i += 1
            reserved[cand] = f
            jobs.append((pid, p, os.path.join(out_dir, cand), f))
        with open(os.path.join(out_dir, "_rename_map.json"), "w", encoding="utf-8") as fh:
            json.dump({v: k for k, v in reserved.items()}, fh, ensure_ascii=False, indent=1)
    return jobs

def convert(job):
    pid, src, dst, orig = job
    if os.path.isfile(dst) and os.path.getsize(dst) > 10000:
        return (pid, orig, "skip", "")
    tmp = dst + ".part.mp3"
    cmd = [FFMPEG, "-hide_banner", "-loglevel", "error", "-y", "-i", src, "-vn", "-ar", "44100", "-ac", "2",
           "-b:a", "128k", "-map_metadata", "0", "-id3v2_version", "3", tmp]
    try:
        r = subprocess.run(cmd, capture_output=True, text=True, timeout=600)
        if r.returncode == 0 and os.path.isfile(tmp) and os.path.getsize(tmp) > 10000:
            os.replace(tmp, dst)
            return (pid, orig, "ok", "")
        if os.path.isfile(tmp):
            os.remove(tmp)
        return (pid, orig, "bad", (r.stderr or "").strip()[-200:])
    except Exception as e:
        if os.path.isfile(tmp):
            os.remove(tmp)
        return (pid, orig, "bad", str(e)[-200:])

if __name__ == "__main__":
    sys.stdout.reconfigure(encoding="utf-8")
    jobs = build_jobs()
    print(f"jobs: {len(jobs)}", flush=True)
    t0 = time.time()
    stats = {}
    done = 0
    with ThreadPoolExecutor(max_workers=WORKERS) as ex:
        futs = [ex.submit(convert, j) for j in jobs]
        for fut in as_completed(futs):
            pid, orig, st, err = fut.result()
            stats.setdefault(pid, {"ok": 0, "skip": 0, "bad": 0})[st] += 1
            done += 1
            if st == "bad":
                print(f"BAD [{pid}] {orig}: {err}", flush=True)
            if done % 25 == 0 or done == len(jobs):
                print(f"progress {done}/{len(jobs)} ({time.time()-t0:.0f}s) {stats}", flush=True)
    print("DONE", json.dumps(stats), flush=True)
