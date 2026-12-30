<?php
declare(strict_types=1);
namespace WC1CSync;
defined('ABSPATH') || exit;

final class Rules {
    private static function value(array $data,string $key,int $default,int $min,int $max,bool $fraction=false): float|int {
        $raw=$data[$key] ?? (string)$default;
        if (!is_scalar($raw)) throw new \RuntimeException('Проверьте числовые настройки.');
        $s=str_replace(',','.',trim((string)$raw));
        if (!preg_match($fraction ? '/^\d{1,10}(?:\.\d{1,4})?$/D' : '/^\d{1,10}$/D',$s) || $s<$min || $s>$max) {
            throw new \RuntimeException("Проверьте параметры. Допустимое значение от $min до $max.");
        }
        return $fraction ? (float)$s : (int)$s;
    }

    public static function read(array $cfg,array $data,array $warehouses): array {
        $cfg['markup']=self::value($data,'markup',0,0,1000,true);
        $cfg['floor']=self::value($data,'floor',0,0,999999999,true);
        $cfg['round']=self::value($data,'round',0,0,100000,true);
        $cfg['reserve']=self::value($data,'reserve',0,0,1000000);
        $cfg['threshold']=self::value($data,'threshold',50,1,100);
        $cfg['minimum']=self::value($data,'minimum',5,1,1000000);
        $cfg['drafts']=!empty($data['drafts']) && $cfg['source']==='direct' && empty($cfg['sku']);
        $mode=$cfg['stock'] ? ($data['scope'] ?? 'single') : 'single';
        if (!in_array($mode,['single','include','exclude'],true)) throw new \RuntimeException('Уточните способ подсчёта остатков.');
        $cfg['scope']=$mode;
        $cfg['stores']=[];
        if ($mode!=='single') {
            $cfg['warehouse']='';
            foreach ((array)($data['stores'] ?? []) as $id) {
                if (!is_string($id) || !isset($warehouses[$id])) throw new \RuntimeException('Склад отсутствует в выгрузке.');
                $cfg['stores'][]=$id;
            }
            $cfg['stores']=array_values(array_unique($cfg['stores']));
            if (!$cfg['stores'] || ($mode==='exclude' && count($cfg['stores'])===count($warehouses))) {
                throw new \RuntimeException('Выберите склады для расчёта. Нельзя исключить все склады.');
            }
        }
        return $cfg;
    }

    public static function price(float $source,array $cfg,int $precision): string {
        $price=max($source*(1+($cfg['markup'] ?? 0)/100),$cfg['floor'] ?? 0);
        $step=$cfg['round'] ?? 0;
        if ($step>0) $price=ceil(round($price/$step,8))*$step;
        $target=wc_format_decimal($price,$precision);
        if ((float)$target<($cfg['floor'] ?? 0)) $target=wc_format_decimal((float)$target+10**(-$precision),$precision);
        return $target;
    }

    public static function check(array $job): void {
        $s=$job['stats'];
        $n=$s['zeroed'] ?? 0;
        $all=$s['valid_stock'];
        if ($n>=($job['cfg']['minimum'] ?? 5) && $n*100>=$all*($job['cfg']['threshold'] ?? 50)) {
            throw new \RuntimeException("Защита от обнуления остановила файл. Остаток станет нулевым у $n из $all позиций с остатками. Каталог не изменён. Проверьте склады, резерв и выгрузку.");
        }
        if (($job['planned']['drafts'] ?? $s['drafts'] ?? 0)>100) throw new \RuntimeException('Больше 100 новых черновиков в одном файле. Разделите выгрузку или отключите создание карточек. Каталог не изменён.');
    }
}
