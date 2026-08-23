@echo off
set ARDUINO_CLI=C:\Program Files\Arduino CLI\arduino-cli.exe
set PORT=%1

if "%PORT%"=="" (
  echo Uzycie: upload-d1-mini-usb.bat COM3
  pause
  exit /b 1
)

"%ARDUINO_CLI%" upload -p %PORT% --fqbn esp8266:esp8266:d1_mini "%~dp0..\firmware\wc_music_d1_mini_ota"
pause
