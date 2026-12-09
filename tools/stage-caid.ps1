param(
    [Parameter(Mandatory)][string] $SiteRoot
)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$site = (Resolve-Path -LiteralPath $SiteRoot).Path
if ((Split-Path -Leaf $site) -ne 'caid.ru' -or (Split-Path -Leaf (Split-Path -Parent $site)) -ne 'Reg.Ru') {
    throw 'Ожидается папка caid.ru внутри Reg.Ru.'
}
$entries = [ordered]@{}
$backend = @('.htaccess','bootstrap.php','domain.php','persistence.php','probes.php','channels.php','worker.php','admin.php','views.php','web.php','run.php')
foreach ($name in $backend) { $entries["system/digitalhealth/$name"] = "app/$name" }
$entries['system/digitalhealth/composer.json'] = 'composer.json'
$entries['system/digitalhealth/composer-lock.json'] = 'composer.lock'
$frontend = @('.htaccess','assets/app.css','assets/app.js','assets/icon-192.png','assets/icon-512.png','manifest.json','offline.html','sw.js','index.php')
foreach ($name in $frontend) { $entries["digitalhealth/$name"] = "public/$name" }
foreach ($remoteName in $entries.Keys) {
    $source = Join-Path $root $entries[$remoteName]
    $target = Join-Path $site $remoteName
    if (-not (Test-Path -LiteralPath $source -PathType Leaf)) {
        throw "Отсутствует файл выпуска $($entries[$remoteName])"
    }
    $null = New-Item -ItemType Directory -Path (Split-Path -Parent $target) -Force
    Copy-Item -LiteralPath $source -Destination $target -Force
    if ((Get-FileHash -Algorithm SHA256 -LiteralPath $source).Hash -ne (Get-FileHash -Algorithm SHA256 -LiteralPath $target).Hash) {
        throw "Не удалось проверить контрольную сумму $remoteName"
    }
}
$entries.Keys -join '|'
