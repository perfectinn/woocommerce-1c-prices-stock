<?php
declare(strict_types=1);
namespace WC1CSync;
defined('ABSPATH') || exit;

final class Inventory {
    const KEY='wc1csync_inventory';
    const SAMPLE='wc1csync_snapshot';
    const LIMIT=50000;

    public static function scope(array $cfg): array {
        return [$cfg['source'],!empty($cfg['sku']),$cfg['warehouse']??'', $cfg['scope']??'single',$cfg['stores']??[],(int)($cfg['reserve']??0)];
    }

    // Only usable stock rows belong to the stock reference. Prices can arrive separately.
    public static function inspect(array &$job,string $path): void {
        $ref=get_option(self::KEY,[]);
        $scope=self::scope($job['cfg']);
        if (!$job['cfg']['stock'] || $scope[0]!=='direct') return;
        $same=$ref && $ref['scope']===$scope && $ref['file']===$job['file'];
        if ($ref && $ref['scope']!==$scope) {
            $job['inventory']='Настройки склада или идентификаторов изменились. Подтвердите новый эталон.';
            if ($job['write'] && $job['counts']['with_stock']) throw new \RuntimeException($job['inventory']);
        }
        $kind=$job['kind']??'unknown';
        $full=$kind==='full' || ($same && $kind==='unknown' && $ref['unmarked']);
        if (!$job['counts']['with_stock'] && !$same) return;
        if ($job['write'] && !$ref) return;
        if ($kind==='partial' && !$same) return;
        if ($job['write'] && !$same) {
            $job['inventory']='Другое имя файла. Эталон не применяется.';
            return;
        }
        $fp=fopen($path,'rb');
        if (!$fp) throw new \RuntimeException('Не удалось проверить состав выгрузки.');
        $ids=[];
        try {
            while (($line=fgets($fp))!==false) {
                [$id,$qty]=json_decode($line,true,8,JSON_THROW_ON_ERROR);
                if ($qty===null) continue;
                $ids[$id]=true;
                if (count($ids)>self::LIMIT) {
                    if ($same) throw new \RuntimeException('Превышен лимит контроля состава в 50 000 позиций.');
                    $job['inventory']='Для эталона доступно до 50 000 позиций.';
                    return;
                }
            }
            if (!feof($fp)) throw new \RuntimeException('Не удалось прочитать весь пакет.');
        } finally {fclose($fp);}
        if (!$job['write'] && !$job['cfg']['live'] && $kind!=='partial' && $ids
            && preg_match('/^(offers|rests|stocks|prices|import)[a-zA-Z0-9._-]{0,100}\.xml$/iD',$job['file'])
            && !$job['counts']['invalid'] && !$job['stats']['errors'] && $job['stats']['valid_stock']) {
            update_option(self::SAMPLE,['scope'=>$scope,'file'=>$job['file'],'kind'=>$kind,
                'id'=>$job['id'],'time'=>time(),'ids'=>array_keys($ids)],false);
        }
        if (!$same) return;
        if (!$full) {
            $job['inventory']=$kind==='partial'?'Частичный обмен. Сравнение пропусков отключено.':'Нет признака полноты. Сравнение пропущено.';
            return;
        }
        $lost=array_diff_key($ref['seen'],$ids);
        $block=count($lost)*100>=count($ref['seen'])*$ref['limit'];
        $job['inventory']=sprintf('Нет в файле %d из %d. Порог остановки %d%%.',count($lost),count($ref['seen']),$ref['limit']);
        $ref['report']=['time'=>time(),'missing'=>array_keys($lost),'blocked'=>$block,'preview'=>!$job['write']];
        self::save($ref);
        if ($lost && $job['write']) Monitor::alert('inventory');
        if ($block) throw new \RuntimeException('Защита от неполной выгрузки. '.$job['inventory'].' Каталог не изменён.');
    }

    private static function save(array $ref): void {
        if (!update_option(self::KEY,$ref,false) && get_option(self::KEY)!==$ref)
            throw new \RuntimeException('Не удалось сохранить контрольный список.');
    }

    public static function record(array $job,string $path): void {
        if (isset($job['pull']) || !$job['write'] || !empty($job['error']) || !empty($job['undo']) || !empty($job['replay'])
            || !$job['cfg']['stock'] || $job['stats']['errors'] || $job['stats']['conflicts']) return;
        $ref=get_option(self::KEY,[]);
        if (!$ref || $ref['file']!==$job['file'] || $ref['scope']!==self::scope($job['cfg'])) return;
        $fp=@fopen($path,'rb');
        if (!$fp) return;
        $time=time();
        try {
            while (($line=fgets($fp))!==false) {
                [$id,$qty]=json_decode($line,true,8,JSON_THROW_ON_ERROR);
                if ($qty!==null && isset($ref['seen'][$id])) $ref['seen'][$id]=$time;
            }
        } finally {fclose($fp);}
        self::save($ref);
    }

    public static function configure(array $data): string {
        return Queue::locked(static function() use ($data) {
            if (get_option('wc1csync_queue') || config()['live']) throw new \RuntimeException('Остановите запись и дождитесь завершения очереди.');
            if ($data['task']==='inventory_off') {
                if (empty($data['remove'])) throw new \RuntimeException('Подтвердите удаление эталона.');
                delete_option(self::KEY);
                delete_option(self::SAMPLE);
                return 'Эталон и отчёт удалены.';
            }
            $s=get_option(self::SAMPLE,[]);
            $limit=filter_var($data['limit']??0,FILTER_VALIDATE_INT);
            if (!$s || $s['id']!==($data['sample']??'') || $s['time']<time()-7200 || $s['scope']!==self::scope(config())
                || ($s['kind']==='unknown' && empty($data['unmarked'])) || empty($data['accept']) || $limit<1 || $limit>100 || !$s['ids'])
                throw new \RuntimeException('Проверьте полный файл повторно и укажите порог от 1 до 100%.');
            self::save(['file'=>$s['file'],'scope'=>$s['scope'],'limit'=>$limit,'unmarked'=>!empty($data['unmarked']),
                'seen'=>array_fill_keys($s['ids'],0),'time'=>time()]);
            delete_option(self::SAMPLE);
            return 'Контроль полноты включён.';
        });
    }

    public static function csv(string $task): void {
        $list=$task==='pull_list';
        $odata=$task==='odata_csv' || $list;
        $ref=get_option(self::KEY,[]);
        $rows=$odata?get_option('wc1csync_compare',[])['rows']??[]:($ref['seen']??[]);
        if ($list) {
            $r=get_option('wc1csync_compare',[]);
            if (empty($r['eligible']) || $r['preview']!==($_POST['preview']??'')) throw new \RuntimeException('Обновите сверку.');
            $rows=$r['eligible'];
        }
        if ($task==='sample_csv') {
            $s=get_option(self::SAMPLE,[]);
            if (!$s || $s['time']<time()-7200 || ($s['id']??'')!==($_POST['sample']??'')) throw new \RuntimeException('Обновите страницу и повторите проверку.');
            $rows=array_fill_keys($s['ids'],0);
            $ref=[];
        }
        $missing=array_fill_keys($ref['report']['missing']??[],true);
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="'.($odata?'odata':'inventory').'.csv"');
        $out=fopen('php://output','wb');
        fwrite($out,"\xEF\xBB\xBF");
        fputcsv($out,$odata?['Идентификатор','1С',$list?'ID WooCommerce':'WooCommerce']:['Идентификатор','Последний успешный пакет','Нет в последней проверке'],';','"','');
        foreach ($rows as $id=>$v) {
            $safe=preg_match('/^[\s\p{C}]*[=+@-]/u',(string)$id)?"'".$id:(string)$id;
            if ($list) $v=[$r['quantities'][$id],$v];
            $line=$odata?[$safe,...$v]:[$safe,$v?wp_date('Y-m-d H:i:s',$v):'—',!isset($ref['report'])?'—':(isset($missing[$id])?'да':'нет')];
            fputcsv($out,$line,';','"','');
        }
        fclose($out);
        exit;
    }
}
