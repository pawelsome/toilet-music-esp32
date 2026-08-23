@echo off
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0update-wc-playlist.ps1" -RenameFiles
pause
