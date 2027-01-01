<?php
declare(strict_types=1);
use WC1CSync\{Queue,Inventory,OData,Admin,Compatibility};
if (PHP_SAPI!=='cli' || getenv('WC1CSYNC_DISPOSABLE')!=='yes' || !isset($argv[1])) exit(2);
require $argv[1];
if (wp_get_environment_type()!=='local' || !class_exists(Queue::class) || get_option('wc1csync_queue')) exit(3);
wp_set_current_user(1);
function expectInv($v,$msg) {
    if (!$v) throw new RuntimeException("FAIL $msg");
    echo "PASS $msg\n";
}
function sendInv(array $rows,string $flag,string $name='rests.xml'): array {
    $f=tmpfile();
    $attr=$flag===''?'':' СодержитТолькоИзменения="'.$flag.'"';
    fwrite($f,"<ПакетПредложений$attr><Предложения>");
    foreach ($rows as $id=>$n) fwrite($f,"<Предложение><Ид>$id</Ид><Количество>$n</Количество></Предложение>");
    fwrite($f,'</Предложения></ПакетПредложений>');
    fflush($f);
    Queue::enqueue(stream_get_meta_data($f)['uri'],$name);
    fclose($f);
    for ($i=0;$i<12 && get_option('wc1csync_queue');$i++) Queue::run();
    expectInv(!get_option('wc1csync_queue'),'queue drained');
    return get_option('wc1csync_reports')[0];
}
delete_option(Inventory::KEY);
delete_option(Inventory::SAMPLE);
$cfg=['type'=>'','source'=>'direct','stock'=>true,'live'=>false,'warehouse'=>''];
update_option('wc1csync_config',$cfg,false);
$stem='inv-'.bin2hex(random_bytes(5));
$a=$stem.'#42';
$b=$stem.'#43';
foreach ([$a,$b] as $id) {
    $p=new WC_Product_Simple();
    $p->set_name('Inventory test');
    $p->set_manage_stock(true);
    $p->set_stock_quantity(8);
    $p->set_regular_price('900');
    $p->update_meta_data(Compatibility::guidKey(),$id);
    $products[$id]=$p->save();
}
sendInv([$a=>8],'true');
expectInv(!get_option(Inventory::SAMPLE),'partial cannot become reference');
$r=sendInv([$a=>8,$b=>8],'false');
Inventory::configure(['task'=>'inventory_set','limit'=>50,'sample'=>$r['id'],'accept'=>1]);
$cfg['live']=true;
update_option('wc1csync_config',$cfg,false);
$r=sendInv([$a=>4,$stem=>5],'false');
expectInv(isset($r['error']) && wc_get_product($products[$a])->get_stock_quantity()===8
    && get_option(Inventory::KEY)['report']['missing']===[$b],'equal row count, missing variant stops before writes');
$r=sendInv([$a=>4],'true');
expectInv(!isset($r['error']) && wc_get_product($products[$a])->get_stock_quantity()===4 &&
    wc_get_product($products[$b])->get_stock_quantity()===8,'partial writes present items only');
$r=sendInv([$a=>3],'');
expectInv(!isset($r['error']) && wc_get_product($products[$a])->get_stock_quantity()===3,'unknown marker safe default');
$r=sendInv([$a=>1],'false','other.xml');
expectInv(!isset($r['error']) && wc_get_product($products[$a])->get_stock_quantity()===1,'different files isolated');
$r=sendInv([$a=>4,$b=>0],'false');
expectInv(!isset($r['error']) && wc_get_product($products[$b])->get_stock_quantity()===0 &&
    get_option(Inventory::KEY)['report']['missing']===[],'explicit zero is present');
$r=sendInv([$a=>1],'false');
expectInv(isset($r['error']) && wc_get_product($products[$a])->get_stock_quantity()===4,'repeated incomplete file never resets baseline');
$cfg['live']=false;
update_option('wc1csync_config',$cfg,false);
$r=sendInv([$a=>3,$b=>2],'');
try {
    Inventory::configure(['task'=>'inventory_set','limit'=>1,'sample'=>$r['id'],'accept'=>1]);
    throw new LogicException('unmarked accepted');
} catch (RuntimeException $e) {echo "PASS consent for unmarked\n";}
Inventory::configure(['task'=>'inventory_set','limit'=>1,'sample'=>$r['id'],'accept'=>1,'unmarked'=>1]);
$cfg['live']=true;
update_option('wc1csync_config',$cfg,false);
$r=sendInv([$a=>1],'');
expectInv(isset($r['error']),'explicit unmarked control');
$r=sendInv([$a=>4],'true');
expectInv(!isset($r['error']),'partial flag overrides unmarked policy');
define('WC1CSYNC_ODATA',['url'=>'https://example.org/odata','user'=>'fixture','password'=>'fixture','id'=>'ref','variant'=>'size','qty'=>'qty']);
$fixture=['value'=>[['ref'=>$stem,'size'=>'42','qty'=>'4.00']]];
add_filter('pre_http_request',function($pre,$args,$url) use (&$fixture) {
    if ($url!==WC1CSYNC_ODATA['url']) return new WP_Error('disabled');
    if ($args['redirection']!==0 || !$args['sslverify'] || !$args['reject_unsafe_urls']) throw new Exception('transport');
    return ['response'=>['code'=>200],'body'=>json_encode($fixture)];
},10,3);
echo OData::run()."\n";
$ok=get_option('wc1csync_compare');
expectInv($ok && array_keys($ok['rows'])===[$b] && $ok['rows'][$b][0]==='Нет строки','OData compares variants and absent rows');
$fixture['odata.nextLink']='https://example.org/next';
OData::run();
expectInv(get_option('wc1csync_compare')===$ok && get_option('wc1csync_compare_error'),'reject paginated response and retain report');
$fixture=['value'=>[['ref'=>$stem,'size'=>'43','qty'=>22]]];
OData::run();
expectInv(get_option('wc1csync_compare')['rows'][$b][0]===22 && wc_get_product($products[$b])->get_stock_quantity()===0,'comparison never writes');
foreach (['{"value":[]}','{"value":[{"ref":"a","qty":1},{"ref":"a","qty":2}]}','{"value":[{"ref":"a","qty":-1}]}'] as $bad) {
    try { OData::decode($bad,['id'=>'ref','qty'=>'qty']); throw new LogicException('bad input accepted'); }
    catch (RuntimeException $e) {echo "PASS bad response rejected\n";}
}
OData::schedule('hourly');
expectInv(wp_get_schedule(OData::HOOK)==='hourly','scheduled');
OData::schedule('off');
expectInv(!wp_next_scheduled(OData::HOOK),'unscheduled');
$_GET=['view'=>'tools'];
ob_start();Admin::screen();$ui=ob_get_clean();
expectInv(str_contains($ui,'Контроль полноты') && str_contains($ui,'Скачать расхождения'),'admin tools');
delete_option(Inventory::KEY);
delete_option(Inventory::SAMPLE);
delete_option('wc1csync_compare');
