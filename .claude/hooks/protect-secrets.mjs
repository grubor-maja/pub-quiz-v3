#!/usr/bin/env node
// PreToolUse hook: Claude never reads, greps, edits or prints a secret.
//
// Permissions (settings.json deny) cover the Read/Edit tools, but not a shell
// command like `cat pub-quiz-api/.env.prod` or `type .env`. This hook sees the
// full tool input of every call and blocks (exit 2) anything that touches:
//   - .env files (except .env.example and *.tpl templates)
//   - ~/.ssh, private keys, the full-access SSH alias koznagde-deploy
//   - credentials.txt (ops_readonly password on the server)
//   - printing env inside a container (docker exec ... printenv / env)
// The reason goes to Claude on stderr, so it can tell Maja what to do instead.
import { readFileSync } from 'node:fs';

let input;
try {
  input = JSON.parse(readFileSync(0, 'utf8'));
} catch {
  process.exit(0); // not our business if the payload is unreadable
}

const tool = input.tool_name ?? '';
const ti = input.tool_input ?? {};
const text = [ti.file_path, ti.path, ti.pattern, ti.glob, ti.command, ti.notebook_path]
  .filter((v) => typeof v === 'string')
  .join('\n');

const rules = [
  {
    // .env, .env.prod, .env.staging, .env.local, ... but not .env.example / .env.*.tpl
    re: /(^|[\\/\s'"`=:(])\.env(?!\.example\b)(?![\w.-]*\.tpl\b)(\.[\w.-]+)?(?=$|[\s'"`;|&)<>\\/*])/m,
    why: '.env fajlovi sadrže tajne. Za uvid koristi `ssh koznagde-ops env-inspect prod|test` (maskirano) ili .env.example za imena ključeva.',
  },
  {
    re: /(^|[\\/\s'"`~])\.ssh([\\/]|$)|id_rsa|id_ed25519|github_actions_deploy|claude_ops(?!\.pub)|koznagde-deploy/m,
    why: 'SSH ključevi i pun pristup serveru nisu za Claude. Server je dostupan samo kroz `ssh koznagde-ops <komanda>`.',
  },
  {
    re: /credentials\.txt/,
    why: 'credentials.txt sadrži lozinku za ops_readonly.',
  },
  {
    re: /docker(\s+compose)?\s+(exec|run)\b[^\n]*\b(printenv|env\s*$|env\s*\||cat\s+\/proc\/\d*\/?environ)/m,
    why: 'Ispis okruženja kontejnera bi pokazao tajne. Koristi `ssh koznagde-ops env-inspect`.',
  },
];

for (const { re, why } of rules) {
  if (re.test(text)) {
    process.stderr.write(`Blokirano (protect-secrets, ${tool}): ${why}\n`);
    process.exit(2);
  }
}
process.exit(0);
