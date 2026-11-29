---
name: rotate-secret
description: Vodi Maju kroz rotaciju ili upis tokena (Apify, Gemini, SYNC_API_KEY, mail lozinka, Discord webhook) - ona nalepi vrednost u scripts/secret.ps1, a Claude prati workflow apply-secrets, proverava da je kontejner preuzeo novu vrednost i da token radi. Koristi kad Maja kaže "rotirala sam token", "novi Apify token", "istekao Gemini ključ", "promenila sam webhook", ili kad scraper-health/env-inspect pokaže 401 ili prazan ključ.
allowed-tools: Bash(gh run *), Bash(gh secret list*), Bash(gh workflow run apply-secrets.yml -f env=staging), Bash(ssh koznagde-ops env-inspect *), Bash(bash .claude/skills/scraper-health/scripts/*), Read
---

# Rotacija tajne

**Vrednost nikad ne prolazi kroz tebe.** Ne traži od Maje da nalepi token u chat. Ako ga ipak
nalepi, reci joj da je taj token sada izložen i da napravi novi.

## Koraci

1. Reci Maji tačnu komandu (ona je kuca u svom terminalu, ne ti):
   ```powershell
   .\scripts\secret.ps1 APIFY_TOKEN                 # produkcija
   .\scripts\secret.ps1 APIFY_TOKEN -Env staging    # test
   .\scripts\secret.ps1 GEMINI_API_KEY -Env both
   .\scripts\secret.ps1 DISCORD_WEBHOOK_URL         # repo nivo, važi za sve
   ```
   Odakle se uzima nova vrednost:
   - Apify: console.apify.com → Settings → API & Integrations
   - Gemini: aistudio.google.com → Get API key
   - Discord: kanal → Edit Channel → Integrations → Webhooks → Copy Webhook URL
   - SYNC_API_KEY: bilo koji dug nasumičan string (npr. `[guid]::NewGuid()` dva puta)

2. Skripta upiše tajnu u GitHub i pokrene `apply-secrets`. Za produkciju javi:
   **„Čeka tvoj Approve: GitHub app → Actions → apply secrets → Review deployments."**

3. Prati: `gh run list --workflow apply-secrets.yml --limit 1`, pa `gh run watch <id>`.

4. Proveri:
   ```bash
   ssh koznagde-ops env-inspect prod                  # novi sha256 otisak, "OK ... isti .env"
   bash .claude/skills/scraper-health/scripts/check.sh   # za Apify: users/me 200
   ```
   Discord poruku („Tajne primenjene" / „NISU primenjene") šalje workflow.

## Izveštaj

```
Rotacija <KEY> na <okruženje>: GOTOVO | ČEKA APPROVE | NIJE PROŠLO
Dokaz: <sha256 pre → posle>, <users/me 200 / gemini 200>, kontejner vidi isti .env
Ako nije prošlo: <HTTP kod> → <verovatan uzrok: pogrešno nalepljen token / nalog bez kredita>
```
Stari `.env` je u `~/backups/env` na serveru, ako treba vratiti.
