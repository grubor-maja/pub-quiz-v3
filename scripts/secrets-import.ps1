<#
JEDNOM: prenosi postojece tajne iz .env fajlova na serveru u GitHub Environments,
da GitHub postane jedini izvor istine. Pokrece se rucno (ne Claude): vrednosti idu
direktno sa servera u "gh secret set" i nigde se ne ispisuju.

  .\scripts\secrets-import.ps1

Koristi SSH alias koznagde-deploy iz ~/.ssh/config (postojeci deploy kljuc).
Tajne koje ne postoje u fajlu se preskacu.
DISCORD_WEBHOOK_URL ne postoji na serveru: upisi ga posebno sa secret.ps1.
#>
param(
  [string]$Server = 'koznagde-deploy'
)
$ErrorActionPreference = 'Stop'
$managed = @('APIFY_TOKEN', 'GEMINI_API_KEY', 'SYNC_API_KEY', 'MAIL_PASSWORD')
$files = @{
  production = '~/pub-quiz-v3/pub-quiz-api/.env.prod'
  staging    = '~/pub-quiz-v3-staging/pub-quiz-api/.env.staging'
}

foreach ($envName in $files.Keys) {
  foreach ($name in $managed) {
    $value = ssh -o BatchMode=yes $Server "grep -E '^$name=' $($files[$envName]) | tail -n1 | cut -d= -f2- | tr -d '\042\r'"
    if ([string]::IsNullOrWhiteSpace($value)) {
      Write-Host "  $envName/${name}: nema u fajlu, preskacem"
      continue
    }
    $value.Trim() | gh secret set $name --env $envName
    Write-Host "  $envName/${name}: upisan ($($value.Trim().Length) znakova)"
    $value = $null
  }
}
Write-Host 'Gotovo. Provera imena (bez vrednosti): gh secret list --env production'
