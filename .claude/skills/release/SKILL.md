---
name: release
description: Pušta ono što je na dev grani na produkciju (koznagde.rs) - proveri šta ulazi i migracije, otvori PR dev → master sa auto-merge, prati CI i deploy koji čeka Majin Approve, pa pokrene deploy-check. Pokreće se samo ručno sa /release.
disable-model-invocation: true
allowed-tools: Bash(git *), Bash(gh pr *), Bash(gh run *), Bash(npm run lint*), Bash(npm run build*), Bash(docker compose exec -T backend php artisan test*), Bash(bash .claude/skills/deploy-check/scripts/*), Read, Grep
---

# Release: dev → produkcija

Produkcija se menja samo ovako: PR `dev → master`, zelen CI, merge i deploy koji **čeka Majin
Approve** (GitHub Environment `production`). Ti nikad ne pushuješ na master. To blokiraju i
dozvole, i hook, i zaštita grane na GitHub-u.

## Koraci

1. **Šta ulazi**
   ```bash
   git fetch origin
   git log --oneline origin/master..origin/dev
   git diff --stat origin/master..origin/dev
   git diff origin/master..origin/dev -- pub-quiz-api/database/migrations
   ```
   Ako je `origin/master..origin/dev` prazno, javi „nema šta da se pusti" i stani.
   Ako lokalni `dev` ima commitove koji nisu na `origin/dev`, pitaj Maju da li ih prvo pushuješ (`git push origin dev`).

2. **Migracije.** Za svaku novu migraciju reci jednom rečenicom šta radi. **Upozori crveno** ako
   briše tabelu ili kolonu, menja tip kolone ili radi `update`/`delete` nad podacima. Deploy pušta
   `migrate --force` posle backupa, ali vraćanje traži ručni restore.

3. **Lokalne provere** (ako Docker radi; ako ne, reci da se oslanjaš na CI):
   ```bash
   docker compose exec -T backend php artisan test
   cd pub-quiz-ui && npm run build
   ```

4. **PR + auto-merge**
   ```bash
   gh pr create --base master --head dev --title "release: <kratko, engleski>" --body "<šta ulazi, migracije, rizik>"
   gh pr merge --auto --merge <broj>
   ```
   `gh pr merge` traži potvrdu (dozvola `ask`). Ako PR već postoji, koristi njega.

5. **Prati**: `gh pr checks <broj> --watch`, pa `gh run list --branch master --limit 1` i `gh run watch <id>`.
   Kad deploy job stoji na „Waiting", javi: **„Deploy čeka tvoj Approve: GitHub app → Actions → Review deployments."**

6. **Posle deploya**: `bash .claude/skills/deploy-check/scripts/check.sh`. Discord poruku
   („PROD deploy prošao/PAO") šalje workflow sam.

## Izveštaj

```
Release: PUŠTENO | ČEKA APPROVE | STAO (<zašto>)
Ulazi: <n> commitova - <2-4 najvažnija>
Migracije: nema | <spisak> (<bezbedno | PAŽNJA: ...>)
PR: <link>   Deploy: <link>
Posle: deploy-check <SVE OK | ...>
```

## Ako nešto pukne

- CI crven na PR-u: pokaži `gh run view <id> --log-failed`, predloži popravku na `dev`. PR ostaje otvoren, auto-merge čeka.
- Deploy pao posle Approve: backup je u `~/backups/predeploy`. Pokreni `deploy-check` i predloži sledeći korak, ne vraćaj ništa sam.
