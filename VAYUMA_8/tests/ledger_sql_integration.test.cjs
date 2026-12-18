'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const {spawnSync} = require('node:child_process');
const php = process.env.VAYUMA_PHP || path.resolve(__dirname, '../bin/php');
const ledger = path.resolve(__dirname, '../vayuma/lib/ledger.php');

test('ledger summary builds valid prepared WHERE clauses (mock mysqli integration)', () => {
  const code = `
    $GLOBALS['queries'] = [];
    class R { private $rows; public $num_rows=0; function __construct($r=[]){$this->rows=$r;$this->num_rows=count($r);} function fetch_assoc(){return array_shift($this->rows)?:null;} function free(){} }
    class S { public $sql; function __construct($q){$this->sql=$q;$GLOBALS['queries'][]=$q;} function bind_param(...$a){return true;} function execute(){return true;} function get_result(){return new R([['cents'=>12345,'cnt'=>3]]);} function close(){} }
    class C { function query($q){return new R([]);} function prepare($q){return new S($q);} }
    function vayuma_sale_ensure_tables($c){}
    require ${JSON.stringify(ledger)};
    $out=vayuma_ledger_summary(new C(),7,2,'all');
    echo json_encode(['queries'=>$GLOBALS['queries'],'summary'=>$out]);
  `;
  const result = spawnSync(php, ['-r', code], {encoding: 'utf8', timeout: 30000});
  assert.equal(result.status, 0, result.stderr);
  const data = JSON.parse(result.stdout);
  const summaryQueries = data.queries.filter((q) => /FROM farm_(expenses|sales)/.test(q));
  assert.ok(summaryQueries.length >= 3);
  for (const sql of summaryQueries) {
    assert.match(sql, /\bWHERE user_id=\? AND farm_id=\?/);
    assert.doesNotMatch(sql, /WHEREuser_id/);
  }
  assert.equal(data.summary.available, true);
  assert.equal(data.summary.expenses.cents, 12345);
});
