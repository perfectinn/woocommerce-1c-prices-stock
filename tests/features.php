<?php
declare(strict_types=1);
// Only on an isolated, disposable local WordPress with WooCommerce and the plugin activated.
use WC1CSync\{Queue,Journal,Monitor,Rules,Links,Sync,Admin};
if (PHP_SAPI!=='cli' || getenv('WC1CSYNC_DISPOSABLE')!=='yes' || !isset($argv[1])) exit(2);
require $argv[1];
if (wp_get_environment_type()!=='local' || !class_exists(Queue::class) || get_option('wc1csync_queue')) exit(3);
wp_set_current_user(1);
if (!current_user_can('manage_woocommerce')) exit(4);
function verify($ok,string $label): void {
    if (!$ok) throw new RuntimeException("FAIL $label");
    echo "PASS $label\n";
}
function drain(): array {
    for ($i=0;$i<30 && get_option('wc1csync_queue');$i++) Queue::run();
    if (get_option('wc1csync_queue')) throw new RuntimeException('Queue timeout');
    return get_option('wc1csync_reports')[0];
}
function loadOffers(string $xml,array $cfg): array {
    update_option('wc1csync_config',$cfg,false);
    $f=tmpfile();
    fwrite($f,"<Предложения>$xml</Предложения>");
    fflush($f);
    Queue::enqueue(stream_get_meta_data($f)['uri'],'offers.xml');
    fclose($f);
    return drain();
}
function row(string $guid,string $data): string {
    return "<Предложение><Ид>$guid</Ид>$data</Предложение>";
}
function price(int $n): string {
    return "<Цены><Цена><ИдТипаЦены>retail</ИдТипаЦены><Валюта>RUB</Валюта><ЦенаЗаЕдиницу>$n</ЦенаЗаЕдиницу></Цена></Цены>";
}
function product(string $guid,string $sku=''): int {
    $p=new WC_Product_Simple();
    $p->set_name('Sample');
    $p->set_manage_stock(true);
    $p->set_stock_quantity(8);
    $p->set_regular_price('900');
    if ($sku!=='') $p->set_sku($sku);
    if ($guid!=='') $p->update_meta_data(WC1CSync\Compatibility::guidKey(),$guid);
    return $p->save();
}
update_option('woocommerce_currency','RUB');
$prefix='test-'.bin2hex(random_bytes(6));
$cfg=['type'=>'retail','source'=>'direct','stock'=>true,'live'=>true,'warehouse'=>''];
$guard='';
for ($i=1;$i<=6;$i++) {
    $ids[$i]=product("$prefix-$i");
    $guard.=row("$prefix-$i",price(700).'<Количество>0</Количество>');
    if ($i===1) for ($n=0;$n<180;$n++) $guard.=row("$prefix-filler$n",'<Количество>3</Количество>');
}
$before=Journal::history();
$r=loadOffers($guard,$cfg);
verify(isset($r['error']) && $r['stats']['zeroed']===6 && $r['stats']['prices']===0 &&
    wc_get_product($ids[1])->get_stock_quantity()===8 && wc_get_product($ids[1])->get_regular_price()==900 && $before===Journal::history(),
    'whole-file guard across chunks, no price or stock changes');
$later=$cfg;
$later['live']=false;
$r=loadOffers($guard,$later);
verify(!get_option('wc1csync_checked') && isset($r['error']),'guard prevents approval');
$cfg=Rules::read($cfg,['scope'=>'include','stores'=>['a','b'],'reserve'=>'2','markup'=>'10','round'=>'50','floor'=>'1000'],['a'=>1,'b'=>1,'c'=>1]);
$parts='<Склад ИдСклада="A" КоличествоНаСкладе="5"/><Склад ИдСклада="B" КоличествоНаСкладе="3"/><Склад ИдСклада="C" КоличествоНаСкладе="11"/>';
$r=loadOffers(row("$prefix-1",price(910).$parts).row("$prefix-2",price(500).$parts).row("$prefix-3",'<Склад ИдСклада="A" КоличествоНаСкладе="5"/>'),$cfg);
verify(wc_get_product($ids[1])->get_regular_price()==1050 && wc_get_product($ids[1])->get_stock_quantity()===6
    && wc_get_product($ids[2])->get_regular_price()==1000 && wc_get_product($ids[3])->get_stock_quantity()===8,'markup, minimum, rounding, reserve, missing warehouse');
wc_update_product_stock($ids[1],1,'decrease');
$p=wc_get_product($ids[2]);
$p->set_regular_price('1199');
$p->save();
update_option('wc1csync_config',$later,false);
$_POST['accept']='1';
Journal::request(Journal::history()[0]['id']);
$r=drain();
verify(wc_get_product($ids[1])->get_regular_price()==900 && wc_get_product($ids[1])->get_stock_quantity()===5 &&
    wc_get_product($ids[2])->get_regular_price()==1199 && wc_get_product($ids[2])->get_stock_quantity()===8 &&
    $r['stats']['conflicts']===2,'undo skips later sale and manual edit independently');
$cfg['stores']=['c'];
$cfg['scope']='exclude';
$r=loadOffers(row("$prefix-3",$parts),$cfg);
verify(wc_get_product($ids[3])->get_stock_quantity()===6,'exclude warehouse + reserve');
$sku=$prefix.'-sku';
$a=product('',$sku);
$b=product('');
$code=(string)random_int(10000000,99999999);
update_post_meta($b,'_barcode',$code);
$links=row("$prefix-match","<Артикул>$sku</Артикул><Количество>8</Количество>")
    .row("$prefix-code","<Штрихкод>$code</Штрихкод><Количество>8</Количество>")
    .row("$prefix-amb","<Артикул>$sku</Артикул><Штрихкод>$code</Штрихкод><Количество>8</Количество>");
$r=loadOffers($links,$later);
verify(!$r['suggestions'] && $r['stats']['conflicts']===3,'reject ambiguous identifiers across offers');
$r=loadOffers(row("$prefix-amb","<Артикул>$sku</Артикул><Штрихкод>$code</Штрихкод><Количество>8</Количество>"),$later);
verify(!$r['suggestions'] && $r['stats']['conflicts']===1,'reject different candidates');
$r=loadOffers(row("$prefix-match","<Артикул>$sku</Артикул><Количество>8</Количество>").row("$prefix-code","<Штрихкод>$code</Штрихкод><Количество>8</Количество>"),$later);
verify(count($r['suggestions'])===2 && $r['stats']['conflicts']===0 && Sync::identifier($a,false)==='','suggest only and reject conflicting barcode');
$fakePassword=static fn()=>'temporary-test-hash';
add_filter('pre_option_wc1csync_password',$fakePassword);
$_GET=['step'=>2,'stage'=>'rules'];
ob_start();Admin::screen();$wizard=ob_get_clean();
verify(str_contains($wizard,'Подтвердить связь') && str_contains($wizard,'Диагностика обмена'),'review suggestions alongside setup guide');
$_GET=['step'=>2,'stage'=>'upload'];
ob_start();Admin::screen();$upload=ob_get_clean();
verify(str_contains($upload,'Первая выгрузка') && !str_contains($upload,'Включить запись'),'file step separate from review');
remove_filter('pre_option_wc1csync_password',$fakePassword);
$_GET=['view'=>'overview'];
ob_start();Admin::screen();$page=ob_get_clean();
verify(str_contains($page,'Обзор обмена') && !str_contains($page,'Самодиагностика'),'overview is separate from tools');
$_GET['view']='tools';
ob_start();Admin::screen();$page.=ob_get_clean();
unset($_GET['view']);
verify(str_contains($page,'Подтвердить связь') && str_contains($page,'Самодиагностика') && str_contains($page,'Откатить последний пакет'),'dashboard, diagnostics, links, rollback');
Links::confirm($r['id'],0);
verify(Sync::identifier($a,false)==="$prefix-match" && !get_option('wc1csync_checked'),'explicit confirm invalidates preview');
$later['drafts']=true;
$draft=row("$prefix-new",'<Наименование>Sample</Наименование><Количество>3</Количество>')
    .row("$prefix-new#1",'<Наименование>Variant</Наименование><Количество>7</Количество>');
$r=loadOffers($draft,$later);
verify($r['stats']['drafts']===1 && !isset(Sync::lookup()["$prefix-new"]),'draft preview without writes');
$later['live']=true;
$r=loadOffers($draft,$later);
$id=Sync::lookup()["$prefix-new"];
verify($r['stats']['drafts']===1 && get_post_status($id)==='draft' && !isset(Sync::lookup()["$prefix-new#1"]),'only simple drafts');
$r=loadOffers($draft,$later);
verify(!$r['stats']['drafts'] && wc_get_product($id)->get_stock_quantity()===3,'idempotent draft');
$recent=[];
foreach ([4,5,6,7] as $qty) {
    $change=loadOffers(row("$prefix-new","<Количество>$qty</Количество>"),$later);
    verify($change['stats']['stock']===1,'distinct stock change');
    array_unshift($recent,$change['id']);
}
verify(array_column(Journal::history(),'id')===array_slice($recent,0,3),'retain exactly the three newest batches');
$token='123456:'.bin2hex(random_bytes(16));
$sent=[];
add_filter('pre_http_request',function($pre,$args,$url) use (&$sent,$token) {
    if ($url==="https://api.telegram.org/bot$token/sendMessage" && $args['redirection']===0) {
        $sent[]=$args['body'];
        return ['response'=>['code'=>200],'body'=>'{"ok":true}'];
    }
    return new WP_Error('disabled');
},PHP_INT_MAX,3);
Monitor::save(['chat'=>'-123456','token'=>$token,'hours'=>1,'consent'=>1]);
$settings=get_option('wc1csync_telegram');
verify(count($sent)===1 && !str_contains(serialize($settings),$token) && wp_next_scheduled('wc1csync_watch'),'mock Telegram, encrypted secret and schedule');
$settings['since']=time()-7200;
update_option('wc1csync_telegram',$settings,false);
delete_option('wc1csync_enabled_at');
delete_option('wc1csync_success');
Monitor::watch();
Monitor::alert('catalog');
verify(wp_next_scheduled('wc1csync_notify',['idle']) && wp_next_scheduled('wc1csync_notify',['catalog']),'inactivity and failure reminders');
Monitor::clear();
verify(!wp_next_scheduled('wc1csync_watch') && !wp_next_scheduled('wc1csync_notify',['idle']) && !get_option('wc1csync_telegram'),'disconnect cleanup');
$catalog="<Каталог><Товары><Товар><Ид>$prefix-plain</Ид><Наименование>Sample</Наименование><Артикул>$prefix-newsku</Артикул></Товар></Товары></Каталог>";
$later['live']=false;
$r=loadOffers($catalog,$later);
verify($r['stats']['drafts']===1 && get_option('wc1csync_checked')===WC1CSync\config(),'new catalog draft approval');
$later['live']=true;
$r=loadOffers($catalog,$later);
verify($r['stats']['drafts']===1 && get_post_status(Sync::lookup()["$prefix-plain"])==='draft','catalog product without price or stock');
$r=loadOffers($catalog,$later);
verify(!$r['stats']['drafts'],'catalog repeat without new drafts');
$same="<Наименование>Example</Наименование><Артикул>$prefix-repeat</Артикул><Количество>8</Количество>";
$r=loadOffers(row("$prefix-s1",$same).row("$prefix-s2",$same),$later);
verify($r['stats']['conflicts']===2 && !$r['stats']['drafts'],'duplicate secondary identifiers blocked');
$many='';
for ($i=0;$i<101;$i++) $many.=row("$prefix-many$i",'<Наименование>Item</Наименование><Количество>7</Количество>');
$r=loadOffers($many,$later);
verify(isset($r['error']) && !isset(Sync::lookup()[$prefix.'-many0']),'large draft batch rejected before writes');
