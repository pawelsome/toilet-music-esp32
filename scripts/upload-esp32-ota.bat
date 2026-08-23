@echo off
set ARDUINO_CLI=C:\Program Files\Arduino CLI\arduino-cli.exe

"%ARDUINO_CLI%" upload -p wc-music-esp32 --fqbn esp32:esp32:esp32 "%~dp0..\firmware\wc_music_esp32_ota"
pause
