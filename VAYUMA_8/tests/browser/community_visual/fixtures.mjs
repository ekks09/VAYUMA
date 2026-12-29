// Deterministic fixtures for the Community browser harness.
// Every record is a FIXTURE. Nothing here is live data, a licensed image or a real publisher item.
// Research items mirror the shape the real endpoint returns (source_id 'research:' prefix,
// attribution-only, source URL). Farmer items mirror farmer_live rows.

const hex = (seed) => (seed.repeat(64)).slice(0, 32);

export const FARMER_POSTS = [
  {
    id: 9101, post_key: hex('a1'), type: 'farmer_live', post_type: 'farmer_live', flair: 'tip',
    author: { id: 1, handle: 'wanjiku_m', display_name: 'Wanjiku Mwangi', is_official: false, is_external: false, is_following: true },
    circle: { slug: 'maize', name: 'Maize', accent: '#10B981' },
    display_time: '2h', county: 'Nakuru', title: 'Top-dressing timing for maize on the Nakuru plots',
    body: 'We split the CAN top-dressing into two passes this season. The second pass went on when the plants had five leaves. Sharing what we saw so far.',
    score: 24, my_vote: 0, comment_count: 6, saved: false, badges: [], source_id: 'farmer:9101',
  },
  {
    id: 9102, post_key: hex('b2'), type: 'farmer_live', post_type: 'farmer_live', flair: 'question',
    author: { id: 2, handle: 'otieno_dairy', display_name: 'Otieno Dairy Unit', is_official: false, is_external: false, is_following: false },
    circle: { slug: 'dairy', name: 'Dairy', accent: '#34D399' },
    display_time: '5h', county: 'Kisumu', title: 'Shed ventilation in the rainy season',
    body: 'Has anyone changed their shed ventilation in the rains? Ours gets damp at night.',
    score: 9, my_vote: 1, comment_count: 2, saved: true, badges: [], source_id: 'farmer:9102',
    image: { url: '/fixtures/fixture-market-stall.png', w: 1200, h: 800, color: '#17221B', credit: 'FIXTURE image' },
  },
];

export const RESEARCH_POSTS = [
  {
    id: -1, post_key: hex('c3'), content_type: 'research', type: 'vc_guide', post_type: 'vc_guide', flair: 'guide',
    author: { id: 0, handle: '', display_name: 'Fixture Agronomy Desk', is_official: false, is_external: true, is_following: false },
    source_id: 'research:' + hex('c3'), source_name: 'Fixture Agronomy Desk', desk_label: 'Fixture Agronomy Desk',
    circle: { slug: 'maize', name: 'Maize', accent: '#34D399' },
    display_time: 'Dec 2026', title: 'Fixture guide: planting window for short-season maize',
    body: 'Fixture summary card for layout testing. Not agronomic advice.',
    source: { url: 'https://example.invalid/fixture-guide' }, score: 0, comment_count: 0, badges: [],
    image: { url: '/fixtures/fixture-maize-rows.png', w: 1200, h: 800, color: '#12201A', credit: 'FIXTURE illustration', kind: 'illustration' },
  },
  {
    id: -2, post_key: hex('d4'), content_type: 'research', type: 'vc_market', post_type: 'vc_market', flair: 'market',
    author: { id: 0, handle: '', display_name: 'Fixture Market Watch', is_official: false, is_external: true, is_following: false },
    source_id: 'research:' + hex('d4'), source_name: 'Fixture Market Watch', desk_label: 'Fixture Market Watch',
    circle: { slug: 'market', name: 'Market', accent: '#34D399' },
    display_time: 'Dec 2026', title: 'Fixture note: produce market update (no prices)',
    body: 'Fixture text-only research card. Prices are intentionally absent.',
    source: { url: 'https://example.invalid/fixture-market' }, score: 0, comment_count: 0, badges: [],
  },
];

export function pageFor(cursor, mode) {
  // Page 1 mixes farmer and research posts; page 2 adds more; page 3 is the end.
  if (!cursor) {
    return { posts: [FARMER_POSTS[0], RESEARCH_POSTS[0], FARMER_POSTS[1], RESEARCH_POSTS[1]], next_cursor: 'fixture-page-2', has_more: true, generation: 'fixture-gen-1' };
  }
  if (cursor === 'fixture-page-2') {
    return { posts: [], next_cursor: '', has_more: false, generation: 'fixture-gen-1' };
  }
  return { posts: [], next_cursor: '', has_more: false, generation: 'fixture-gen-1' };
}
