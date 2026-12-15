# Dot-source from the project root: . .\scripts\dev\env.ps1
$ClassroomRoot = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..\..'))
$ClassroomPhp = Join-Path $ClassroomRoot '.tools\php'
if (-not (Test-Path -LiteralPath (Join-Path $ClassroomPhp 'php.exe'))) {
    throw 'PHP проекта не подготовлен. Выполните node scripts/dev/prepare-tools.mjs.'
}
if (($env:PATH -split ';') -notcontains $ClassroomPhp) { $env:PATH = $ClassroomPhp + ';' + $env:PATH }
$env:COMPOSER_HOME = Join-Path $ClassroomRoot '.tools\composer-home'
$env:COMPOSER_CACHE_DIR = Join-Path $ClassroomRoot '.cache\composer'
$env:npm_config_cache = Join-Path $ClassroomRoot '.cache\npm'
function composer { & (Join-Path $ClassroomPhp 'php.exe') (Join-Path $ClassroomRoot '.tools\composer.phar') @args }
Write-Output 'Среда проекта подключена только для текущего окна PowerShell.'
