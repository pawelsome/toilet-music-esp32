@echo off
set ARDUINO_CLI=C:\Program Files\Arduino CLI\arduino-cli.exe

"%ARDUINO_CLI%" compile --fqbn esp8266:esp8266:d1_mini "%~dp0..\firmware\wc_music_d1_mini_ota"
"%ARDUINO_CLI%" compile --fqbn esp32:esp32:esp32 "%~dp0..\firmware\wc_music_esp32_ota"

pause
