<?php
declare(strict_types=1);
namespace WC1CSync;
defined('ABSPATH') || exit;

/** One read-only, administrator-defined stock projection. No URL from requests or response links. */
final class OData {
    const HOOK='wc1csync_compare_run';
    const MAX=8388608;

    public static function schedule($interval): string {
        if (!in_array($interval,['off','hourly','daily'],true)) throw new \RuntimeException('Выберите расписание.');
        if ($interval!=='off' && !defined('WC1CSYNC_ODATA')) throw new \RuntimeException('Сначала настройте подключение в wp-config.php.');
        if (wp_clear_scheduled_hook(self::HOOK)===false) throw new \RuntimeException('Ошибка удаления расписания.');
        if ($interval==='off') return 'Расписание OData выключено.';
        if (!wp_schedule_event(time()+60,$interval,self::HOOK)) throw new \RuntimeException('Не удалось создать расписание.');
        return 'Расписание OData сохранено.';
    }

    public static function decode(string $body,array $fields): array {
        $json=json_decode($body,true,32,JSON_THROW_ON_ERROR);
        $data=$json['d']??$json;
        $rows=$data['value']??$data['results']??null;
        if (!is_array($rows) || !array_is_list($rows) || !$rows || count($rows)>Inventory::LIMIT
            || isset($data['@odata.nextLink']) || isset($data['odata.nextLink']) || isset($data['__next'])
            || isset($data['nextLink']) || isset($data['error'])) throw new \RuntimeException('Нужен один полный ответ 1С без разбивки на страницы.');
        foreach (['odata.count','@odata.count','__count'] as $name) {
            if (isset($data[$name]) && (string)$data[$name]!== (string)count($rows)) throw new \RuntimeException('Неполный ответ 1С.');
        }
        $stock=[];
        foreach ($rows as $row) {
            $id=$row[$fields['id']]??null;
            $value=$row[$fields['qty']]??null;
            if (!is_string($id) || trim($id)==='' || preg_match('/[\x00-\x1f]/',$id) || !is_scalar($value) || is_bool($value)
                || !preg_match('/^\d{1,9}(?:\.0+)?$/D',(string)$value)) throw new \RuntimeException('Проверьте поля идентификатора и целого остатка.');
            if (!empty($fields['variant'])) {
                $variant=$row[$fields['variant']]??null;
                if (!is_string($variant) || str_contains($id,'#')) throw new \RuntimeException('Проверьте поле характеристики.');
                if (trim($variant)!=='' && trim($variant)!=='00000000-0000-0000-0000-000000000000') $id=trim($id).'#'.trim($variant);
            }
            $id=CommerceML::guid($id);
            if (preg_match('/[\x00-\x1f]/',$id)) throw new \RuntimeException('Недопустимый идентификатор.');
            if (strlen($id)>255 || isset($stock[$id])) throw new \RuntimeException('Нужна одна строка на полный идентификатор. Проверьте склады и характеристики.');
            $stock[$id]=(int)$value;
        }
        return $stock;
    }

    private static function fetch(array $cfg): array {
        $url=$cfg['url']??'';
        $parts=wp_parse_url($url);
        if (($parts['scheme']??'')!=='https' || empty($parts['host']) || isset($parts['user']) || isset($parts['fragment'])
            || empty($cfg['user']) || empty($cfg['password']) || empty($cfg['id']) || empty($cfg['qty']))
            throw new \RuntimeException('Проверьте настройки WC1CSYNC_ODATA в wp-config.php.');
        $r=wp_safe_remote_get($url,['timeout'=>20,'redirection'=>0,'sslverify'=>true,'limit_response_size'=>self::MAX+1,
            'headers'=>['Accept'=>'application/json','Authorization'=>'Basic '.base64_encode($cfg['user'].':'.$cfg['password'])]]);
        if (is_wp_error($r) || wp_remote_retrieve_response_code($r)!==200) throw new \RuntimeException('Нет успешного ответа 1С. Проверьте адрес и права чтения.');
        $body=wp_remote_retrieve_body($r);
        if (strlen($body)>self::MAX) throw new \RuntimeException('Ответ 1С больше 8 МБ.');
        return self::decode($body,$cfg);
    }

    public static function tick(): void {
        self::run((bool)StockPull::active());
    }

    public static function run(bool $write=false): string {
        $started=time();
        $state=StockPull::active();
        if ($write && !$state) return 'Сверка не выполнена. Запись OData отключена.';
        $fp=fopen(Queue::dir().'/run.lock','c');
        if (!$fp) return 'Сверка не выполнена. Проверьте временный каталог.';
        if (!flock($fp,LOCK_EX|LOCK_NB)) {
            fclose($fp);
            return 'Сверка не выполнена. Сейчас идёт обмен. Повторите сверку позже.';
        }
        try {
            if (get_option('wc1csync_queue')) return 'Сверка не выполнена. Дождитесь завершения очереди и повторите сверку.';
            $cfg=config();
            $source=defined('WC1CSYNC_ODATA')?WC1CSYNC_ODATA:[];
            if (($source['match']??'guid')!==(!empty($cfg['sku'])?'sku':'guid')) throw new \RuntimeException('Способ сопоставления в OData и плагине различается.');
            $stock=self::fetch($source);
            $map=Sync::lookup(!empty($cfg['sku']));
            $ref=get_option(Inventory::KEY,[]);
            $expected=($ref['scope']??null)===Inventory::scope($cfg)?$ref['seen']:[];
            $ids=array_keys($stock+$expected+($state['map']??[]));
            if (count($ids)>Inventory::LIMIT) throw new \RuntimeException('Слишком много строк для сверки.');
            $eligible=$before=$diff=[];
            foreach (array_chunk($ids,250) as $chunk) {
                $posts=array_filter(array_intersect_key($map,array_fill_keys($chunk,true)));
                if ($posts) update_meta_cache('post',array_values($posts));
                foreach ($chunk as $id) {
                    $pid=$map[$id]??null;
                    $wc=$pid===null?'Нет связи':($pid===0?'Конфликт':'Без учёта');
                    if ($pid && get_post_meta($pid,'_manage_stock',true)==='yes') {
                        $qty=get_post_meta($pid,'_stock',true);
                        if (is_numeric($qty)) $wc=(float)$qty;
                    }
                    if (isset($stock[$id]) && is_float($wc)) {
                        $eligible[$id]=$pid;
                        $before[$id]=$wc;
                    }
                    if (!isset($stock[$id]) || !is_float($wc) || $wc!==(float)$stock[$id]) $diff[$id]=[$stock[$id]??'Нет строки',$wc];
                }
            }
            if (get_option('wc1csync_queue') || $cfg!==config()) throw new \RuntimeException('Настройки или очередь изменились. Повторите сверку.');
            $report=['time'=>$started,'count'=>count($stock),'rows'=>$diff,
                'signature'=>StockPull::signature(),'sku'=>!empty($cfg['sku']),'eligible'=>$eligible,
                'preview'=>bin2hex(random_bytes(12)),'quantities'=>array_intersect_key($stock,$eligible)];
            if (!update_option('wc1csync_compare',$report,false) && get_option('wc1csync_compare')!==$report)
                throw new \RuntimeException('Не удалось сохранить результат сверки.');
            if ($write) {
                if ($state['id']!==(StockPull::active()['id']??'')) throw new \RuntimeException('Повторите запуск после смены разрешения.');
                $message=StockPull::enqueue($state,$stock,$eligible,$before,$started);
                delete_option('wc1csync_compare_error');
                return $message;
            }
            delete_option('wc1csync_compare_error');
            if ($diff) Monitor::alert('odata');
            return 'Сверка завершена. Расхождений: '.count($diff).'. Каталог не изменён.';
        } catch (\Throwable $e) {
            $message=$e instanceof \RuntimeException?$e->getMessage():'Ошибка сверки. Проверьте JSON и настройки 1С.';
            update_option('wc1csync_compare_error',current_time('mysql').' · '.$message,false);
            Monitor::alert('odata');
            return 'Сверка не выполнена. '.$message;
        } finally {flock($fp,LOCK_UN); fclose($fp);}
    }
}
