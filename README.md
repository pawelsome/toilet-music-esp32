# WC Music ESP32

Event-aware toilet music powered by an ESP32, a tiny I2S amplifier and a NAS.

When the WC light turns on, the ESP32 powers up, connects to Wi-Fi, downloads
today's dynamic playlist from the NAS and starts playing random MP3s through the
speaker. When the light goes off, the device loses power. No buttons, no app, no
manual routine.

![WC Music hardware diagram](docs/hardware-diagram.svg)

## What It Does

- Plays music automatically whenever the bathroom light is on.
- Builds a fresh playlist from a calendar of events, seasons and special days.
- Supports event-only playlists or weighted mixes with the default music pool.
- Lets you force any playlist for a few minutes or hours from the web panel or
  Home Assistant.
- Supports time-based volume rules, for example 30% after 22:00 and 100% after
  07:00, with a one-click schedule disable.
- Logs ESP starts as WC visits and exposes simple JSON status for dashboards.
- Installs as a local PWA, so the admin panel can live on your phone home
  screen.
- Includes a mobile-first "Now Playing" screen, QR install page and quick modes
  such as Dinner, Party, Quiet Night and Festival.
- Keeps the firmware simple: it only downloads `wc-config.txt` and
  `wc-playlist.txt`, then streams MP3 URLs over HTTP.

The fun part is the event calendar. You can make the toilet switch moods for
Tomorrowland weekends, Halloween, Christmas, Easter, birthdays, football finals,
New Year's Eve, a dinner party, a house party, a quiet spa evening, or any other
occasion that deserves its own soundtrack.

## How It Works

1. The light circuit powers the ESP32 only while the WC light is on.
2. On boot, the ESP32 connects to Wi-Fi and downloads:
   - `config/wc-config.txt` for runtime settings such as `gain=0.25`
   - `config/wc-playlist.txt`, dynamically rewritten to `playlist.php`
3. `playlist.php` checks `config/events.json`, picks the active event with the
   highest priority, builds a playlist and returns plain MP3 URLs.
4. The firmware streams a random track through an I2S DAC/amplifier such as a
   MAX98357A.
5. Each ESP fetch can be logged as a visit and optionally sent to Home Assistant
   through a webhook.

```text
WC light switch -> ESP32 boot -> Wi-Fi -> NAS playlist endpoint -> MP3 stream -> I2S amp -> speaker
                                      -> Home Assistant webhook/status API
```

## Hardware

| Part | Notes |
| --- | --- |
| ESP32 DevKit | Main firmware target. Powered from the WC light circuit through a safe, isolated 5 V supply. |
| MAX98357A or similar I2S amplifier | ESP32 default pins: BCLK GPIO26, LRC GPIO25, DIN GPIO22. |
| Speaker | Match impedance/power to the amplifier module. |
| NAS or small server | Apache + PHP 8, serves MP3 files and generates playlists. |
| Optional Wemos D1 mini / ESP8266 | Alternative firmware variant is included. |

Do not connect mains voltage directly to the ESP32. Use a proper certified AC/DC
power supply or ask an electrician to handle the light-circuit side.

## Repository Layout

```text
firmware/wc_music_esp32_ota/     Arduino sketch for ESP32, OTA, I2S and HTTP MP3 streaming
firmware/wc_music_d1_mini_ota/   ESP8266 / Wemos D1 mini variant
server/                          NAS web root files: playlist.php, admin panel and shared PHP library
config-examples/                 Example events.json, settings.json and wc-config.txt
home-assistant/                  REST sensors, override command and visit webhook automation
scripts/                         Windows helpers for compile/upload/OTA and playlist maintenance
tools/                           Python tools for MP3 preparation and free starter music fetching
docs/                            Hardware diagram and project documentation assets
```

Music files are intentionally not committed. A good starter pool can be calm
Creative Commons music, local MP3s you own, or short event-specific folders under
`events/<event-id>/`.

## Event Playlists

Events live in `config/events.json`. Each event can define:

- `yearly` rules, for dates like `12-24` to `12-26`
- `range` rules, for one-off periods such as a festival weekend
- `easter` offsets, for Easter-related days
- `weekday` rules, for recurring weekend or dinner playlists
- optional time windows, including ranges that pass midnight
- priority, so Christmas can beat a generic weekend rule
- `only` mode or `mix` mode with a configurable event ratio

Example ideas:

| Event | Suggested mode |
| --- | --- |
| Tomorrowland | `mix`, 60-70% festival tracks during the event weekends |
| Halloween | `mix` or `only`, spooky tracks on October 31 |
| Christmas | `only`, December 24-26 |
| Birthday | `only`, one yearly date with personal favorites |
| Dinner | `mix`, weekday/time-window rule with quiet background music |
| Party | temporary override for 3-8 hours |
| Spa / relax | default pool or a low-priority evening event |

## Web Panel

Open:

```text
http://NAS/wc-music/admin/
```

The panel lets you:

- use a phone-friendly "Now Playing" screen for daily control
- scan a QR code from the install screen and add the panel as a PWA
- trigger quick presets for Dinner, Party, Quiet Night and Festival
- see what would play right now or on a simulated date
- force an event playlist for a limited time
- edit event rules, priorities, icons and modes
- upload MP3 files into event folders
- link tracks from the default `songs/` pool without copying them
- sanitize file names and optimize MP3 files to CBR 128 kbps
- adjust ESP gain for the next boot
- configure a daily gain schedule, such as quiet nights and normal mornings
- inspect recent playlist fetches and visit counters

The panel is intended for a trusted LAN and has no login system.

## JSON API

`server/admin/api.php` exposes:

| Endpoint | Purpose |
| --- | --- |
| `?action=status` | Current event, mode, track counts, visits, override and upcoming events. |
| `?action=preview&date=2026-12-24` | Simulate what would play on a given date. |
| `?action=override&event=<id>&hours=3` | Force an event playlist. Use `event=default` for the default pool. |
| `?action=quick_preset&preset=party` | Apply a quick mode with matching playlist, duration and gain. |
| `?action=override&clear=1` | Clear the current override. |
| `?action=gain&value=0.3` | Save ESP output gain. |
| `?action=gain_schedule` | Read or update the time-based gain schedule. |
| `?action=events` | List configured events with rule summaries. |
| `?action=log&n=20` | Return recent playlist fetches and visit counters. |

## Home Assistant

Use:

- `home-assistant/configuration-snippet.yaml` for REST sensors and override
  commands
- `home-assistant/automation-wc-music.yaml` for the visit webhook automation

Replace the sample NAS address, Home Assistant address and webhook ID with your
local values.

## Installation

1. Copy `server/` to your NAS web root as `wc-music/`.
2. Create writable directories on the NAS: `songs/`, `events/`, `logs/` and
   `config/`.
3. Copy the files from `config-examples/*.example` into `config/` and remove the
   `.example` suffix.
4. Enable Apache `mod_rewrite` and `AllowOverride All`, so
   `config/wc-playlist.txt` can be served by `playlist.php`.
5. Put MP3 files into `songs/`. For best compatibility use CBR 128 kbps,
   44.1 kHz stereo.
6. Edit the ESP firmware with your Wi-Fi SSID, password, OTA password and NAS
   URL.
7. Flash by USB, for example:

```bat
scripts\upload-esp32-usb.bat COM3
```

After the first flash, OTA updates can use:

```bat
scripts\upload-esp32-ota.bat 192.168.1.50
```

## MP3 Preparation

Use the included helpers to make ESP-friendly audio:

```powershell
scripts\update-wc-playlist.ps1 -RenameFiles -OptimizeAudio
```

or:

```bash
python tools/prepare_playlists.py
```

The firmware has a `MAX_TRACKS` limit of 160. The server setting
`max_tracks` should stay aligned with that value.

## Security Notes

- Keep real Wi-Fi credentials, OTA passwords and local `config/settings.json`
  out of git.
- The admin panel is designed for a private LAN, not for the public internet.
- PWA installation works best over HTTPS. Put the panel behind a local HTTPS
  reverse proxy such as Caddy, Nginx Proxy Manager or your NAS reverse proxy.
- The ESP32 must be powered through a safe isolated power supply. Treat the
  light circuit as mains-voltage work.

## Other audio formats (opus, m4a, flac, ...)

The ESP32 firmware decodes **MP3 only**. The admin panel accepts other formats (`m4a, aac, opus, ogg, oga, flac, wav, wma, mp4, webm, ...`)
and converts them on the server to MP3 128 kb/s CBR / 44.1 kHz / stereo (tags are kept) using **ffmpeg**.
QNAP ships a 2011 ffmpeg without an MP3 encoder, so put a modern static build (e.g. johnvansickle.com/ffmpeg) at
`/share/CACHEDEV1_DATA/wc-music-bin/ffmpeg` or point `"ffmpeg"` in `config/settings.json` to it. Without ffmpeg the panel falls back
to `.mp3` only; on a PC you can batch-convert with `tools/prepare_playlists.py` (same encoder settings).
