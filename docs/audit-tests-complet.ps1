param(
    [ValidateSet('Normal', 'Aleatoire', 'Cibles')]
    [string] $Mode = 'Normal',
    [int] $Seed = 1709,
    [ValidateRange(512, 4096)]
    [int] $MemoryLimitMiB = 1024,
    [string[]] $Tests = @(),
    [string] $Filter = ''
)

$ErrorActionPreference = 'Stop'
if ($Tests.Count -gt 0 -and $Mode -ne 'Normal') {
    throw 'A test selection requires Normal mode.'
}
if ($Filter -ne '' -and $Tests.Count -eq 0) {
    throw 'A test filter requires explicit test files.'
}
$project = Split-Path -Parent $PSScriptRoot
$php = (Get-Command php.exe -CommandType Application).Source
$extensions = Join-Path (Split-Path -Parent $php) 'ext'
$run = Join-Path ([IO.Path]::GetTempPath()) ('simpledevis-validation-' + [guid]::NewGuid().ToString('N'))
$copy = Join-Path $run 'project'
$storage = Join-Path $run 'storage'
$temp = Join-Path $run 'temp'
$scan = Join-Path $run 'scan'
$child = Join-Path $run 'child'
New-Item -ItemType Directory -Path $copy, (Join-Path $storage 'framework/views'), $temp, $scan, $child | Out-Null
Write-Output "Audit $Mode dans $run"

# Copy source, dependencies and fixtures, including current untracked test files.
# Leave the source profile files, application storage, and public/storage link in place.
foreach ($directory in 'app', 'bootstrap', 'config', 'database', 'docs', 'lang', 'public', 'resources', 'routes', 'tests', 'tools', 'vendor') {
    $exclude = switch ($directory) {
        'bootstrap' { @('/XD', 'cache') }
        'database' { @('/XF', '*.sqlite*') }
        'public' { @('/XD', 'storage') }
        default { @() }
    }
    & robocopy.exe (Join-Path $project $directory) (Join-Path $copy $directory) /E /XJ /R:1 /W:1 /NFL /NDL /NJH /NJS /NP @exclude | Out-Null
    if ($LASTEXITCODE -ge 8) { throw "Cannot stage $directory (robocopy $LASTEXITCODE)." }
}
foreach ($file in 'artisan', 'composer.json', 'composer.lock', 'phpunit.xml', 'superpdp.json', 'factures-test/reference-superpdp-tricatel.xml') {
    $destination = Join-Path $copy $file
    [IO.Directory]::CreateDirectory([IO.Path]::GetDirectoryName($destination)) | Out-Null
    Copy-Item -LiteralPath (Join-Path $project $file) -Destination $destination
}
New-Item -ItemType Directory -Path (Join-Path $copy 'bootstrap/cache') | Out-Null

$testKey = 'base64:' + [Convert]::ToBase64String([byte[]](0..31))
[IO.File]::WriteAllText((Join-Path $copy '.env'), @"
APP_ENV=testing
APP_KEY=$testKey
APP_URL=http://localhost
DB_CONNECTION=sqlite
DB_DATABASE=:memory:
DB_URL=
CACHE_STORE=array
SESSION_DRIVER=array
MAIL_MAILER=array
QUEUE_CONNECTION=sync
"@)
# One test exercises the explicit sandbox bootstrap with PDO disabled in its subprocess.
[IO.File]::WriteAllText((Join-Path $copy '.env.sandbox'), @"
APP_ENV=sandbox
APP_KEY=$testKey
APP_URL=http://127.0.0.1:8000
DB_CONNECTION=superpdp_sandbox
DB_DATABASE=fabyjulien_simpledevis_test
DB_USERNAME=fabyjulien_simpledevis_test
DB_HOST=database.invalid
DB_PASSWORD=fixture-only
DB_URL=
DB_SOCKET=
SUPERPDP_ENVIRONMENT=sandbox
SUPERPDP_API_URL=https://api.superpdp.tech/v1.beta
SUPERPDP_SANDBOX_COMPANY_ID=3
SUPERPDP_SANDBOX_COMPANY_NUMBER_SCHEME=sandbox
SUPERPDP_SANDBOX_COMPANY_NUMBER=000000002
SUPERPDP_CLIENT_ID=fixture-only
SUPERPDP_CLIENT_SECRET=fixture-only
SUPERPDP_REDIRECT_URI=http://127.0.0.1:8000/facturation-electronique/callback
CACHE_STORE=array
SESSION_DRIVER=array
MAIL_MAILER=array
QUEUE_CONNECTION=sync
"@)

$ini = @"
extension_dir="$extensions"
extension=fileinfo
extension=gd
extension=mbstring
extension=openssl
extension=pdo_sqlite
date.timezone=UTC
memory_limit=${MemoryLimitMiB}M
allow_url_fopen=1
allow_url_include=0
disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_connect,mail,ftp_connect,ftp_ssl_connect
"@
[IO.File]::WriteAllText((Join-Path $run 'php.ini'), $ini)
[IO.File]::WriteAllText((Join-Path $child 'php.ini'), $ini.Replace('allow_url_fopen=1', 'allow_url_fopen=0'))

$processValues = @{
    PHPRC = $run
    PHP_INI_SCAN_DIR = $scan
    SD_AUDIT_CHILD_INI = $child
    SD_AUDIT_RUN = $run
    SD_AUDIT_MODE = $Mode
    SD_AUDIT_SEED = $Seed.ToString()
    SD_AUDIT_TESTS = ConvertTo-Json -InputObject @($Tests) -Compress
    SD_AUDIT_FILTER = $Filter
    TEMP = $temp
    TMP = $temp
    LARAVEL_STORAGE_PATH = $storage
    APP_ENV = 'testing'
    APP_KEY = $testKey
    APP_URL = 'http://localhost'
    APP_CONFIG_CACHE = (Join-Path $run 'config.php')
    APP_ROUTES_CACHE = (Join-Path $run 'routes.php')
    DB_CONNECTION = 'sqlite'
    DB_DATABASE = ':memory:'
    DB_URL = ''
    DB_HOST = 'database.invalid'
    DB_USERNAME = ''
    DB_PASSWORD = ''
    STRIPE_KEY = ''
    STRIPE_SECRET = ''
    STRIPE_WEBHOOK_SECRET = ''
    SUPERPDP_CLIENT_ID = ''
    SUPERPDP_CLIENT_SECRET = ''
    BCRYPT_ROUNDS = '4'
    CACHE_STORE = 'array'
    SESSION_DRIVER = 'array'
    MAIL_MAILER = 'array'
    QUEUE_CONNECTION = 'sync'
}
$previous = @{}
$exitCode = 0
Push-Location -LiteralPath $copy
try {
    foreach ($name in $processValues.Keys) {
        $previous[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
        [Environment]::SetEnvironmentVariable($name, $processValues[$name], 'Process')
    }

    $bootstrap = Join-Path $copy 'docs/audit-tests-complet-bootstrap.php'
    & $php $bootstrap --preflight
    if ($LASTEXITCODE -ne 0) { throw 'Audit preflight failed.' }

    if ($Mode -eq 'Cibles') {
        & powershell.exe -NoProfile -ExecutionPolicy Bypass -File (Join-Path $copy 'docs/audit-tests-457.ps1') *> (Join-Path $run 'output.log')
    } else {
        & $php $bootstrap *> (Join-Path $run 'output.log')
    }
    $exitCode = $LASTEXITCODE
    "exit_code=$exitCode" | Set-Content -LiteralPath (Join-Path $run 'exit.txt') -Encoding ASCII
    Write-Output "Audit $Mode termine (code $exitCode). Rapports bruts locaux dans $run"
} finally {
    foreach ($name in $previous.Keys) {
        [Environment]::SetEnvironmentVariable($name, $previous[$name], 'Process')
    }
    Pop-Location
}
exit $exitCode
