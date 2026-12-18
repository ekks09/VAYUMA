const {test} = require('node:test');
const assert = require('node:assert/strict');
const {spawnSync} = require('node:child_process');
const path = require('node:path');
const php = process.env.VAYUMA_PHP || 'php';
const policy = path.resolve(__dirname, '../vayuma/includes/onboarding_policy.php');
function run(code) {
  const r = spawnSync(php, ['-r', `require ${JSON.stringify(policy)}; ${code}`], {encoding:'utf8'});
  assert.equal(r.status, 0, r.stderr);
  return JSON.parse(r.stdout);
}
test('onboarding privileges are a separate explicit staff allowlist', () => {
  assert.deepEqual(run("echo json_encode([vayuma_onboarding_phone_allowed('+254 712 345 678','0712345678, 0733333333'),vayuma_onboarding_phone_allowed('0712345679','0712345678'),vayuma_onboarding_phone_allowed('',''),vayuma_onboarding_phone_allowed('0712345678','0712345678abc')]);"), [true,false,false,false]);
});
test('Kenyan phone formats normalize to a shared identity; invalid phones fail', () => {
  assert.deepEqual(run("echo json_encode([vayuma_onboarding_phone('0712 345 678'),vayuma_onboarding_phone('+254-712-345-678'),vayuma_onboarding_phone('254712345678'),vayuma_onboarding_phone('abc')]);"), ['0712345678','0712345678','0712345678',null]);
});
test('county aliases normalize to the catalogue value; missing, malformed and unsupported counties fail clearly', () => {
  const result = run(`$base=['full_name'=>'Test Person','phone'=>'0712345678','county'=>'Muranga','role'=>'buyer','activity'=>'','farm_size'=>'','farm_size_unit'=>'','preferred_language'=>'en','consent'=>'yes']; $missing=$base; unset($missing['county']); $bad=$base; $bad['county']=['Nairobi']; $unsupported=$base; $unsupported['county']='Atlantis'; echo json_encode([vayuma_onboarding_validate($base,["Murang'a"]),vayuma_onboarding_validate($missing,["Murang'a"]),vayuma_onboarding_validate($bad,["Murang'a"]),vayuma_onboarding_validate($unsupported,["Murang'a"]),vayuma_onboarding_canonical_county("Murang'a",['Muranga'])]);`);
  assert.equal(result[0][1], null);
  assert.equal(result[0][0].county, "Murang'a");
  assert.match(result[1][1], /47 Kenyan counties/);
  assert.match(result[2][1], /47 Kenyan counties/);
  assert.match(result[3][1], /47 Kenyan counties/);
  assert.equal(result[4], "Murang'a");
});
test('requires consent and farmer details but allows an optional National ID', () => {
  const data = run(`$base=['full_name'=>'Test Person','phone'=>'0712345678','county'=>'Nairobi','role'=>'farmer','activity'=>'Maize','farmer_id'=>'12345678','farmer_location'=>'Example village','farm_size'=>'2.5','farm_size_unit'=>'acres','preferred_language'=>'sw','consent'=>'yes']; $noConsent=$base; unset($noConsent['consent']); $badSize=$base; $badSize['farm_size']='-2'; $noId=$base; unset($noId['farmer_id']); $badId=$base; $badId['farmer_id']='not-an-id'; $buyer=$base; $buyer['role']='buyer'; $buyer['activity']=''; $buyer['farm_size']=''; $buyer['farm_size_unit']=''; echo json_encode([vayuma_onboarding_validate($base,['Nairobi']),vayuma_onboarding_validate($noConsent,['Nairobi']),vayuma_onboarding_validate($badSize,['Nairobi']),vayuma_onboarding_validate($buyer,['Nairobi']),vayuma_onboarding_validate($noId,['Nairobi']),vayuma_onboarding_validate($badId,['Nairobi'])]);`);
  assert.equal(data[0][1], null); assert.equal(data[0][0].phone, '0712345678');
  assert.match(data[1][1], /agreed/); assert.match(data[2][1], /farm size/);
  assert.equal(data[3][1], null); assert.equal(data[3][0].farm_size, null);
  assert.equal(data[4][1], null); assert.equal(data[4][0].farmer_id, '');
  assert.match(data[5][1], /farmer ID/);
});
