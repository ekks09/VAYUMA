<?php
/**
 * VAYUMA — Non-farmer dashboards share the farmer workspace look
 * (includes/role_dashboard.php). CLI only, no database.
 *
 *   php tests/role_dashboards_tests.php
 *
 * Covers: the header and notification bell for every role, English and
 * Kiswahili strings (same keys in both, every key the dashboards use is
 * defined), next steps rendered on every role dashboard, every link pointing
 * at a real page, one failing card never blanking the others, NULL and
 * 0000-00-00 dates shown as "—", zero-row accounts rendering empty states with
 * one call to action, escaping, read-only rendering (no notifications, no AI)
 * and the 360px layout rules.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

$appRoot = dirname(__DIR__);
if (session_status() !== PHP_SESSION_ACTIVE) { $_SESSION = []; }
ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'); // skipped-card logs are expected here
require_once $appRoot . '/includes/role_dashboard.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; echo "  FAIL  $name\n"; }
}
$src = static fn(string $f): string => (string)file_get_contents(dirname(__DIR__) . '/' . $f);

/* In-memory connection: answers by SQL fragment; $broken makes matching queries throw like a missing table. */
final class RdFakeResult { private int $i = 0; public function __construct(private array $rows) {} public function fetch_assoc(): ?array { return $this->rows[$this->i++] ?? null; } }
final class RdFakeStmt {
    private array $vals = [];
    public function __construct(private RdFakeConn $c, private string $sql) {}
    public function bind_param(string $types, ...$vals): bool { $this->vals = $vals; return true; }
    public function execute(): bool { $this->c->log[] = [$this->sql, $this->vals]; return true; }
    public function get_result(): RdFakeResult { return new RdFakeResult($this->c->answer($this->sql)); }
    public function close(): bool { return true; }
}
final class RdFakeConn {
    public array $log = [];
    public function __construct(private array $answers = [], private string $broken = '') {}
    public function prepare(string $sql) {
        if ($this->broken !== '' && str_contains($sql, $this->broken)) throw new RuntimeException("Table '{$this->broken}' doesn't exist");
        return new RdFakeStmt($this, $sql);
    }
    public function answer(string $sql): array {
        foreach ($this->answers as $needle => $rows) if (str_contains($sql, $needle)) return $rows;
        return str_contains($sql, 'COUNT(') ? [['n' => 0]] : [];
    }
}

$roles = ['buyer', 'consumer', 'transport_provider', 'researcher', 'extension_officer', 'cooperative', 'financial_institution',
    'input_supplier', 'manufacturer', 'warehouse_provider', 'retailer', 'agribusiness', 'veterinary_officer', 'insurance_provider',
    'government_officer', 'ngo_partner', 'agricultural_service_provider', 'strategic_partner'];
$hrefs = static function (string $html): array { preg_match_all('/href="([^"]+)"/', $html, $m); return array_map('html_entity_decode', $m[1]); };
$realPage = static function (string $href) use ($appRoot): bool {
    if (str_starts_with($href, '#') || str_starts_with($href, 'frontend/') || str_starts_with($href, 'assets/')) return true;
    if (preg_match('#^(https?:)?//#', $href)) return false;
    $path = explode('#', explode('?', $href)[0])[0];
    return $path !== '' && !str_contains($path, '..') && is_file($appRoot . '/' . $path);
};

echo "== Part A: header and bell for every role ==\n";
vayuma_rd_lang('en');
foreach ($roles as $role) {
    $html = vayuma_rd_header(['kicker' => 'K', 'title' => 'Hi', 'sub' => 'S', 'unread' => 0, 'quick' => vayuma_rd_quick($role)]);
    $quick = vayuma_rd_quick($role);
    check("$role: header, bell and 1–5 quick links", str_contains($html, 'class="fw-header vy-rd-header')
        && str_contains($html, 'data-vy-rd-bell') && str_contains($html, 'href="notifications.php"')
        && str_contains($html, '<nav class="vy-quick"') && count($quick) >= 1 && count($quick) <= 5);
    $bad = array_filter(array_column($quick, 2), static fn($h) => !$realPage($h));
    check("$role: every quick link is a real page", $bad === []);
    check("$role: profile link is a real page", $realPage(vayuma_rd_profile_href($role)));
}
$badge = vayuma_rd_header(['title' => 'x', 'unread' => 3]);
check('unread badge shows the count and an accessible label', str_contains($badge, '<span class="m-header--badge">3</span>') && str_contains($badge, 'aria-label="Notifications, 3 unread"'));
check('unread badge caps at 99+', str_contains(vayuma_rd_header(['title' => 'x', 'unread' => 250]), '>99+<'));
check('no badge when nothing is unread', !str_contains(vayuma_rd_header(['title' => 'x', 'unread' => 0]), 'm-header--badge'));
$xss = vayuma_rd_header(['kicker' => '<b>k</b>', 'title' => '<script>alert(1)</script>', 'sub' => '"q"']);
check('header text is escaped', !str_contains($xss, '<script>alert') && str_contains($xss, '&lt;script&gt;') && str_contains($xss, '&quot;q&quot;') && !str_contains($xss, '<b>k'));
check('pre-escaped titles are printed as given', str_contains(vayuma_rd_header(['title_html' => 'Hi, A &amp; B']), '<h1 class="fw-greet">Hi, A &amp; B</h1>'));
check('bell unread count is 0 without a real connection', vayuma_rd_unread(new RdFakeConn(), 7) === 0 && vayuma_rd_unread(null, 7) === 0);

echo "\n== Part B: English and Kiswahili ==\n";
$dict = vayuma_rd_dict();
check('only en and sw dictionaries', array_keys($dict) === ['en', 'sw']);
check('en and sw define the same keys', array_diff(array_keys($dict['en']), array_keys($dict['sw'])) === [] && array_diff(array_keys($dict['sw']), array_keys($dict['en'])) === []);
$placeholders = static fn(string $s): int => preg_match_all('/%(\d+\$)?[sd]/', $s);
$mismatch = array_filter(array_keys($dict['en']), static fn($k) => $placeholders($dict['en'][$k]) !== $placeholders($dict['sw'][$k]));
check('en and sw use the same placeholders' . ($mismatch ? ' (' . implode(', ', $mismatch) . ')' : ''), $mismatch === []);
check('no empty strings', array_filter(array_merge($dict['en'], $dict['sw']), static fn($v) => trim((string)$v) === '') === []);
$pages = ['includes/role_dashboard.php', 'buyer_dashboard.php', 'consumer_dashboard.php', 'transport_dashboard.php', 'researcher_dashboard.php',
    'extension_dashboard.php', 'cooperative_dashboard.php', 'finance_dashboard.php', 'stakeholder_dashboard_core.php', 'stakeholder_dashboard.php'];
$missing = [];
foreach ($pages as $page) {
    preg_match_all("/vayuma_rd_t\\('([a-z0-9_]+)'/", $src($page), $m);
    foreach (array_unique($m[1]) as $key) if (!isset($dict['en'][$key], $dict['sw'][$key])) $missing[] = "$page:$key";
}
check('every string the dashboards use exists in en and sw' . ($missing ? ' (' . implode(', ', $missing) . ')' : ''), $missing === []);
vayuma_rd_lang('sw');
$swHeader = vayuma_rd_header(['title' => 'x', 'unread' => 2, 'quick' => vayuma_rd_quick('buyer')]);
check('Kiswahili header strings', str_contains($swHeader, vayuma_rd_h($dict['sw']['q_market'])) && str_contains($swHeader, vayuma_rd_h(sprintf($dict['sw']['bell_unread'], 2))));
$swGroups = vayuma_rd_role_groups(new RdFakeConn(), 7, 'transport_provider');
check('Kiswahili cards and empty states', str_contains($swGroups, vayuma_rd_h($dict['sw']['grp_work'])) && !str_contains($swGroups, vayuma_rd_h($dict['en']['grp_work'])));
check('Kiswahili dates', vayuma_rd_date('2026-12-25', '2026-11-30') === '25/12/2026' && vayuma_rd_date('2026-11-30', '2026-11-30') === $dict['sw']['date_today']);
vayuma_rd_lang('en');
check('English dates', vayuma_rd_date('2026-12-25', '2026-11-30') === '25 Dec 2026' && vayuma_rd_date('2026-12-01', '2026-11-30') === 'Tomorrow');
check('unknown language falls back to English', vayuma_rd_lang('sheng') === 'en' || vayuma_rd_lang() === 'en');
vayuma_rd_lang('en');

echo "\n== Part C: dates ==\n";
foreach ([null, '', '0000-00-00', '0000-00-00 00:00:00', 'not a date', '2026-02-30', 0] as $value) {
    check('"' . var_export($value, true) . '" renders —', vayuma_rd_date($value) === '—');
}
check('datetime values use their calendar day', vayuma_rd_ymd('2026-12-03 18:45:00') === '2026-12-03');
check('today is computed in Africa/Nairobi', VAYUMA_RD_TZ === 'Africa/Nairobi' && vayuma_rd_today() === (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d'));
$listed = vayuma_rd_list([['title' => 'A', 'meta' => ['m'], 'status' => 'pending', 'date' => '0000-00-00'], ['title' => 'B', 'date' => null]], 'L');
check('lists print — for NULL and 0000-00-00 dates', substr_count($listed, '>—<') === 2);

echo "\n== Part D: zero-row accounts and real links ==\n";
$conn = new RdFakeConn();
foreach ($roles as $role) {
    $html = vayuma_rd_role_groups($conn, 7, $role, ['today' => '2026-11-30']);
    check("$role: cards render for a new account", str_contains($html, 'fw-section') && !str_contains($html, 'fw-errorbox'));
    $bad = array_values(array_filter($hrefs($html), static fn($h) => !$realPage($h)));
    check("$role: every card link is a real page" . ($bad ? ' (' . implode(', ', $bad) . ')' : ''), $bad === []);
    preg_match_all('/<div class="fw-empty vy-rd-empty">(.*?)<\/div>/s', $html, $empties);
    $oneCta = array_filter($empties[1], static fn($e) => substr_count($e, '<a ') !== 1);
    check("$role: every empty state has exactly one call to action", $oneCta === []);
}
$listingsHtml = vayuma_rd_card_listings($conn);
check('marketplace card: empty state links to the marketplace', str_contains($listingsHtml, 'fw-empty') && str_contains($listingsHtml, 'href="market_connect.php"'));
$withRows = new RdFakeConn(['FROM delivery_requests' => [['id' => 9, 'pickup_location' => 'Nyeri', 'delivery_location' => '<i>Thika</i>', 'status' => 'requested', 'requested_date' => '0000-00-00']]]);
$jobs = vayuma_rd_card_jobs($withRows, 7);
check('rows render escaped with — for an empty date', str_contains($jobs, 'Nyeri') && str_contains($jobs, '&lt;i&gt;Thika') && !str_contains($jobs, '<i>Thika') && str_contains($jobs, '>—<'));
$scoped = new RdFakeConn();
vayuma_rd_role_groups($scoped, 42, 'extension_officer');
vayuma_rd_role_groups($scoped, 42, 'consumer');
$unscoped = array_filter($scoped->log, static fn($q) => !in_array(42, $q[1], true) && !preg_match('/FROM (produce_listings|orders o|orders)\b.*(GROUP BY|created_at >=)|role_intelligence/i', $q[0]));
check('member queries are scoped to the member', $scoped->log !== [] && $unscoped === []);

echo "\n== Part E: one failing card never blanks the page ==\n";
$level = ob_get_level();
$boom = vayuma_rd_card('rd-x', 'Broken card', static function () { echo 'half-written'; throw new RuntimeException('boom'); });
check('a throwing card becomes a short notice', str_contains($boom, 'fw-errorbox') && str_contains($boom, 'Broken card') && !str_contains($boom, 'half-written') && !str_contains($boom, 'boom'));
check('output buffers are restored after a failure', ob_get_level() === $level);
$typeErr = vayuma_rd_card('rd-y', 'Typed', static function () { return strlen([]); });
check('type errors are contained too', str_contains($typeErr, 'fw-errorbox'));
foreach (['transport_provider' => 'delivery_requests', 'extension_officer' => 'extension_field_visits', 'consumer' => 'saved_items',
    'researcher' => 'stakeholder_offer_requests', 'cooperative' => 'cooperative_profiles', 'financial_institution' => 'stakeholder_offers'] as $role => $table) {
    $html = vayuma_rd_role_groups(new RdFakeConn([], $table), 7, $role, ['today' => '2026-11-30']);
    $sections = substr_count($html, '<section class="fw-section');
    $errors = substr_count($html, 'fw-errorbox');
    check("$role: missing $table fails only its own cards ($errors of $sections)", $errors >= 1 && $sections > $errors && !str_contains($html, "doesn't exist"));
}
$noConn = vayuma_rd_role_groups(null, 7, 'buyer');
check('no connection at all still renders the layout', str_contains($noConn, 'vy-dash-group') && str_contains($noConn, 'fw-errorbox'));
check('count helper returns null on failure, 0 on zero rows', vayuma_rd_count(new RdFakeConn([], 'orders'), 'SELECT COUNT(*) AS n FROM orders') === null
    && vayuma_rd_count(new RdFakeConn(), 'SELECT COUNT(*) AS n FROM orders') === 0);

echo "\n== Part F: every role dashboard uses the shared layout and next steps ==\n";
$routes = $src('includes/role_routes.php');
preg_match_all("/'dashboard'\\s*=>\\s*'([^']+)'/", $routes, $m);
$dashboards = array_values(array_unique(array_filter($m[1], static fn($d) => $d !== 'farmer_dashboard.php')));
check('role routes list the non-farmer dashboards', count($dashboards) >= 17);
foreach ($dashboards as $page) {
    $p = $src($page);
    if (str_contains($p, "'/stakeholder_dashboard_core.php'")) $p .= $src('stakeholder_dashboard_core.php');
    check("$page: shared header, role cards and next steps", is_file($appRoot . '/' . $page) && str_contains($p, 'vayuma_rd_assets()')
        && str_contains($p, 'vayuma_rd_header(') && (str_contains($p, 'vayuma_rd_role_groups(') || str_contains($p, 'vayuma_rd_group('))
        && str_contains($p, 'vayuma_ns_render(') && str_contains($p, "includes/role_dashboard.php"));
    check("$page: plan banner, then next steps", strpos($p, 'render_subscription_banner(') !== false && strpos($p, 'vayuma_ns_render(') > strpos($p, 'render_subscription_banner('));
}
check('farmer dashboard layout untouched by this include', !str_contains($src('farmer_dashboard.php'), 'role_dashboard.php'));
check('buyer and consumer hide steps that open their own page', str_contains($src('buyer_dashboard.php'), "'current_page' => 'buyer_dashboard.php'") && str_contains($src('consumer_dashboard.php'), "'current_page' => 'consumer_dashboard.php'"));
check('extension keeps four "Count not available" labels', substr_count($src('extension_dashboard.php'), 'Count not available') === 4);
foreach (['buyer_dashboard.php', 'consumer_dashboard.php'] as $page) {
    check("$page: profile and AI shortcuts stay in .dashboard-quick-links", preg_match('/dashboard-quick-links[\s\S]*profile\.php\?return_to=[\s\S]*feature_access\.php\?feature=ai|dashboard-quick-links[\s\S]*feature_access\.php\?feature=ai[\s\S]*profile\.php\?return_to=/', $src($page)) === 1);
}

echo "\n== Part G: read-only, no AI, styles ==\n";
$lib = $src('includes/role_dashboard.php');
check('no notification inserts, pushes or mail on render', !preg_match('/INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|vayuma_notify|send_push|mail\(/i', $lib));
check('no AI calls in the layout', !preg_match('/nvidia|ai_client|chat\/completions|curl_init/i', $lib));
check('all output escaped with ENT_QUOTES and UTF-8', str_contains($lib, "htmlspecialchars((string)\$value, ENT_QUOTES, 'UTF-8')"));
$css = $src('assets/css/role-dashboard.css');
check('small-phone (360px) rules exist', str_contains($css, '@media (max-width: 420px)') && str_contains($css, '.vy-rd-item__side { width: 100%'));
check('desktop two-column grid exists', (bool)preg_match('/@media \(min-width: 1024px\)[^}]*\{[^}]*\.vy-rd-grid/', $css));
check('bell is pinned in the header on every shell', str_contains($css, '.vy-rd-header .fw-headerrow') && str_contains($css, '.vy-rd-header .m-header--badge'));
check('stylesheet is linked once with a version', str_contains(vayuma_rd_assets() . vayuma_rd_assets(), 'role-dashboard.css?v=') && substr_count(vayuma_rd_assets(), 'role-dashboard.css') === 0);

echo "\nSummary: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
