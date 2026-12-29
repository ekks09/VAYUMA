/*
 * Community feed request routing. Pure logic: no DOM, no network, no globals.
 *
 * Three separate control levels, combined here into one request:
 *   tab     : For You | Following | My Posts        (where the posts come from)
 *   sort    : Latest (new) | Trending | Best | Top  (how they are ordered)
 *   filter  : All | Crops | Livestock | Kenya, plus an optional county under Kenya
 *
 * Two backend lanes serve these:
 *   mixed  : api/community/feed.php?feed=mixed  -- farmer posts + approved research,
 *            keyset cursor. Serves sort new|trending, tab foryou|following|me, and
 *            filters circle, geo=kenya and geo=county. It does NOT take q or type.
 *   legacy : api/community/feed.php (default)   -- the original feed. Serves sort
 *            new|best|top, tab foryou|following|me|circle, circle, q and type. It has
 *            no geography filter. Best and Top keep their existing behaviour here.
 *
 * A combination neither lane can serve is reported as a conflict with a reason. The
 * UI disables the conflicting control and explains why; it is never dropped silently.
 */

export const FEED_TABS = Object.freeze(['foryou', 'following', 'me']);
export const FILTERS = Object.freeze(['all', 'crops', 'livestock', 'kenya']);
export const MIXED_SORTS = Object.freeze(['new', 'trending']);
export const LEGACY_SORTS = Object.freeze(['new', 'best', 'top']);

// Crops and Livestock are groups of circles. The backend validates each slug.
export const GROUP_CIRCLES = Object.freeze({
  crops: Object.freeze(['maize', 'legumes', 'potatoes', 'vegetables', 'fruits', 'cash-crops', 'pests', 'soil', 'irrigation', 'weather']),
  livestock: Object.freeze(['dairy', 'poultry', 'livestock', 'fish-bees']),
});

export function filterCircle(filter) {
  return GROUP_CIRCLES[filter] ? GROUP_CIRCLES[filter].join(',') : '';
}

/**
 * Crops and Livestock are circle GROUPS (comma-separated slugs). Only the mixed lane takes
 * a group; the legacy lane takes one slug, so Best and Top cannot combine with a group.
 */
export function hasGroup(s) {
  return s.filter === 'crops' || s.filter === 'livestock';
}

/** Search text or a post-type filter: only the legacy lane can apply these. */
export function hasSearch(s) {
  return !!(String(s.query || '').trim() || s.filterType);
}

/** Kenya geography. A county only refines Kenya; it is never required. */
export function hasGeo(s) {
  return s.filter === 'kenya';
}

/** Reason the chosen sort cannot run with the current search/filter, or null. */
export function sortConflict(sort, s) {
  if (sort === 'trending' && hasSearch(s)) return 'trending_search';
  if ((sort === 'best' || sort === 'top') && (hasGeo(s) || hasGroup(s))) return 'legacy_filter';
  return null;
}

/** Reason the chosen filter cannot run with the current sort, or null. */
export function filterConflict(filter, s) {
  if ((filter === 'kenya' || filter === 'crops' || filter === 'livestock') && (s.sort === 'best' || s.sort === 'top')) {
    return 'legacy_filter';
  }
  return null;
}

/** Reason the current search/type cannot run with the current sort, or null. */
export function searchConflict(s) {
  if (hasSearch(s) && s.sort === 'trending') return 'trending_search';
  return null;
}

/**
 * Resolve the UI state into one endpoint request.
 * Returns { lane: 'mixed'|'legacy'|null, params, reason }.
 * `reason` is set (and lane null) when the combination cannot be served.
 */
export function resolveFeedRequest(s) {
  const isCircleView = s.tab === 'circle';
  const tab = isCircleView ? 'foryou' : s.tab;
  const circle = isCircleView ? String(s.circle || '') : filterCircle(s.filter);
  const geo = hasGeo(s) ? (s.county ? 'county' : 'kenya') : '';
  const county = hasGeo(s) && s.county ? String(s.county) : '';
  const search = String(s.query || '');
  const type = s.filterType || '';
  const reject = (reason) => ({ lane: null, params: null, reason });

  if (s.sort === 'trending') {
    if (hasSearch(s)) return reject('trending_search');
    return { lane: 'mixed', reason: null, params: { feed: 'mixed', tab, sort: 'trending', geo, county, circle } };
  }
  if (s.sort === 'new') {
    // Unfiltered Latest keeps the original default request (bootstrap cache and poller).
    if (!hasSearch(s) && s.filter === 'all' && !isCircleView) {
      return { lane: 'legacy', reason: null, params: { tab, sort: 'new', circle: '', type: '', q: '' } };
    }
    if (!hasSearch(s)) {
      return { lane: 'mixed', reason: null, params: { feed: 'mixed', tab, sort: 'new', geo, county, circle } };
    }
    // Search or post type with a filter cannot be combined on either lane yet.
    if (s.filter !== 'all' || geo) return reject('search_filter');
    return { lane: 'legacy', reason: null, params: { tab: s.tab, sort: 'new', circle, type, q: search } };
  }
  if (s.sort === 'best' || s.sort === 'top') {
    if (geo || hasGroup(s)) return reject('legacy_filter');
    const params = { tab: s.tab, sort: s.sort, circle, type, q: search };
    if (s.sort === 'top') params.range = s.range || 'all';
    return { lane: 'legacy', reason: null, params };
  }
  return reject('unknown_sort');
}

/** A short, user-facing explanation for a conflict reason. */
export const CONFLICT_COPY = Object.freeze({
  trending_search: 'Trending works without search or post type. Clear them to use Trending.',
  legacy_filter: 'Best and Top work with All and single circles. Use Latest or Trending with Crops, Livestock or Kenya.',
  search_filter: 'Search works with All posts only. Clear the filter or the search.',
  unknown_sort: 'That sort is not available.',
});
