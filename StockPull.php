<?php
declare(strict_types=1);
namespace WC1CSync;
defined('ABSPATH') || exit;

/** A separate approval pins the endpoint, the product identities and the stock owner. */
final class StockPull {
    const KEY='wc1csync_pull';
    const AGE=900;

    public static function active(): array {
        return get_option(self::KEY,[]);
    }

    public static function signature(): string {
        if (!defined('WC1CSYNC_ODATA') || !is_array(WC1CSYNC_ODATA)) return '';
        return hash_hmac('sha256',serialize(WC1CSYNC_ODATA),wp_salt('auth'));
    }

    public static function available(): bool {
        $cfg=config();
        return !legacy() && !Compatibility::stockModule() && (!$cfg['live'] || !$cfg['stock'])
            && !apply_filters('wc1csync_external_stock_writer',false);
    }

    private static function check(array $state): void {
        if (!$state || !self::available() || $state['signature']!==self::signature()
            || $state['sku']!==!empty(config()['sku'])) {
            throw new \RuntimeException('Запись OData недоступна. Проверьте источник остатков и повторите сверку.');
        }
    }

    public static function enable(array $data): string {
        return Queue::locked(static function() use ($data) {
            $r=get_option('wc1csync_compare',[]);
            if (!current_user_can('manage_woocommerce') || !current_user_can('edit_products')
                || empty($data['confirm']) || empty($r['eligible']) || empty($r['signature'])
                || ($data['preview']??'')!==$r['preview'] || $r['time']<time()-self::AGE
                || get_option('wc1csync_compare_error') || get_option('wc1csync_queue') || self::active()) {
                throw new \RuntimeException('Дождитесь очереди, запустите новую сверку и подтвердите список в течение 15 минут.');
            }
            $state=['id'=>bin2hex(random_bytes(16)),'signature'=>$r['signature'],'sku'=>$r['sku'],
                'map'=>$r['eligible'],'time'=>time()];
            self::check($state);
            if (!add_option(self::KEY,$state,'',false)) throw new \RuntimeException('Не удалось сохранить разрешение.');
            return 'Запись остатков OData разрешена. Проверьте расписание или запустите импорт вручную.';
        });
    }

    public static function stop(): string {
        Queue::locked(static function() {
            if (self::active() && !delete_option(self::KEY)) throw new \RuntimeException('Не удалось выключить запись.');
            delete_option('wc1csync_compare');
        });
        return 'Запись OData отключена. Расписание продолжит сверку. Завершённые изменения сохранены.';
    }

    // The existing worker checks this before planning and before each WooCommerce batch.
    public static function valid(array $job): bool {
        if (!isset($job['pull'])) {
            if (!empty($job['write']) && (!empty($job['cfg']['stock']) || !empty($job['undo'])) && self::active()) return false;
            return $job['cfg']===config();
        }
        wp_cache_delete(self::KEY,'options');
        $state=self::active();
        self::check($state);
        if ($job['pull']!==$state['id'] || time()-$job['started']>self::AGE)
            throw new \RuntimeException('Разрешение отозвано или данные OData устарели. Запустите новый импорт.');
        return true;
    }

    public static function enqueue(array $state,array $stock,array $matched,array $before,int $started): string {
        self::check($state);
        if (array_diff_assoc($state['map'],$matched)) {
            throw new \RuntimeException('Неполный ответ или изменилась связь с товаром. Весь пакет OData отклонён.');
        }
        $cfg=array_replace(config(),['source'=>'odata','stock'=>true,'live'=>true,'drafts'=>false,
            'type'=>'','warehouse'=>'','reserve'=>0,'scope'=>'single','stores'=>[],'threshold'=>50,'minimum'=>1]);
        $job=Queue::job($cfg,'OData',true,false);
        $job['pull']=$state['id'];
        $job['started']=$started;
        $job['kind']='full';
        $n=count($state['map']);
        $job['counts']=['offers'=>$n,'with_stock'=>$n,'with_price'=>0,'other_warehouse'=>0,
            'invalid'=>0,'duplicates'=>0,'negative'=>0,'zero_prices'=>0];
        $job['warehouses']=$job['duplicates']=[];
        $path=Queue::dir().'/'.$job['id'].'.rows';
        $fp=fopen($path,'xb');
        if (!$fp) throw new \RuntimeException('Не удалось создать файл очереди.');
        try {
            try {
                foreach ($state['map'] as $id=>$pid) {
                    $line=json_encode([(string)$id,$stock[$id],null,null,$pid,$before[$id]],JSON_THROW_ON_ERROR)."\n";
                    if (fwrite($fp,$line)!==strlen($line)) throw new \RuntimeException('Не удалось подготовить пакет.');
                }
                if (!fflush($fp)) throw new \RuntimeException('Не удалось сохранить пакет.');
            } finally {fclose($fp);}
            Queue::locked(static function() use ($job) {
                self::valid($job);
                if (get_option('wc1csync_queue')) throw new \RuntimeException('Очередь занята. Повторите импорт.');
                if (!update_option('wc1csync_queue',[$job],false)) throw new \RuntimeException('Ошибка сохранения очереди.');
            });
        } catch (\Throwable $e) { @unlink($path); throw $e; }
        Queue::schedule();
        return 'Пакет OData поставлен в очередь. Результат появится в истории.';
    }
}
