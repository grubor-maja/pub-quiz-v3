#!/usr/bin/env node
// PostToolUse hook after Edit/Write: format the file Claude just changed.
//   pub-quiz-ui/**/*.ts(x)  -> eslint --fix
//   pub-quiz-api/**/*.php   -> pint (inside the backend container)
// Never blocks and never fails the edit: if Docker is not running or a tool is
// missing, the file is simply left as written.
import { readFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import path from 'node:path';

let input;
try {
  input = JSON.parse(readFileSync(0, 'utf8'));
} catch {
  process.exit(0);
}
const file = input.tool_input?.file_path;
const root = process.env.CLAUDE_PROJECT_DIR || input.cwd || process.cwd();
if (!file) process.exit(0);

const rel = path.relative(root, path.resolve(root, file)).split(path.sep).join('/');
const opts = { cwd: root, timeout: 60_000, stdio: 'ignore', shell: process.platform === 'win32' };

if (/^pub-quiz-ui\/src\/.*\.(ts|tsx)$/.test(rel)) {
  spawnSync('npx', ['eslint', '--fix', rel.replace(/^pub-quiz-ui\//, '')], { ...opts, cwd: path.join(root, 'pub-quiz-ui') });
} else if (/^pub-quiz-api\/.*\.php$/.test(rel) && !rel.includes('/vendor/')) {
  const up = spawnSync('docker', ['compose', 'ps', '--status', 'running', '-q', 'backend'], { ...opts, stdio: 'pipe' });
  if (up.status === 0 && String(up.stdout).trim()) {
    spawnSync('docker', ['compose', 'exec', '-T', 'backend', './vendor/bin/pint', rel.replace(/^pub-quiz-api\//, '')], opts);
  }
}
process.exit(0);
