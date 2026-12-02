<?php
define('ABSPATH','/fixture/');
define('DB_NAME','woo_fixture');
function __($s,$d) {return $s;}
function wc_get_order($id) {return $GLOBALS['orders'][$id] ?? null;}
function wc_add_notice($s,$t) {$GLOBALS['notices'][]=[$s,$t];}
function is_wp_error($x) {return $x instanceof WP_Error;}
function wp_parse_url($x) {return parse_url($x);}
function wp_salt($scheme) {return 'synthetic-only';}
function wp_generate_uuid4() {return 'a879c8c2-b553-4e60-a0de-7c69a042a5fe';}
function add_query_arg($args,$url) {return $url . '?' . http_build_query($args);}
function as_next_scheduled_action($hook,$args,$group) {return $GLOBALS['jobs'][serialize($args)] ?? false;}
function as_schedule_single_action($at,$hook,$args,$group,$unique) {
    if (!$GLOBALS['scheduler']) return 0;
    $GLOBALS['jobs'][serialize($args)]=$at;
    return 1;
}
class Olkoo_Payment_Webhook_Handler { public static function get_webhook_url($id) {return 'https://store.example.test/webhook';} }
class WP_Error {public function __construct($code,$message) {}}
class FixtureDb {
    public $prefix='wp_',$allow=true,$held=false;
    public function prepare($sql,$value) {return $sql;}
    public function get_var($sql) {
        if (strpos($sql,'GET_LOCK')!==false) {
            if (!$this->allow || $this->held) return 0;
            $this->held=true;
            return 1;
        }
        $this->held=false;
        return 1;
    }
}
class Abstract_Olkoo_Payment_Gateway {
    protected $api_key='fixture',$test_mode=true,$api_client;
    public $id='taramoney';
    public function get_return_url($o) {return 'https://store.example.test/order-received/'.$o->get_id().'/?key=fixture';}
    public function get_webhook_url() {return 'https://store.example.test/webhook';}
    protected function log_info($m,$ctx=[]) {}
    protected function log_error($m,$ctx=[]) {}
}
class O {
    public $status='pending',$currency='XAF',$total='2500.00',$method='taramoney',$meta=[],$calls=0,$id=41;
    public function get_id(){return $this->id;}
    public function get_order_number(){return (string)$this->id;}
    public function get_items(){return [];}
    public function get_total(){return $this->total;}
    public function get_currency(){return $this->currency;}
    public function get_payment_method(){return $this->method;}
    public function needs_payment(){return $this->status==='pending'||$this->status==='failed';}
    public function is_paid(){return $this->status==='processing';}
    public function get_checkout_payment_url(){return 'https://store.example.test/order-pay/'.$this->id.'/?key=fixture';}
    public function get_meta($key,$single){return $this->meta[$key] ?? '';}
    public function update_meta_data($k,$v){$this->meta[$k]=$v;}
    public function save(){}
    public function save_meta_data(){}
    public function payment_complete($id){$this->calls++;$this->status='processing';$this->meta['paymentId']=$id;return true;}
}
class A {
    public $responses=[],$requests=[];
    public function post($route,$payload) {$this->requests[]=[$route,$payload];return $this->responses[$route]??new WP_Error('unavailable','');}
}
require __DIR__.'/../includes/gateways/class-olkoo-gateway-taramoney.php';
function expect($bool,$msg){if (!$bool) throw new RuntimeException($msg);}
function check($label,$run){
    $GLOBALS['orders']=[41=>new O,42=>new O];
    $GLOBALS['orders'][42]->id=42;
    $GLOBALS['jobs']=[];$GLOBALS['notices']=[];$GLOBALS['wpdb']=new FixtureDb;$GLOBALS['scheduler']=true;
    $r=new ReflectionClass('Olkoo_Gateway_TaraMoney');$g=$r->newInstanceWithoutConstructor();$a=new A;
    $p=$r->getProperty('api_client');$p->setAccessible(true);$p->setValue($g,$a);$p=$r->getProperty('business_id');$p->setAccessible(true);$p->setValue($g,'fixture-business');
    $verify=$r->getMethod('reconcile');$verify->setAccessible(true);
    $run($g,$a,$GLOBALS['orders'][41],$verify);
    echo "PASS $label\n";
}
function init_attempt($g,$a,$order){
    $a->responses['paymentlinks']=['data'=>['status'=>'success','generalLink'=>'https://pay.example.test/checkout']];
    expect($g->process_payment(41)['result']==='success','initialize');
    return $order->meta['_olkoo_tara_attempt']['reference'];
}
function remote_paid($a,$ref,$changes=[]){
    $p=array_replace(['status'=>'SUCCESS','businessId'=>'fixture-business','productId'=>$ref,'amount'=>'2500','currency'=>'XAF','paymentId'=>'provider-pay-1'],$changes);
    $a->responses['transactions/status']=['data'=>['status'=>'SUCCESS','payload'=>json_encode($p)]];
}
check('checkout contract; same link reused; no completion',function($g,$a,$o){
    $ref=init_attempt($g,$a,$o);
    $p=$a->requests[0][1];
    expect($p['productId']===$ref && $ref!=='41' && $p['productPrice']===2500,'reference and amount');
    expect($p['successUrl']===$g->get_return_url($o) && $p['errorUrl']===$o->get_checkout_payment_url() && !isset($p['returnUrl']),'return contract');
    expect($g->process_payment(41)['redirect']==='https://pay.example.test/checkout' && count($a->requests)===1,'idempotent link');
    expect(count($GLOBALS['jobs'])===1 && $o->calls===0 && $o->status==='pending','independent job');
});
check('provider returns no usable URL; order remains payable',function($g,$a,$o){
    $a->responses['paymentlinks']=['data'=>['status'=>'success','generalLink'=>'bad','cardLink'=>'http://pay.example.test/']];
    expect($g->process_payment(41)['result']==='failure' && $o->calls===0 && isset($GLOBALS['notices'][0]),'checkout retry');
});
check('scheduler unavailable fails before issuing a payment link',function($g,$a,$o){
    $GLOBALS['scheduler']=false;
    expect($g->process_payment(41)['result']==='failure' && count($a->requests)===0,'fail closed');
});
check('rejects unsupported currency and fractional XAF',function($g,$a,$o){
    $o->currency='USD';expect($g->process_payment(41)['result']==='failure','currency');
    $o->currency='XAF';$o->total='2500.50';expect($g->process_payment(41)['result']==='failure','fractional');
    expect(count($a->requests)===0,'no request');
});
check('old attempt requires manual reconciliation before reissue',function($g,$a,$o){
    $o->meta['_taramoney_payment_type']='order_link';
    expect($g->process_payment(41)['result']==='failure' && count($a->requests)===0,'legacy');
});
check('authenticated callback only queues; no authoritative check in handler',function($g,$a,$o){
    init_attempt($g,$a,$o);
    parse_str(parse_url($a->requests[0][1]['webHookUrl'],PHP_URL_QUERY),$_GET);
    expect($g->process_webhook([])===true && count($GLOBALS['jobs'])===2 && $o->calls===0,'callback is a signal');
    expect($g->process_webhook([])===true && count($GLOBALS['jobs'])===2,'deduplicated jobs');
});
check('rejects unauthenticated callback without creating verification work',function($g,$a,$o){
    init_attempt($g,$a,$o);
    $_GET=[];
    expect(is_wp_error($g->process_webhook([])) && count($GLOBALS['jobs'])===1 && $o->calls===0,'authentication required');
});
check('authoritative status completes once even without browser or webhook',function($g,$a,$o,$v){
    $ref=init_attempt($g,$a,$o);remote_paid($a,$ref);
    expect($v->invoke($g,41,$ref)==='stop' && $o->calls===1 && $o->meta['paymentId']==='provider-pay-1','settlement');
    expect($v->invoke($g,41,$ref)==='stop' && $o->calls===1,'no duplicate');
});
check('pending, mismatched reference/merchant/amount/currency cannot settle',function($g,$a,$o,$v){
    $ref=init_attempt($g,$a,$o);
    foreach ([['productId'=>'other'],['businessId'=>'other'],['amount'=>'2500.99'],['currency'=>'USD'],['paymentId'=>''],['status'=>'PENDING'],['status'=>'FAILURE']] as $c){
        remote_paid($a,$ref,$c);
        expect($v->invoke($g,41,$ref)==='retry' && $o->calls===0,'reject mismatch');
    }
    $o->total='3000';remote_paid($a,$ref);
    expect($v->invoke($g,41,$ref)==='stop' && $o->calls===0,'stale local order');
});
check('paid collection fallback requires exact reference and amount',function($g,$a,$o,$v){
    $ref=init_attempt($g,$a,$o);
    $p=['productId'=>$ref,'identifier'=>'collection-1','collectionStatus'=>'PAID','dailyAmount'=>2500];
    $a->responses['paid/transactionlist']=['data'=>['transactionList'=>[array_replace($p,['dailyAmount'=>2499])]]];
    expect($v->invoke($g,41,$ref)==='retry' && $o->calls===0,'fallback mismatch');
    $a->responses['paid/transactionlist']=['data'=>['transactionList'=>[$p]]];
    expect($v->invoke($g,41,$ref)==='stop' && $o->calls===1,'fallback valid');
});
check('settlement waits on an overlapping writer',function($g,$a,$o,$v){
    $ref=init_attempt($g,$a,$o);remote_paid($a,$ref);$GLOBALS['wpdb']->allow=false;
    expect($v->invoke($g,41,$ref)==='retry' && $o->calls===0,'lock unavailable');
});
