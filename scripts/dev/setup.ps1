$ErrorActionPreference = 'Stop'
Set-Location (Resolve-Path (Join-Path $PSScriptRoot '../..'))
. (Join-Path $PSScriptRoot 'env.ps1')

composer install --no-interaction --prefer-dist
if ($LASTEXITCODE -ne 0) { throw 'Composer install failed.' }
npm ci --cache .cache/npm
if ($LASTEXITCODE -ne 0) { throw 'npm ci failed.' }
if (!(Test-Path -LiteralPath '.env')) { Copy-Item -LiteralPath '.env.example' -Destination '.env' }
if (!(Test-Path -LiteralPath 'database/database.sqlite')) {
    New-Item -Path 'database/database.sqlite' -ItemType File | Out-Null
}
if (!(Select-String -LiteralPath '.env' -Pattern '^APP_KEY=.+$' -Quiet)) {
    php artisan key:generate --no-interaction
    if ($LASTEXITCODE -ne 0) { throw 'Key generation failed.' }
}
php artisan migrate --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'Migrations failed.' }
npm run build
if ($LASTEXITCODE -ne 0) { throw 'Frontend build failed.' }
Write-Host 'Ready. Create your account: php artisan teacher:create'
Write-Host 'Run: php artisan serve --host=127.0.0.1 --port=8000'
