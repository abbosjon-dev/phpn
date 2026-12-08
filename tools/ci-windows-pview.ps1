# examples/pview on a Windows runner (CI: .github/workflows/ci.yml, job windows-webview2) — the {webview} as a
# Microsoft Edge WebView2 (runtime/ui_webview2.c), the map with OpenStreetMap tiles over WinHTTP (runtime/ui_tiles.c).
# The .exe is cross-built with mingw on Linux (job windows) and comes with WebView2Loader.dll next to it.
# Checks (stderr of the app, PHPN_UI_TRACE): the WebView2 Runtime is found, the controller is placed, the page loads
# (on_load), its JavaScript reaches PHP (on_message "ready"), eval= runs (on_result 42), the map's tiles load
# (on_load); then a click into the page's text field and typed text (tools/pview-input.txt: SendInput) come back
# from the page (on_message "typed:hello web" — a warning only: it needs an interactive desktop). Screenshots of the
# window (with the WebView2: the screen's pixels, not the app's own frame) at the script's marks.
# Usage: pwsh tools/ci-windows-pview.ps1 <dir with pview.exe> [out-dir]
param([string]$AppDir = 'pview-windows', [string]$Out = 'windows-pview')

$ErrorActionPreference = 'Stop'
New-Item -ItemType Directory -Force -Path $Out | Out-Null
$Out = (Resolve-Path $Out).Path
$AppDir = (Resolve-Path $AppDir).Path
$Root = Split-Path -Parent $PSScriptRoot
$failures = 0
function Ok($what) { Write-Host "ok   $what" }
function Bad($what) { Write-Host "FAIL $what"; $script:failures++ }

Add-Type -AssemblyName System.Drawing
Add-Type @'
using System;
using System.Runtime.InteropServices;
public static class PhpnWin {
    [StructLayout(LayoutKind.Sequential)] public struct RECT { public int Left, Top, Right, Bottom; }
    [DllImport("user32.dll")] public static extern bool GetWindowRect(IntPtr h, out RECT r);
    [DllImport("user32.dll")] public static extern bool SetForegroundWindow(IntPtr h);
    [DllImport("user32.dll")] public static extern bool PrintWindow(IntPtr h, IntPtr dc, uint flags);
    [DllImport("user32.dll")] public static extern bool SetProcessDPIAware();
}
'@
[PhpnWin]::SetProcessDPIAware() | Out-Null

# the WebView2 Runtime (Evergreen): its version in the registry
$keys = 'HKLM:\SOFTWARE\WOW6432Node\Microsoft\EdgeUpdate\Clients\{F3017226-FE2A-4295-8BDF-00C3A9A7E4C5}',
        'HKLM:\SOFTWARE\Microsoft\EdgeUpdate\Clients\{F3017226-FE2A-4295-8BDF-00C3A9A7E4C5}',
        'HKCU:\Software\Microsoft\EdgeUpdate\Clients\{F3017226-FE2A-4295-8BDF-00C3A9A7E4C5}'
$rt = $keys | ForEach-Object { (Get-ItemProperty -Path $_ -ErrorAction SilentlyContinue).pv } | Where-Object { $_ } | Select-Object -First 1
Write-Host "WebView2 Runtime: $(if ($rt) { $rt } else { 'not found in the registry' })"
if (-not (Test-Path "$AppDir\WebView2Loader.dll")) { Bad "WebView2Loader.dll next to pview.exe" }

function Shot($proc, $file) {
    $proc.Refresh()
    $h = $proc.MainWindowHandle
    if ($h -eq [IntPtr]::Zero) { Write-Host "::warning::no window handle for a screenshot"; return }
    [PhpnWin]::SetForegroundWindow($h) | Out-Null
    Start-Sleep -Milliseconds 300
    $r = New-Object PhpnWin+RECT
    [PhpnWin]::GetWindowRect($h, [ref]$r) | Out-Null
    $w = $r.Right - $r.Left; $hh = $r.Bottom - $r.Top
    if ($w -le 0 -or $hh -le 0) { Write-Host "::warning::empty window rect"; return }
    $bmp = New-Object System.Drawing.Bitmap $w, $hh
    $g = [System.Drawing.Graphics]::FromImage($bmp)
    $g.CopyFromScreen($r.Left, $r.Top, 0, 0, $bmp.Size)
    $g.Dispose()
    $bmp.Save("$Out\$file", [System.Drawing.Imaging.ImageFormat]::Png)
    # the same window through PrintWindow (PW_RENDERFULLCONTENT: composed content, also when it is covered)
    $bmp2 = New-Object System.Drawing.Bitmap $w, $hh
    $g2 = [System.Drawing.Graphics]::FromImage($bmp2)
    $dc = $g2.GetHdc()
    [PhpnWin]::PrintWindow($h, $dc, 2) | Out-Null
    $g2.ReleaseHdc($dc)
    $g2.Dispose()
    $bmp2.Save("$Out\" + ($file -replace '\.png$', '-printwindow.png'), [System.Drawing.Imaging.ImageFormat]::Png)
    Write-Host "screenshot: $Out\$file (${w}x$hh)"
}

$errFile = "$Out\stderr.txt"
$outFile = "$Out\stdout.txt"
$env:PHPN_UI_TRACE = '1'
$env:PHPN_WEBVIEW2 = '1'          # WebView2 in a scripted run too (tests draw the fallback)
$env:PHPN_UI_TILES = '1'          # map tiles in a scripted run too
$env:PHPN_UI_SCRIPT = "$Root\tools\pview-input.txt"
$proc = Start-Process -FilePath "$AppDir\pview.exe" -WorkingDirectory $AppDir -PassThru `
    -RedirectStandardError $errFile -RedirectStandardOutput $outFile
$null = $proc.Handle # keeps the exit code readable after the process ends
function Seen($s) { # stderr (the trace, "pview:" lines), stdout too
    $f = @($errFile, $outFile | Where-Object { Test-Path $_ })
    ($f.Count -gt 0) -and [bool](Select-String -Path $f -SimpleMatch -Quiet -Pattern $s)
}
function WaitFor($s, $secs) {
    for ($i = 0; $i -lt $secs * 2; $i++) { if (Seen $s) { return $true }; Start-Sleep -Milliseconds 500 }
    return $false
}
function Check($s, $secs, $what) { if (WaitFor $s $secs) { Ok $what } else { Bad $what } }

Check 'WebView2: runtime' 30 'WebView2Loader.dll found an installed WebView2 Runtime'
Check 'native WebView2 at' 40 'a WebView2 controller is placed at the web view''s box'
Check 'pview: webview load' 40 'the page loaded (on_load)'
Check 'pview: message ready' 20 'the page''s JavaScript reached PHP (on_message: ready)'
Check 'pview: webview result 42' 20 'eval= ran in the page (on_result: 42)'
if (WaitFor 'pview: map load' 40) { Ok 'the map''s OpenStreetMap tiles loaded (WinHTTP)' } else { Write-Host '::warning::the map tiles did not load (network?)' }
if (WaitFor '[ui] mark ready' 30) { Shot $proc 'windows-webview2.png' }
if (WaitFor '[ui] mark typed' 30) {
    if (Seen 'pview: message typed:hello web') { Ok 'typed text reached the page and came back (on_message: typed:hello web)' }
    else { Write-Host '::warning::the typed text did not come back (SendInput needs an interactive desktop)' }
    Shot $proc 'windows-webview2-typed.png'
}
if (-not $proc.WaitForExit(30000)) { Bad 'the app closes when the script ends'; Stop-Process -Id $proc.Id -Force }
elseif ($proc.ExitCode -ne 0) { Bad "exit code $($proc.ExitCode)" }
else { Ok 'the app closed when the script ended' }

Write-Host '--- stdout'; Get-Content $outFile -ErrorAction SilentlyContinue
Write-Host '--- stderr (WebView2, pview lines)'
Select-String -Path $errFile -Pattern 'WebView2|pview|map|mark' -ErrorAction SilentlyContinue | Select-Object -First 80 | ForEach-Object { $_.Line }
if ($failures -gt 0) { Write-Host "Windows pview: $failures check(s) failed"; exit 1 }
Write-Host 'Windows pview: all checks passed'
