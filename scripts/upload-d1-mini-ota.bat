@echo off
set ARDUINO_CLI=C:\Program Files\Arduino CLI\arduino-cli.exe

"%ARDUINO_CLI%" upload -p wc-music-d1-mini --fqbn esp8266:esp8266:d1_mini "%~dp0..\firmware\wc_music_d1_mini_ota"
pause
