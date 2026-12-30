<?php
declare(strict_types=1);
namespace WC1CSync;
defined('ABSPATH') || exit;

/** Secondary identifiers only suggest links. They never select a target for a write. */
final class Links {
    private static ?array $index=null;

    public static function reset(): void { self::$index=null; }

    private static function lookup(): array {
        if (self::$index!==null) return self::$index;
        global $wpdb;
        $rows=$wpdb->get_results("SELECT m.post_id,m.meta_key,m.meta_value FROM {$wpdb->postmeta} m
          INNER JOIN {$wpdb->posts} p ON p.ID=m.post_id
          WHERE m.meta_key IN ('_sku','_global_unique_id','_barcode','_ean','_gtin')
          AND p.post_type IN ('product','product_variation') AND p.post_status NOT IN ('trash','auto-draft')
          AND TRIM(m.meta_value)<>''",ARRAY_N);
        if ($wpdb->last_error) throw new \RuntimeException('Не удалось проверить артикулы и штрихкоды.');
        $index=[];
        foreach ($rows as [$pid,$key,$value]) {
            $k=($key==='_sku'?'sku:':'barcode:').CommerceML::guid($value);
            $index[$k]=isset($index[$k]) && $index[$k]!== (int)$pid ? 0 : (int)$pid;
        }
        return self::$index=$index;
    }

    private static function candidate(array $meta): ?array {
        if ($meta['unsafe']) return [0,'конфликт'];
        $pid=null;
        $via=[];
        foreach (['sku'=>'артикул','barcode'=>'штрихкод'] as $field=>$label) {
            if ($meta[$field]==='') continue;
            $match=self::lookup()[$field.':'.CommerceML::guid($meta[$field])] ?? null;
            if ($match===null) continue;
            if (!$match || ($pid!==null && $match!==$pid)) return [0,'конфликт'];
            $pid=$match;
            $via[]=$label;
        }
        return $pid===null ? null : [$pid,implode(' + ',$via)];
    }

    public static function missing(array &$job,string $guid,array $meta): ?array {
        $match=self::candidate($meta);
        if ($match!==null) {
            [$pid,$via]=$match;
            $item=$pid ? wc_get_product($pid) : null;
            if (!$item || !$item->is_type(['simple','variation']) || Sync::identifier($pid,false)!==''
                || (str_contains($guid,'#') && !$item->is_type('variation'))) {
                ++$job['stats']['conflicts'];
            } elseif (count($job['suggestions'])<20) {
                $job['suggestions'][]=compact('guid','pid','via','meta');
            }
            return null;
        }
        if (empty($job['cfg']['drafts']) || ($meta['barcode']!=='' && !preg_match('/^\d{8,14}$/D',$meta['barcode'])) || str_contains($guid,'#') || $meta['name']==='' ||
            $guid!==sanitize_text_field($guid) || $meta['sku']!==sanitize_text_field($meta['sku'])) return null;
        ++$job['stats']['drafts'];
        if (count($job['draft_names'])<8) $job['draft_names'][]=$meta['name'];
        return ['draft'=>$meta,'guid'=>$guid];
    }

    public static function confirm(string $id,int $index): string {
        return Queue::locked(static function() use ($id,$index) {
            $last=get_option('wc1csync_reports',[])[0] ?? [];
            $link=$last['suggestions'][$index] ?? null;
            $cfg=config();
            if (!$link || !empty($last['error']) || $id!==($last['id'] ?? '') || $cfg['source']!=='direct' || $cfg['live'] || !empty($cfg['sku'])
                || get_option('wc1csync_queue') || !current_user_can('edit_post',$link['pid'])) {
                throw new \RuntimeException('Остановите запись и повторите проверку файла.');
            }
            $pid=$link['pid'];
            $guid=$link['guid'];
            self::reset();
            $p=wc_get_product($pid);
            if (!$p || (self::candidate($link['meta'])[0] ?? null)!==$pid || isset(Sync::lookup()[$guid])
                || Sync::identifier($pid,false)!=='' || $guid!==sanitize_text_field($guid)
                || !$p->is_type(['simple','variation']) || (str_contains($guid,'#') && !$p->is_type('variation'))) {
                throw new \RuntimeException('Связь изменилась или неоднозначна. Проверьте карточку товара.');
            }
            $p->update_meta_data(Compatibility::guidKey(),$guid);
            $p->save_meta_data();
            if (Sync::identifier($pid,false)!==$guid) throw new \RuntimeException('Не удалось сохранить связь.');
            delete_option('wc1csync_checked');
            delete_option('wc1csync_proof');
            return 'Связь сохранена. Проверьте XML повторно перед запуском.';
        });
    }

    public static function create(array $entry,array &$map): int {
        $guid=$entry['guid'];
        $m=$entry['draft'];
        if (isset($map[$guid]) || self::candidate($m)!==null || ($m['sku']!=='' && wc_get_product_id_by_sku($m['sku']))) return 0;
        $name=sanitize_text_field($m['name']);
        if ($name==='') return 0;
        $p=new \WC_Product_Simple();
        $p->set_status('draft');
        $p->set_name($name);
        $p->set_stock_status('outofstock');
        if ($m['sku']!=='') $p->set_sku($m['sku']);
        if ($m['barcode']!=='' && preg_match('/^\d{8,14}$/D',$m['barcode'])) {
            if (method_exists($p,'set_global_unique_id')) $p->set_global_unique_id($m['barcode']);
            else $p->update_meta_data('_barcode',$m['barcode']);
        }
        $p->update_meta_data(Compatibility::guidKey(),$guid);
        $p->update_meta_data('_wc1csync_created','yes');
        $id=(int)$p->save();
        if (!$id) throw new \RuntimeException('Не удалось создать черновик.');
        $map[$guid]=$id;
        foreach (['sku','barcode'] as $field) {
            if ($m[$field]!=='') self::$index[$field.':'.CommerceML::guid($m[$field])]=$id;
        }
        return $id;
    }
}
