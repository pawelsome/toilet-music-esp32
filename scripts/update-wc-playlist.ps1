param(
    [switch]$RenameFiles,
    [switch]$OptimizeAudio,
    [string]$AudioBitrate = "128k",
    [string]$BaseUrl = "http://192.168.1.100/wc-music/songs/"
)

$ErrorActionPreference = "Stop"

$scriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$rootDir = Split-Path -Parent $scriptDir
$songsDir = Join-Path $rootDir "songs"
$configDir = Join-Path $rootDir "config"
$logsDir = Join-Path $rootDir "logs"
$backupRoot = Join-Path $rootDir "backup"

$playlistPath = Join-Path $configDir "wc-playlist.txt"
$renameLogPath = Join-Path $logsDir "wc-rename-log.csv"
$audioLogPath = Join-Path $logsDir "wc-audio-optimize-log.csv"
$backupDir = Join-Path $backupRoot "original-mp3"
$badDir = Join-Path $backupRoot "bad-mp3"

function Convert-ToSafeName {
    param([string]$Name)

    $baseName = [System.IO.Path]::GetFileNameWithoutExtension($Name).ToLowerInvariant()
    $baseName = $baseName -replace "\u0142", "l" -replace "\u0141", "l"

    $normalized = $baseName.Normalize([Text.NormalizationForm]::FormD)
    $chars = New-Object System.Collections.Generic.List[char]

    foreach ($char in $normalized.ToCharArray()) {
        $category = [Globalization.CharUnicodeInfo]::GetUnicodeCategory($char)
        if ($category -ne [Globalization.UnicodeCategory]::NonSpacingMark) {
            $chars.Add($char)
        }
    }

    $safe = -join $chars
    $safe = $safe -replace "[^a-z0-9]+", "_"
    $safe = $safe.Trim("_")

    if ([string]::IsNullOrWhiteSpace($safe)) {
        $safe = "track"
    }

    return "$safe.mp3"
}

function Get-UniqueName {
    param(
        [string]$Name,
        [hashtable]$Reserved
    )

    $stem = [System.IO.Path]::GetFileNameWithoutExtension($Name)
    $ext = [System.IO.Path]::GetExtension($Name)
    $candidate = $Name
    $counter = 2

    while ($Reserved.ContainsKey($candidate.ToLowerInvariant())) {
        $candidate = "$stem`_$counter$ext"
        $counter++
    }

    $Reserved[$candidate.ToLowerInvariant()] = $true
    return $candidate
}

function Optimize-Mp3File {
    param(
        [System.IO.FileInfo]$Mp3,
        [string]$Bitrate,
        [string]$BackupDirectory
    )

    if (-not (Get-Command ffmpeg -ErrorAction SilentlyContinue)) {
        throw "Brak ffmpeg w PATH. Zainstaluj ffmpeg albo uruchom bez -OptimizeAudio."
    }

    if (-not (Test-Path -LiteralPath $BackupDirectory)) {
        New-Item -ItemType Directory -Path $BackupDirectory | Out-Null
    }

    $backupPath = Join-Path $BackupDirectory $Mp3.Name
    if (-not (Test-Path -LiteralPath $backupPath)) {
        Copy-Item -LiteralPath $Mp3.FullName -Destination $backupPath
    }

    $tempPath = Join-Path $songsDir ("." + $Mp3.BaseName + ".optimized.tmp.mp3")
    if (Test-Path -LiteralPath $tempPath) {
        Remove-Item -LiteralPath $tempPath -Force
    }

    & ffmpeg -hide_banner -loglevel error -y `
        -i $backupPath `
        -vn `
        -ar 44100 `
        -ac 2 `
        -b:a $Bitrate `
        -map_metadata 0 `
        $tempPath

    if ($LASTEXITCODE -ne 0 -or -not (Test-Path -LiteralPath $tempPath)) {
        if (Test-Path -LiteralPath $tempPath) {
            Remove-Item -LiteralPath $tempPath -Force
        }
        throw "ffmpeg nie przekonwertowal pliku: $($Mp3.Name)"
    }

    Move-Item -LiteralPath $tempPath -Destination $Mp3.FullName -Force
}

foreach ($dir in $songsDir, $configDir, $logsDir, $backupRoot) {
    if (-not (Test-Path -LiteralPath $dir)) {
        New-Item -ItemType Directory -Path $dir | Out-Null
    }
}

if (-not $BaseUrl.EndsWith("/")) {
    $BaseUrl += "/"
}

$renameLog = New-Object System.Collections.Generic.List[string]
$renameLog.Add("old_name,new_name")

$mp3Files = Get-ChildItem -LiteralPath $songsDir -Filter "*.mp3" -File | Sort-Object Name

if ($RenameFiles) {
    $reservedNames = @{}

    foreach ($mp3 in $mp3Files) {
        $safeName = Get-UniqueName -Name (Convert-ToSafeName $mp3.Name) -Reserved $reservedNames

        if ($mp3.Name -cne $safeName) {
            $targetPath = Join-Path $songsDir $safeName
            Move-Item -LiteralPath $mp3.FullName -Destination $targetPath
            $renameLog.Add(('"{0}","{1}"' -f ($mp3.Name -replace '"', '""'), ($safeName -replace '"', '""')))
        }
    }

    $mp3Files = Get-ChildItem -LiteralPath $songsDir -Filter "*.mp3" -File | Sort-Object Name
}

$audioLog = New-Object System.Collections.Generic.List[string]
$audioLog.Add("file,status,bitrate,sample_rate,channels,message")

if ($OptimizeAudio) {
    foreach ($mp3 in $mp3Files) {
        Write-Host "Konwertuje audio: $($mp3.Name)"
        try {
            Optimize-Mp3File -Mp3 $mp3 -Bitrate $AudioBitrate -BackupDirectory $backupDir
            $audioLog.Add(('"{0}","ok","{1}","44100","2",""' -f ($mp3.Name -replace '"', '""'), $AudioBitrate))
        } catch {
            if (-not (Test-Path -LiteralPath $badDir)) {
                New-Item -ItemType Directory -Path $badDir | Out-Null
            }

            $badPath = Join-Path $badDir $mp3.Name
            Move-Item -LiteralPath $mp3.FullName -Destination $badPath -Force

            $message = $_.Exception.Message -replace '"', '""'
            $audioLog.Add(('"{0}","bad","","","","{1}"' -f ($mp3.Name -replace '"', '""'), $message))
            Write-Host "Pominieto uszkodzony MP3: $($mp3.Name)"
        }
    }

    $mp3Files = Get-ChildItem -LiteralPath $songsDir -Filter "*.mp3" -File | Sort-Object Name
}

$entries = $mp3Files | ForEach-Object {
    if ($RenameFiles) {
        $BaseUrl + $_.Name
    } else {
        $BaseUrl + [Uri]::EscapeDataString($_.Name)
    }
}

$utf8NoBom = New-Object System.Text.UTF8Encoding($false)
[System.IO.File]::WriteAllLines($playlistPath, [string[]]$entries, $utf8NoBom)

Write-Host "Zaktualizowano wc-playlist.txt: $($entries.Count) plikow MP3."
if ($RenameFiles) {
    [System.IO.File]::WriteAllLines($renameLogPath, [string[]]$renameLog, $utf8NoBom)
    Write-Host "Zapisano log zmian nazw: wc-rename-log.csv"
}

if ($OptimizeAudio) {
    [System.IO.File]::WriteAllLines($audioLogPath, [string[]]$audioLog, $utf8NoBom)
    Write-Host "Zoptymalizowano MP3 do CBR $AudioBitrate, 44.1 kHz, stereo."
    Write-Host "Backup oryginalow: backup/original-mp3"
}
