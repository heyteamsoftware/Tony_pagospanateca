# Arranca Pagos Panateca en local: http://localhost:8765/
# Datos de prueba en dev-data/ (se crea con: php -c dev/php-local.ini web/app/cli.php init)
$raiz = Split-Path -Parent $PSScriptRoot
$env:PG_DATA_DIR = Join-Path $raiz 'dev-data'
$env:PG_COOKIE_SECURE = 'false'
$php = (Get-Command php -ErrorAction SilentlyContinue).Source
if (-not $php) { $php = "$env:LOCALAPPDATA\Microsoft\WinGet\Packages\PHP.PHP.NTS.8.5_Microsoft.Winget.Source_8wekyb3d8bbwe\php.exe" }
& $php -c (Join-Path $raiz 'dev\php-local.ini') -S 127.0.0.1:8765 -t (Join-Path $raiz 'web') (Join-Path $raiz 'dev\router.php')
