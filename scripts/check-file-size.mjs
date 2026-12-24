#!/usr/bin/env node
// ADR-157: a source file holds at most 500 lines of code. Comment and blank
// lines don't count. A file already over the cap has its size in LIMITS: that
// number may only go down, and the entry goes when the file fits. A hotfix may
// raise it in the same PR, with a comment beside it saying why.
// Run: node scripts/check-file-size.mjs [--self-test]
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import assert from 'node:assert/strict';

const ROOT = resolve(dirname(new URL(import.meta.url).pathname), '..');
const CAP = 500;
const SOURCES = ['backend/app', 'backend/routes', 'admin/src', 'storefront/src', 'reseller/src'];
// Tests, generated copies (scripts/sync-shared-files.mjs) and plain data.
const EXEMPT = /\.test\.tsx?$|\.generated\.|\/lib\/theme-presets\.ts$|\/clip\/dict\//;

const LIMITS = {
  'backend/app/Services/Fulfillment/OrderFulfillmentService.php': 1021,
  'admin/src/app/admin/orders/page.tsx': 953,
  'backend/app/Services/Report/ReportService.php': 929,
  'backend/routes/api.php': 859,
  'admin/src/app/admin/games/page.tsx': 716,
  'backend/app/Models/Order.php': 613,
  'admin/src/app/admin/resellers/page.tsx': 602,
  'storefront/src/components/order/OrderForm.tsx': 582,
  'admin/src/app/middleware/product-manager/page.tsx': 576,
  'backend/app/Http/Controllers/Admin/OrderController.php': 574,
  'storefront/src/components/order/ReviewModal.tsx': 559,
  'backend/app/Services/Accounting/TransactionRegisterService.php': 540,
  'reseller/src/lib/portal.ts': 531,
  'admin/src/app/admin/vouchers/page.tsx': 528,
  'admin/src/app/admin/affiliates/page.tsx': 523,
};

// ponytail: line-based, so a line opening with `*` or `//` inside a string
// counts as a comment. Swap in a parser if someone ever hides code that way.
export function codeLines(text) {
  let inBlock = false;
  let count = 0;
  for (const raw of text.split('\n')) {
    const line = raw.trim();
    if (inBlock) {
      if (line.includes('*/')) inBlock = false;
      continue;
    }
    if (line === '' || line.startsWith('//')) continue;
    if (/^\{?\/\*/.test(line)) {
      if (!line.includes('*/')) inBlock = true;
      continue;
    }
    count += 1;
  }
  return count;
}

export function problemsFor(sizes, limits) {
  const problems = [];
  for (const [file, size] of Object.entries(sizes)) {
    const limit = limits[file];
    if (limit === undefined && size > CAP) problems.push(`${file}: ${size} lines of code, over the ${CAP} cap. Split it by responsibility (ADR-157).`);
    if (limit !== undefined && size > limit) problems.push(`${file}: grew from ${limit} to ${size} lines of code. Split out the part you are changing, or for a hotfix raise its limit with a reason (ADR-157).`);
    if (limit !== undefined && size < limit) problems.push(`${file}: now ${size}. ${size > CAP ? `Lower its limit from ${limit}` : 'Remove it from LIMITS'} in scripts/check-file-size.mjs.`);
  }
  for (const file of Object.keys(limits)) if (!(file in sizes)) problems.push(`${file}: gone. Remove it from LIMITS in scripts/check-file-size.mjs.`);
  return problems;
}

if (process.argv.includes('--self-test')) {
  assert.equal(codeLines('<?php\n\n// a\n/**\n * b\n */\n$x = 1; // c\n{/* d */}\n# e\n'), 3);
  assert.deepEqual(problemsFor({ a: 500, b: 900 }, { b: 900 }), []);
  assert.equal(problemsFor({ a: 501 }, {}).length, 1);
  assert.equal(problemsFor({ b: 901 }, { b: 900 }).length, 1);
  assert.equal(problemsFor({ b: 899 }, { b: 900 }).length, 1);
  assert.equal(problemsFor({}, { b: 900 }).length, 1);
  console.log('check-file-size self-test passed');
} else {
  const files = execFileSync('git', ['ls-files', ...SOURCES], { cwd: ROOT, encoding: 'utf8' }).split('\n').filter((f) => /\.(php|tsx?)$/.test(f) && !EXEMPT.test(f));
  const sizes = Object.fromEntries(files.map((f) => [f, codeLines(readFileSync(join(ROOT, f), 'utf8'))]));
  const problems = problemsFor(sizes, LIMITS);
  for (const p of problems) console.error(`::error::${p}`);
  console.log(problems.length ? `${problems.length} file size problem(s)` : 'file sizes ok');
  process.exit(problems.length ? 1 : 0);
}
