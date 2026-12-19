'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const php = process.env.VAYUMA_PHP || path.resolve(__dirname, '../bin/php');
const source = fs.readFileSync(path.resolve(__dirname, '../vayuma/admin_dashboard.php'), 'utf8');

test('role, subscription and registration result rows are consumed before freeing the result', () => {
  const blocks = [
    ['role breakdown', /\$roleBreakdown = \[\];([\s\S]*?)\/\/ ---- Subscription status breakdown/],
    ['subscription status breakdown', /\$subStatusBreakdown = \[\];([\s\S]*?)\/\/ ---- Recent registrations/],
    ['recent registrations', /\$recentRegistrations = \[\];([\s\S]*?)\/\/ ---- Staff accounts/],
  ];
  for (const [name, re] of blocks) {
    const match = source.match(re);
    assert.ok(match, `${name} query block exists`);
    const block = match[1];
    assert.match(block, /while \(\$stmt && \(\$row = \$stmt->fetch_assoc\(\)\)\)/, `${name} drains the result`);
    assert.match(block, /if \(\$stmt\) \$stmt->free\(\);/, `${name} frees after consuming rows`);
    assert.doesNotMatch(block, /free_result\(\)\s*;\s*\}/, `${name} does not close the result inside the fetch loop`);
  }
  assert.doesNotMatch(source, /\$stmt->free_result\(\)/, 'dashboard does not free query results mid-iteration');
});

test('role, subscription and recent-registration blocks render multiple mock query rows then free once', () => {
  const specs = [
    ['roles', /\$roleBreakdown = \[\];([\s\S]*?)\/\/ ---- Subscription status breakdown/, 'SELECT role, COUNT(*) AS n FROM users GROUP BY role ORDER BY n DESC', [
      {role:'farmer',n:5},{role:'buyer',n:2},
    ]],
    ['subscriptions', /\$subStatusBreakdown = \[\];([\s\S]*?)\/\/ ---- Recent registrations/, 'SELECT status, COUNT(*) AS n FROM user_subscriptions GROUP BY status ORDER BY n DESC', [
      {status:'active',n:4},{status:'expired',n:1},
    ]],
    ['registrations', /\$recentRegistrations = \[\];([\s\S]*?)\/\/ ---- Staff accounts/, 'SELECT id, full_name, phone, email, role, created_at FROM users WHERE created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY) ORDER BY created_at DESC LIMIT 8', [
      {id:21,full_name:'Farmer A',phone:'0700000001',email:'a@example.test',role:'farmer',created_at:'2026-12-18'},
      {id:22,full_name:'Farmer B',phone:'0700000002',email:'b@example.test',role:'buyer',created_at:'2026-12-17'},
    ]],
  ];
  const blocks = specs.map(([key,re,sql,rows]) => {
    const match=source.match(re);
    assert.ok(match,`${key} production block exists`);
    return {key,block:match[1],sql,rows};
  });
  const code = `
    class ResultMock {
      private array $rows; public bool $freed=false; public int $fetches=0;
      function __construct(array $rows){$this->rows=$rows;}
      function fetch_assoc(): array|null {$this->fetches++; return array_shift($this->rows) ?: null;}
      function free(): void {if($this->rows!==[]) throw new RuntimeException('result freed before all rows were consumed'); if($this->freed) throw new RuntimeException('result freed twice'); $this->freed=true;}
    }
    class ConnectionMock {
      public array $results=[]; private array $fixtures;
      function __construct(array $fixtures){$this->fixtures=$fixtures;}
      function query(string $sql): ResultMock|false {foreach($this->fixtures as $needle=>$rows){if(str_contains($sql,$needle)){ $result=new ResultMock($rows); $this->results[]=$result; return $result; }} return false;}
    }
    $conn=new ConnectionMock(json_decode(getenv('FIXTURES'),true));
    $roleBreakdown=[];
    ${blocks[0].block}
    $subStatusBreakdown=[];
    ${blocks[1].block}
    $recentRegistrations=[];
    ${blocks[2].block}
    echo json_encode(['roles'=>$roleBreakdown,'subscriptions'=>$subStatusBreakdown,'registrations'=>$recentRegistrations,'result_lifecycle'=>array_map(fn($r)=>['freed'=>$r->freed,'fetches'=>$r->fetches],$conn->results)]);
  `;
  const fixtures=Object.fromEntries(blocks.map(block=>[block.sql,block.rows]));
  const result=spawnSync(php,['-d','display_errors=0','-r',code],{encoding:'utf8',timeout:30000,env:{...process.env,FIXTURES:JSON.stringify(fixtures)}});
  assert.equal(result.status,0,result.stderr||result.stdout);
  const output=JSON.parse(result.stdout);
  assert.deepEqual(output.roles,[{role:'farmer',n:5},{role:'buyer',n:2}]);
  assert.deepEqual(output.subscriptions,[{status:'active',n:4},{status:'expired',n:1}]);
  assert.deepEqual(output.registrations,[
    {id:21,full_name:'Farmer A',phone:'0700000001',email:'a@example.test',role:'farmer',created_at:'2026-12-18'},
    {id:22,full_name:'Farmer B',phone:'0700000002',email:'b@example.test',role:'buyer',created_at:'2026-12-17'},
  ]);
  assert.deepEqual(output.result_lifecycle,[{freed:true,fetches:3},{freed:true,fetches:3},{freed:true,fetches:3}],
    'each result is fully consumed (two rows plus EOF) and freed exactly once after iteration');
});

test('dashboard keeps all three visible sections and logs safe operation metadata', () => {
  for (const phrase of ['Account type breakdown', 'Subscription status breakdown', 'Recent registrations']) {
    assert.ok(source.includes(phrase), `${phrase} remains present`);
  }
  for (const operation of ['role_breakdown', 'subscription_status_breakdown', 'recent_registrations']) {
    assert.ok(source.includes(`'operation' => '${operation}'`), `${operation} has distinct diagnostic context`);
  }
  assert.doesNotMatch(source, /getMessage\(\).*Admin|Admin.*getMessage\(\)/, 'raw exception detail is not logged');
});
