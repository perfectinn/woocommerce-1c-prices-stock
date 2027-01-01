<?php
declare(strict_types=1);
namespace WC1CSync;
defined('ABSPATH') || exit;

/** A plan is immutable once the guard passes. Keep three undo records outside autoload. */
final class Journal {
    private const HISTORY='wc1csync_history';
    public static function history(): array { return get_option(self::HISTORY,[]); }

    private static function key(string $id,int $part): string {
        return 'wc1csync_changes_'.$id.'_'.$part;
    }

    public static function stage(array &$job,array $rows): void {
        if (!$rows || !$job['write']) return;
        $key=self::key($job['id'],$job['parts']);
        if (!update_option($key,$rows,false) && get_option($key)!==$rows) {
            throw new \RuntimeException('Не удалось сохранить план изменений. Запись остановлена.');
        }
        ++$job['parts'];
    }

    public static function drop(array $batch): void {
        for ($i=0;$i<$batch['parts'];++$i) delete_option(self::key($batch['id'],$i));
    }

    public static function finish(array $job): void {
        if (!empty($job['undo'])) {
            if (empty($job['error']) && !$job['stats']['errors']) {
                $history=self::history();
                if (($history[0]['id'] ?? '')===$job['undo']) {
                    $done=array_shift($history);
                    if (update_option(self::HISTORY,$history,false)) self::drop($done);
                }
            }
            return;
        }
        if (empty($job['parts'])) return;
        if (empty($job['applied'])) {
            self::drop($job);
            return;
        }
        $history=self::history();
        if (($history[0]['id'] ?? '')===$job['id']) return;
        array_unshift($history,['id'=>$job['id'],'parts'=>$job['parts'],'time'=>current_time('mysql'),
            'file'=>$job['file'],'items'=>$job['applied'],'sku'=>!empty($job['cfg']['sku'])]);
        if (update_option(self::HISTORY,array_slice($history,0,3),false)) {
            foreach (array_slice($history,3) as $expired) self::drop($expired);
        }
    }

    public static function request(string $id): string {
        Queue::locked(static function() use ($id) {
            $batch=self::history()[0] ?? null;
            $cfg=config();
            if (StockPull::active()) throw new \RuntimeException('Сначала выключите запись OData.');
            if (!$batch || $batch['id']!==$id || $cfg['live'] || get_option('wc1csync_queue') ||
                !current_user_can('manage_woocommerce') || empty($_POST['accept'])) {
                throw new \RuntimeException('Остановите запись, дождитесь завершения очереди и подтвердите откат последней записи.');
            }
            $job=Queue::job($cfg,'Откат · '.$batch['file'],true,false);
            $job['undo']=$id;
            $job['sku']=$batch['sku'];
            $job['parts']=$batch['parts'];
            $job['phase']='apply';
            delete_option('wc1csync_checked');
            delete_option('wc1csync_proof');
            if (!update_option('wc1csync_queue',[$job],false)) throw new \RuntimeException('Не удалось запланировать откат.');
        });
        Queue::schedule();
        return 'Откат поставлен в очередь. Результаты появятся в отчёте.';
    }

    public static function state($p): array {
        return [
            'price'=>[(string)$p->get_regular_price('edit'),(string)$p->get_sale_price('edit')],
            'stock'=>[$p->get_manage_stock('edit'),$p->get_stock_quantity('edit'),$p->get_stock_status('edit'),$p->get_backorders('edit')],
        ];
    }

    private static function restore($p,array $entry,array &$stats): bool {
        $current=self::state($p);
        $changed=false;
        foreach ($entry['after'] as $field=>$expected) {
            if ($current[$field]!==$expected) {
                ++$stats['conflicts'];
                continue;
            }
            $old=$entry['before'][$field];
            if ($field==='price') {
                $p->set_regular_price($old[0]);
            } else {
                $p->set_manage_stock($old[0]);
                $p->set_stock_quantity($old[1]);
                $p->set_stock_status($old[2]);
            }
            $changed=true;
        }
        if (!$changed) return false;
        if (!$p->save()) throw new \RuntimeException('Ошибка отката.');
        foreach ($entry['after'] as $field=>$expected) {
            if ($current[$field]===$expected) ++$stats[$field==='price'?'prices':'stock'];
        }
        return true;
    }

    public static function apply(array &$job,array &$map): void {
        $undo=isset($job['undo']);
        $key=self::key($job['undo'] ?? $job['id'],$job['part']);
        $rows=get_option($key,null);
        if (!is_array($rows)) throw new \RuntimeException('Часть журнала недоступна. Обработка остановлена.');
        $stats=&$job['stats'];
        $parents=[];
        $saved=[];
        foreach ($rows as $entry) {
            $pid=$entry['pid'] ?? 0;
            try {
                if ($undo && !isset($entry['after'])) continue;
                if (isset($entry['after']) && !$undo) {
                    // A worker can be restarted after a successful chunk but before its checkpoint.
                    $saved[]=$entry;
                    ++$job['applied'];
                    continue;
                }
                if (isset($entry['draft'])) {
                    if (!$undo && Links::create($entry,$map)) ++$stats['drafts'];
                    else ++$stats['conflicts'];
                    continue;
                }
                $guid=$entry['guid'];
                if ($undo) ++$stats['read'];
                $p=wc_get_product($pid);
                if (!$p || !$p->is_type(['simple','variation']) || ($map[$guid] ?? null)!==$pid
                    || CommerceML::guid(Sync::identifier($pid,$job['sku']))!==$guid) {
                    ++$stats['conflicts'];
                    continue;
                }
                if ($undo) {
                    ++$stats['found'];
                    if (!self::restore($p,$entry,$stats)) continue;
                } else {
                    $before=self::state($p);
                    if (array_intersect_key($before,$entry['before'])!==$entry['before']) {
                        ++$stats['conflicts'];
                        continue;
                    }
                    if (isset($entry['price'])) $p->set_regular_price($entry['price']);
                    if (isset($entry['stock'])) {
                        $p->set_manage_stock(true);
                        $p->set_stock_quantity($entry['stock']);
                    }
                    if (!$p->save()) throw new \RuntimeException('Ошибка записи WooCommerce.');
                    if (isset($entry['price'])) ++$stats['prices'];
                    if (isset($entry['stock'])) ++$stats['stock'];
                    $entry['after']=array_intersect_key(self::state($p),$entry['before']);
                    $saved[]=$entry;
                    ++$job['applied'];
                }
                if ($p->get_parent_id()) $parents[$p->get_parent_id()]=true;
            } catch (\Throwable $e) {
                ++$stats['errors'];
                if (count($job['fail_ids'])<5) $job['fail_ids'][]=$pid;
            }
        }
        if (!$undo && !update_option($key,$saved,false) && get_option($key)!==$saved) {
            throw new \RuntimeException('Не удалось подтвердить запись журнала. Проверьте каталог.');
        }
        foreach (array_keys($parents) as $parent) {
            try { \WC_Product_Variable::sync($parent); }
            catch (\Throwable $e) { ++$stats['errors']; }
        }
        ++$job['part'];
    }
}
