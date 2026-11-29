<#
Upisuje jednu tajnu u GitHub i primenjuje je na server. Vrednost se kuca/nalepi
skriveno i ide pravo u GitHub; ne ostaje u istoriji terminala, u fajlu ni u Claude-u.

  .\scripts\secret.ps1 APIFY_TOKEN                  # produkcija (deploy ceka tvoj Approve)
  .\scripts\secret.ps1 APIFY_TOKEN -Env staging     # test
  .\scripts\secret.ps1 GEMINI_API_KEY -Env both     # oba okruzenja, ista vrednost
  .\scripts\secret.ps1 DISCORD_WEBHOOK_URL          # zajednicka za ceo repo
  .\scripts\secret.ps1 APIFY_TOKEN -NoApply         # samo upisi, bez restarta servera

Posle upisa pokrece workflow "apply secrets": upise vrednost u .env na serveru,
restartuje backend (i scheduler), proveri token i javi rezultat na Discord.
#>
param(
  [Parameter(Mandatory = $true, Position = 0)]
  [ValidateSet('APIFY_TOKEN', 'GEMINI_API_KEY', 'SYNC_API_KEY', 'MAIL_PASSWORD', 'DISCORD_WEBHOOK_URL')]
  [string]$Name,
  [ValidateSet('production', 'staging', 'both')]
  [string]$Env = 'production',
  [switch]$NoApply
)
$ErrorActionPreference = 'Stop'

# Jedan webhook za sve: repo nivo, da ga vide i health/audit workflowi.
$repoLevel = @('DISCORD_WEBHOOK_URL')

gh auth status *> $null
if ($LASTEXITCODE -ne 0) { throw 'gh nije ulogovan: pokreni "gh auth login".' }

$secure = Read-Host -AsSecureString "Nalepi vrednost za $Name (ne vidi se) pa Enter"
$bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
try {
  $plain = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr).Trim()
  if ([string]::IsNullOrWhiteSpace($plain)) { throw 'Prazna vrednost, nista nije upisano.' }

  if ($repoLevel -contains $Name) {
    $plain | gh secret set $Name
    $targets = @('production', 'staging')
    Write-Host "OK: $Name upisan na nivou repoa."
  } else {
    $targets = if ($Env -eq 'both') { @('production', 'staging') } else { @($Env) }
    foreach ($t in $targets) {
      $plain | gh secret set $Name --env $t
      Write-Host "OK: $Name upisan u okruzenje $t."
    }
  }
} finally {
  [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr)
  $plain = $null
}

if ($NoApply) { Write-Host 'Server nije diran (-NoApply).'; exit 0 }

foreach ($t in $targets) {
  gh workflow run apply-secrets.yml -f env=$t | Out-Null
  if ($t -eq 'production') {
    Write-Host "Pokrenut 'apply secrets' za production: ceka tvoj Approve (GitHub app ili Actions)."
  } else {
    Write-Host "Pokrenut 'apply secrets' za staging."
  }
}
Write-Host 'Rezultat stize na Discord. Pracenje: gh run watch'
