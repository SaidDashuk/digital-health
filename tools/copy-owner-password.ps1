$ErrorActionPreference = 'Stop'
$file = Join-Path (Split-Path -Parent $PSScriptRoot) 'local\owner-credential.clixml'
if (-not (Test-Path -LiteralPath $file -PathType Leaf)) {
    throw 'На этом компьютере не найден сохранённый пароль владельца Digital Health.'
}
$credential = Import-Clixml -LiteralPath $file
Set-Clipboard -Value ($credential.GetNetworkCredential().Password)
Write-Host 'Пароль кабинета скопирован в буфер обмена.'
