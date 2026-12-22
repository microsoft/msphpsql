param(
    [Parameter(Mandatory = $true)][string]$PhpPath,
    [Parameter(Mandatory = $true)][string]$TestDirectory,
    [Parameter(Mandatory = $true)][string]$WorkDirectory,
    [string]$DebuggerPath
)

$ErrorActionPreference = 'Stop'
$diff = Join-Path $TestDirectory 'srv_1703_empty_tvp.diff'
if (!(Test-Path $diff) -or !(Select-String -LiteralPath $diff -SimpleMatch 'Termsig=-1073741819' -Quiet)) {
    Write-Host 'No empty-TVP access violation to diagnose.'
    exit 0
}

$test = Join-Path $TestDirectory 'srv_1703_empty_tvp.php'
if (!(Test-Path $test)) {
    throw 'The failed PHPT runner did not retain its PHP reproducer.'
}
New-Item -ItemType Directory -Force -Path $WorkDirectory | Out-Null

function Invoke-BoundedProcess($FilePath, $Arguments, $Seconds) {
    $process = Start-Process -FilePath $FilePath -ArgumentList $Arguments -PassThru
    $null = $process.Handle
    if (!$process.WaitForExit($Seconds * 1000)) {
        Stop-Process -Id $process.Id -Force
        throw "Diagnostic process timed out: $FilePath"
    }
    if ($process.ExitCode -ne 0) {
        throw "Diagnostic process exited with $($process.ExitCode): $FilePath"
    }
}

if (!$DebuggerPath) {
    $DebuggerPath = "${env:ProgramFiles(x86)}\Windows Kits\10\Debuggers\x64\cdb.exe"
    if (!(Test-Path $DebuggerPath)) {
        $setup = Join-Path $WorkDirectory 'sdksetup.exe'
        Invoke-WebRequest -UseBasicParsing 'https://go.microsoft.com/fwlink/?linkid=2196241' -OutFile $setup
        $signature = Get-AuthenticodeSignature $setup
        if ($signature.Status -ne 'Valid' -or
            $signature.SignerCertificate.Subject -notmatch '^CN=Microsoft Corporation,') {
            throw 'The SDK bootstrapper must have a valid Microsoft signature.'
        }
        $layout = Join-Path $WorkDirectory 'sdk-layout'
        Invoke-BoundedProcess $setup @('/layout', "`"$layout`"", '/features',
            'OptionId.WindowsDesktopDebuggers', '/quiet', '/norestart') 300
        $installer = Join-Path $layout 'Installers\X64 Debuggers And Tools-x64_en-us.msi'
        if (!(Test-Path $installer)) {
            throw 'The SDK layout is missing the x64 debugger installer.'
        }
        $extracted = Join-Path $WorkDirectory 'sdk-extracted'
        Invoke-BoundedProcess 'msiexec.exe' @('/a', "`"$installer`"",
            "TARGETDIR=`"$extracted`"", '/qn', '/norestart') 120
        $DebuggerPath = Join-Path $extracted 'Windows Kits\10\Debuggers\x64\cdb.exe'
    }
}
if (!(Test-Path $DebuggerPath)) {
    throw 'The x64 Microsoft console debugger was not found.'
}

$commands = Join-Path $WorkDirectory 'commands.txt'
$stack = '.echo TVP_CRASH_STACK_BEGIN; .lastevent; k; lm m php*; lm m msodbcsql*; .echo TVP_CRASH_STACK_END; q'
@(
    "sxd -c2 `"$stack`" av"
    'g'
) | Set-Content -LiteralPath $commands -Encoding ASCII
$stdout = Join-Path $WorkDirectory 'debugger-stdout.txt'
$stderr = Join-Path $WorkDirectory 'debugger-stderr.txt'
$symbols = Join-Path (Split-Path -Parent $PhpPath) 'ext'
$process = Start-Process -FilePath $DebuggerPath -WorkingDirectory $TestDirectory -PassThru `
    -RedirectStandardOutput $stdout -RedirectStandardError $stderr `
    -ArgumentList @('-g', '-G', '-cf', "`"$commands`"", '-y', "`"$symbols`"",
        "`"$PhpPath`"", '-d', 'output_buffering=0', "`"$test`"")
$null = $process.Handle
if (!$process.WaitForExit(120000)) {
    Stop-Process -Id $process.Id -Force
    throw 'The native crash diagnostic exceeded two minutes.'
}

# Publish stack frames and module names only, never raw process dumps or memory.
$inStack = $false
$foundStack = $false
foreach ($line in Get-Content -LiteralPath $stdout) {
    if ($line -match '^(\d+|Recovered \d+|Invalid type rejected)$') {
        Write-Host "TVP diagnostic progress: $line"
    }
    if ($line.Trim() -eq 'TVP_CRASH_STACK_BEGIN') {
        $inStack = $true
        $foundStack = $true
    }
    if ($inStack) {
        Write-Host $line
    }
    if ($line.Trim() -eq 'TVP_CRASH_STACK_END') {
        $inStack = $false
    }
}
Write-Host "Debugger exit code: $($process.ExitCode)"
if (!$foundStack) {
    if ($process.ExitCode -ne 0) {
        throw 'The debugger exited unsuccessfully without capturing an access-violation stack.'
    }
    Write-Host 'No unhandled access violation reproduced without coverage instrumentation.'
}
