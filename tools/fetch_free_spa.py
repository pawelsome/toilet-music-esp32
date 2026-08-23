"""Pobiera spokojne utwory Kevina MacLeoda (incompetech.com, CC BY 4.0) jako starter playlisty 'spa'."""
import os, sys, time, urllib.request, urllib.parse

OUT = os.path.join(os.path.dirname(os.path.abspath(__file__)), "spa_src")
os.makedirs(OUT, exist_ok=True)
BASE = "https://incompetech.com/music/royalty-free/mp3-royaltyfree/"
TITLES = [
    # klasyka (nagrania Kevina MacLeoda)
    "Gymnopedie No 1", "Gymnopedie No 2", "Gymnopedie No 3", "Clair de Lune", "Moonlight Sonata",
    "Prelude in C - BWV 846", "Canon in D Major", "Air Prelude", "Morning",
    # ambient / relaks
    "Meditation Impromptu 01", "Meditation Impromptu 02", "Meditation Impromptu 03", "Relaxing Piano Music",
    "Healing", "Heavenly", "Immersed", "Floating Cities", "Frozen Star", "Frost Waltz", "Deep Haze", "Fluidscape",
    "Calmant", "Dreamy Flashback", "Eternal Hope", "Peace of Mind", "Tranquility", "Water Lily", "Wisps of Whorls",
    "Blue Feather", "Sincerely", "Sovereign", "Long Note One", "Long Note Two", "Long Note Three", "Long Note Four",
    "Garden Music", "Dream Culture", "Dreams Become Real", "Almost Bliss", "Bittersweet", "Thinking Music",
    "Touching Moments One - Pulse", "Touching Moments Two - Higher", "Touching Moments Three - Roundabout",
    "Touching Moments Four - Melody", "Touching Moments Five - Piano", "Touching Moments Six - Voice",
    "Wholesome", "Easy Lemon", "Dewdrop Fantasy", "Light Awash", "Private Reflection", "Heartwarming",
    "Beauty Flow", "Inner Light", "Evening Fall (Harp)", "Evening Fall (Piano)", "Ethereal Relaxation",
    "Serene", "Soft Light", "Gentle", "Reawakening", "Sunday Dub", "Lazy Day", "Soothing", "Mesmerize",
    "Satiate - only percussion", "Satiate Strings", "Despair and Triumph", "Silver Flame", "Nocturne",
    "Agnus Dei X", "Anamalie", "Cambodian Odyssey", "Virtutes Instrumenti", "Virtutes Vocis",
]
sys.stdout.reconfigure(encoding="utf-8")
ok = bad = 0
for t in TITLES:
    url = BASE + urllib.parse.quote(t) + ".mp3"
    dst = os.path.join(OUT, t + ".mp3")
    if os.path.isfile(dst) and os.path.getsize(dst) > 500000:
        print("skip", t); ok += 1; continue
    try:
        req = urllib.request.Request(url, headers={"User-Agent": "Mozilla/5.0 wc-music-spa/1.0"})
        with urllib.request.urlopen(req, timeout=60) as r:
            data = r.read()
        if len(data) > 500000 and (data[:3] == b"ID3" or data[:2] == b"\xff\xfb" or data[:2] == b"\xff\xf3"):
            with open(dst, "wb") as fh:
                fh.write(data)
            print(f"OK   {t} ({len(data)//1024} kB)", flush=True); ok += 1
        else:
            print(f"NOPE {t} (size {len(data)})", flush=True); bad += 1
    except Exception as e:
        print(f"MISS {t}: {str(e)[:60]}", flush=True); bad += 1
    time.sleep(0.4)
print(f"DONE ok={ok} missing={bad}")
