'use strict';
// 2026-12-13 (user: "how algorithms are going to control the feed also inspect
// algorithms for bugs"). Executes the REAL pure feed algorithm functions from
// lib/community/Feed.php under bin/php (extracted brace-matched, since Feed.php
// connects to MySQL on include) and asserts their contracts:
//  A2     64-bucket decks: 4 decks disjoint, covering every bucket exactly once.
//  A4     Efraimidis-Spirakis weighted pick: deterministic under a seeded
//         stream, honours take, survives missing quality scores.
//  A5     cursor encode/decode round-trips; garbage falls back to defaults.
//  Walk   per-circle bucket watermark (audit fix): selected tracked rows
//         advance id ASC; fetched leftovers keep the bucket; empty buckets
//         advance the deck stride (overflow rows used to walk past rows).
//  alloc  largest-remainder + 4-cap NEVER leaves slots unassigned (audit fix).
const { execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const assert = require('assert');

const php = process.env.VAYUMA_PHP || path.join(__dirname, '..', 'bin', 'php');
const feedSrc = fs.readFileSync(path.join(__dirname, '..', 'vayuma', 'lib', 'community', 'Feed.php'), 'utf8');

/** Extract `function NAME(...){...}` verbatim (brace-matched, string/comment aware). */
function extractFn(src, name) {
  const anchor = 'function ' + name + '(';
  const at = src.indexOf(anchor);
  assert.ok(at >= 0, 'function ' + name + ' exists in Feed.php');
  let i = src.indexOf('{', at);
  let depth = 0, mode = 'code';
  for (; i < src.length; i++) {
    const ch = src[i], nx = src[i + 1];
    if (mode === 'code') {
      if (ch === "'") mode = 'sq';
      else if (ch === '"') mode = 'dq';
      else if (ch === '/' && nx === '/') mode = 'line';
      else if (ch === '#') mode = 'line';
      else if (ch === '/' && nx === '*') { mode = 'block'; i++; }
      else if (ch === '{') depth++;
      else if (ch === '}') { depth--; if (depth === 0) return src.slice(at, i + 1); }
    } else if (mode === 'sq') { if (ch === '\\') i++; else if (ch === "'") mode = 'code'; }
    else if (mode === 'dq') { if (ch === '\\') i++; else if (ch === '"') mode = 'code'; }
    else if (mode === 'line') { if (ch === '\n') mode = 'code'; }
    else if (mode === 'block') { if (ch === '*' && nx === '/') { mode = 'code'; i++; } }
  }
  throw new Error('unbalanced braces extracting ' + name);
}

const maxAge = (feedSrc.match(/define\('VAYUMA_CF_CURSOR_MAXAGE',\s*(\d+)\)/) || [])[1] || '86400';
const body = [
  "define('VAYUMA_CF_CURSOR_MAXAGE', " + maxAge + ');',
  extractFn(feedSrc, 'vayuma_cf_allocate'),
  extractFn(feedSrc, 'vayuma_cf_deck_buckets'),
  extractFn(feedSrc, 'vayuma_cf_engagement_weight'),
  extractFn(feedSrc, 'vayuma_cf_weighted_pick'),
  extractFn(feedSrc, 'vayuma_cf_initial_bucket'),
  extractFn(feedSrc, 'vayuma_cf_cursor_encode'),
  extractFn(feedSrc, 'vayuma_cf_cursor_decode'),
  extractFn(feedSrc, 'vayuma_cf_cursor_step'),
].join('\n\n');

const phpTest = `<?php
${body}
function ok(bool $c, string $m): void { if (!$c) { fwrite(STDERR, "FAIL: $m\\n"); exit(1); } }

// ---- A1: each screen's starting bucket is deterministic and in range
$screenBucket = vayuma_cf_initial_bucket(5, 'screen-alpha');
ok($screenBucket === vayuma_cf_initial_bucket(5, 'screen-alpha'), 'same profile/screen repeats the starting bucket');
ok($screenBucket >= 0 && $screenBucket < 64, 'starting bucket stays in 0..63');

// ---- A2: decks are disjoint and cover 0..63 exactly once
$all = [];
foreach ([0, 1, 2, 3] as $deck) {
    foreach (vayuma_cf_deck_buckets($deck) as $b) { $all[] = $b; }
}
sort($all);
ok($all === range(0, 63), 'deck buckets cover 0..63 exactly once');
ok(count(array_unique($all)) === 64, 'deck buckets disjoint');

// ---- alloc: every slot assigned, cap respected when possible
$a = vayuma_cf_allocate(10, ['a' => 1, 'b' => 1, 'c' => 1, 'd' => 1, 'e' => 1, 'f' => 1, 'g' => 1, 'h' => 1, 'i' => 1, 'j' => 1, 'k' => 1, 'l' => 1, 'm' => 1, 'n' => 1, 'o' => 1, 'p' => 1]);
ok(array_sum($a) === 10, '16 circles: all 10 slots assigned');
foreach ($a as $q) { ok($q <= 4, 'per-circle cap respected with many circles'); }
$b = vayuma_cf_allocate(10, ['a' => 4, 'b' => 1]);
ok(array_sum($b) === 10, 'few circles + cap: all 10 slots assigned (audit fix)');
ok($b['a'] <= 8, 'cap overflowed only as needed');
ok(vayuma_cf_allocate(5, []) === [], 'no weights -> no allocation');
ok(array_sum(vayuma_cf_allocate(0, ['a' => 1])) === 0, 'zero slots -> zeros');

// ---- A4: weighted pick
mt_srand(42);
$rows = [];
for ($i = 0; $i < 20; $i++) { $rows[] = ['id' => $i, 'quality_score' => ($i % 3 === 0 ? null : 0.2 + $i / 20)]; }
mt_srand(42);
$p1 = vayuma_cf_weighted_pick($rows, 5);
mt_srand(42);
$p2 = vayuma_cf_weighted_pick($rows, 5);
ok(count($p1) === 5, 'picks exactly take rows');
ok(array_column($p1, 'id') === array_column($p2, 'id'), 'deterministic under seeded stream');
ok(count(vayuma_cf_weighted_pick($rows, 0)) === 0, 'take 0 -> empty');
ok(count(vayuma_cf_weighted_pick([], 5)) === 0, 'no rows -> empty');
mt_srand(7);
$odd = [['id' => 1], ['id' => 2, 'quality_score' => 0]];
ok(count(vayuma_cf_weighted_pick($odd, 2)) === 2, 'missing/zero quality survives (0.05 floor)');

// ---- A5: cursor round-trip
$cur = ['v' => 1, 'c' => ['maize' => ['b' => 12, 'a' => 345]], 'fa' => 9, 'n' => 3, 's' => 'foryou'];
$back = vayuma_cf_cursor_decode(vayuma_cf_cursor_encode($cur));
ok($back['c']['maize']['b'] === 12 && $back['c']['maize']['a'] === 345, 'cursor round-trips buckets');
ok($back['n'] === 3 && $back['fa'] === 9, 'cursor round-trips page counters');
$bad = vayuma_cf_cursor_decode('!!!not-base64!!!');
ok($bad['n'] === 0 && $bad['c'] === [], 'garbage cursor falls back to defaults');

// ---- walk step rules (audit fix)
$pid = 5;
$defB = (int)(crc32((string)$pid) % 64);
$step = vayuma_cf_cursor_step(['b' => $defB, 'a' => 10], $pid, [
    ['id' => 12, 'shuffle_bucket' => $defB], ['id' => 15, 'shuffle_bucket' => $defB],
], [12, 15]);
ok($step['b'] === $defB && $step['a'] === 15, 'tracked selections advance watermark in-bucket');
$step = vayuma_cf_cursor_step(['b' => $defB, 'a' => 10], $pid, [
    ['id' => 12, 'shuffle_bucket' => $defB], ['id' => 15, 'shuffle_bucket' => $defB],
], [12]);
ok($step['b'] === $defB && $step['a'] === 12, 'unselected leftovers keep the bucket for refetch');
$step = vayuma_cf_cursor_step(['b' => $defB, 'a' => 10], $pid, [
    ['id' => 40, 'shuffle_bucket' => ($defB + 4) % 64],
], [40]);
ok($step['b'] === ($defB + 4) % 64 && $step['a'] === 0, 'empty tracked bucket advances the deck stride');
$step = vayuma_cf_cursor_step(['b' => $defB, 'a' => 10], $pid, []);
ok($step['b'] === ($defB + 4) % 64 && $step['a'] === 0, 'no rows -> walk advances');
$step = vayuma_cf_cursor_step(null, $pid, [['id' => 2, 'shuffle_bucket' => $defB]], [2]);
ok($step['b'] === $defB && $step['a'] === 2, 'fresh walk starts at the profile bucket');

echo "ALL OK\\n";
`;

const tmp = path.join(os.tmpdir(), 'vayuma_feed_algo_' + process.pid + '.php');
fs.writeFileSync(tmp, phpTest);
try {
  const out = execFileSync(php, [tmp], { encoding: 'utf8', timeout: 60000 });
  assert.ok(out.includes('ALL OK'), 'php assertions passed, got: ' + out.slice(0, 200));
  console.log('community_feed_algo: OK');
} finally {
  try { fs.unlinkSync(tmp); } catch (e) {}
}
