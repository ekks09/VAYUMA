const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {spawnSync} = require('node:child_process');
const php = process.env.VAYUMA_PHP || path.resolve(__dirname, '../bin/php');
const root = path.resolve(__dirname, '../vayuma');

function runPhp(body) {
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', body], {encoding: 'utf8'});
  assert.equal(result.status, 0, result.stderr + result.stdout);
  assert.ok(result.stdout.trim(), 'PHP mock returned no JSON: ' + result.stderr);
  return JSON.parse(result.stdout);
}

test('subscription activates only from a verified, matching local payment and duplicate callbacks do not extend twice', () => {
  const helper = path.join(root, 'lib/paystack_subscription_payments.php');
  const code = `require ${JSON.stringify(helper)};
  class FR { private $row; function __construct($row){$this->row=$row;} function fetch_assoc(){return $this->row;} }
  class FS { public $affected_rows=0; private $sql; private $args=[]; private $row=null;
    function __construct($sql){$this->sql=$sql;}
    function bind_param($types,&...$args){foreach($args as $i=>&$v)$this->args[$i]=&$v;unset($v);}
    function execute(){ $d=$GLOBALS['db']; $d->sql[]=$this->sql;
      if(strpos($this->sql,'SELECT sp.id AS payment_id')===0){$this->row=$d->membership;return true;}
      if(strpos($this->sql,'UPDATE subscription_payments')===0){$d->paymentWrites++;$d->membership['payment_status']='paid';$this->affected_rows=1;return true;}
      if(strpos($this->sql,'UPDATE user_subscriptions')===0){$d->membershipWrites++;$this->affected_rows=1;return true;}
      if(strpos($this->sql,'INSERT INTO subscription_status_history')===0){$d->historyWrites++;$this->affected_rows=1;return true;}
      return true;
    }
    function get_result(){return new FR($this->row);}
    function close(){}
  }
  class FD { public $membership; public $paymentWrites=0; public $membershipWrites=0; public $historyWrites=0; public $sql=[]; public $rollbacks=0; public $commits=0;
    function __construct($paid=false){$this->membership=['payment_id'=>91,'payment_user_id'=>12,'expected_amount'=>'299.00','payment_currency'=>'KES','customer_email'=>'buyer@example.test','payment_status'=>$paid?'paid':'pending','payment_interval'=>'monthly','subscription_id'=>5,'user_id'=>12,'subscription_status'=>'payment_due','payment_provider'=>null,'expires_at'=>null,'billing_interval'=>'monthly','monthly_price'=>'299.00','currency'=>'KES'];}
    function begin_transaction(){return true;} function prepare($sql){return new FS($sql);} function commit(){$this->commits++;return true;} function rollback(){$this->rollbacks++;return true;}
  }
  $verified=['status'=>'success','reference'=>'VYSUB-TEST-001','id'=>8123,'amount'=>29900,'currency'=>'KES','paid_at'=>'2026-12-18 12:00:00','channel'=>'card','metadata'=>['domain'=>'subscription','subscription_id'=>5,'payment_id'=>91,'user_id'=>12],'customer'=>['email'=>'buyer@example.test','customer_code'=>'CUS_TEST']];
  $GLOBALS['db']=new FD(false); $first=paystack_apply_verified_subscription_payment($GLOBALS['db'],'VYSUB-TEST-001',$verified,null,'mock');
  $firstState=[$first,$GLOBALS['db']->paymentWrites,$GLOBALS['db']->membershipWrites,$GLOBALS['db']->historyWrites,$GLOBALS['db']->commits,$GLOBALS['db']->rollbacks];
  $GLOBALS['db']=new FD(true); $duplicate=paystack_apply_verified_subscription_payment($GLOBALS['db'],'VYSUB-TEST-001',$verified,null,'mock');
  $duplicateState=[$duplicate,$GLOBALS['db']->membershipWrites,$GLOBALS['db']->commits];
  $out=[]; foreach([['amount',29800],['currency','USD'],['user',99],['reference','VYSUB-OTHER']] as [$kind,$value]){
    $bad=$verified; if($kind==='amount')$bad['amount']=$value; if($kind==='currency')$bad['currency']=$value; if($kind==='user')$bad['metadata']['user_id']=$value; if($kind==='reference')$bad['reference']=$value;
    $GLOBALS['db']=new FD(false); try{paystack_apply_verified_subscription_payment($GLOBALS['db'],'VYSUB-TEST-001',$bad,null,'mock');$out[]=false;}catch(Throwable $e){$out[]=[$GLOBALS['db']->paymentWrites,$GLOBALS['db']->membershipWrites,$GLOBALS['db']->rollbacks];}
  }
  echo json_encode([$firstState,$duplicateState,$out]);`;
  const rows = runPhp(code);
  assert.deepEqual(rows[0], [91, 2, 1, 1, 1, 0]);
  assert.deepEqual(rows[1], [91, 0, 1]);
  assert.deepEqual(rows[2], [[0, 0, 1], [0, 0, 1], [0, 0, 1], [0, 0, 0]]);
});

test('marketplace settlement consumes a prior reservation once; terminal failure releases it idempotently', () => {
  const helper = path.join(root, 'lib/paystack_marketplace.php');
  const code = `class FR {private $row;function __construct($row){$this->row=$row;}function fetch_assoc(){return $this->row;}}
  class FS {public $affected_rows=0;private $sql;private $args=[];private $row=null;function __construct($sql){$this->sql=$sql;}
    function bind_param($types,&...$args){foreach($args as $i=>&$v)$this->args[$i]=&$v;unset($v);}
    function execute(){$d=$GLOBALS['db'];$d->sql[]=$this->sql;
      if(strpos($this->sql,'SELECT * FROM mp_paystack_payments')===0 || strpos($this->sql,'SELECT id, order_id, status FROM mp_paystack_payments')===0){$this->row=$d->payment;return true;}
      if(strpos($this->sql,'SELECT status, listing_id, quantity, stock_reserved FROM mp_orders')===0 || strpos($this->sql,'SELECT listing_id, quantity, stock_reserved, payment_status FROM mp_orders')===0){$this->row=$d->order;return true;}
      if(strpos($this->sql,"UPDATE mp_paystack_payments SET status='paid'")===0){if($d->payment['status']==='pending'){$d->payment['status']='paid';$d->payment['transaction_id']=$this->args[0];$this->affected_rows=1;}return true;}
      if(strpos($this->sql,"UPDATE mp_paystack_payments SET status='failed'")===0){if($d->payment['status']==='pending'){$d->payment['status']='failed';$this->affected_rows=1;}return true;}
      if(strpos($this->sql,'UPDATE produce_listings SET quantity=quantity+?')===0){$d->stock+=(float)$this->args[0];$this->affected_rows=1;return true;}
      if(strpos($this->sql,'UPDATE produce_listings SET quantity=quantity-?')===0){$d->stock-=(float)$this->args[0];$this->affected_rows=1;return true;}
      if(strpos($this->sql,'UPDATE mp_orders SET payment_status=?, stock_reserved=?')===0){$d->order['payment_status']=$this->args[0];$d->order['stock_reserved']=$this->args[1];$this->affected_rows=1;return true;}
      if(strpos($this->sql,"UPDATE mp_orders SET payment_status='unpaid'")===0){$d->order['payment_status']='unpaid';$d->order['stock_reserved']=0;$this->affected_rows=1;return true;}
      if(strpos($this->sql,"UPDATE produce_listings SET status='sold'")===0){return true;} return true;
    } function get_result(){return new FR($this->row);}function close(){}
  }
  class FD {public $payment;public $order;public $stock=6.5;public $sql=[];public $commits=0;public $rollbacks=0;
    function __construct($status='pending',$reserved=1){$this->payment=['id'=>20,'order_id'=>30,'buyer_id'=>12,'seller_id'=>8,'reference'=>'VYMP-TEST-001','status'=>$status,'gross_amount'=>'100.00','currency'=>'KES','customer_email'=>'buyer@example.test','transaction_id'=>null,'refund_requested_at'=>null];$this->order=['status'=>'pending','listing_id'=>42,'quantity'=>'3.50','stock_reserved'=>$reserved,'payment_status'=>'pending'];}
    function begin_transaction(){return true;}function prepare($sql){return new FS($sql);}function commit(){$this->commits++;return true;}function rollback(){$this->rollbacks++;return true;}
  }
  $source=file_get_contents(${JSON.stringify(helper)});$source=str_replace(["require_once __DIR__ . '/paystack_client.php';","require_once __DIR__ . '/../includes/payment_gate.php';",'mysqli $conn'],['','','$conn'],$source);eval(substr($source,5));
  $verified=['status'=>'success','reference'=>'VYMP-TEST-001','id'=>921,'amount'=>10000,'currency'=>'KES','paid_at'=>'2026-12-18 12:00:00','channel'=>'card','metadata'=>['domain'=>'marketplace','order_id'=>30,'payment_id'=>20,'buyer_id'=>12,'seller_id'=>8],'customer'=>['email'=>'buyer@example.test']];
  $GLOBALS['db']=new FD('pending',1);$settled=vayuma_mp_paystack_settle($GLOBALS['db'],'VYMP-TEST-001',$verified);$settleState=[$settled,$GLOBALS['db']->payment['status'],$GLOBALS['db']->order['payment_status'],$GLOBALS['db']->stock,count(array_filter($GLOBALS['db']->sql,fn($s)=>strpos($s,'quantity=quantity-?')!==false))];
  $GLOBALS['db']=new FD('pending',1);$released=vayuma_mp_paystack_fail($GLOBALS['db'],'VYMP-TEST-001');$failedState=[$released,$GLOBALS['db']->payment['status'],$GLOBALS['db']->order['payment_status'],$GLOBALS['db']->order['stock_reserved'],$GLOBALS['db']->stock];$again=vayuma_mp_paystack_fail($GLOBALS['db'],'VYMP-TEST-001');
  $bad=$verified;$bad['amount']=9999;$GLOBALS['db']=new FD('pending',1);try{vayuma_mp_paystack_settle($GLOBALS['db'],'VYMP-TEST-001',$bad);$badState='accepted';}catch(Throwable $e){$badState=[$GLOBALS['db']->payment['status'],$GLOBALS['db']->order['payment_status'],$GLOBALS['db']->stock,$GLOBALS['db']->rollbacks];}
  $cross=$verified;$cross['metadata']['order_id']=99;$GLOBALS['db']=new FD('pending',1);try{vayuma_mp_paystack_settle($GLOBALS['db'],'VYMP-TEST-001',$cross);$crossState='accepted';}catch(Throwable $e){$crossState=[$GLOBALS['db']->payment['status'],$GLOBALS['db']->order['payment_status'],$GLOBALS['db']->stock,$GLOBALS['db']->rollbacks];}
  echo json_encode([$settleState,$failedState,$again,$badState,$crossState]);`;
  const rows = runPhp(code);
  assert.deepEqual(rows[0], [30, 'paid', 'paid', 6.5, 0]);
  assert.deepEqual(rows[1], [true, 'failed', 'unpaid', 0, 10]);
  assert.equal(rows[2], false, 'duplicate terminal events do not add stock twice');
  assert.deepEqual(rows[3], ['pending', 'pending', 6.5, 1]);
  assert.deepEqual(rows[4], ['pending', 'pending', 6.5, 1], 'cross-order references cannot settle another order');
});
