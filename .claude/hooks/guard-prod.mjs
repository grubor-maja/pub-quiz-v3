#!/usr/bin/env node
// PreToolUse hook on shell commands: things that must never happen from a
// Claude session, whatever the permissions say.
//
//  - spending Apify credit: instagram:sync, instagram:test-actor, the sync API,
//    starting an Apify actor (the free tier is $5 a month)
//  - pushing to master or force-pushing (master deploys production; it is
//    reached only through a PR from /release, with Maja's Approve)
//  - destroying data: dropping volumes, wiping or refreshing a database
//  - touching production containers directly (changes go through GitHub
//    Actions workflows, which leave a trace and wait for Approve)
import { readFileSync } from 'node:fs';

let input;
try {
  input = JSON.parse(readFileSync(0, 'utf8'));
} catch {
  process.exit(0);
}
const cmd = String(input.tool_input?.command ?? '');
if (!cmd) process.exit(0);

const rules = [
  {
    re: /instagram:(sync|test-actor)|\/api\/instagram\/sync|api\.apify\.com\/v2\/(acts|actor-tasks)\/[^\s]*\/runs/,
    why: 'Troši plaćeni Apify kredit. Sync pokreće scheduler u 07:00; ručno samo Maja.',
  },
  {
    re: /git\s+push\b[^\n]*(\bmaster\b|\bmain\b|--force\b|\s-f\b|--force-with-lease|--mirror|--delete|:\S)/,
    why: 'Push na master/force push nije dozvoljen. Produkcija ide kroz /release (PR + Approve).',
  },
  {
    re: /(migrate:(fresh|reset|rollback)|db:wipe|docker\s+volume\s+(rm|prune)|compose[^\n]*\bdown\b[^\n]*(-v\b|--volumes)|docker\s+system\s+prune)/,
    why: 'Briše podatke. Ako je stvarno potrebno, Maja to radi ručno.',
  },
  {
    re: /(docker-compose\.prod\.yml|\bpubquiz-(backend|mysql|scheduler|frontend)\b)[^\n]*\b(down|stop|restart|kill|rm|up|exec|run|build)\b/,
    why: 'Produkcijski kontejneri se ne diraju direktno. Koristi workflow (deploy, apply-secrets) ili samo-čitanje kroz `ssh koznagde-ops`.',
  },
];

for (const { re, why } of rules) {
  if (re.test(cmd)) {
    process.stderr.write(`Blokirano (guard-prod): ${why}\n`);
    process.exit(2);
  }
}
process.exit(0);
