# 🚽🎵 toilet-music-esp32 (wc-music)

Muzyka w toalecie: gdy zapala się światło w WC, ESP32 dostaje zasilanie, pobiera z NAS-a
**playlistę na dziś** (kalendarz wydarzeń: święta, urodziny, mundial, festiwale…) i gra losowo
przez wzmacniacz I2S, aż światło zgaśnie. Zero przycisków, zero aplikacji — samo działa.

```
[włącznik światła WC]──zasilanie──▶[ESP32 + I2S DAC/wzmacniacz]──WiFi──▶ GET /wc-music/config/wc-playlist.txt
                                                                          │  (rewrite → playlist.php)
                                   [NAS: Apache + PHP]  ◀──────────────────┘
                                    ├─ kalendarz wydarzeń (events.json) → playlista na dziś
                                    ├─ panel WWW /wc-music/admin/  (wydarzenia, upload MP3, wymuszenia, gain)
                                    └─ webhook + JSON API ──▶ [Home Assistant]  (sensory wizyt, wymuszanie playlist)
```

## Sprzęt

| Element | Uwagi |
|---|---|
| ESP32 (albo Wemos D1 mini / ESP8266 — drugi wariant firmware) | zasilany z obwodu światła WC |
| DAC/wzmacniacz I2S, np. MAX98357A | ESP32: BCLK=GPIO26, LRC=GPIO25, DIN=GPIO22 |
| Głośnik | |
| NAS/serwer z Apache + PHP 8 (u mnie QNAP) | serwuje MP3 i generuje playlisty |

## Struktura repo

```
firmware/wc_music_esp32_ota/     szkic Arduino dla ESP32 (OTA, I2S, streaming MP3 po HTTP)
firmware/wc_music_d1_mini_ota/   wariant dla ESP8266/D1 mini
server/                          pliki na NAS → /share/Web/wc-music/  (playlist.php, lib/, admin/, .htaccess)
config-examples/                 events.json / settings.json / wc-config.txt — przykłady (na NAS-ie w config/)
home-assistant/                  snippet do configuration.yaml + automatyzacja webhooka
scripts/                         narzędzia Windows: kompilacja/OTA (arduino-cli), porządkowanie MP3 (ffmpeg)
tools/                           prepare_playlists.py (masowa konwersja do 128k CBR + bezpieczne nazwy),
                                 fetch_free_spa.py (spokojna muzyka CC BY z incompetech.com)
```

W repo **nie ma plików muzycznych** (prawa autorskie). Startowa playlista „spa” u mnie to utwory
Kevina MacLeoda z [incompetech.com](https://incompetech.com) — licencja CC BY 4.0 (wymagane wskazanie autora).

## Jak to działa

1. Firmware przy starcie pobiera `config/wc-config.txt` (`gain=0.25`) i `config/wc-playlist.txt`
   (max 160 linii URL-i MP3), potem w pętli losuje utwory. Restart = nowa playlista.
2. Na NAS-ie `.htaccess` przepisuje `config/wc-playlist.txt` → `playlist.php`, który:
   - liczy **aktywne wydarzenia** na dziś (`config/events.json`): reguły `yearly` (MM-DD, może
     przechodzić przez Nowy Rok), `range` (zakres dat), `easter` (± dni od Wielkanocy, liczonej
     automatycznie), `weekday` (dni tygodnia) + opcjonalne okno godzinowe; wygrywa najwyższy priorytet,
   - tryb `only` (tylko utwory wydarzenia z `events/<id>/`) albo `mix` (dolosowane do puli `songs/`
     w zadanej proporcji — ESP losuje z listy, więc proporcja = prawdopodobieństwo),
   - obsługuje **wymuszenie** (override) na X godzin — z panelu albo z Home Assistant,
   - loguje każde pobranie (start ESP = wizyta w WC) i opcjonalnie woła webhook HA,
   - w razie problemu zawsze zwraca awaryjnie pulę `songs/` (ESP nigdy nie zostaje bez muzyki).
3. Panel `http://NAS/wc-music/admin/` — podgląd co gra, symulacja dowolnej daty, nadchodzące
   wydarzenia, edycja reguł, upload MP3 (z sanityzacją nazw), linkowanie utworów z puli
   (symlinki, bez kopii), optymalizacja ffmpeg do CBR 128k, głośność, statystyki wizyt.

## API (`server/admin/api.php`)

| Akcja | Opis |
|---|---|
| `?action=status` | co gra, wizyty dziś/7 dni, ostatnia wizyta (ISO), override, nadchodzące |
| `?action=preview&date=2026-12-24` | co grałoby danego dnia (+ pełna lista) |
| `?action=override&event=<id>&hours=3` / `&clear=1` | wymuś / odwołaj playlistę |
| `?action=gain&value=0.3` | głośność ESP |
| `?action=events`, `?action=log&n=20` | lista wydarzeń, log pobrań |

## Home Assistant

`home-assistant/configuration-snippet.yaml` → sensory REST (aktywna playlista, wizyty dziś/7 dni,
ostatnia wizyta) i `rest_command` do wymuszania playlist z automatyzacji.
`home-assistant/automation-wc-music.yaml` → webhook: każde wejście do WC ląduje w Dzienniku HA
i natychmiast odświeża sensory. Wstaw własny `webhook_id` i adresy.

## Instalacja (skrót)

1. Skopiuj `server/` do katalogu WWW NAS-a jako `wc-music/` + utwórz `songs/`, `events/`, `logs/`,
   `config/` (z plików `config-examples/*.example`). Wymagane: PHP 8, `mod_rewrite`, `AllowOverride All`.
2. Wgraj MP3 do `songs/` (najlepiej CBR 128k/44.1kHz — `tools/prepare_playlists.py` albo
   `scripts/update-wc-playlist.ps1 -RenameFiles -OptimizeAudio`).
3. W firmware ustaw SSID/hasło WiFi, hasło OTA i adres NAS-a; wgraj przez USB
   (`scripts/upload-esp32-usb.bat COM3`), potem aktualizacje przez OTA.
4. Panel: `http://NAS/wc-music/admin/` — dodaj wydarzenia i utwory. Gotowe.

> **Sekrety:** w plikach są placeholdery (`TWOJE_WIFI_SSID` itd.) — uzupełnij lokalnie,
> nie commituj prawdziwych haseł ani `config/settings.json` (jest w `.gitignore`).
