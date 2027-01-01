<?php
declare(strict_types=1);
use WC1CSync\{Queue,Journal,Admin,Compatibility,StockPull,OData};
if (PHP_SAPI!=='cli' || getenv('WC1CSYNC_DISPOSABLE')!=='yes' || !isset($argv[1])) exit(2);
require $argv[1];
if (wp_get_environment_type()!=='local' || !class_exists(Queue::class) || get_option('wc1csync_queue')) exit(3);
wp_set_current_user(1);
function testPull($value,string $label): void {
    if (!$value) throw new RuntimeException("FAIL $label");
    echo "PASS $label\n";
}
function finishPull(): array {
    for ($i=0;$i<20 && get_option('wc1csync_queue');$i++) Queue::run();
    if (get_option('wc1csync_queue')) throw new RuntimeException('worker timeout');
    return get_option('wc1csync_reports')[0];
}
function confirmPull(): void {
    $preview=get_option('wc1csync_compare');
    StockPull::enable(['preview'=>$preview['preview'],'confirm'=>1]);
}
function blockedPull(callable $fn): bool {
    try { $fn(); } catch (RuntimeException $e) {return true;}
    return false;
}
function qtyPull($pid) {return wc_get_product($pid)->get_stock_quantity();}
StockPull::stop();
$cfg=['type'=>'','source'=>'off','stock'=>false,'live'=>false,'warehouse'=>''];
update_option('wc1csync_config',$cfg,false);
define('WC1CSYNC_ODATA',['url'=>'https://example.org/odata','user'=>'fixture','password'=>'fixture','id'=>'ref','qty'=>'qty']);
$id=bin2hex(random_bytes(5));
$a=$id.'#1';$b=$id.'#2';$c=$id.'#3';
foreach ([$a,$b,$c] as $guid) {
    $p=new WC_Product_Simple();
    $p->set_name('Stock test');
    $p->set_manage_stock(true);
    $p->set_stock_quantity(8);
    $p->set_regular_price('900');
    $p->update_meta_data(Compatibility::guidKey(),$guid);
    $products[$guid]=$p->save();
}
$stock=[$a=>5,$b=>9];
add_filter('pre_http_request',function($pre,$args,$url) use (&$stock) {
    if ($url!==WC1CSYNC_ODATA['url']) return new WP_Error('disabled');
    if ($args['method']!=='GET') throw new LogicException('Expected GET');
    $rows=[];
    foreach ($stock as $key=>$v) $rows[]=['ref'=>$key,'qty'=>$v];
    return ['response'=>['code'=>200],'body'=>json_encode(['value'=>$rows])];
},10,3);
OData::tick();
testPull(!get_option('wc1csync_queue') && !StockPull::active(),'read only after upgrade');
testPull(blockedPull(fn()=>StockPull::enable([])),'requires confirmation');
update_option('wc1csync_config',array_merge($cfg,['source'=>'direct','live'=>true,'stock'=>true]),false);
testPull(blockedPull('confirmPull'),'CommerceML stock conflict');
update_option('wc1csync_config',$cfg,false);
$_GET=['view'=>'tools'];
ob_start();Admin::screen();$ui=ob_get_clean();
testPull(str_contains($ui,'Разрешить запись OData'),'approval form');
confirmPull();
testPull(count(StockPull::active()['map'])===2,'pinned approval');
OData::run();
testPull(!get_option('wc1csync_queue'),'compare button always read only');
$stock=[$a=>1,$c=>7];
OData::tick();
testPull(!get_option('wc1csync_queue') && get_option('wc1csync_compare_error') && qtyPull($products[$a])===8,'same count substitute rejected');
$stock=[$a=>0,$b=>0];
OData::tick();
$r=finishPull();
testPull(!empty($r['error']) && qtyPull($products[$a])===8,'mass zero blocked');
$stock=[$a=>3,$b=>4,$c=>5];
OData::tick();
wc_update_product_stock($products[$a],1,'decrease');
$r=finishPull();
testPull(!empty($r['error']) && qtyPull($products[$a])===7 && qtyPull($products[$b])===8,'sale after fetch blocks plan');
do_action('wc1csync_compare_run');
$r=finishPull();
testPull(empty($r['error']) && $r['stats']['stock']===2 && qtyPull($products[$a])===3 && qtyPull($products[$b])===4,'cron updates approved stock');
testPull(qtyPull($products[$c])===8 && wc_get_product($products[$a])->get_regular_price()==900,'new SKU and price untouched');
$batch=Journal::history()[0]['id'];
$_POST['accept']=1;
testPull(blockedPull(fn()=>Journal::request($batch)),'stop before undo');
OData::run(true);
$r=finishPull();
testPull(!$r['stats']['stock'] && !$r['stats']['errors'] && empty($r['error']),'idempotent repeat');
$stock[$a]=6;
OData::run(true);
StockPull::stop();
$r=finishPull();
testPull(isset($r['error']) && qtyPull($products[$a])===3,'stop revokes queued job');
Journal::request($batch);
$r=finishPull();
testPull(qtyPull($products[$a])===7 && qtyPull($products[$b])===8,'undo stock');
OData::tick();
testPull(!get_option('wc1csync_queue'),'cron returns to compare only');
$parent=new WC_Product_Variable();
$parent->set_name('Model');
$parentId=$parent->save();
$v=new WC_Product_Variation();
$v->set_parent_id($parentId);
$v->set_regular_price('700');
$v->set_manage_stock(true);
$v->set_stock_quantity(2);
$v->update_meta_data(Compatibility::guidKey(),$id.'#42');
$vid=$v->save();
$stock=[$id.'#42'=>4,$a=>2,$b=>9];
OData::run();
confirmPull();
$stock[$id.'#42']=0;
OData::tick();
$r=finishPull();
testPull(empty($r['error']) && qtyPull($vid)===0 && !wc_get_product($vid)->is_in_stock(),'variation zero updates availability');
$stock[$id.'#42']=3;
OData::tick();
$r=finishPull();
testPull(empty($r['error']) && qtyPull($vid)===3 && wc_get_product($vid)->is_in_stock(),'variation restocked');
update_post_meta($vid,Compatibility::guidKey(),$id.'#43');
$stock[$a]=12;
OData::tick();
testPull(!get_option('wc1csync_queue') && qtyPull($products[$a])===2,'changed identity blocks entire package');
StockPull::stop();
