<?php
declare(strict_types=1);
namespace WC1CSync {
    function config(): array {return ['source'=>'direct'];}
    function legacy(): bool {return false;}
}
namespace {
// Only synthetic data and in-memory doubles. Do not load in WordPress.
if (PHP_SAPI!=='cli' || defined('ABSPATH')) exit;
define('ABSPATH',__DIR__.'/');
require dirname(__DIR__).'/Compatibility.php';
require dirname(__DIR__).'/CommerceML.php';
require dirname(__DIR__).'/Orders.php';
use WC1CSync\Orders;

class TestQueue { public static function locked($fn) { return $fn(); } }
class TestSync {
    public static function lookup(bool $sku) { return ['model#42'=>7]; }
    public static function identifier(int $id,bool $sku) { return 'model#42'; }
}
class_alias(TestQueue::class,'WC1CSync\Queue');
class_alias(TestSync::class,'WC1CSync\Sync');
function get_option($key,$default=[]) { return $GLOBALS['opts'][$key] ?? $default; }
function update_option($key,$value,$auto) { $GLOBALS['opts'][$key]=$value; return true; }
function delete_option($key) { unset($GLOBALS['opts'][$key]); }
function wc_get_order_statuses() { return ['wc-processing'=>'Processing']; }
function wp_generate_uuid4() { return uniqid(); }
function wc_get_price_decimals() { return 2; }
function wc_format_decimal($v,$dp) { return number_format($v,$dp,'.',''); }
function current_time($format) { return '2026-01-01T10:00:00'; }
function wc_get_orders($args) {
    $rows=array_values($GLOBALS['rows']);
    return (object)['orders'=>$rows,'total'=>count($rows),'max_num_pages'=>1];
}
function wc_get_order($id) { return $GLOBALS['rows'][$id]; }
class WC_Order_Item_Product {
    public function __construct(private int $id) {}
    public function get_variation_id() {return $this->id;}
    public function get_quantity() {return 2;}
    public function get_total() {return 10;}
    public function get_total_tax() {return 2;}
    public function get_name() {return 'Тест & размер';}
}
class WC_Order {
    private array $meta=[];
    public function __construct(public int $id, public int $product, public int $ts) {}
    public function get_id() {return $this->id;}
    public function get_type() {return 'shop_order';}
    public function get_status() {return 'processing';}
    public function get_date_created() {return $this;}
    public function getTimestamp() {return $this->ts;}
    public function date($format) {return gmdate($format,$this->ts);}
    public function get_order_number() {return $this->id;}
    public function get_currency() {return 'EUR';}
    public function get_total() {return 12;}
    public function get_customer_id() {return 0;}
    public function get_billing_first_name() {return 'Тест';}
    public function get_billing_last_name() {return 'Покупатель';}
    public function get_items($types) {return [new WC_Order_Item_Product($this->product)];}
    public function get_meta($key) {return $this->meta[$key] ?? '';}
    public function update_meta_data($key,$value) {$this->meta[$key]=$value;}
    public function save_meta_data() {}
    public function read_meta_data($force) {}
}
function check(bool $ok): void { if (!$ok) throw new RuntimeException('Unexpected sale state'); }
function reject($mode,$session,$code): void {
    try { Orders::handle($mode,$session); } catch (RuntimeException $e) {check($e->getCode()===$code);return;}
    throw new RuntimeException('Unexpected success');
}
reject('query','one',403);
Orders::enable(['wc-processing']);
$since=Orders::settings()['since'];
$rows=[11=>new WC_Order(11,7,$since-20),12=>new WC_Order(12,7,$since),13=>new WC_Order(13,9,$since)];
reject('success','one',409);
foreach (['one','two'] as $session) {
    $xml=Orders::handle('query',$session);
    $dom=new DOMDocument();
    check($dom->loadXML($xml,LIBXML_NONET));
    check($dom->getElementsByTagName('Документ')->length===1 && str_contains($xml,'<Ид>12</Ид>'));
    check(str_contains($xml,'Тест &amp; размер') && str_contains($xml,'<Сумма>12.00</Сумма>'));
    check(get_option('wc1csync_sale_report')['failed']===[13]);
}
reject('success','one',409);
check(Orders::handle('success','two')==='success');
check(Orders::handle('success','two')==='success');
reject('query','two',422);
$rows[13]->product=7;
check(str_contains(Orders::handle('query','two'),'<Ид>13</Ид>'));
check(Orders::handle('success','two')==='success');
check(!str_contains(Orders::handle('query','two'),'<Документ>'));
Orders::disable();
reject('query','two',403);
echo "PASS consent, date cutoff, UTF-8, conflicts, retry, stale and repeated acknowledgment, empty batch\n";
}
