@echo off
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0update-wc-playlist.ps1" -RenameFiles -OptimizeAudio -AudioBitrate 128k
pause
