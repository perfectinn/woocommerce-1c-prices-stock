<?php
declare(strict_types=1);
namespace WC1CSync;

defined('ABSPATH') || exit;

final class Sync {
    // Один идентификатор на карточку, одна карточка на идентификатор.
    public static function lookup(bool $sku=false): array {
        global $wpdb;
        $guidKey = Compatibility::guidKey();
        $key = $sku ? "m.meta_key='_sku'" : "(m.meta_key='$guidKey' OR (m.meta_key='_id_1c' AND NOT EXISTS
                (SELECT 1 FROM {$wpdb->postmeta} x WHERE x.post_id=m.post_id AND x.meta_key='$guidKey' AND TRIM(x.meta_value)<>'')))";
        $sql = "SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m
            INNER JOIN {$wpdb->posts} p ON p.ID=m.post_id
            WHERE $key
            AND p.post_type IN ('product','product_variation') AND p.post_status IN ('publish','draft','private')
            AND TRIM(m.meta_value)<>''";
        $rows = $wpdb->get_results($sql,ARRAY_N);
        if ($wpdb->last_error) throw new \RuntimeException('Ошибка поиска GUID в базе WordPress.');
        $map = $first = [];
        foreach ($rows as [$pid,$value]) {
            $id = CommerceML::guid($value);
            if ($id==='') continue;
            $first[$pid] ??= $id;
            if ($first[$pid]!==$id) {
                $map[$first[$pid]]=$map[$id]=0;
                continue;
            }
            $map[$id] = isset($map[$id]) && $map[$id] !== (int)$pid ? 0 : (int)$pid;
        }
        return $map;
    }

    public static function identifier(int $pid,bool $sku): string {
        if ($sku) return trim((string)get_post_meta($pid,'_sku',true));
        $id=trim((string)get_post_meta($pid,Compatibility::guidKey(),true));
        return $id!=='' ? $id : trim((string)get_post_meta($pid,'_id_1c',true));
    }

    public static function coverage(): array {
        global $wpdb;
        $ids=$wpdb->get_col("SELECT v.ID FROM {$wpdb->posts} v
            JOIN {$wpdb->posts} p ON p.ID=v.post_parent AND p.post_type='product'
            WHERE v.post_type='product_variation' AND v.post_status='publish' AND p.post_status='publish'");
        if ($wpdb->last_error) throw new \RuntimeException('Ошибка проверки вариаций.');
        return ['total'=>count($ids),'left'=>array_fill_keys($ids,true),'available'=>0,'base'=>0,'conflicts'=>[]];
    }

    private static function currency(string $v): string {
        $v = strtoupper(trim($v));
        return in_array($v,['руб','руб.','РУБ','РУБ.','Руб','Руб.','RUR','643','₽'],true) ? 'RUB' : $v;
    }

    public static function batch(array $items, array &$job, array $map): void {
        if (!$items) return;
        $rows = [];
        $stats = &$job['stats'];
        $cfg = $job['cfg'];
        $store = get_option('woocommerce_currency');
        $decimals = wc_get_price_decimals();
        $fallback = $job['types'][$cfg['type']]['currency'] ?? '';
        foreach ($items as $item) {
            [$guid,$qty,$price]=$item;
            ++$stats['read'];
            $pid = $map[$guid] ?? null;
            if ($pid===null) {
                ++$stats['missing'];
                if (isset($job['duplicates'][$guid])) {
                    ++$stats['conflicts'];
                } elseif (isset($item[3])) {
                    $draft=Links::missing($job,$guid,$item[3]);
                    if ($draft) $rows[]=$draft;
                }
                if (isset($job['coverage'])) {
                    if ($qty>0) ++$job['coverage']['available'];
                    if (empty($cfg['sku']) && str_contains($guid,'#') && isset($map[explode('#',$guid,2)[0]])) ++$job['coverage']['base'];
                }
                if (count($job['missing_ids'])<5) $job['missing_ids'][] = $guid;
                continue;
            }
            if (!$pid) {
                if (isset($job['coverage']) && count($job['coverage']['conflicts'])<8) $job['coverage']['conflicts'][]=$guid;
                ++$stats['ambiguous'];
                continue;
            }
            try {
                $p = wc_get_product($pid);
                $effective = self::identifier((int)$pid,!empty($cfg['sku']));
                if (CommerceML::guid($effective)!==$guid) {
                    ++$stats['ambiguous'];
                    continue;
                }
                if (!$p || !$p->is_type(['simple','variation'])) {
                    ++$stats['skipped'];
                    continue;
                }
                ++$stats['found'];
                unset($job['coverage']['left'][$pid]);
                $regular = $p->get_regular_price('edit');
                $sale = $p->get_sale_price('edit');
                $oldQty = $p->get_stock_quantity('edit');
                if (isset($job['pull']) && ($pid!==$item[4] || $p->get_manage_stock('edit')!==true
                    || $oldQty===null || (float)$oldQty!==(float)$item[5])) {
                    ++$stats['conflicts'];
                    continue;
                }
                $changePrice = $changeStock = false;
                if ($price && $cfg['type']!=='') {
                    [$n,$currency] = $price;
                    $target = Rules::price((float)$n,$cfg,$decimals);
                    $currency = self::currency($currency ?: $fallback);
                    if ($currency!==$store || (float)$target<=0 ||
                        ($sale!=='' && (float)$sale>=(float)$target)) {
                        ++$stats['blocked'];
                    } else {
                        ++$stats['valid_prices'];
                        $changePrice = $regular==='' || (float)$regular!==(float)$target;
                    }
                }
                if ($cfg['stock'] && $qty!==null) {
                    ++$stats['valid_stock'];
                    if ($qty===0 && ($oldQty>0 || ($oldQty===null && $p->is_in_stock()))) ++$stats['zeroed'];
                    $changeStock = $p->get_manage_stock('edit')!==true || $oldQty===null || (float)$oldQty!==(float)$qty;
                }
                if (!$changeStock && !$changePrice) continue;
                $sample = [$pid,$p->get_name('edit'),$changePrice ? [($regular===''?'—':$regular),$target] : null,
                    $changeStock ? [$oldQty ?? '—',$qty] : null, $sale];
                $entry=['pid'=>$pid,'guid'=>$guid];
                if ($changePrice) $entry['price']=$target;
                if ($changeStock) $entry['stock']=$qty;
                $entry['before']=array_intersect_key(Journal::state($p),$entry);
                $rows[]=$entry;
                if ($changePrice) ++$stats['prices'];
                if ($changeStock) ++$stats['stock'];
                if (count($job['sample'])<12) $job['sample'][] = $sample;
            } catch (\Throwable $e) {
                ++$stats['errors'];
                if (count($job['fail_ids'])<5) $job['fail_ids'][] = $pid;
            }
        }
        Journal::stage($job,$rows);
    }
}
