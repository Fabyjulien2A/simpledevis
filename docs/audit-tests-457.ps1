param([switch] $ListTests)

$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path -Parent $PSScriptRoot
$php = (Get-Command php.exe -CommandType Application).Source
$extensionDirectory = (Join-Path (Split-Path -Parent $php) 'ext').Replace('\', '/')
$temporaryRoot = Join-Path ([IO.Path]::GetTempPath()) ('simpledevis-tests-457-' + [guid]::NewGuid().ToString('N'))
$phpChild = Join-Path $temporaryRoot 'child'
$phpScan = Join-Path $temporaryRoot 'scan'

$groups = @{
    1 = @(
        'tests/Unit/Services/SuperPdp/OutgoingEmissionTest.php'
        'tests/Unit/Http/SuperPdpOAuthRefreshTest.php'
        'tests/Feature/SuperPdpInvoiceReceptionTest.php'
        'tests/Unit/Services/SuperPdp/SuperPdpEventPresentationTest.php'
        'tests/Unit/Services/SuperPdp/SandboxOutgoingStatusDateTest.php'
        'tests/Feature/SuperPdpPurchaseEventPresentationTest.php'
    )
    2 = @(
        'tests/Unit/Http/InvoiceEmissionHttpTest.php'
        'tests/Unit/Services/SuperPdp/SandboxOutgoingStatusTransportTest.php'
        'tests/Unit/Services/SuperPdp/SuperPdpOAuthSandboxIdentityTest.php'
        'tests/Unit/Services/SuperPdp/SandboxOAuthTokenRefreshTest.php'
        'tests/Unit/Http/SuperPdpOAuthStartTest.php'
        'tests/Unit/Services/SuperPdp/InvoiceReceptionOwnershipTest.php'
    )
}

$ini = @"
extension_dir="$extensionDirectory"
extension=fileinfo
extension=gd
extension=mbstring
extension=openssl
extension=pdo_sqlite
date.timezone=UTC
memory_limit=512M
allow_url_fopen=1
allow_url_include=0
disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_connect,mail,ftp_connect,ftp_ssl_connect
"@

$phpRunner = @'
<?php
foreach (['http', 'https', 'ftp', 'ftps'] as $wrapper) {
    if (in_array($wrapper, stream_get_wrappers(), true)) {
        stream_wrapper_unregister($wrapper);
    }
}

if (PDO::getAvailableDrivers() !== ['sqlite'] || class_exists('mysqli')
    || array_intersect(stream_get_wrappers(), ['http', 'https', 'ftp', 'ftps'])
    || function_exists('curl_exec') || function_exists('stream_socket_client')
    || getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'sqlite'
    || getenv('DB_DATABASE') !== ':memory:') {
    fwrite(STDERR, "SQLite-only offline test isolation could not be verified.\n");
    exit(9);
}

$_ENV['DB_URL'] = $_SERVER['DB_URL'] = '';
$_ENV['PHPRC'] = $_SERVER['PHPRC'] = getenv('SD_457_CHILD_INI');
putenv('PHPRC='.$_ENV['PHPRC']);

$arguments = json_decode(getenv('SD_457_PEST_ARGS'), true, flags: JSON_THROW_ON_ERROR);
$_SERVER['argv'] = $argv = ['vendor/bin/pest', ...$arguments];
$_SERVER['argc'] = $argc = count($argv);
require 'vendor/bin/pest';
'@

$processValues = @{
    PHPRC = $temporaryRoot
    PHP_INI_SCAN_DIR = $phpScan
    SD_457_CHILD_INI = $phpChild
    APP_ENV = 'testing'
    DB_CONNECTION = 'sqlite'
    DB_DATABASE = ':memory:'
    DB_URL = ''
}
$previous = @{}
$exitCode = 0
Push-Location -LiteralPath $projectRoot
try {
    New-Item -ItemType Directory -Path $phpChild, $phpScan -Force | Out-Null
    [IO.File]::WriteAllText((Join-Path $temporaryRoot 'php.ini'), $ini)
    [IO.File]::WriteAllText((Join-Path $phpChild 'php.ini'), $ini.Replace('allow_url_fopen=1', 'allow_url_fopen=0'))

    foreach ($name in ($processValues.Keys + @('LARAVEL_STORAGE_PATH', 'SD_457_PEST_ARGS'))) {
        $previous[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
    }
    foreach ($name in $processValues.Keys) {
        [Environment]::SetEnvironmentVariable($name, $processValues[$name], 'Process')
    }

    foreach ($group in 1, 2) {
        $env:LARAVEL_STORAGE_PATH = Join-Path $temporaryRoot "storage-$group"
        New-Item -ItemType Directory -Path (Join-Path $env:LARAVEL_STORAGE_PATH 'framework/views') -Force | Out-Null
        $arguments = @('--do-not-cache-result', '--colors=never')
        if ($ListTests) {
            $arguments += '--list-tests'
        } else {
            $report = (Join-Path $temporaryRoot "lot-$group.xml").Replace('\', '/')
            $arguments += @('--compact', '--log-junit', $report)
        }
        $env:SD_457_PEST_ARGS = ConvertTo-Json -InputObject ($arguments + $groups[$group]) -Compress
        $phpRunner | & $php
        if ($LASTEXITCODE -ne 0) {
            $exitCode = $LASTEXITCODE
        }
    }
    if (-not $ListTests) {
        Write-Output "Rapports JUnit dans $temporaryRoot"
    }
} finally {
    foreach ($name in $previous.Keys) {
        [Environment]::SetEnvironmentVariable($name, $previous[$name], 'Process')
    }
    Pop-Location
}
exit $exitCode
