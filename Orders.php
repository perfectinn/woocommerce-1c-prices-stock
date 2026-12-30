<?php
declare(strict_types=1);
namespace WC1CSync;

defined('ABSPATH') || exit;

/** Отдельный добровольный обмен sale. Данные покупателя в отчёт не попадают. */
final class Orders {
    private const SENT = '_wc1csync_confirmed_at';
    private const LIMIT = 100;

    public static function settings(): array {
        return get_option('wc1csync_sales_config',[]);
    }

    public static function disable(): void {
        delete_option('wc1csync_sales_config');
        delete_option('wc1csync_sale_batch');
        delete_option('wc1csync_sale_report');
    }

    public static function enable(array $statuses): void {
        $statuses=array_values(array_intersect(array_keys(wc_get_order_statuses()),$statuses));
        if (!$statuses || !class_exists('XMLWriter')) throw new \RuntimeException('Выберите статусы и проверьте наличие XMLWriter.');
        if (self::settings()) throw new \RuntimeException('Сначала отключите прежнюю выгрузку заказов.');
        update_option('wc1csync_sales_config',[
            'since'=>time()+1,'statuses'=>$statuses,'key'=>wp_generate_uuid4(),
            'sku'=>!empty(config()['sku']),
        ],false);
    }

    private static function amount($value): string {
        return wc_format_decimal($value,wc_get_price_decimals());
    }

    private static function document(\WC_Order $o,array $map,bool $sku): string {
        $date=$o->get_date_created();
        $x=new \XMLWriter();
        $x->openMemory();
        $x->startElement('Документ');
        $x->writeElement('Ид',(string)$o->get_id());
        $x->writeElement('Номер',(string)$o->get_order_number());
        $x->writeElement('Дата',$date->date('Y-m-d'));
        $x->writeElement('Время',$date->date('H:i:s'));
        $x->writeElement('ХозОперация','Заказ товара');
        $x->writeElement('Роль','Продавец');
        $x->writeElement('Валюта',$o->get_currency());
        $x->writeElement('Сумма',self::amount($o->get_total()));
        $x->startElement('Контрагенты');
        $x->startElement('Контрагент');
        $x->writeElement('Ид',$o->get_customer_id() ? 'wc-'.$o->get_customer_id() : 'guest-'.$o->get_id());
        $name=trim($o->get_billing_first_name().' '.$o->get_billing_last_name());
        $x->writeElement('Наименование',$name ?: ($o->get_billing_company() ?: 'Покупатель'));
        $x->writeElement('Роль','Покупатель');
        $x->endElement();
        $x->endElement();
        $x->startElement('Товары');
        foreach ($o->get_items(['line_item','shipping','fee']) as $item) {
            if ($item instanceof \WC_Order_Item_Product) {
                $pid=$item->get_variation_id() ?: $item->get_product_id();
                $key=Sync::identifier((int)$pid,$sku);
                $qty=(float)$item->get_quantity();
                if ($key==='' || $qty<=0 || ($map[CommerceML::guid($key)] ?? 0)!==(int)$pid) {
                    throw new \DomainException('Нет однозначной связи с товаром.');
                }
            } else {
                $key=$item instanceof \WC_Order_Item_Shipping ? 'ORDER_DELIVERY' : 'ORDER_FEE';
                $qty=1;
            }
            $sum=(float)$item->get_total()+(float)$item->get_total_tax();
            $x->startElement('Товар');
            $x->writeElement('Ид',$key);
            $x->writeElement('Наименование',$item->get_name());
            $x->writeElement('ЦенаЗаЕдиницу',self::amount($sum/$qty));
            $x->writeElement('Количество',(string)$qty);
            $x->writeElement('Сумма',self::amount($sum));
            $x->endElement();
        }
        $x->endElement();
        $x->endElement();
        $body=$x->outputMemory();
        if (!@(new \DOMDocument())->loadXML($body,LIBXML_NONET)) throw new \RuntimeException('Invalid order XML');
        return $body;
    }

    private static function export(array $cfg,string $session): string {
        $map=Sync::lookup($cfg['sku']);
        $xml=new \XMLWriter();
        $xml->openMemory();
        $xml->startDocument('1.0','UTF-8');
        $xml->startElement('КоммерческаяИнформация');
        $xml->writeAttribute('ВерсияСхемы','2.07');
        $xml->writeAttribute('ДатаФормирования',current_time('Y-m-d\TH:i:s'));
        $page=1;
        $ids=$failed=[];
        $errors=0;
        do {
            // Объекты WooCommerce для HPOS и стандартного хранилища заказов.
            $result=wc_get_orders([
                'type'=>'shop_order','status'=>$cfg['statuses'],'date_created'=>'>='.$cfg['since'],
                'return'=>'objects','orderby'=>'ID','order'=>'ASC','limit'=>self::LIMIT,
                'page'=>$page,'paginate'=>true,
            ]);
            if (!is_array($result->orders ?? null)) throw new \RuntimeException('Orders unavailable');
            $expected=min(self::LIMIT,max(0,(int)$result->total-($page-1)*self::LIMIT));
            $errors+=max(0,$expected-count($result->orders));
            foreach ($result->orders as $o) {
                if (!$o instanceof \WC_Order || !$o->get_id()) { ++$errors; continue; }
                $id=$o->get_id();
                if (isset($ids[$id]) || $o->get_type()!=='shop_order' || !in_array('wc-'.$o->get_status(),$cfg['statuses'],true)
                    || !$o->get_date_created() || $o->get_date_created()->getTimestamp()<$cfg['since']
                    || $o->get_meta(self::SENT) || Compatibility::confirmed($o)) continue;
                try {
                    $body=self::document($o,$map,$cfg['sku']);
                    if (!$xml->writeRaw($body)) throw new \RuntimeException('Cannot write order');
                    $ids[$id]=$id;
                } catch (\Throwable $e) {
                    ++$errors;
                    if (count($failed)<8) $failed[]=$id;
                }
                if (count($ids)>=self::LIMIT) break 2;
            }
        } while (++$page<=(int)$result->max_num_pages);
        $xml->endElement();
        $xml->endDocument();
        $report=['time'=>current_time('mysql'),'count'=>count($ids),'errors'=>$errors,'failed'=>$failed,'confirmed'=>null];
        update_option('wc1csync_sale_report',$report,false);
        if (!$ids && $errors) {
            delete_option('wc1csync_sale_batch');
            throw new \RuntimeException('No exportable orders. Check report',422);
        }
        $batch=['session'=>$session,'orders'=>array_values($ids),'done'=>false,'id'=>wp_generate_uuid4()];
        if (!update_option('wc1csync_sale_batch',$batch,false)) throw new \RuntimeException('Cannot save batch');
        return $xml->outputMemory();
    }

    private static function confirm(string $session): string {
        $batch=get_option('wc1csync_sale_batch',[]);
        if (($batch['session'] ?? '')!==$session) throw new \RuntimeException('No matching batch',409);
        if ($batch['done']) return 'success';
        foreach ($batch['orders'] as $id) {
            $order=wc_get_order($id);
            if (!$order instanceof \WC_Order) throw new \RuntimeException('Order unavailable');
            if (!$order->get_meta(self::SENT)) {
                $order->update_meta_data(self::SENT,current_time('mysql'));
                $order->save_meta_data();
                $order->read_meta_data(true);
                if (!$order->get_meta(self::SENT)) throw new \RuntimeException('Confirmation failed');
            }
        }
        $report=get_option('wc1csync_sale_report',[]);
        $report['confirmed']=count($batch['orders']);
        update_option('wc1csync_sale_report',$report,false);
        $batch['done']=true;
        update_option('wc1csync_sale_batch',$batch,false);
        return 'success';
    }

    public static function handle(string $mode,string $session): string {
        if ($mode==='init') return "zip=no\nfile_limit=4194304";
        return Queue::locked(static function() use ($mode,$session) {
            $cfg=self::settings();
            if (!$cfg || legacy() || config()['source']!=='direct') throw new \RuntimeException('Sales disabled',403);
            if ($mode==='success') return self::confirm($session);
            if ($mode!=='query') throw new \RuntimeException('Unsupported mode',400);
            $xml=self::export($cfg,$session);
            header('Content-Type: text/xml; charset=UTF-8');
            return $xml;
        });
    }
}
