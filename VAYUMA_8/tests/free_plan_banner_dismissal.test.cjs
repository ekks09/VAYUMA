'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { JSDOM } = require('jsdom');

const app = path.resolve(__dirname, '../vayuma');
const php = process.env.VAYUMA_PHP || path.resolve(__dirname, '../bin/php');
const uiKit = path.join(app, 'includes/components/ui_kit.php');
const subscriptionLib = fs.readFileSync(path.join(app, 'lib/subscription_lib.php'), 'utf8');
const brandCss = fs.readFileSync(path.join(app, 'frontend/css/brand-system.css'), 'utf8');

function renderBanner(userId, subscription) {
  const code = `require ${JSON.stringify(uiKit)};
    $subscription = json_decode(getenv('SUBSCRIPTION'), true);
    echo vayuma_trial_banner($subscription, ['user_id'=>(int)getenv('USER_ID')]);`;
  const result = spawnSync(php, ['-d','display_errors=0','-r',code], {
    encoding:'utf8', timeout:30000,
    env:{...process.env, USER_ID:String(userId), SUBSCRIPTION:JSON.stringify(subscription)},
  });
  assert.equal(result.status,0,result.stderr || result.stdout);
  return result.stdout;
}

const staffFreePlan = (userId) => ({
  id:0,user_id:userId,plan_id:null,status:'free_account',is_staff:1,role_key:null,
  plan_type:null,monthly_price:0,currency:'KES',billing_interval:'monthly',
  expires_at:null,trial_ends_at:null,grace_period_ends_at:null,
  negotiated_approved:1,dashboard_free_until_utc:null,payment_provider:null,
});
const dismissKey = (userId) => `vayuma_subscription_notice_free-plan-v1_${userId}`;
function page(markup, stored = {}) {
  return new JSDOM(`<!doctype html><html><body>${markup}</body></html>`, {
    runScripts:'dangerously', url:'https://vayuma.test/farmer_dashboard.php',
    beforeParse(window) {
      for (const [key,value] of Object.entries(stored)) window.localStorage.setItem(key,value);
    },
  });
}

test('staff-only presentation metadata leaves Free Plan access unchanged', () => {
  const code=`require ${JSON.stringify(path.join(app,'lib/subscription_lib.php'))};
    class StaffResult { private $row; function __construct($row){$this->row=$row;} function fetch_assoc(){return $this->row;} }
    class StaffStatement { private $staff; function __construct($staff){$this->staff=$staff;} function bind_param($types,&...$args){return true;} function execute(){return true;} function get_result(){return new StaffResult(['is_staff'=>$this->staff]);} function close(){} }
    class StaffDb { private $staff; function __construct($staff){$this->staff=$staff;} function prepare($sql){return new StaffStatement($this->staff);} }
    echo json_encode([vayuma_subscription_user_is_staff(new StaffDb(1),17),vayuma_subscription_user_is_staff(new StaffDb(0),18),subscription_is_accessible(['status'=>'free_account'])]);`;
  const result=spawnSync(php,['-r',code],{encoding:'utf8',timeout:30000});
  assert.equal(result.status,0,result.stderr || result.stdout);
  assert.deepEqual(JSON.parse(result.stdout),[true,false,true],
    'staff metadata is read-only and exempt accounts keep the existing access grant');
  assert.match(fs.readFileSync(path.join(app,'stakeholder_dashboard_core.php'),'utf8'),
    /render_subscription_banner\(\$conn, \(int\)\$_SESSION\["user_id"\]\)/,
    'the shared staff-capable stakeholder dashboard remains the banner caller');
});

test('staff free-account banner appears initially with an accessible dismiss control', () => {
  const markup=renderBanner(17,staffFreePlan(17));
  const dom=page(markup);
  const banner=dom.window.document.querySelector('[data-free-banner]');
  const button=banner && banner.querySelector('[data-dismiss-free-banner]');
  assert.ok(banner,'staff exemption renders the Free Plan notice');
  assert.match(banner.textContent,/Free plan — no payment needed/);
  assert.ok(button,'notice includes a close control');
  assert.equal(button.hidden,false,'the close control is visible after initialization');
  assert.equal(button.getAttribute('aria-label'),'Dismiss Free Plan notice');
  assert.equal(button.type,'button','dismissal is a button, not a link or form submission');
  assert.equal(button.closest('a,form'),null,'activating dismissal cannot navigate or submit checkout');
  assert.match(button.textContent,/Dismiss/,'visible button copy is explicit');
  dom.window.close();
});

test('non-staff Free Plan accounts keep the default notice behavior', () => {
  const nonStaff={...staffFreePlan(27),is_staff:0};
  const dom=page(renderBanner(27,nonStaff));
  const banner=dom.window.document.querySelector('[data-free-banner]');
  assert.equal(banner,null,'the targeted staff-only affordance is not added to unrelated free accounts');
  assert.match(dom.window.document.body.textContent,/Free plan — no payment needed/);
  dom.window.close();
});

test('missing account identity never falls back to a shared dismissal key', () => {
  const dom=page(renderBanner(0,staffFreePlan(0)));
  assert.match(dom.window.document.body.textContent,/Free plan — no payment needed/);
  assert.equal(dom.window.document.querySelector('[data-dismiss-free-banner]'),null,
    'without a positive server-side account id no dismiss control or global key is emitted');
  dom.window.close();
});

test('dismissal persists on reload for this account only', () => {
  const markup=renderBanner(17,staffFreePlan(17));
  const first=page(markup);
  first.window.document.querySelector('[data-dismiss-free-banner]').click();
  assert.equal(first.window.document.querySelector('[data-free-banner]').hidden,true);
  assert.equal(first.window.localStorage.getItem(dismissKey(17)),'1');
  first.window.close();

  const reloaded=page(markup,{[dismissKey(17)]:'1'});
  assert.equal(reloaded.window.document.querySelector('[data-free-banner]').hidden,true,
    'the same account stays dismissed after dashboard navigation/reload');
  reloaded.window.close();

  const otherAccount=page(renderBanner(18,staffFreePlan(18)),{[dismissKey(17)]:'1'});
  assert.equal(otherAccount.window.document.querySelector('[data-free-banner]').hidden,false,
    'a shared device preference for account 17 does not hide account 18 notice');
  assert.equal(otherAccount.window.localStorage.getItem(dismissKey(18)),null);
  otherAccount.window.close();
});

test('dismissal is presentation-only and does not affect Free Plan entitlement or billing notices', () => {
  const html=renderBanner(17,staffFreePlan(17));
  assert.doesNotMatch(html,/claim_trial\.php|checkout|paystack|mpesa/i,
    'the Free Plan notice has no claim or payment action');
  assert.match(subscriptionLib,/if \(\(int\)\(\$row\['is_staff'\] \?\? 0\) === 1\) return true;/,
    'staff remains subscription-exempt');
  assert.match(subscriptionLib,/'is_staff' => vayuma_subscription_user_is_staff/,
    'only the existing staff identity receives the additional dismiss affordance');
  assert.match(subscriptionLib,/'status' => 'free_account'/,
    'staff exemption still resolves to free_account');
  assert.match(subscriptionLib,/\$out\['access_granted'\] = \$exempt;/,
    'entitlement remains granted by the existing exemption path');
  assert.match(html,/banner\.hidden=true[\s\S]*?localStorage\.setItem\(key,"1"\)/,
    'the only dismissal side effects hide the notice and store its account-scoped preference');
  assert.match(html,/free-plan-v1/,'Free Plan notice persistence has its own versioned key');

  const paymentDue=renderBanner(17,{
    status:'payment_due',monthly_price:1200,trial_days:0,has_used_trial:1,
    grace_period_ends_at:null,expires_at:null,trial_ends_at:null,
  });
  assert.match(paymentDue,/Renew to keep full access/);
  assert.match(paymentDue,/data-renew-trigger/);
  assert.doesNotMatch(paymentDue,/data-dismiss-free-banner|data-free-banner/,
    'billing warnings keep their existing renewal behavior and are not hidden with the Free Plan notice');

  const trialOffer=renderBanner(17,{
    status:'payment_due',monthly_price:1200,trial_days:61,has_used_trial:0,
    grace_period_ends_at:null,expires_at:null,trial_ends_at:null,
  });
  const offerPage=page(trialOffer,{[dismissKey(17)]:'1'});
  const offer=offerPage.window.document.querySelector('[data-free-banner]');
  assert.ok(offer,'an unused free-trial onboarding offer remains visible despite Free Plan notice dismissal');
  assert.match(offer.textContent,/61 free days are waiting for you/);
  assert.notEqual(offerPage.window.localStorage.getItem('vayuma_subscription_notice_trial-claim-v1_17'),'1');
  offerPage.window.close();
});

test('small-screen banner keeps the dismiss action reachable with a 44px target', () => {
  const css=brandCss;
  assert.match(css,/\[data-dismiss-free-banner\] \{ min-height: 44px/);
  assert.match(css,/@media \(max-width: 767px\)[\s\S]*?\.vy-trial__actions \{ width: 100%; flex-wrap: wrap; \}/,
    'subscription actions wrap to full-width rows on narrow mobile layouts');
  const dom=page(renderBanner(17,staffFreePlan(17)));
  const button=dom.window.document.querySelector('[data-dismiss-free-banner]');
  assert.ok(button && !button.hidden,'close control stays available in mobile DOM');
  dom.window.close();
});
