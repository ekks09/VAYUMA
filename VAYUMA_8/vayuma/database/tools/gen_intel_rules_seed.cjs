// Regenerate: npm i php-parser && node database/tools/gen_intel_rules_seed.cjs (from vayuma/)
// Generate SQL seed for agronomy_checklist_rules from lib/farm_intel_kb.php,
// mirroring database/tools/seed_intel_rules.php mapping exactly.
const fs = require('node:fs');
const parser = require('php-parser') // npm i php-parser;
const engine = new parser({ parser: { extractDoc: true, php7: true }, ast: { withPositions: true } });
const src = fs.readFileSync(__dirname + '/../../lib/farm_intel_kb.php', 'utf8');
const ast = engine.parseCode(src, 'farm_intel_kb.php');

// find function vayuma_intel_kb -> $kb = [...] assignment
let arrNode = null;
for (const n of ast.children) {
  if (n.kind === 'function' && n.name && n.name.name === 'vayuma_intel_kb') {
    for (const st of n.body.children) {
      if (st.kind === 'expressionstatement' && st.expression.kind === 'assign'
          && st.expression.left.kind === 'variable' && st.expression.left.name === 'kb'
          && st.expression.right.kind === 'array') arrNode = st.expression.right;
    }
  }
}
if (!arrNode) { console.error('KB array not found'); process.exit(1); }

// PHP single-quote unescape on raw source slice
function phpStr(node) {
  let raw = src.slice(node.loc.start.offset + 1, node.loc.end.offset - 1); // strip quotes
  return raw.replace(/\\(.)/gs, (m, c) => (c === '\\' || c === "'") ? c : m);
}
function val(node) {
  if (node.kind === 'string') return phpStr(node);
  if (node.kind === 'number') return Number(node.value);
  if (node.kind === 'boolean') return node.value;
  if (node.kind === 'nullkeyword') return null;
  if (node.kind === 'array') {
    const isList = node.items.every(e => e.key === null);
    if (isList) return node.items.map(e => val(e.value));
    const o = {};
    for (const e of node.items) o[String(val(e.key))] = val(e.value);
    return o;
  }
  throw new Error('unexpected node ' + node.kind);
}
const kb = val(arrNode);
const rows = [];
for (const [entKey, def] of Object.entries(kb)) {
  let type = String(def.type || 'crop');
  if (!['crop', 'livestock', 'general'].includes(type)) type = 'crop';
  for (const rule of (def.rules || [])) {
    let stage = '*';
    const st = rule.st;
    if (Array.isArray(st)) stage = st.includes('*') ? '*' : st.slice(0, 8).join(',');
    else if (typeof st === 'string' && st !== '') stage = st;
    const wx = rule.wx;
    rows.push({
      code: String(rule.code), type, ent: String(entKey), stage,
      cad: String(rule.cad || 'daily_morning'),
      pri: Math.max(1, Math.min(100, parseInt(rule.pri ?? 50, 10))),
      t0: String(rule.t[0]), t1: String(rule.t[1]),
      b0: String(rule.beg[0]), b1: String(rule.beg[1]),
      e0: String(rule.exp[0]), e1: String(rule.exp[1]),
      w0: String(rule.why[0]), w1: String(rule.why[1]),
      wx: (wx && typeof wx === 'object') ? JSON.stringify(wx).replace(/\//g, '\\/') : null,
      route: (rule.route ?? '') !== '' ? String(rule.route) : null,
      ai: (rule.ai ?? '') !== '' ? String(rule.ai) : null,
    });
  }
}
const esc = s => "'" + String(s).replace(/\\/g, '\\\\').replace(/'/g, "\\'").replace(/\n/g, '\\n').replace(/\r/g, '\\r').replace(/\t/g, '\\t') + "'";
const lit = v => v === null ? 'NULL' : (typeof v === 'number' ? String(v) : esc(v));
let out = `-- ============================================================================
-- VAYUMA — Seed: agronomy_checklist_rules catalog (SQL edition of
-- database/tools/seed_intel_rules.php, generated from lib/farm_intel_kb.php).
-- Idempotent: INSERT ... ON DUPLICATE KEY UPDATE on rule_code. Re-running
-- after a KB copy change refreshes the catalog without duplicating rows.
-- Paste AFTER 2026_12_farm_intelligence.sql. Re-runnable.
-- Rules: ${rows.length} | Generated: 2026-12-06
-- ============================================================================

SET NAMES utf8mb4;

INSERT INTO agronomy_checklist_rules (rule_code, enterprise_type, enterprise_key, stage_code, cadence, priority_score, title_en, title_sw, action_beginner_en, action_beginner_sw, action_experienced_en, action_experienced_sw, why_matters_en, why_matters_sw, weather_conditions_json, target_route, ai_prompt_template) VALUES
`;
out += rows.map(r => `(${lit(r.code)}, ${lit(r.type)}, ${lit(r.ent)}, ${lit(r.stage)}, ${lit(r.cad)}, ${r.pri}, ${lit(r.t0)}, ${lit(r.t1)}, ${lit(r.b0)}, ${lit(r.b1)}, ${lit(r.e0)}, ${lit(r.e1)}, ${lit(r.w0)}, ${lit(r.w1)}, ${lit(r.wx)}, ${lit(r.route)}, ${lit(r.ai)})`).join(',\n');
out += `
ON DUPLICATE KEY UPDATE enterprise_type=VALUES(enterprise_type), enterprise_key=VALUES(enterprise_key), stage_code=VALUES(stage_code), cadence=VALUES(cadence), priority_score=VALUES(priority_score), title_en=VALUES(title_en), title_sw=VALUES(title_sw), action_beginner_en=VALUES(action_beginner_en), action_beginner_sw=VALUES(action_beginner_sw), action_experienced_en=VALUES(action_experienced_en), action_experienced_sw=VALUES(action_experienced_sw), why_matters_en=VALUES(why_matters_en), why_matters_sw=VALUES(why_matters_sw), weather_conditions_json=VALUES(weather_conditions_json), target_route=VALUES(target_route), ai_prompt_template=VALUES(ai_prompt_template);
`;
fs.writeFileSync(__dirname + '/../migrations/2026_12_intel_rules_seed.sql', out);
const codes = rows.map(r => r.code);
console.log('rows:', rows.length, '| unique codes:', new Set(codes).size, '| enterprises:', new Set(rows.map(r => r.ent)).size);
console.log('bytes:', out.length);
