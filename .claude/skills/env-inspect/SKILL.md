---
name: env-inspect
description: Pokazuje kako je podešeno okruženje (produkcija, test ili lokalno) bez otkrivanja tajni - obične vrednosti (APP_URL, MAIL_MAILER...) u čistom tekstu, tajne samo kao "set, N znakova, sha256:xxxx", da li kontejner vidi isti .env kao fajl na disku i koje tajne postoje u GitHub-u. Koristi kad Maja pita "šta je u env-u", "da li je token upisan", "zašto sajt koristi stari token", "koja je vrednost APP_URL na testu", ili pre/posle rotacije tokena.
allowed-tools: Bash(ssh koznagde-ops env-inspect *), Bash(gh secret list*), Read
---

# Env inspect

Tajne nikad ne vidiš i ne ispisuješ. `.env` fajlove ne otvaraš (blokira ih hook
`protect-secrets`). Sve ide kroz kapiju na serveru koja maskira.

## Koraci

1. Server (produkcija ili test):
   ```bash
   ssh koznagde-ops env-inspect prod
   ssh koznagde-ops env-inspect test
   ```
2. Šta postoji u GitHub-u (samo imena i datum izmene, bez vrednosti):
   ```bash
   gh secret list                      # repo nivo (SERVER_*, DISCORD_WEBHOOK_URL, CLAUDE_CODE_OAUTH_TOKEN)
   gh secret list --env production
   gh secret list --env staging
   ```
3. Lokalno: za imena ključeva čitaj `pub-quiz-api/.env.example`. Lokalni `.env` ne čitaš.

## Kako čitati

| Vidiš | Znači | Predlog |
|---|---|---|
| `KEY  PRAZNO` za APIFY/GEMINI | tajna nije upisana | `.\scripts\secret.ps1 KEY` (skill `rotate-secret`) |
| `!! ... kontejner vidi STARI .env` | fajl promenjen, kontejner nije recreate-ovan | `gh workflow run apply-secrets.yml -f env=production` (čeka Approve) |
| isti `sha256:` na prod i test za APIFY_TOKEN | isti token na oba | u redu je, ali test troši isti Apify kredit |
| tajna u GitHub-u novija od `menjano:` fajla | upisana, nije primenjena | pokreni apply-secrets |
| `APP_DEBUG true` na prod | opasno, curi stack trace | izmena u `.env.prod` (Maja) |

## Izveštaj

Kratko: okruženje, šta nije u redu (sa dokazom: ključ + otisak/vrednost), predlog.
Nikad ne prepisuj ceo izlaz ako je sve OK. Dovoljno je „env prod: OK, kontejneri vide isti .env".
