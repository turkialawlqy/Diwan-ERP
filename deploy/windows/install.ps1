<#
.SYNOPSIS
    Diwan ERP - complete one-click install on Windows 10/11 (run Diwan-Setup.bat).

.DESCRIPTION
    Sets up everything under C:\Diwan, on a computer with nothing installed:
      - Microsoft Visual C++ runtime (needed by PHP)
      - portable PHP 8.3, MariaDB (MySQL-compatible) and the Caddy web server
        (its official release on github.com/caddyserver/caddy, checked by SHA-512)
      - the latest ready-built release of the system (libraries + interface)
      - database, .env (local install mode), database tables
      - background tasks at start-up: database service, web server (Caddy +
        php-cgi workers), queue and scheduler, daily update
      - firewall rule for the office network, desktop and Start menu shortcuts
    Safe to run again: keeps the database, settings and uploaded files.

    Console messages are English: Windows consoles do not render Arabic well.
    Windows PowerShell 5.1 compatible (no ?? / ternaries). Run as administrator.

.NOTES
    Options (environment variables): DIWAN_DIR (C:\Diwan), DIWAN_PORT (8000),
    DIWAN_PACKAGE (path or URL of diwan-erp.zip).
    What the window shows also goes to logs\install.log (C:\Diwan\logs\install.log); when a run
    fails, logs\install-error.txt says at which step and why (never a password).
    The last line marks the end of the file: Diwan-Setup.bat runs only a complete download.
    The functions are tested on Windows by tests/windows (Pester, CI "Windows installer").
#>

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue' # Invoke-WebRequest is very slow with a progress bar
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12

$Repo = 'turkialawlqy/Diwan-ERP'
$Root = if ($env:DIWAN_DIR) { $env:DIWAN_DIR } else { 'C:\Diwan' }
$PackageUrl = if ($env:DIWAN_PACKAGE) { $env:DIWAN_PACKAGE } else { "https://github.com/$Repo/releases/latest/download/diwan-erp.zip" }
$Bin = Join-Path $Root 'bin'
$PhpDir = Join-Path $Bin 'php'
$DbDir = Join-Path $Bin 'mariadb'
$DataDir = Join-Path $Root 'data'
$Shared = Join-Path $Root 'shared'
$Releases = Join-Path $Root 'releases'
$Current = Join-Path $Root 'current'
$Scripts = Join-Path $Root 'scripts'
$Logs = Join-Path $Root 'logs'
$ConfigFile = Join-Path $Root 'diwan.json'
$DbService = 'DiwanDB'
$Workers = 6
$LogFile = Join-Path $Logs 'install.log'

$ErrorReport = Join-Path $Logs 'install-error.txt'
$script:CurrentStep = 'Starting'
$script:Reported = $false

function Step($n, $text) { $script:CurrentStep = "$n/9 $text"; Write-Host ''; Write-Host "==> [$n/9] $text" -ForegroundColor Cyan }
function Ok($text) { Write-Host "    OK  $text" -ForegroundColor Green }
function Warn($text) { Write-Host "    !   $text" -ForegroundColor Yellow }
# Why the run stopped, in a small file of its own beside the full log: the step, the reason and this computer. Never a password.
function Write-FailureReport($text) {
    try {
        $os = [Environment]::OSVersion.Version
        $lines = @(
            "Diwan setup did not finish.",
            "When:    $(Get-Date -Format 'yyyy-MM-dd HH:mm:ss')",
            "Step:    $($script:CurrentStep)",
            "Reason:  $text",
            "Windows: $($os.Major).$($os.Minor) build $($os.Build)",
            "Folder:  $Root",
            "Log:     $LogFile",
            'Running Diwan-Setup.bat again is safe: it keeps the database, the settings and the uploaded files.'
        )
        [IO.File]::WriteAllText($ErrorReport, ($lines -join "`r`n") + "`r`n", (New-Object System.Text.UTF8Encoding($false)))
    } catch { }
}
function Fail($text) {
    Write-Host ''
    Write-Host "    ERROR: $text" -ForegroundColor Red
    Write-Host "    Take a screenshot of this window (or send $LogFile) to ask for help, then run Diwan-Setup.bat again (it is safe to repeat)." -ForegroundColor Red
    $script:Reported = $true
    Write-FailureReport $text
    throw $text
}

# UTF-8 with BOM, so Windows PowerShell 5.1 reads generated scripts correctly.
function Write-Utf8Bom($path, $text) { [IO.File]::WriteAllText($path, $text, (New-Object System.Text.UTF8Encoding($true))) }
function Write-Utf8($path, $text) { [IO.File]::WriteAllText($path, $text, (New-Object System.Text.UTF8Encoding($false))) }

function Download($url, $out) {
    $curl = Join-Path $env:SystemRoot 'System32\curl.exe'
    if (Test-Path $curl) {
        & $curl -fL --retry 3 --progress-bar -A 'Diwan-Installer' -o $out $url
        if ($LASTEXITCODE -eq 0) { return }
    }
    Invoke-WebRequest -UseBasicParsing -UserAgent 'Diwan-Installer' -Uri $url -OutFile $out
}

function Expand-Zip($zip, $dest) {
    New-Item -ItemType Directory -Force -Path $dest | Out-Null
    $tar = Join-Path $env:SystemRoot 'System32\tar.exe'
    if (Test-Path $tar) {
        & $tar -xf $zip -C $dest
        if ($LASTEXITCODE -eq 0) { return }
    }
    Expand-Archive -Path $zip -DestinationPath $dest -Force
}

function Random-Secret($length) {
    $chars = [char[]]'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789'
    $bytes = New-Object byte[] $length
    [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
    -join ($bytes | ForEach-Object { $chars[$_ % $chars.Length] })
}

function Port-Free($port) {
    -not (Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue)
}

# ------------------------------------------------------------------ diagnosis
# Is $path a file inside $folder? (Diwan's own programs all live under its folder.)
function Test-UnderFolder($path, $folder) {
    if (-not $path -or -not $folder) { return $false }
    return ([string]$path).StartsWith(([string]$folder).TrimEnd('\') + '\', [StringComparison]::OrdinalIgnoreCase)
}

# The programs listening on $port: id, name and file of each.
function Get-PortOwners($port) {
    $ids = @(Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue | Select-Object -ExpandProperty OwningProcess -Unique)
    foreach ($id in $ids) {
        $process = Get-Process -Id $id -ErrorAction SilentlyContinue
        $name = 'a Windows component'
        $file = ''
        if ($process) { $name = $process.ProcessName; try { $file = [string]$process.Path } catch { } }
        New-Object PSObject -Property @{ Id = $id; Name = $name; Path = $file }
    }
}

# Those of them that are not Diwan's (not under $folder): a program of someone else holds the port.
function Get-ForeignPortOwners($port, $folder) {
    @(Get-PortOwners $port | Where-Object { -not (Test-UnderFolder $_.Path $folder) })
}

function Format-PortOwners($owners) {
    (@($owners) | ForEach-Object { if ($_.Path) { "$($_.Name) (PID $($_.Id), $($_.Path))" } else { "$($_.Name) (PID $($_.Id))" } }) -join ', '
}

# The first port from $start with $count free ports in a row.
function Find-FreePort($start, $count) {
    for ($port = [int]$start; $port -lt 65000; $port++) {
        $free = $true
        for ($i = 0; $i -lt $count; $i++) { if (-not (Port-Free ($port + $i))) { $free = $false; $port += $i; break } }
        if ($free) { return $port }
    }
    throw "No $count free port(s) from $start."
}

# Stops Diwan's own web server, PHP workers, queue and scheduler: only programs that run from $folder,
# never a caddy.exe or php.exe of another program on this computer (XAMPP, Laragon, a developer's PHP).
function Stop-DiwanProcesses($folder) {
    $stopped = 0
    Get-CimInstance Win32_Process -ErrorAction SilentlyContinue |
        Where-Object { @('caddy.exe', 'php-cgi.exe', 'php.exe') -contains $_.Name -and (Test-UnderFolder $_.ExecutablePath $folder) } |
        Where-Object { $_.Name -ne 'php.exe' -or $_.CommandLine -match 'queue:work|schedule:work' } |
        ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue; $stopped++ }
    return $stopped
}

# A file with passwords is for administrators and Windows itself (Diwan runs as SYSTEM), not for every user of the computer.
function Protect-SecretFile($path) {
    if (-not (Test-Path -LiteralPath $path -PathType Leaf)) { return $false }
    $icacls = Join-Path $env:SystemRoot 'System32\icacls.exe'
    $ErrorActionPreference = 'Continue'
    & $icacls $path /inheritance:r /grant:r '*S-1-5-32-544:(F)' '*S-1-5-18:(F)' 2>$null | Out-Null
    return ($LASTEXITCODE -eq 0)
}

# The last lines of a log, for the window and install.log ('' when there is no such file).
function Get-LogTail($path, $lines) {
    if (-not $path -or -not (Test-Path -LiteralPath $path -PathType Leaf)) { return '' }
    try { return ((Get-Content -LiteralPath $path -Tail $lines -ErrorAction Stop) -join "`r`n") } catch { return '' }
}

# '' when php.exe runs, else why it does not (the usual causes: an interrupted download, an antivirus, the Visual C++ runtime).
function Test-PhpRuns($phpExe) {
    if (-not (Test-Path -LiteralPath $phpExe -PathType Leaf)) { return 'php.exe is missing.' }
    $ErrorActionPreference = 'Continue'
    $output = ''
    try { $output = (& $phpExe -n -r 'echo PHP_VERSION;' 2>&1 | Out-String).Trim() } catch { return "php.exe did not start: $(($_.Exception.Message -replace '(?s)\s*At line:.*$', '').Trim())" }
    if ($LASTEXITCODE -ne 0) { return "php.exe ended with code $LASTEXITCODE. $output".Trim() }
    if ($output -notmatch '^\d+\.\d+\.\d+') { return "php.exe answered something unexpected: $output" }
    if ([version]($output -replace '^(\d+\.\d+\.\d+).*$', '$1') -lt [version]'8.2.0') { return "PHP $output is too old (8.2 or newer is needed)." }
    return ''
}

# Why Diwan does not answer on $port, in plain words: who holds the port, which of its programs run, what it answered.
function Get-WebDiagnosis($port, $folder, $status, $webLog, $appLog) {
    $found = @()
    $foreign = @(Get-ForeignPortOwners $port $folder)
    $running = @(Get-CimInstance Win32_Process -ErrorAction SilentlyContinue | Where-Object { Test-UnderFolder $_.ExecutablePath $folder })
    $caddy = @($running | Where-Object { $_.Name -eq 'caddy.exe' }).Count
    $workers = @($running | Where-Object { $_.Name -eq 'php-cgi.exe' }).Count
    if ($foreign.Count) {
        $found += "Port $port is used by another program: $(Format-PortOwners $foreign). Close it (or stop its service), then run Diwan-Setup.bat again."
    } elseif (-not $caddy) {
        $found += "The web server (caddy.exe) is not running: an antivirus may have blocked it, or it stopped on an error (see $webLog)."
    } elseif (Port-Free $port) {
        $found += "The web server runs but does not listen on port $port (see $webLog)."
    }
    if (-not $workers) { $found += 'No PHP worker (php-cgi.exe) is running: an antivirus may have blocked it.' }
    if ($status -ge 500) { $found += "Diwan answered with error $status (see $appLog)." }
    elseif ($status -eq 404) { $found += "Something answers on port $port, but it is not Diwan (error 404)." }
    elseif ($status) { $found += "Diwan answered with code $status instead of 200." }
    if (-not $found.Count) { $found += "Diwan did not answer in time on port $port (a slow computer or an antivirus scan); run Diwan-Setup.bat again." }
    return ($found -join ' ')
}

# Directory junction (no developer mode needed, unlike symbolic links).
function Set-Junction($link, $target) {
    if (Test-Path $link) { cmd /c rmdir "$link" | Out-Null }
    cmd /c mklink /J "$link" "$target" | Out-Null
}

# ------------------------------------------------------------------ Caddy (the web server)
# The official ready-built releases of github.com/caddyserver/caddy. The latest stable version is
# where its releases/latest page redirects (releases/tag/v2.x.y), not the GitHub REST API (which
# limits anonymous calls). The zip for this processor must match the checksum its release lists,
# and its caddy.exe must run, before it takes the place of anything. (The download service of the
# Caddy website, used before, builds Caddy on demand and answers 401 Unauthorized without an API key.)
$CaddyReleases = 'https://github.com/caddyserver/caddy/releases'

# The processor of Windows itself (AMD64, ARM64...), whatever kind of PowerShell runs this.
function Get-WindowsArch {
    $arch = $null
    try { $arch = (Get-ItemProperty 'HKLM:\SYSTEM\CurrentControlSet\Control\Session Manager\Environment' -Name PROCESSOR_ARCHITECTURE -ErrorAction Stop).PROCESSOR_ARCHITECTURE } catch { }
    if (-not $arch) { $arch = $env:PROCESSOR_ARCHITEW6432 }
    if (-not $arch) { $arch = $env:PROCESSOR_ARCHITECTURE }
    return "$arch".ToUpperInvariant()
}

# How the files of a Caddy release name that processor; $null when Caddy has no Windows build for it.
function ConvertTo-CaddyArch($windowsArch) {
    switch ("$windowsArch".ToUpperInvariant()) {
        'AMD64' { return 'amd64' }
        'ARM64' { return 'arm64' }
    }
    return $null
}

# 2.11.9 from https://github.com/caddyserver/caddy/releases/tag/v2.11.9; $null for a pre-release or any other page.
function Get-ReleaseVersion($url) {
    if ("$url" -match '^https://github\.com/caddyserver/caddy/releases/tag/v(\d+\.\d+\.\d+)$') { return $Matches[1] }
    return $null
}

function Get-LatestCaddyVersion {
    $page = "$CaddyReleases/latest"
    $final = $null
    $curl = Join-Path $env:SystemRoot 'System32\curl.exe'
    if (Test-Path $curl) {
        $final = & $curl -fsSL --retry 3 -A 'Diwan-Installer' -o NUL -w '%{url_effective}' $page
        if ($LASTEXITCODE -ne 0) { $final = $null }
    }
    if (-not $final) {
        # Through the proxy settings of Windows, which curl does not read.
        $request = [Net.WebRequest]::Create($page)
        $request.UserAgent = 'Diwan-Installer'
        $response = $request.GetResponse()
        try { $final = $response.ResponseUri.AbsoluteUri } finally { $response.Close() }
    }
    $version = Get-ReleaseVersion $final
    if (-not $version) { throw "the latest release page led to $final, not to a stable release of caddyserver/caddy" }
    return $version
}

# The digest a checksums file of a release lists for one of its files ("<hex>  <name>" lines:
# SHA-512 for Caddy, SHA-256 read too): @{ Algorithm; Hash }, or $null when the file is not listed.
function Find-ReleaseChecksum($checksumFile, $fileName) {
    foreach ($line in [IO.File]::ReadAllLines($checksumFile)) {
        if ($line -match '^\s*([0-9A-Fa-f]{128}|[0-9A-Fa-f]{64})\s+\*?(\S+)\s*$' -and $Matches[2] -eq $fileName) {
            $algorithm = 'SHA256'
            if ($Matches[1].Length -eq 128) { $algorithm = 'SHA512' }
            return @{ Algorithm = $algorithm; Hash = $Matches[1].ToUpperInvariant() }
        }
    }
    return $null
}

# The version a caddy.exe reports ("v2.11.9 h1:..." gives 2.11.9), or $null when it is missing,
# does not run (damaged, blocked by an antivirus) or does not answer within 30 seconds. One that
# does not answer is stopped and waited for: a caddy.exe that still runs cannot be deleted.
function Get-CaddyVersion($exe) {
    if (-not $exe -or -not (Test-Path -LiteralPath $exe -PathType Leaf)) { return $null }
    $process = $null
    try {
        $info = New-Object Diagnostics.ProcessStartInfo
        $info.FileName = $exe
        $info.Arguments = 'version'
        $info.UseShellExecute = $false
        $info.CreateNoWindow = $true
        $info.RedirectStandardOutput = $true
        $info.RedirectStandardError = $true
        $process = [Diagnostics.Process]::Start($info)
        $output = $process.StandardOutput.ReadToEndAsync()
        $null = $process.StandardError.ReadToEndAsync()
        if (-not $process.WaitForExit(30000)) {
            try { $process.Kill(); $null = $process.WaitForExit(10000) } catch { }
            return $null
        }
        if ($process.ExitCode -eq 0 -and $output.Result -match 'v?(\d+\.\d+\.\d+)') { return $Matches[1] }
    } catch {
    } finally {
        if ($process) { $process.Dispose() }
    }
    return $null
}

# Deletes a temporary folder of the installer. Right after caddy.exe ran from it, Windows or an
# antivirus can still hold that file for a moment, so a folder that does not go at once is tried
# again for about 10 seconds. One that still cannot be deleted is reported: nothing needs it any
# more, so that never stops the installation. Writes nothing to the output (it runs in finally).
function Remove-TempFolder($path) {
    $problem = $null
    for ($attempt = 1; $attempt -le 10; $attempt++) {
        if ($attempt -gt 1) { Start-Sleep -Milliseconds (250 * ($attempt - 1)) }
        $failures = $null
        Remove-Item -LiteralPath $path -Recurse -Force -ErrorAction SilentlyContinue -ErrorVariable failures
        if (-not (Test-Path -LiteralPath $path)) { return }
        if ($failures) { $problem = "$($failures[0].Exception.Message)".Trim().TrimEnd('.') }
    }
    $why = ''
    if ($problem) { $why = " ($problem)" }
    Warn "Temporary folder not deleted: $path$why. Nothing needs it any more: delete it later."
}

# Puts the official Caddy release for this processor at $destination (absent when called), after
# checking the download against the checksums of its release and running it. Returns its version.
function Install-Caddy($destination) {
    $windowsArch = Get-WindowsArch
    $arch = ConvertTo-CaddyArch $windowsArch
    if (-not $arch) { Fail "Caddy, the web server, has no Windows build for this processor ($windowsArch). Diwan needs a 64-bit Intel, AMD or ARM processor." }
    try { $version = Get-LatestCaddyVersion }
    catch { Fail "Could not find the latest Caddy release on github.com ($($_.Exception.Message)). Check the internet connection (github.com must open), then run Diwan-Setup.bat again." }
    $asset = "caddy_$($version)_windows_$arch.zip"
    $base = "$CaddyReleases/download/v$version"
    $temp = Join-Path $env:TEMP ('diwan-caddy-' + [guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Force -Path $temp | Out-Null
    try {
        $sums = Join-Path $temp 'checksums.txt'
        try { Download "$base/caddy_$($version)_checksums.txt" $sums }
        catch { Fail "Could not download the checksums of Caddy $version ($($_.Exception.Message)). Check the internet connection, then run Diwan-Setup.bat again." }
        $expected = Find-ReleaseChecksum $sums $asset
        if (-not $expected) { Fail "Caddy $version has no Windows build for this processor ($arch): its release has no $asset." }
        $zip = Join-Path $temp $asset
        Write-Host "    Downloading Caddy $version ($arch) from its official release on github.com"
        try { Download "$base/$asset" $zip }
        catch { Fail "Could not download Caddy $version ($($_.Exception.Message)). Check the internet connection, then run Diwan-Setup.bat again." }
        if (-not (Test-Path -LiteralPath $zip -PathType Leaf) -or (Get-FileHash -LiteralPath $zip -Algorithm $expected.Algorithm).Hash -ne $expected.Hash) {
            Fail "The Caddy download is damaged: it does not match the $($expected.Algorithm) checksum of its release. Run Diwan-Setup.bat again."
        }
        $unpacked = Join-Path $temp 'unpacked'
        try { Expand-Zip $zip $unpacked }
        catch { Fail "Could not unpack $asset ($($_.Exception.Message))." }
        $exe = Join-Path $unpacked 'caddy.exe'
        if (-not (Test-Path -LiteralPath $exe -PathType Leaf)) { Fail "$asset has no caddy.exe." }
        $got = Get-CaddyVersion $exe
        if (-not $got) { Fail "The downloaded caddy.exe does not run on this computer. If an antivirus blocked it, allow $Root in it, then run Diwan-Setup.bat again." }
        if ($got -ne $version) { Fail "The downloaded caddy.exe reports version $got instead of $version." }
        Copy-Item -LiteralPath $exe -Destination "$destination.new" -Force
        Move-Item -LiteralPath "$destination.new" -Destination $destination -Force
        return $version
    } finally {
        Remove-TempFolder $temp
        Remove-Item -LiteralPath "$destination.new" -Force -ErrorAction SilentlyContinue
    }
}

# Keeps the caddy.exe already here when it runs (a run again of the installer), otherwise installs
# the official release. A copy that does not run (left by an interrupted earlier attempt, say) is
# set aside rather than deleted, and comes back if the new one cannot be installed. Returns the version.
function Initialize-Caddy($caddyExe) {
    $have = Get-CaddyVersion $caddyExe
    if ($have) { return $have }
    $aside = $null
    if (Test-Path -LiteralPath $caddyExe) {
        Warn "$caddyExe does not run (damaged or incomplete): it is replaced by the official release."
        # The web task keeps trying to start it: stop the task and what it started from this file.
        Stop-ScheduledTask -TaskName 'Diwan Web' -ErrorAction SilentlyContinue
        Get-CimInstance Win32_Process -Filter "Name = 'caddy.exe'" -ErrorAction SilentlyContinue |
            Where-Object { $_.ExecutablePath -eq $caddyExe } |
            ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
        $aside = "$caddyExe.damaged"
        try { Move-Item -LiteralPath $caddyExe -Destination $aside -Force }
        catch { Fail "Could not replace $caddyExe ($($_.Exception.Message)). Restart the computer, then run Diwan-Setup.bat again." }
    }
    try { $version = Install-Caddy $caddyExe }
    catch {
        if ($aside -and -not (Test-Path -LiteralPath $caddyExe)) { Move-Item -LiteralPath $aside -Destination $caddyExe -Force -ErrorAction SilentlyContinue }
        throw
    }
    if ($aside) { Remove-Item -LiteralPath $aside -Force -ErrorAction SilentlyContinue }
    return $version
}

# ------------------------------------------------------------------ shortcuts
# English names: WScript.Shell saves a shortcut only when its path fits the code page of Windows,
# so the Arabic names of earlier installers failed on Windows in another language ("Unable to
# save shortcut", FileNotFoundException). Those earlier shortcuts, and the .lnk files of the
# interim fixed installer, go once their replacement exists. Each shortcut is checked once saved.

# A folder of Windows for all users (CommonDesktopDirectory, CommonPrograms), made when missing.
function Get-CommonFolder($name, $fallback) {
    $path = $null
    try { $path = [Environment]::GetFolderPath([Environment+SpecialFolder]$name, [Environment+SpecialFolderOption]::Create) } catch { }
    if (-not $path) { $path = $fallback }
    return $path
}

# An internet shortcut (.url) that opens $url in the default browser. $true when it exists afterwards.
function New-UrlShortcut($path, $url) {
    try {
        New-Item -ItemType Directory -Force -Path (Split-Path -Parent $path) | Out-Null
        Write-Utf8 $path "[InternetShortcut]`r`nURL=$url`r`n"
        if (Test-Path -LiteralPath $path -PathType Leaf) { return $true }
        Warn "Shortcut not created: $path"
    } catch { Warn "Shortcut not created: $path ($($_.Exception.Message))" }
    return $false
}

# A shortcut (.lnk) that runs $target with $arguments. $true when it exists afterwards.
function New-ProgramShortcut($path, $target, $arguments, $workingDirectory, $description) {
    try {
        if (-not (Test-Path -LiteralPath $target -PathType Leaf)) { throw "its program is missing: $target" }
        New-Item -ItemType Directory -Force -Path (Split-Path -Parent $path) | Out-Null
        $link = (New-Object -ComObject WScript.Shell).CreateShortcut($path)
        $link.TargetPath = $target
        $link.Arguments = $arguments
        $link.WorkingDirectory = $workingDirectory
        $link.Description = $description
        $link.Save()
        if (Test-Path -LiteralPath $path -PathType Leaf) { return $true }
        Warn "Shortcut not created: $path"
    } catch { Warn "Shortcut not created: $path ($($_.Exception.Message))" }
    return $false
}

# The desktop shortcut and the Start menu folder "Diwan ERP": open Diwan, and the tools of
# local-tools.ps1 when it is there. Never stops the installation; returns the shortcuts not created.
function Install-Shortcuts($url, $desktop, $programs, $toolsScript, $powershell, $workingDirectory) {
    $failed = New-Object 'System.Collections.Generic.List[string]'
    # $old: the shortcuts the new one at $path replaces, removed once $path exists.
    function Add-Result($made, $path, $old) {
        if (-not $made) { $failed.Add($path); return }
        foreach ($o in @($old)) { if ($o -and (Test-Path -LiteralPath $o)) { Remove-Item -LiteralPath $o -Force -ErrorAction SilentlyContinue } }
    }
    if ($desktop) {
        $path = Join-Path $desktop 'Diwan ERP.url'
        Add-Result (New-UrlShortcut $path $url) $path @((Join-Path $desktop 'Diwan ERP.lnk'), (Join-Path $desktop 'الديوان.url'))
    } else {
        Warn 'Windows has no desktop folder for all users here: no desktop shortcut.'
        $failed.Add('Desktop\Diwan ERP.url')
    }
    if (-not $programs) {
        Warn 'Windows has no Start menu folder for all users here: no Start menu shortcuts.'
        $failed.Add('Start menu\Diwan ERP')
        return $failed.ToArray()
    }
    $menu = Join-Path $programs 'Diwan ERP'
    $oldMenu = Join-Path $programs 'الديوان'
    $path = Join-Path $menu 'Open Diwan ERP.url'
    Add-Result (New-UrlShortcut $path $url) $path @((Join-Path $menu 'Open Diwan ERP.lnk'), (Join-Path $oldMenu 'فتح الديوان.url'))
    if (Test-Path -LiteralPath $toolsScript -PathType Leaf) {
        $tools = @(
            @{ Action = 'update'; Name = 'Update Diwan'; Old = 'تحديث الديوان' },
            @{ Action = 'backup'; Name = 'Backup Diwan'; Old = 'نسخة احتياطية الآن' },
            @{ Action = 'restart'; Name = 'Restart Diwan'; Old = 'إعادة تشغيل الديوان' },
            @{ Action = 'uninstall'; Name = 'Uninstall Diwan'; Old = 'إلغاء تثبيت الديوان' }
        )
        foreach ($tool in $tools) {
            $path = Join-Path $menu "$($tool.Name).lnk"
            $arguments = "-NoProfile -ExecutionPolicy Bypass -File `"$toolsScript`" -Action $($tool.Action)"
            Add-Result (New-ProgramShortcut $path $powershell $arguments $workingDirectory "Diwan ERP: $($tool.Name)") $path (Join-Path $oldMenu "$($tool.Old).lnk")
        }
    } else {
        Warn "The Diwan tools are missing ($toolsScript): no Update, Backup, Restart and Uninstall shortcuts."
        $failed.Add("$menu\(tools)")
    }
    # The Start menu folder of earlier installers goes once it is empty.
    if ((Test-Path -LiteralPath $oldMenu) -and -not (Get-ChildItem -LiteralPath $oldMenu -Force -ErrorAction SilentlyContinue)) {
        Remove-Item -LiteralPath $oldMenu -Force -ErrorAction SilentlyContinue
    }
    return $failed.ToArray()
}

# An error nobody expected (a download that fails, a Windows command that refuses) also says at which step it happened,
# goes to logs\install-error.txt and ends the run with code 1: Diwan-Setup.bat then says a run again is safe.
trap {
    if (-not $script:Reported) {
        $where = ''
        if ($_.InvocationInfo -and $_.InvocationInfo.ScriptLineNumber) { $where = " (line $($_.InvocationInfo.ScriptLineNumber))" }
        $reason = "$($_.Exception.Message)$where"
        Write-Host ''
        Write-Host "    ERROR at step $($script:CurrentStep): $reason" -ForegroundColor Red
        Write-Host "    Take a screenshot of this window (or send $LogFile) to ask for help, then run Diwan-Setup.bat again (it is safe to repeat)." -ForegroundColor Red
        Write-FailureReport $reason
    }
    try { Stop-Transcript | Out-Null } catch { }
    exit 1
}

# ------------------------------------------------------------------ checks
$principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    Write-Host 'Please double-click Diwan-Setup.bat and answer "Yes" when Windows asks for permission.' -ForegroundColor Yellow
    exit 1
}

# What this window shows also goes to logs\install.log, for warnings that scroll away and for asking for help.
try {
    New-Item -ItemType Directory -Force -Path $Logs | Out-Null
    Start-Transcript -Path $LogFile -Append | Out-Null
} catch { Write-Host "    !   No log file ($($_.Exception.Message)); the installation goes on." -ForegroundColor Yellow }

Write-Host '==============================================' -ForegroundColor Cyan
Write-Host '   Diwan ERP setup' -ForegroundColor Cyan
Write-Host '   Takes 10-20 minutes depending on your internet speed.' -ForegroundColor Cyan
Write-Host '   Keep this window open until it says "Installed successfully".' -ForegroundColor Cyan
Write-Host '==============================================' -ForegroundColor Cyan

Step 1 'Checking this computer'
if (-not [Environment]::Is64BitOperatingSystem) { Fail 'Diwan needs 64-bit Windows.' }
if ([Environment]::OSVersion.Version.Build -lt 17763) { Fail 'Diwan needs Windows 10 (version 1809 or newer) or Windows 11. Update Windows, then try again.' }
$drive = (Get-Item ([IO.Path]::GetPathRoot($Root))).PSDrive
if ($drive.Free -lt 3GB) { Fail "Less than 3 GB free on drive $($drive.Name):. Free some space, then try again." }
foreach ($d in @($Root, $Bin, $Shared, $Releases, $Scripts, $Logs, $DataDir)) { New-Item -ItemType Directory -Force -Path $d | Out-Null }
# The folder takes files (a read-only or protected folder, a disk that is full or failing).
$probe = Join-Path $Logs 'write-test.tmp'
try { [IO.File]::WriteAllText($probe, 'ok'); Remove-Item -LiteralPath $probe -Force }
catch { Fail "Windows does not let the installer write in $Root ($($_.Exception.Message)). Choose another folder (DIWAN_DIR) or check the disk and its antivirus protection." }
# Diwan starts with Windows through the Task Scheduler, and its database is a Windows service.
$scheduler = Get-Service -Name 'Schedule' -ErrorAction SilentlyContinue
if (-not $scheduler -or $scheduler.Status -ne 'Running') { Fail 'The Windows service "Task Scheduler" is not running: Diwan cannot start with Windows without it. Start it (services.msc), then try again.' }
$dbServiceInfo = Get-CimInstance Win32_Service -Filter "Name = '$DbService'" -ErrorAction SilentlyContinue
if ($dbServiceInfo -and $dbServiceInfo.PathName -and ($dbServiceInfo.PathName.IndexOf($Root.TrimEnd('\') + '\', [StringComparison]::OrdinalIgnoreCase) -lt 0)) {
    Fail "A database service $DbService of another Diwan folder is on this computer ($($dbServiceInfo.PathName)). Run the setup with that folder (DIWAN_DIR), or uninstall it first from Start menu > Diwan ERP."
}

$config = @{}
$firstInstall = -not (Test-Path $ConfigFile)
if (Test-Path $ConfigFile) {
    $saved = Get-Content $ConfigFile -Raw | ConvertFrom-Json
    $saved.PSObject.Properties | ForEach-Object { $config[$_.Name] = $_.Value }
}
if (-not $config.port) {
    $port = 8000
    if ($env:DIWAN_PORT) { $port = [int]$env:DIWAN_PORT }
    $wanted = $port
    while (-not (Port-Free $port)) { $port++ }
    if ($port -ne $wanted) { Warn "Port $wanted is used by $(Format-PortOwners (Get-PortOwners $wanted)): Diwan takes port $port instead." }
    $config.port = $port
} else {
    # A run again keeps the address the office already uses. Diwan's own web server may hold the port; another program may not.
    $foreign = @(Get-ForeignPortOwners $config.port $Root)
    if ($foreign.Count) {
        Fail "Port $($config.port), the one Diwan uses on this computer, is now used by another program: $(Format-PortOwners $foreign). Close that program (or stop its service), then run Diwan-Setup.bat again."
    }
}
# The PHP workers listen on $Workers ports in a row, on this computer only. Earlier installs used 9001 and up.
if (-not $config.cgi_port) {
    $config.cgi_port = 9001
    if ($firstInstall) { $config.cgi_port = Find-FreePort 9001 $Workers }
}
$busy = @(0..($Workers - 1) | ForEach-Object { Get-ForeignPortOwners ([int]$config.cgi_port + $_) $Root })
if ($busy.Count) {
    $moved = Find-FreePort ([int]$config.cgi_port + $Workers) $Workers
    Warn "Ports $($config.cgi_port)-$([int]$config.cgi_port + $Workers - 1) of the PHP workers are used by $(Format-PortOwners $busy): they move to $moved-$($moved + $Workers - 1)."
    $config.cgi_port = $moved
}
if (-not $config.db_port) {
    $dbPort = 3306
    while (-not (Port-Free $dbPort)) { $dbPort++ }
    $config.db_port = $dbPort
}
if (-not $config.db_root_password) { $config.db_root_password = Random-Secret 24 }
if (-not $config.db_password) { $config.db_password = Random-Secret 24 }
if (-not $config.backup_password) { $config.backup_password = Random-Secret 32 }
$config | ConvertTo-Json | Set-Content -Path $ConfigFile -Encoding UTF8
if (-not (Protect-SecretFile $ConfigFile)) { Warn "Could not restrict $ConfigFile to administrators; it holds the database passwords." }
Ok "Folder $Root, port $($config.port)"

# ------------------------------------------------------------------ runtime
Step 2 'Microsoft Visual C++ runtime (needed by PHP)'
$vc = Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\x64' -ErrorAction SilentlyContinue
if (-not $vc -or -not $vc.Installed -or $vc.Minor -lt 30) {
    $vcExe = Join-Path $env:TEMP 'vc_redist.x64.exe'
    Download 'https://aka.ms/vs/17/release/vc_redist.x64.exe' $vcExe
    $p = Start-Process -FilePath $vcExe -ArgumentList '/install', '/quiet', '/norestart' -Wait -PassThru
    if (@(0, 1638, 3010) -notcontains $p.ExitCode) { Fail "Could not install Visual C++ (code $($p.ExitCode))." }
}
Ok 'Visual C++ is ready.'

# ------------------------------------------------------------------ PHP
Step 3 'PHP 8.3'
$phpExe = Join-Path $PhpDir 'php.exe'
function Install-Php($destination) {
    $index = Invoke-RestMethod -UseBasicParsing -UserAgent 'Diwan-Installer' -Uri 'https://downloads.php.net/~windows/releases/releases.json'
    $build83 = $index.'8.3'.'nts-vs16-x64'.zip
    $phpZip = Join-Path $env:TEMP 'php.zip'
    Download "https://downloads.php.net/~windows/releases/$($build83.path)" $phpZip
    if ((Get-FileHash $phpZip -Algorithm SHA256).Hash -ne $build83.sha256.ToUpper()) { Fail 'The PHP download is corrupted. Try again.' }
    Expand-Zip $phpZip $destination
    Remove-Item $phpZip -Force
}
$phpIsNew = -not (Test-Path $phpExe)
if ($phpIsNew) { Install-Php $PhpDir }
$phpProblem = Test-PhpRuns $phpExe
if ($phpProblem -and -not $phpIsNew) {
    # What an interrupted earlier run or an antivirus leaves: the programs that use it stop, and PHP is downloaded again.
    Warn "The PHP in $PhpDir does not run ($phpProblem): downloading it again."
    foreach ($t in @('Diwan Web', 'Diwan Worker')) { Stop-ScheduledTask -TaskName $t -ErrorAction SilentlyContinue }
    Stop-DiwanProcesses $Root | Out-Null
    $brokenPhp = "$PhpDir.damaged"
    if (Test-Path $brokenPhp) { Remove-Item -LiteralPath $brokenPhp -Recurse -Force }
    Move-Item -LiteralPath $PhpDir -Destination $brokenPhp
    Install-Php $PhpDir
    $phpProblem = Test-PhpRuns $phpExe
    if (-not $phpProblem) { Remove-Item -LiteralPath $brokenPhp -Recurse -Force -ErrorAction SilentlyContinue }
}
if ($phpProblem) { Fail "PHP does not run on this computer: $phpProblem Check that an antivirus did not block or remove files in $PhpDir, then run Diwan-Setup.bat again." }
$caBundle = Join-Path $Bin 'cacert.pem'
if (-not (Test-Path $caBundle)) { Download 'https://curl.se/ca/cacert.pem' $caBundle }

# php.ini: the production defaults plus what Diwan needs (only extensions this build ships as DLLs).
$ini = Get-Content (Join-Path $PhpDir 'php.ini-production') -Raw
$lines = @('', '; ---- Diwan ERP ----', 'extension_dir = "ext"')
foreach ($e in @('curl', 'fileinfo', 'gd', 'intl', 'mbstring', 'openssl', 'pdo_mysql', 'mysqli', 'sodium', 'zip', 'bcmath', 'exif')) {
    if (Test-Path (Join-Path $PhpDir "ext\php_$e.dll")) { $lines += "extension=$e" }
}
if (Test-Path (Join-Path $PhpDir 'ext\php_opcache.dll')) { $lines += @('zend_extension=opcache', 'opcache.enable=1', 'opcache.memory_consumption=192') }
$lines += @(
    'memory_limit = 512M', 'max_execution_time = 300', 'upload_max_filesize = 32M', 'post_max_size = 40M',
    'date.timezone = Asia/Riyadh', "curl.cainfo = `"$caBundle`"", "openssl.cafile = `"$caBundle`"", 'realpath_cache_ttl = 5'
)
Write-Utf8 (Join-Path $PhpDir 'php.ini') ($ini + "`r`n" + ($lines -join "`r`n") + "`r`n")
$modules = & $phpExe -m
foreach ($need in @('pdo_mysql', 'mbstring', 'intl', 'gd', 'zip', 'openssl', 'curl', 'fileinfo')) {
    if ($modules -notcontains $need) { Fail "PHP extension missing: $need" }
}
Ok "PHP $(& $phpExe -r 'echo PHP_VERSION;')"

# ------------------------------------------------------------------ database
Step 4 'Database (MariaDB, MySQL-compatible)'
$mysqld = Join-Path $DbDir 'bin\mariadbd.exe'
if (-not (Test-Path $mysqld)) {
    $info = Invoke-RestMethod -UseBasicParsing -Uri 'https://downloads.mariadb.org/rest-api/mariadb/11.4/latest/'
    $mdbRelease = $info.releases.PSObject.Properties | Select-Object -First 1
    $file = $mdbRelease.Value.files | Where-Object { $_.file_name -like '*-winx64.zip' } | Select-Object -First 1
    if (-not $file) { Fail 'Could not find the MariaDB package for Windows.' }
    $dbZip = Join-Path $env:TEMP 'mariadb.zip'
    Download $file.file_download_url $dbZip
    if ((Get-FileHash $dbZip -Algorithm SHA256).Hash -ne $file.checksum.sha256sum.ToUpper()) { Fail 'The MariaDB download is corrupted. Try again.' }
    $tmpDb = Join-Path $env:TEMP 'diwan-mariadb'
    if (Test-Path $tmpDb) { Remove-Item $tmpDb -Recurse -Force }
    Expand-Zip $dbZip $tmpDb
    Move-Item (Get-ChildItem $tmpDb -Directory | Select-Object -First 1).FullName $DbDir
    Remove-Item $dbZip, $tmpDb -Recurse -Force -ErrorAction SilentlyContinue
}
$dbCli = Join-Path $DbDir 'bin\mariadb.exe'
$myIni = Join-Path $DataDir 'my.ini'
if (-not (Get-Service $DbService -ErrorAction SilentlyContinue)) {
    if (-not (Test-Path (Join-Path $DataDir 'mysql'))) {
        & (Join-Path $DbDir 'bin\mariadb-install-db.exe') "--datadir=$DataDir" "--password=$($config.db_root_password)" "--port=$($config.db_port)" "--service=$DbService" | Out-Null
    } else {
        & $mysqld --install $DbService "--defaults-file=$myIni" | Out-Null
    }
    if ($LASTEXITCODE -ne 0) { Fail 'Could not set up the database.' }
}
# The database answers this computer only (the office devices reach the web server, not the database).
if ((Test-Path $myIni) -and -not (Select-String -Path $myIni -Pattern '^bind-address' -Quiet)) {
    Write-Utf8 $myIni ((Get-Content $myIni -Raw) -replace '\[mysqld\]', "[mysqld]`r`nbind-address=127.0.0.1")
    Restart-Service $DbService -ErrorAction SilentlyContinue
}
Set-Service $DbService -StartupType Automatic
try { Start-Service $DbService }
catch {
    $dbLog = Get-ChildItem -LiteralPath $DataDir -Filter '*.err' -File -ErrorAction SilentlyContinue | Sort-Object LastWriteTime -Descending | Select-Object -First 1
    $dbPortOwners = @(Get-ForeignPortOwners $config.db_port $Root)
    if ($dbLog) { Write-Host (Get-LogTail $dbLog.FullName 25) -ForegroundColor DarkGray }
    if ($dbPortOwners.Count) { Fail "The database service $DbService did not start: its port $($config.db_port) is used by another program: $(Format-PortOwners $dbPortOwners). Close it, then run Diwan-Setup.bat again." }
    Fail "The database service $DbService did not start ($($_.Exception.Message)). Its last messages are above$(if ($dbLog) { " and in $($dbLog.FullName)" }). Your data in $DataDir was not touched."
}
function Invoke-Db($query) {
    # Native stderr redirected under 'Stop' would end the script on the first error line (PowerShell 5.1).
    $ErrorActionPreference = 'Continue'
    & $dbCli -uroot "-p$($config.db_root_password)" -h localhost "-P$($config.db_port)" -e $query 2>$null
    if ($LASTEXITCODE -ne 0) { & $dbCli -uroot "-p$($config.db_root_password)" -h 127.0.0.1 "-P$($config.db_port)" -e $query 2>$null }
}
$ready = $false
for ($i = 0; $i -lt 30; $i++) {
    Invoke-Db 'SELECT 1' | Out-Null
    if ($LASTEXITCODE -eq 0) { $ready = $true; break }
    Start-Sleep -Seconds 2
}
if (-not $ready) { Fail "The database runs but does not accept the installer's password. If $ConfigFile was replaced or edited, put back the one that belongs to $DataDir (the passwords are also in $Root\secrets.txt)." }
Invoke-Db ("CREATE DATABASE IF NOT EXISTS diwan CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; " +
    "CREATE USER IF NOT EXISTS 'diwan'@'localhost' IDENTIFIED BY '$($config.db_password)'; " +
    "CREATE USER IF NOT EXISTS 'diwan'@'127.0.0.1' IDENTIFIED BY '$($config.db_password)'; " +
    "GRANT ALL PRIVILEGES ON diwan.* TO 'diwan'@'localhost'; GRANT ALL PRIVILEGES ON diwan.* TO 'diwan'@'127.0.0.1'; FLUSH PRIVILEGES;")
if ($LASTEXITCODE -ne 0) { Fail 'Could not create the database.' }
Ok "MariaDB runs as the Windows service $DbService (port $($config.db_port))."

# ------------------------------------------------------------------ the system
Step 5 'Downloading the latest Diwan release'
$zip = Join-Path $env:TEMP 'diwan-erp.zip'
if (Test-Path $PackageUrl) {
    Copy-Item $PackageUrl $zip -Force
} else {
    try { Download $PackageUrl $zip } catch { Fail 'Could not download Diwan. Check the internet connection (or that a release is published on the project''s Releases page).' }
    $haveSha = $true
    try { Download "$PackageUrl.sha256" "$zip.sha256" } catch { $haveSha = $false }
    if ($haveSha -and (Get-FileHash $zip -Algorithm SHA256).Hash -ne (Get-Content "$zip.sha256" -Raw).Trim().ToUpper()) { Fail 'The download is corrupted. Try again.' }
}
$unpack = Join-Path $env:TEMP 'diwan-unpack'
if (Test-Path $unpack) { Remove-Item $unpack -Recurse -Force }
Expand-Zip $zip $unpack
$version = (Get-Content (Join-Path $unpack 'diwan-erp\VERSION') -Raw).Trim()
$release = Join-Path $Releases ((Get-Date -Format 'yyyyMMddHHmmss') + "-$version")
Move-Item (Join-Path $unpack 'diwan-erp') $release
Remove-Item $zip, "$zip.sha256", $unpack -Recurse -Force -ErrorAction SilentlyContinue

# What survives updates: settings and storage (uploads, backups, logs).
$sharedStorage = Join-Path $Shared 'storage'
if (-not (Test-Path $sharedStorage)) { Move-Item (Join-Path $release 'storage') $sharedStorage } else { Remove-Item (Join-Path $release 'storage') -Recurse -Force }
Set-Junction (Join-Path $release 'storage') $sharedStorage
Set-Junction (Join-Path $release 'public\storage') (Join-Path $sharedStorage 'app\public')
Ok "Version $version"

# ------------------------------------------------------------------ settings
Step 6 'Settings and database tables'
# Branch synchronisation (optional): asks whether this server is stand-alone, the head office or a branch of one, so nobody edits
# .env by hand. A branch also gets its database's id stepping, so ids of two servers never meet.
# Without a window to ask in, use DIWAN_SYNC_ROLE (hub|branch|standalone), DIWAN_SYNC_NODE, DIWAN_SYNC_HUB_URL, DIWAN_SYNC_TOKEN.
function Get-EnvValue($file, $key) {
    $line = Select-String -Path $file -Pattern "^$key=(.*)$" | Select-Object -Last 1
    if ($line) { return $line.Matches[0].Groups[1].Value.Trim() }
    return ''
}
function Configure-Sync($phpExe, $release, $envFile, $myIni, $dbService) {
    $syncArgs = @('artisan', 'sync:setup', '--skip-join')
    if ((-not $env:DIWAN_SYNC_ROLE) -and ((Get-EnvValue $envFile 'SYNC_ROLE') -match '^(hub|branch)$')) {
        Ok 'Synchronisation is already set up on this server (left as it is).'
        return
    }
    if ($env:DIWAN_SYNC_ROLE) {
        $syncArgs += "--role=$($env:DIWAN_SYNC_ROLE)"
        $syncArgs += '--no-interaction'
        if ($env:DIWAN_SYNC_NODE) { $syncArgs += "--node=$($env:DIWAN_SYNC_NODE)" }
        if ($env:DIWAN_SYNC_HUB_URL) { $syncArgs += "--hub-url=$($env:DIWAN_SYNC_HUB_URL)" }
        if ($env:DIWAN_SYNC_TOKEN) { $syncArgs += "--token=$($env:DIWAN_SYNC_TOKEN)" }
    } elseif ([Environment]::UserInteractive -and (-not [Console]::IsInputRedirected) -and (-not [Console]::IsOutputRedirected)) {
        Write-Host ''
        Write-Host 'Branch synchronisation (press Enter to keep a normal stand-alone server)' -ForegroundColor Cyan
    } else {
        return
    }
    & $phpExe @syncArgs
    if ($LASTEXITCODE -ne 0) { Warn 'Branch synchronisation was not set up (see above). Run later: php artisan sync:setup'; return }
    $releaseEnv = Join-Path $release '.env'
    $role = Get-EnvValue $releaseEnv 'SYNC_ROLE'
    $node = Get-EnvValue $releaseEnv 'SYNC_NODE'
    Copy-Item $releaseEnv $envFile -Force
    if (($role -ne 'hub') -and ($role -ne 'branch')) { return }
    if (Test-Path $myIni) {
        $ini = (Get-Content $myIni -Raw) -replace '(?m)^(auto_increment_increment|auto_increment_offset|log_bin_trust_function_creators)=.*\r?\n', ''
        $ini = $ini -replace '\[mysqld\]', "[mysqld]`r`nauto_increment_increment=100`r`nauto_increment_offset=$node`r`nlog_bin_trust_function_creators=1"
        Write-Utf8 $myIni $ini
        Restart-Service -Name $dbService -ErrorAction SilentlyContinue
    } else {
        Warn "Set auto_increment_increment=100 and auto_increment_offset=$node in the database settings, then run: php artisan sync:join $node"
    }
    $joinArgs = @('artisan', 'sync:join', $node)
    if ($env:DIWAN_SYNC_FORCE) { $joinArgs += '--force' }
    & $phpExe @joinArgs
    if ($LASTEXITCODE -ne 0) { Warn "Run again after fixing the message above: php artisan sync:join $node"; return }
    & $phpExe artisan optimize | Out-Null
    Ok "Synchronisation set up as $role (node $node)."
}
$envFile = Join-Path $Shared '.env'
if (-not (Test-Path $envFile)) {
    $dumpExe = Join-Path $DbDir 'bin\mariadb-dump.exe'
    $text = Get-Content (Join-Path $release '.env.local-install.example') -Raw -Encoding UTF8
    $text = $text.Replace('__PORT__', [string]$config.port).Replace('__DB_PORT__', [string]$config.db_port)
    $text = $text.Replace('__DB_PASSWORD__', $config.db_password).Replace('__BACKUP_PASSWORD__', $config.backup_password)
    $text = $text.Replace('__MYSQLDUMP__', "'$dumpExe'").Replace('__MYSQL__', "'$dbCli'")
    Write-Utf8 $envFile $text
}
Protect-SecretFile $envFile | Out-Null
# Linking a single file needs developer mode: each release gets a copy, refreshed on update and restart.
Copy-Item $envFile (Join-Path $release '.env') -Force
Push-Location $release
try {
    if (-not (Select-String -Path $envFile -Pattern '^APP_KEY=base64' -Quiet)) {
        & $phpExe artisan key:generate --force | Out-Null
        Copy-Item (Join-Path $release '.env') $envFile -Force
    }
    Protect-SecretFile (Join-Path $release '.env') | Out-Null
    & $phpExe artisan migrate --force --seed
    if ($LASTEXITCODE -ne 0) { Fail "Could not create the database tables (the reason is above; more in $sharedStorage\logs\laravel.log)." }
    & $phpExe artisan optimize | Out-Null
    Configure-Sync $phpExe $release $envFile $myIni $DbService
} finally { Pop-Location }
Set-Junction $Current $release
Write-Utf8 (Join-Path $Root 'secrets.txt') (
    "Diwan ERP - keep these passwords somewhere safe, outside this computer.`r`n" +
    "DB_ROOT_PASSWORD=$($config.db_root_password)`r`nDB_PASSWORD=$($config.db_password)`r`nBACKUP_PASSWORD=$($config.backup_password)`r`n")
Protect-SecretFile (Join-Path $Root 'secrets.txt') | Out-Null
Ok "Ready. Passwords saved in $Root\secrets.txt"

# ------------------------------------------------------------------ background tasks
Step 7 'Starting Diwan automatically with Windows'
$caddyExe = Join-Path $Bin 'caddy.exe'
$caddyVersion = Initialize-Caddy $caddyExe
Ok "Web server: Caddy $caddyVersion ($caddyExe)"
$cgiFirst = [int]$config.cgi_port
$upstreams = (0..($Workers - 1) | ForEach-Object { "127.0.0.1:$($cgiFirst + $_)" }) -join ' '
$publicDir = (Join-Path $Current 'public').Replace('\', '/')
$caddyLog = (Join-Path $Logs 'web.log').Replace('\', '/')
Write-Utf8 (Join-Path $Root 'Caddyfile') @"
{
	admin off
	auto_https off
}

:$($config.port) {
	root * $publicDir
	encode gzip
	php_fastcgi $upstreams {
		lb_try_duration 10s
	}
	file_server
	log {
		output file $caddyLog
	}
}
"@

# The web server and $Workers PHP workers, restarted whenever one stops (php-cgi exits after N requests by design).
Write-Utf8Bom (Join-Path $Scripts 'run-web.ps1') @"
`$ErrorActionPreference = 'Continue'
`$env:PHP_FCGI_MAX_REQUESTS = '2000'
`$cgi = @{}
`$caddy = `$null
while (`$true) {
    if (-not `$caddy -or `$caddy.HasExited) {
        `$caddy = Start-Process -FilePath '$caddyExe' -ArgumentList 'run', '--config', '$(Join-Path $Root 'Caddyfile')', '--adapter', 'caddyfile' -WorkingDirectory '$Root' -WindowStyle Hidden -PassThru
    }
    foreach (`$port in $($cgiFirst)..$($cgiFirst + $Workers - 1)) {
        `$p = `$cgi[`$port]
        if (-not `$p -or `$p.HasExited) {
            `$cgi[`$port] = Start-Process -FilePath '$(Join-Path $PhpDir 'php-cgi.exe')' -ArgumentList '-b', "127.0.0.1:`$port" -WorkingDirectory '$Current' -WindowStyle Hidden -PassThru
        }
    }
    Start-Sleep -Seconds 2
}
"@

# Queue (invoices to the tax authority, mail, exports) and scheduler (backups, recurring entries, alerts).
Write-Utf8Bom (Join-Path $Scripts 'run-worker.ps1') @"
`$ErrorActionPreference = 'Continue'
`$queue = `$null
`$schedule = `$null
while (`$true) {
    if (-not `$queue -or `$queue.HasExited) {
        `$queue = Start-Process -FilePath '$phpExe' -ArgumentList 'artisan', 'queue:work', 'database', '--queue=zatca,default,webhooks,exports', '--sleep=3', '--tries=3', '--max-time=3600' -WorkingDirectory '$Current' -WindowStyle Hidden -PassThru
    }
    if (-not `$schedule -or `$schedule.HasExited) {
        `$schedule = Start-Process -FilePath '$phpExe' -ArgumentList 'artisan', 'schedule:work' -WorkingDirectory '$Current' -WindowStyle Hidden -PassThru
    }
    Start-Sleep -Seconds 5
}
"@

$psExe = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
$system = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
$forever = New-ScheduledTaskSettingsSet -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 10 -RestartInterval (New-TimeSpan -Minutes 1) `
    -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable -MultipleInstances IgnoreNew
# A re-run replaces the tasks: stop them, then the processes they started.
foreach ($t in @('Diwan Web', 'Diwan Worker', 'Diwan Update', 'Diwan Remote Access')) {
    Stop-ScheduledTask -TaskName $t -ErrorAction SilentlyContinue
    Unregister-ScheduledTask -TaskName $t -Confirm:$false -ErrorAction SilentlyContinue
}
# Only Diwan's own programs (those under $Root): a caddy or PHP of another program on this computer keeps running.
Stop-DiwanProcesses $Root | Out-Null
# The port is Diwan's again, or still free: nothing else took it while the installation ran.
$foreign = @(Get-ForeignPortOwners $config.port $Root)
if ($foreign.Count) { Fail "Port $($config.port) is used by another program: $(Format-PortOwners $foreign). Close it (or stop its service), then run Diwan-Setup.bat again." }
function Register-DiwanTask($name, $script, $trigger) {
    $action = New-ScheduledTaskAction -Execute $psExe -Argument "-NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -File `"$script`""
    Register-ScheduledTask -TaskName $name -Action $action -Trigger $trigger -Principal $system -Settings $forever | Out-Null
}
Register-DiwanTask 'Diwan Web' (Join-Path $Scripts 'run-web.ps1') (New-ScheduledTaskTrigger -AtStartup)
Register-DiwanTask 'Diwan Worker' (Join-Path $Scripts 'run-worker.ps1') (New-ScheduledTaskTrigger -AtStartup)
Register-DiwanTask 'Diwan Update' (Join-Path $Current 'deploy\windows\local-update.ps1') (New-ScheduledTaskTrigger -Daily -At '3:30AM')
# Internet access (Cloudflare Tunnel / Tailscale): no trigger, the dashboard starts it when the owner asks (it runs as SYSTEM).
$onDemand = New-ScheduledTaskSettingsSet -ExecutionTimeLimit (New-TimeSpan -Minutes 30) -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew
Register-ScheduledTask -TaskName 'Diwan Remote Access' -Action (New-ScheduledTaskAction -Execute $psExe -Argument "-NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -File `"$(Join-Path $Current 'deploy\windows\remote-access.ps1')`"") -Principal $system -Settings $onDemand | Out-Null
Start-ScheduledTask -TaskName 'Diwan Web'
Start-ScheduledTask -TaskName 'Diwan Worker'
# The answer test: Diwan's own health page must answer 200 on its port, through the web server and a PHP worker.
$up = $false
$lastStatus = 0
for ($i = 0; $i -lt 30; $i++) {
    Start-Sleep -Seconds 2
    try {
        $lastStatus = [int](Invoke-WebRequest -UseBasicParsing -Uri "http://127.0.0.1:$($config.port)/up" -TimeoutSec 10).StatusCode
        if ($lastStatus -eq 200) { $up = $true; break }
    } catch {
        $lastStatus = 0
        if ($_.Exception.Response) { try { $lastStatus = [int]$_.Exception.Response.StatusCode } catch { } }
    }
}
if (-not $up) {
    $appLog = Join-Path $sharedStorage 'logs\laravel.log'
    foreach ($log in @((Join-Path $Logs 'web.log'), $appLog)) {
        $tail = Get-LogTail $log 15
        if ($tail) { Write-Host "    ---- last lines of $log" -ForegroundColor DarkGray; Write-Host $tail -ForegroundColor DarkGray }
    }
    Fail (Get-WebDiagnosis $config.port $Root $lastStatus (Join-Path $Logs 'web.log') $appLog)
}
Ok 'Diwan is running, and starts with Windows even before anyone logs in. It updates itself daily at 3:30 AM.'

# ------------------------------------------------------------------ office network
Step 8 'Allowing the office devices to connect'
Remove-NetFirewallRule -DisplayName 'Diwan ERP' -ErrorAction SilentlyContinue
New-NetFirewallRule -DisplayName 'Diwan ERP' -Direction Inbound -Protocol TCP -LocalPort $config.port -Action Allow -Profile Private, Domain | Out-Null
if (Get-NetConnectionProfile -ErrorAction SilentlyContinue | Where-Object { $_.NetworkCategory -eq 'Public' }) {
    Warn 'Your network is set to "Public": other devices cannot connect until you set it to "Private" (see the guide).'
}
Ok "The firewall allows port $($config.port) on private networks only."

# ------------------------------------------------------------------ shortcuts
Step 9 'Shortcuts'
$url = "http://localhost:$($config.port)"
# Diwan runs already (step 7): a shortcut that cannot be made is reported, it does not fail the installation.
$desktop = Get-CommonFolder 'CommonDesktopDirectory' $(if ($env:PUBLIC) { Join-Path $env:PUBLIC 'Desktop' })
$programs = Get-CommonFolder 'CommonPrograms' $(if ($env:ProgramData) { Join-Path $env:ProgramData 'Microsoft\Windows\Start Menu\Programs' })
$missingShortcuts = @(Install-Shortcuts $url $desktop $programs (Join-Path $Current 'deploy\windows\local-tools.ps1') $psExe $Root)
if ($missingShortcuts.Count -eq 0) { Ok 'Desktop shortcut "Diwan ERP"; tools in Start menu > Diwan ERP.' }
else { Warn "$($missingShortcuts.Count) shortcut(s) could not be created (see above and $LogFile). Diwan itself is installed and running." }

$lan = Get-NetIPAddress -AddressFamily IPv4 -ErrorAction SilentlyContinue |
    Where-Object { $_.IPAddress -match '^(10\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.)' } |
    Select-Object -First 1 -ExpandProperty IPAddress
Write-Host ''
Write-Host '======================================================' -ForegroundColor Green
Write-Host '   Installed successfully!' -ForegroundColor Green
Write-Host "   On this computer:           $url"
if ($lan) { Write-Host "   From office devices/phones: http://$($lan):$($config.port)" }
Write-Host '   First time: enter your company details and the manager account'
Write-Host '   in the page that opens now.'
Write-Host "   Passwords: $Root\secrets.txt (copy it somewhere safe)"
if ($missingShortcuts.Count -gt 0) { Write-Host '   Some shortcuts are missing: open the address above in a browser.' -ForegroundColor Yellow }
Write-Host "   Log of this installation: $LogFile"
Write-Host '======================================================' -ForegroundColor Green
try { Start-Process $url } catch { Warn "Could not open the browser ($($_.Exception.Message)): open $url in it." }
# The report of an earlier run that failed is no longer true.
if (Test-Path -LiteralPath $ErrorReport) { Remove-Item -LiteralPath $ErrorReport -Force -ErrorAction SilentlyContinue }
try { Stop-Transcript | Out-Null } catch { }
exit 0
# Diwan-Setup.bat runs a downloaded installer only when its last line, the one below, arrived.
# Diwan installer end
