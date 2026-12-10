/* VAYUMA — Community social feed (Reddit-style) acceptance pins.
   Feed-first social surface: vote rails on posts, Hot/New/Top sorting,
   composer first, circles demoted (but present for the remediation pins),
   role flairs for every member category, images-only media. */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', 'vayuma');
const pagePath = path.join(ROOT, 'farmer_community.php');
const page = fs.readFileSync(pagePath, 'utf8');
const lib = fs.readFileSync(path.join(ROOT, 'lib/value_chain_community.php'), 'utf8');
const votesJs = fs.readFileSync(path.join(ROOT, 'assets/js/community-votes.js'), 'utf8');
const feedCss = fs.readFileSync(path.join(ROOT, 'assets/css/community-feed.css'), 'utf8');
const voteApi = fs.readFileSync(path.join(ROOT, 'api/community/vote.php'), 'utf8');
const lang = fs.readFileSync(path.join(ROOT, 'includes/lang_dashboard.php'), 'utf8');

function section(label, body) {
  const start = page.indexOf(label);
  assert.notEqual(start, -1, `missing section: ${label}`);
  return page.slice(start, start + body);
}

test('reddit-style up/down vote rail renders on every post', () => {
  assert.ok(page.includes('comm_action" value="vote"'), 'no-JS vote form action');
  assert.ok(page.includes("} elseif ($action === 'vote') {"), 'server vote handler');
  assert.ok(page.includes('vc-vote__up') && page.includes('vc-vote__down'), 'vote buttons');
  assert.ok(page.includes('data-vc-score='), 'score readout');
  assert.ok(page.includes('data-vote-value="1"') && page.includes('data-vote-value="-1"'), 'up and down values');
  for (const [needle, label] of [
    ['vayuma_vc_votes_for_posts(', 'vote aggregation'],
    ['vayuma_vc_set_vote(', 'vote upsert'],
    ['vayuma_vc_votes_for_posts', 'lib vote reader'],
    ['vayuma_vc_set_vote', 'lib vote writer'],
  ]) {
    const where = page + lib;
    assert.ok(where.includes(needle), `missing ${label}: ${needle}`);
  }
  assert.ok(votesJs.includes('api/community/vote.php'), 'vote JS endpoint');
  assert.ok(voteApi.includes("'post_id'") && voteApi.includes("'value'"), 'vote API contract');
  assert.ok(voteApi.includes('vayuma_csrf_valid'), 'vote API CSRF gate');
});

test('feed sorts by Hot / New / Top like Reddit', () => {
  assert.ok(page.includes('vc-sort-tabs'), 'sort tabs markup');
  for (const s of ['hot', 'new', 'top']) {
    assert.ok(page.includes(`sort=${s}`), `sort link ${s}`);
  }
  assert.ok(page.includes("$feedSort"), 'server-side sort state');
  assert.ok(page.includes('usort($posts'), 'hot/top reordering');
});

test('composer is feed-first: top of the feed, text + images only', () => {
  const composer = page.indexOf('id="vc-composer"');
  const grid = page.indexOf('id="vc-social-app"');
  const feedTitle = page.indexOf('id="vc-feed-title"');
  assert.ok(composer !== -1 && grid !== -1, 'composer/grid present');
  assert.ok(composer < grid, 'composer must render before the feed grid');
  assert.ok(page.indexOf('data-post-media-previews') < feedTitle, 'photo previews wired into the composer');
  assert.ok(page.includes('accept="image/jpeg,image/png,image/webp"'), 'images-only accept list');
  assert.ok(page.includes('Images only'), 'images-only composer copy');
  assert.ok(!page.includes('accept="video/'), 'no video uploads in composer');
});

test('circles are demoted but present (groups section, pins intact)', () => {
  assert.ok(page.includes('vc-groups'), 'demoted groups container');
  assert.ok(page.includes('id="vc-circles"'), 'browse circles anchor kept');
  assert.ok(page.includes('id="vc-create-circle"'), 'create circle anchor kept');
  assert.ok(page.includes('data-open-circle-form'), 'circle form opener kept');
  assert.ok(page.includes('name="comm_action" value="join"') && page.includes('name="comm_action" value="leave"'), 'join/leave kept');
  const detailsOpen = page.match(/<details class="vy-bento-card vc-groups">/);
  assert.ok(detailsOpen && !detailsOpen[0].includes(' open'), 'groups start collapsed');
});

test('role flairs cover every member category', () => {
  assert.ok(lib.includes('vc-flair vc-flair--'), 'flair renderer');
  assert.ok(feedCss.includes('.vc-flair--farmer'), 'farmer flair');
  assert.ok(feedCss.includes('.vc-flair--buyer'), 'buyer flair');
  assert.ok(feedCss.includes('.vc-flair--transporter'), 'transporter flair');
  assert.ok(feedCss.includes('.vc-flair--extension_officer'), 'advisory flair');
  assert.ok(feedCss.includes('.vc-flair--cooperative'), 'cooperative flair');
  assert.ok(page.includes('vayuma_vc_render_role_pill'), 'flairs render on posts');
});

test('voting is progressive-enhancement safe (works without JS)', () => {
  assert.ok(page.includes('<form method="post" action="farmer_community.php" data-vc-vote'), 'vote forms submit without JS');
  assert.ok(votesJs.includes('preventDefault'), 'JS intercepts for optimistic UI');
  assert.ok(votesJs.includes("aria-pressed"), 'accessible vote state');
  assert.ok(voteApi.includes('community_post_votes'), 'vote table name');
  assert.ok(lib.includes('community_post_votes'), 'lib targets vote table');
});

test('feed-first copy sells farmer connection (EN + SW)', () => {
  assert.ok(lang.includes("'fd_vc_social_headline' => 'How farmers use VAYUMA'"), 'EN hero');
  assert.ok(lang.includes("'fd_vc_social_headline' => 'Jinsi wakulima wanavyotumia VAYUMA'"), 'SW hero');
  assert.ok(lang.includes('Feed first — circles are optional.'), 'EN migration note');
  assert.ok(lang.includes('Mtiririko kwanza — vikundi ni hiari.'), 'SW migration note');
});
