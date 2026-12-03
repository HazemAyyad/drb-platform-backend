$ErrorActionPreference = 'Stop'
$rpDatabaseUser = 'u227071417_rp_drbike_next'
$rpCredentialDirectory = Join-Path $env:USERPROFILE '.ssh'
$rpCredentialPath = Join-Path $rpCredentialDirectory 'retail-platform-drbike-next.credential.xml'
if (-not (Test-Path -LiteralPath $rpCredentialDirectory -PathType Container)) {
    throw 'The existing private SSH directory is required.'
}
if ((Get-Item -LiteralPath $rpCredentialDirectory).Attributes -band [IO.FileAttributes]::ReparsePoint) {
    throw 'A linked credential directory is not allowed.'
}
if (Test-Path -LiteralPath $rpCredentialPath) {
    throw 'The credential file already exists. It has not been overwritten.'
}
$rpDatabasePassword = Read-Host "Password for the NEW empty database user $rpDatabaseUser" -AsSecureString
if ($rpDatabasePassword.Length -eq 0) { throw 'An empty database password is not allowed.' }
$rpDatabaseCredential = New-Object System.Management.Automation.PSCredential($rpDatabaseUser, $rpDatabasePassword)
# Windows DPAPI protects this password for the current Windows account.
$rpDatabaseCredential | Export-Clixml -LiteralPath $rpCredentialPath -NoClobber
Write-Host 'Saved the encrypted credential for the new database. No database connection was opened.'
