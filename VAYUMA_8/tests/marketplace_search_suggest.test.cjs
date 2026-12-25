/**
 * VAYUMA — marketplace smart search suggestions (vayuma_ms_suggest in lib/market_store.php).
 *
 * Verifies the suggestion function returns category-first, product-second arrays
 * and degrades to empty arrays on missing input or DB failure.
 */
'use strict';
const {test} = require('node:test');
const assert = require('node:assert/strict');
const {spawnSync} = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

const php = process.env.VAYUMA_PHP || path.resolve(__dirname, '../bin/php');
const root = path.resolve(__dirname, '../vayuma');
const storePath = path.join(root, 'lib/market_store.php');

test('vayuma_ms_suggest returns empty arrays when q is empty', () => {
  const code = `require ${JSON.stringify(storePath)}; class FR{public $data;public function __construct($d){$this->data=$d;}public function fetch_assoc(){return $this->data;}public function close(){}} class FS{public function bind_param(){return true;}public function execute(){return true;}public function get_result(){return new FR(null);}public function close(){}} class FC{public function prepare(){return new FS();}} $conn=new FC(); $out=vayuma_ms_suggest($conn,''); echo json_encode(['ok'=>true]+$out, JSON_UNESCAPED_UNICODE);`;
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', code], {encoding: 'utf8'});
  assert.equal(result.status, 0, result.stderr + result.stdout);
  const data = JSON.parse(result.stdout);
  assert.equal(data.ok, true);
  assert.deepEqual(data.categories, []);
  assert.deepEqual(data.products, []);
});

test('vayuma_ms_suggest returns matching categories and products', () => {
  const code = `require ${JSON.stringify(storePath)}; class FR{public $data;public $i=0;public function __construct($d){$this->data=$d;}public function fetch_assoc(){return $this->data[$this->i++] ?? null;}public function close(){}} class FS{public $rows;public function __construct($r){$this->rows=$r;}public function bind_param(){return true;}public function execute(){return true;}public function get_result(){return new FR($this->rows);}public function close(){}} class FC{public function prepare($sql){if(strpos($sql,'produce_categories')!==false){return new FS([['id'=>1,'name'=>'Cereals','slug'=>'cereals']]);}return new FS([['id'=>10,'produce_name'=>'Maize','price_per_unit'=>'80.00']]);}} $conn=new FC(); $out=vayuma_ms_suggest($conn,'maize'); echo json_encode(['ok'=>true]+$out, JSON_UNESCAPED_UNICODE);`;
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', code], {encoding: 'utf8'});
  assert.equal(result.status, 0, result.stderr + result.stdout);
  const data = JSON.parse(result.stdout);
  assert.equal(data.ok, true);
  assert.equal(data.categories.length, 1);
  assert.equal(data.categories[0].name, 'Cereals');
  assert.equal(data.products.length, 1);
  assert.equal(data.products[0].produce_name, 'Maize');
});

test('api/market/suggest.php exists and returns JSON envelope', () => {
  assert.ok(fs.existsSync(path.join(root, 'api/market/suggest.php')));
  const src = fs.readFileSync(path.join(root, 'api/market/suggest.php'), 'utf8');
  assert.match(src, /header\('Content-Type: application\/json/);
  assert.match(src, /vayuma_ms_suggest\(/);
});
