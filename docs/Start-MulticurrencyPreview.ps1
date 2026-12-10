param([ValidateRange(1024,65535)][int]$Port = 8790)
$ErrorActionPreference = 'Stop'
$project = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
if ((Split-Path -Leaf $project) -ne 'point-of-sale-multicurrency' -or -not (Test-Path -LiteralPath (Join-Path $project 'artisan'))) {
    throw 'Run this launcher from the isolated multicurrency worktree only.'
}
if ((Test-Path -LiteralPath (Join-Path $project '.env')) -or (Test-Path -LiteralPath (Join-Path $project '.env.multicurrency-preview'))) {
    throw 'This preview does not read an .env file. Leave that worktree unconfigured.'
}
$tag = [Guid]::NewGuid().ToString('N')
$previewDir = (Resolve-Path (Join-Path $project 'storage/app/private')).Path
$db = Join-Path $previewDir "multicurrency-preview-$tag.sqlite"
$vars = @{
    APP_ENV = 'multicurrency-preview'
    APP_KEY = 'base64:' + [Convert]::ToBase64String([System.Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
    APP_CONFIG_CACHE = (Join-Path $previewDir "multicurrency-config-$tag.php")
    APP_DEBUG = 'false'; APP_URL = "http://127.0.0.1:$Port"
    DB_CONNECTION = 'sqlite'; DB_DATABASE = $db; DB_URL = $null
    SESSION_DRIVER = 'file'; SESSION_COOKIE = "pos_preview_$tag"; SESSION_DOMAIN = $null; SESSION_SECURE_COOKIE = 'false'
    CACHE_STORE = 'array'; QUEUE_CONNECTION = 'sync'; POS_MULTICURRENCY_ENABLED = 'true'
    POS_PREVIEW_OWNER_PASSWORD = [Convert]::ToBase64String([System.Security.Cryptography.RandomNumberGenerator]::GetBytes(24))
    POS_PREVIEW_STAFF_PASSWORD = [Convert]::ToBase64String([System.Security.Cryptography.RandomNumberGenerator]::GetBytes(24))
}
$previous = @{}
Push-Location $project
try {
    foreach ($name in $vars.Keys) {
        $previous[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
        [Environment]::SetEnvironmentVariable($name, $vars[$name], 'Process')
    }
    $new = [IO.File]::Open($db, [IO.FileMode]::CreateNew, [IO.FileAccess]::Write)
    $new.Dispose()
    php artisan migrate --no-interaction --force
    if ($LASTEXITCODE -ne 0) { throw 'Disposable preview migration failed.' }
    php artisan db:seed --class=MulticurrencyPreviewSeeder --no-interaction --force
    if ($LASTEXITCODE -ne 0) { throw 'Disposable preview fixture failed.' }

    Write-Host "Preview URL: http://127.0.0.1:$Port/admin"
    Write-Host "Preview owner: owner@pos-preview.test | Password: $($vars.POS_PREVIEW_OWNER_PASSWORD)"
    Write-Host "Preview shopkeeper: clerk@pos-preview.test | Password: $($vars.POS_PREVIEW_STAFF_PASSWORD)"
    [Environment]::SetEnvironmentVariable('POS_PREVIEW_OWNER_PASSWORD', $null, 'Process')
    [Environment]::SetEnvironmentVariable('POS_PREVIEW_STAFF_PASSWORD', $null, 'Process')
    Write-Host "Disposable DB: $db"
    Write-Host 'Keep this window open. Press Ctrl+C to stop. This server binds only to loopback.'
    php artisan serve --host=127.0.0.1 --port=$Port --tries=1 --no-reload
} finally {
    foreach ($name in $previous.Keys) { [Environment]::SetEnvironmentVariable($name, $previous[$name], 'Process') }
    Pop-Location
}
