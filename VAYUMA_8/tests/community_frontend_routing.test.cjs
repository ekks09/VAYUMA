/* Deterministic tests for the Community request matrix (assets/js/community-routing.js).
 * Pure logic: no DOM, no network. Every tab x sort x filter combination is resolved,
 * and each request is checked against the parameters its backend lane accepts. */
const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const { pathToFileURL } = require('node:url');

const modPath = path.join(__dirname, '..', 'vayuma', 'assets', 'js', 'community-routing.js');
let R;
test.before(async () => { R = await import(pathToFileURL(modPath).href); });

const base = { tab: 'foryou', sort: 'new', range: 'all', filter: 'all', county: '', circle: '', query: '', filterType: '' };
const st = (over) => Object.assign({}, base, over);

// Parameters each lane accepts (matches api/community/feed.php).
const MIXED_KEYS = ['feed', 'tab', 'sort', 'geo', 'county', 'circle'];
const LEGACY_KEYS = ['tab', 'sort', 'circle', 'type', 'q', 'range'];

test('mixed lane: every tab x (Trending | filtered Latest) resolves to mixed params', () => {
  for (const tab of ['foryou', 'following', 'me']) {
    for (const [sort, filter] of [['trending', 'all'], ['trending', 'crops'], ['trending', 'livestock'], ['trending', 'kenya'], ['new', 'crops'], ['new', 'livestock'], ['new', 'kenya']]) {
      const r = R.resolveFeedRequest(st({ tab, sort, filter }));
      const id = `${tab}/${sort}/${filter}`;
      assert.equal(r.reason, null, `${id} must not conflict`);
      assert.equal(r.lane, 'mixed', `${id} uses the mixed lane`);
      assert.deepEqual(Object.keys(r.params).sort(), [...MIXED_KEYS].sort(), `${id}: only mixed-lane keys are sent`);
      assert.equal(r.params.feed, 'mixed');
      assert.equal(r.params.tab, tab);
      assert.equal(r.params.sort, sort);
    }
  }
});

test('unfiltered Latest keeps the original legacy default request for every tab', () => {
  for (const tab of ['foryou', 'following', 'me']) {
    const r = R.resolveFeedRequest(st({ tab, sort: 'new', filter: 'all' }));
    assert.equal(r.lane, 'legacy', `${tab} Latest uses the legacy default`);
    assert.deepEqual(r.params, { tab, sort: 'new', circle: '', type: '', q: '' });
  }
});

test('filters map to the backend parameters', () => {
  assert.equal(R.resolveFeedRequest(st({ filter: 'crops' })).params.circle, R.GROUP_CIRCLES.crops.join(','));
  assert.equal(R.resolveFeedRequest(st({ filter: 'livestock' })).params.circle, R.GROUP_CIRCLES.livestock.join(','));
  const all = R.resolveFeedRequest(st({ filter: 'all' }));
  assert.equal(all.params.circle, '');
  assert.equal(all.params.geo || '', '', 'legacy default carries no geography');
  assert.equal(R.resolveFeedRequest(st({ filter: 'kenya' })).params.geo, 'kenya');
});

test('county refines Kenya and is never required', () => {
  const national = R.resolveFeedRequest(st({ filter: 'kenya', county: '' })).params;
  assert.equal(national.geo, 'kenya');
  assert.equal(national.county, '');
  const county = R.resolveFeedRequest(st({ filter: 'kenya', county: 'Nakuru' })).params;
  assert.equal(county.geo, 'county');
  assert.equal(county.county, 'Nakuru');
  // A county left over from Kenya does not leak into other filters.
  const crops = R.resolveFeedRequest(st({ filter: 'crops', county: 'Nakuru' })).params;
  assert.equal(crops.geo, '');
  assert.equal(crops.county, '');
});

test('Crops and Livestock combine with Kenya and a county', () => {
  const r = R.resolveFeedRequest(st({ filter: 'crops', sort: 'trending' }));
  assert.equal(r.lane, 'mixed');
  const k = R.resolveFeedRequest(st({ filter: 'kenya', county: 'Kisumu', sort: 'trending' }));
  assert.equal(k.lane, 'mixed');
  assert.equal(k.params.geo, 'county');
});

test('Trending with search or post type is a stated conflict, not a silent fallback', () => {
  assert.equal(R.resolveFeedRequest(st({ sort: 'trending', query: 'maize' })).reason, 'trending_search');
  assert.equal(R.resolveFeedRequest(st({ sort: 'trending', filterType: 'vc_guide' })).reason, 'trending_search');
  assert.equal(R.resolveFeedRequest(st({ sort: 'trending', query: '   ' })).reason, null, 'whitespace is not a search');
  assert.equal(R.searchConflict(st({ sort: 'trending', query: 'x' })), 'trending_search');
  assert.equal(R.searchConflict(st({ sort: 'new', query: 'x' })), null);
});

test('Latest with search uses the legacy lane, which applies q and type', () => {
  const r = R.resolveFeedRequest(st({ sort: 'new', query: 'maize', filterType: 'farmer_live' }));
  assert.equal(r.lane, 'legacy');
  assert.deepEqual(Object.keys(r.params).sort(), [...LEGACY_KEYS].filter((k) => k !== 'range').sort());
  assert.equal(r.params.q, 'maize');
  assert.equal(r.params.type, 'farmer_live');
  assert.equal(r.params.sort, 'new');
});

test('Search or post type with any filter is a stated conflict', () => {
  assert.equal(R.resolveFeedRequest(st({ sort: 'new', query: 'x', filter: 'kenya' })).reason, 'search_filter');
  assert.equal(R.resolveFeedRequest(st({ sort: 'new', query: 'x', filter: 'crops' })).reason, 'search_filter');
});

test('Top keeps its range on the legacy lane', () => {
  const top = R.resolveFeedRequest(st({ sort: 'top', range: 'week' }));
  assert.equal(top.lane, 'legacy');
  assert.equal(top.params.range, 'week', 'Top keeps its range');
  assert.equal(R.resolveFeedRequest(st({ sort: 'top' })).params.range, 'all', 'Top defaults to all-time');
});

test('Best and Top with Kenya, a county, or a circle group are stated conflicts', () => {
  assert.equal(R.resolveFeedRequest(st({ sort: 'best', filter: 'kenya' })).reason, 'legacy_filter');
  assert.equal(R.resolveFeedRequest(st({ sort: 'top', filter: 'kenya', county: 'Nyeri' })).reason, 'legacy_filter');
  assert.equal(R.resolveFeedRequest(st({ sort: 'best', filter: 'crops' })).reason, 'legacy_filter', 'legacy takes one circle slug, not a group');
  assert.equal(R.resolveFeedRequest(st({ sort: 'top', filter: 'livestock' })).reason, 'legacy_filter');
  assert.equal(R.filterConflict('kenya', st({ sort: 'best' })), 'legacy_filter');
  assert.equal(R.filterConflict('crops', st({ sort: 'top' })), 'legacy_filter');
  assert.equal(R.filterConflict('kenya', st({ sort: 'new' })), null);
  assert.equal(R.filterConflict('all', st({ sort: 'best' })), null, 'All works with Best');
});

test('Best and Top with All and no group stay on the legacy lane', () => {
  const best = R.resolveFeedRequest(st({ sort: 'best', filter: 'all' }));
  assert.equal(best.lane, 'legacy');
  assert.equal(best.params.sort, 'best');
  assert.equal('range' in best.params, false);
});

test('the single-circle view keeps its circle and resolves to the right lane', () => {
  const latest = R.resolveFeedRequest(st({ tab: 'circle', circle: 'poultry', sort: 'new' }));
  assert.equal(latest.lane, 'mixed');
  assert.equal(latest.params.tab, 'foryou', 'circle view queries the foryou tab with a circle');
  assert.equal(latest.params.circle, 'poultry');
  const top = R.resolveFeedRequest(st({ tab: 'circle', circle: 'poultry', sort: 'top' }));
  assert.equal(top.lane, 'legacy');
  assert.equal(top.params.tab, 'circle', 'legacy circle requests keep tab=circle');
});

test('unknown sorts are rejected rather than sent', () => {
  const r = R.resolveFeedRequest(st({ sort: 'surprise' }));
  assert.equal(r.lane, null);
  assert.equal(r.reason, 'unknown_sort');
});

test('every conflict reason has user-facing copy', () => {
  for (const reason of ['trending_search', 'legacy_filter', 'search_filter', 'unknown_sort']) {
    assert.ok(R.CONFLICT_COPY[reason] && R.CONFLICT_COPY[reason].length > 10, reason);
  }
});

test('cursor safety contract: a sort or filter change always yields a different request', () => {
  // The backend cursor context hashes sort, geo, circle, tab and county. Two states that
  // differ in any of them must produce different mixed params, so a stale cursor is rejected.
  const a = R.resolveFeedRequest(st({ sort: 'new', filter: 'all' })).params;
  const b = R.resolveFeedRequest(st({ sort: 'trending', filter: 'all' })).params;
  const c = R.resolveFeedRequest(st({ sort: 'new', filter: 'kenya', county: 'Nakuru' })).params;
  const key = (p) => JSON.stringify([p.sort, p.geo, p.circle, p.tab, p.county]);
  assert.notEqual(key(a), key(b));
  assert.notEqual(key(a), key(c));
  assert.notEqual(key(b), key(c));
});
