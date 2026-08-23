@echo off
set ARDUINO_CLI=C:\Program Files\Arduino CLI\arduino-cli.exe
set PORT=%1

if "%PORT%"=="" (
  echo Uzycie: upload-esp32-usb.bat COM3
  pause
  exit /b 1
)

"%ARDUINO_CLI%" upload -p %PORT% --fqbn esp32:esp32:esp32 "%~dp0..\firmware\wc_music_esp32_ota"
pause
