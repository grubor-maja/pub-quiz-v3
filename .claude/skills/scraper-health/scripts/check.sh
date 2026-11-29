#!/usr/bin/env bash
# Scraper health na produkciji (ili testu). Samo cita: ne pokrece sync, ne trosi
# Apify kredit, ne menja bazu. Token se nikad ne ispisuje.
#
#   bash .claude/skills/scraper-health/scripts/check.sh          # produkcija
#   bash .claude/skills/scraper-health/scripts/check.sh test     # test
set -u
ENV="${1:-prod}"
# Sve se radi na serveru kroz claude-gate (SSH alias koznagde-ops, kljuc samo za citanje).
exec ssh -o BatchMode=yes -o ConnectTimeout=15 koznagde-ops scraper-health "$ENV"
