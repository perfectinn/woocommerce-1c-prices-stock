<?php
declare(strict_types=1);
namespace WC1CSync;

defined('ABSPATH') || exit;

final class Queue {
    public const MAX = 134217728;
    public const ACTION = 'wc1csync_run';
    public static function dir(): string {
        $base = realpath(sys_get_temp_dir());
        if (!$base) throw new \RuntimeException('Недоступен временный каталог PHP.');
        $dir = $base.'/wc1csync-'.substr(hash_hmac('sha256',ABSPATH.'|'.get_current_blog_id(),wp_salt('auth')),0,32);
        if (!is_dir($dir) && !@mkdir($dir,0700) && !is_dir($dir)) throw new \RuntimeException('Не удалось создать временный каталог.');
        if (is_link($dir) || str_starts_with($dir.'/',rtrim((string)realpath(ABSPATH),'/').'/')) {
            throw new \RuntimeException('Настройте временный каталог вне WordPress.');
        }
        return $dir;
    }

    public static function locked(callable $fn) {
        $lock = fopen(self::dir().'/queue.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) throw new \RuntimeException('Очередь недоступна.');
        try {
            // Другой PHP-процесс мог принять следующий пакет, пока выполнялся текущий.
            wp_cache_delete('wc1csync_queue','options');
            wp_cache_delete('notoptions','options');
            return $fn();
        }
        finally { fclose($lock); }
    }

    public static function legacyFile(string $file): string {
        $dir = wp_get_upload_dir()['basedir'].'/1c-exchange/uploads/';
        if (!preg_match('/^(offers|prices|rests|stocks)[a-zA-Z0-9._-]*\.xml$/iD',$file)
            || is_link($dir.$file) || !is_readable($dir.$file)) {
            throw new \RuntimeException('Файл не найден. Дождитесь следующего обмена 1С или выберите XML вручную.');
        }
        return $dir.$file;
    }

    public static function job(array $cfg,string $name,bool $write,bool $replay,?string $id=null): array {
        return ['id'=>$id ?? bin2hex(random_bytes(16)),'replay'=>$replay,'file'=>sanitize_file_name($name),
            'cfg'=>$cfg,'write'=>$write,'sku'=>!empty($cfg['sku']),'started'=>time(),'offset'=>0,'types'=>[],
            'phase'=>'plan','parts'=>0,'part'=>0,'applied'=>0,'suggestions'=>[],'draft_names'=>[],
            'sample'=>[],'missing_ids'=>[],'fail_ids'=>[],
            'stats'=>array_fill_keys(['read','found','missing','ambiguous','skipped','valid_prices','valid_stock',
                'prices','stock','blocked','errors','zeroed','conflicts','drafts'],0)];
    }

    public static function enqueue(string $path,string $name,bool $manual=false, bool $replay=false): void {
        $cfg = config();
        if (!$manual && $cfg['source']==='off') return;
        $write = !$manual && $cfg['live'];
        $id = bin2hex(random_bytes(16));
        $copy = self::dir().'/'.$id.'.xml';
        $in = @fopen($path,'rb');
        if (!$in) throw new \RuntimeException('Не удалось открыть XML.');
        try {
            if (!flock($in,LOCK_SH)) throw new \RuntimeException('Файл занят.');
            $out = fopen($copy,'xb');
            if (!$out) throw new \RuntimeException('Не удалось сохранить копию XML.');
            try {
                $size = stream_copy_to_stream($in,$out,self::MAX+1);
                if (!$size || $size>self::MAX || $size!==fstat($in)['size']) {
                    throw new \RuntimeException('Файл пустой, повреждён или превышает 128 МБ.');
                }
            } finally { fclose($out); }
            $job=self::job($cfg,$name,$write,$replay,$id);
            self::locked(function() use ($job) {
                $queue = get_option('wc1csync_queue',[]);
                if (count($queue)>=16) throw new \RuntimeException('Очередь заполнена. Проверьте планировщик WooCommerce.');
                $queue[] = $job;
                if (!update_option('wc1csync_queue',$queue,false)) throw new \RuntimeException('Ошибка сохранения очереди.');
            });
        } catch (\Throwable $e) {
            @unlink($copy);
            throw $e;
        } finally { fclose($in); }
        self::schedule();
    }

    // Цены и остатки могут приходить двумя отдельными файлами одного обмена.
    private static function checkPreview(array $job): void {
        delete_option('wc1csync_checked');
        if (!empty($job['error']) || $job['stats']['errors']) {
            delete_option('wc1csync_proof');
            return;
        }
        $cfg = $job['cfg'];
        $proof = get_option('wc1csync_proof',[]);
        if (($proof['cfg'] ?? [])!==$cfg || ($proof['expires'] ?? 0)<time()) {
            $proof = ['cfg'=>$cfg,'expires'=>time()+7200,'prices'=>false,'stock'=>false];
        }
        if ($job['counts']['with_price']) $proof['prices'] = $job['stats']['valid_prices']>0;
        if ($job['counts']['with_stock'] || $job['counts']['other_warehouse']) $proof['stock'] = $job['stats']['valid_stock']>0;
        $canCreate=!empty($cfg['drafts']) && !empty($job['stats']['drafts']) && !$job['stats']['found'];
        $verified=($cfg['type']==='' || $proof['prices']) && (!$cfg['stock'] || $proof['stock']);
        update_option('wc1csync_proof',$proof,false);
        if (($cfg['type']!=='' || $cfg['stock']) && ($verified || $canCreate)) {
            update_option('wc1csync_checked',$cfg,false);
        }
    }

    // During setup, recheck the same input after a price or warehouse is chosen.
    // Keep at most one recent sample per data kind, outside the WordPress directory.
    public static function discard(string $id): void {
        if (preg_match('/^[a-f0-9]{32}$/D',$id)) @unlink(self::dir().'/'.$id.'.sample');
    }

    public static function clearSamples(): void {
        foreach (array_unique(array_column(get_option('wc1csync_samples',[]),'id')) as $id) self::discard($id);
        delete_option('wc1csync_samples');
    }

    private static function remember(array $job,string $base): void {
        $scope = $job['cfg']['source'];
        if (!empty($job['replay']) || $job['cfg']['live'] || $scope!=='direct' || !empty($job['error']) || $job['stats']['errors']) return;
        $samples = get_option('wc1csync_samples',[]);
        $keys = [];
        if ($job['counts']['with_price']) $keys[]='price';
        if ($job['counts']['with_stock'] || $job['counts']['other_warehouse']) $keys[]='stock';
        if (!$keys || !is_file($base.'.xml')) return;
        $expires = $job['started'] + 7200;
        if (!as_schedule_single_action($expires,'wc1csync_discard',[$job['id']],'wc1csync')) return;
        if (!@rename($base.'.xml',$base.'.sample')) return;
        $old = array_column($samples,'id');
        foreach ($keys as $key) {
            $samples[$key] = ['id'=>$job['id'],'file'=>$job['file'],'expires'=>$expires];
        }
        update_option('wc1csync_samples',$samples,false);
        foreach (array_diff($old,array_column($samples,'id')) as $id) self::discard($id);
    }

    public static function recheck(array $cfg): bool {
        if ($cfg['source']==='legacy') {
            $file = Compatibility::lastFile();
            if (!$file) return false;
            try { $path = self::legacyFile($file); }
            catch (\RuntimeException $e) { return false; }
            self::enqueue($path,$file,true);
            return true;
        }
        if ($cfg['source']!=='direct') return false;
        $samples = get_option('wc1csync_samples',[]);
        $input = [];
        foreach (['price'=>$cfg['type']!=='','stock'=>$cfg['stock']] as $key=>$needed) {
            if (!$needed) continue;
            $sample = $samples[$key] ?? null;
            if (!$sample || $sample['expires']<=time() || !preg_match('/^[a-f0-9]{32}$/D',$sample['id'])) return false;
            $path = self::dir().'/'.$sample['id'].'.sample';
            if (!is_file($path)) return false;
            $input[$path]=$sample['file'];
        }
        foreach ($input as $path=>$name) self::enqueue($path,$name,true,true);
        return (bool)$input;
    }

    public static function schedule(): void {
        if (!as_enqueue_async_action(self::ACTION,[],'wc1csync')) {
            throw new \RuntimeException('Проверьте запланированные действия WooCommerce.');
        }
    }

    private static function checkpoint(array $job): void {
        self::locked(static function() use ($job) {
            $queue=get_option('wc1csync_queue',[]);
            if (($queue[0]['id'] ?? '')!==$job['id']) throw new \RuntimeException('Задание отменено.');
            $queue[0]=$job;
            $queue[0]['touched']=time();
            if (!update_option('wc1csync_queue',$queue,false) && get_option('wc1csync_queue')!==$queue) {
                throw new \RuntimeException('Не удалось сохранить прогресс обмена.');
            }
        });
    }

    public static function run(): void {
        $dir = self::dir();
        $guard = fopen($dir.'/run.lock','c');
        if (!$guard || !flock($guard,LOCK_EX|LOCK_NB)) return;
        try {
            $job = self::locked(fn()=>get_option('wc1csync_queue',[])[0] ?? null);
            if (!$job) return;
            $base = $dir.'/'.$job['id'];
            $done = false;
            $deadline = microtime(true)+12;
            try {
                if (!isset($job['phase'])) {
                    $job+=self::job($job['cfg'],$job['file'],$job['write'],false);
                    $job['stats']+=['drafts'=>0,'zeroed'=>0,'conflicts'=>0];
                    if ($job['offset']) throw new \RuntimeException('Обновление плагина во время обмена. Проверьте уже обработанные позиции и повторите выгрузку.');
                    unset($job['counts']);
                }
                Links::reset();
                if (!StockPull::valid($job)) throw new \RuntimeException('Настройки изменились. Запустите проверку повторно.');
                if (time()-$job['started']>7200) throw new \RuntimeException('Файл устарел. Нужна свежая выгрузка.');
                if ($job['write'] && $job['cfg']['source']==='direct' && legacy()) {
                    throw new \RuntimeException('Действует старый обмен. Выберите совместный режим.');
                }
                if ($job['phase']==='plan') {
                    if (!isset($job['counts'])) {
                        $parser = new CommerceML($job['cfg']['warehouse'],$job['sku'],$job['cfg']);
                        $fp = fopen($base.'.rows','wb');
                        try { $parser->prepare($base.'.xml',$job['cfg']['type'],$fp); }
                        finally { fclose($fp); }
                        $job['counts'] = $parser->counts;
                        $job['kind']=$parser->kind;
                        $job['duplicates']=$parser->conflicts;
                        $job['types'] = $parser->types;
                        $job['warehouses'] = $parser->warehouses;
                        unset($parser);
                        if ($job['cfg']['live'] || $job['cfg']['source']!=='direct') @unlink($base.'.xml');
                    }
                    $fp = @fopen($base.'.rows','rb');
                    if (!$fp || fseek($fp,$job['offset'])!==0) throw new \RuntimeException('Данные очереди потеряны. Повторите выгрузку.');
                    try {
                        $map = Sync::lookup(!empty($job['cfg']['sku']));
                        if (!isset($job['coverage'])) $job['coverage']=Sync::coverage();
                        while (microtime(true)<$deadline) {
                            wp_cache_delete('wc1csync_config','options');
                            if (!StockPull::valid($job)) throw new \RuntimeException('Обмен остановлен после изменения настроек.');
                            $items = [];
                            while (count($items)<150 && ($line=fgets($fp))!==false) {
                                $items[] = json_decode($line,true,8,JSON_THROW_ON_ERROR);
                            }
                            Sync::batch($items,$job,$map);
                            $job['offset'] = ftell($fp);
                            if (feof($fp)) { $done = true; break; }
                            if (!$items) throw new \RuntimeException('Ошибка чтения очереди.');
                            if (function_exists('wp_cache_flush_runtime') && wp_cache_supports('flush_runtime')) wp_cache_flush_runtime();
                        }
                    } finally { fclose($fp); }
                    if ($done) {
                        $job['planned']=array_intersect_key($job['stats'],array_flip(['stock','prices','drafts']));
                        if ($job['write']) {
                            foreach ($job['planned'] as $key=>$count) $job['stats'][$key]=0;
                        }
                        if (isset($job['pull']) && ($job['stats']['valid_stock']!==$job['counts']['offers']
                            || $job['stats']['conflicts'] || $job['stats']['errors'])) {
                            throw new \RuntimeException('Изменились карточки или остатки после сверки OData. Запись отменена.');
                        }
                        Inventory::inspect($job,$base.'.rows');
                        Rules::check($job);
                        if ($job['write']) {
                            if ($job['stats']['errors']) throw new \RuntimeException('Ошибка предварительного расчёта. Каталог не изменён.');
                            $job['phase']='apply';
                            // Persist the validated plan before the first write, including for a worker restart.
                            self::checkpoint($job);
                            $done=false;
                        }
                    }
                }
                if ($job['phase']==='apply') {
                    Links::reset();
                    $map=Sync::lookup($job['sku']);
                    while ($job['part']<$job['parts'] && microtime(true)<$deadline) {
                        wp_cache_delete('wc1csync_config','options');
                        if (!StockPull::valid($job)) throw new \RuntimeException('Настройки изменились. Обработка остановлена.');
                        Journal::apply($job,$map);
                        self::checkpoint($job);
                        if (function_exists('wp_cache_flush_runtime') && wp_cache_supports('flush_runtime')) wp_cache_flush_runtime();
                    }
                    $done=$job['part']===$job['parts'];
                }
            } catch (\Throwable $e) {
                $job['error'] = $e instanceof \RuntimeException ? $e->getMessage() : 'Ошибка импорта. Проверьте журнал PHP.';
                $done = true;
            }
            $more = self::locked(function() use ($job,$done,$base) {
                $q = get_option('wc1csync_queue',[]);
                if (($q[0]['id'] ?? '')!==$job['id']) return (bool)$q;
                if ($done) {
                    array_shift($q);
                    if (isset($job['coverage'])) {
                        $left=$job['coverage']['left'];
                        $job['coverage']['covered']=$job['coverage']['total']-count($left);
                        $job['coverage']['examples']=array_slice(array_keys($left),0,8);
                        unset($job['coverage']['left']);
                    }
                    Journal::finish($job);
                    try { Inventory::record($job,$base.'.rows'); }
                    catch (\Throwable $e) { $job['inventory']='Не удалось обновить даты присутствия.'; }
                    unset($job['duplicates']);
                    $report = $job;
                    if ($job['write'] && ($job['phase'] ?? '')==='plan') {
                        $report['stats']['prices']=$report['stats']['stock']=$report['stats']['drafts']=0;
                    }
                    unset($report['offset'],$report['replay']);
                    $report['time'] = current_time('mysql');
                    $history = get_option('wc1csync_reports',[]);
                    array_unshift($history,$report);
                    update_option('wc1csync_reports',array_slice($history,0,8),false);
                    if (!empty($report['warehouses'])) update_option('wc1csync_warehouses',$report['warehouses'],false);
                    if (!empty($report['types'])) update_option('wc1csync_types',$report['types'],false);
                    if (!$job['write'] && !$job['cfg']['live'] && $job['cfg']===config()) {
                        self::checkPreview($job);
                        self::remember($job,$base);
                    }
                    try { Monitor::record($report); }
                    catch (\Throwable $e) { update_option('wc1csync_warning','Не удалось записать статус уведомлений.',false); }
                    @unlink($base.'.xml');
                    @unlink($base.'.rows');
                } else {
                    $job['touched']=time();
                    $q[0] = $job;
                }
                update_option('wc1csync_queue',$q,false);
                return (bool)$q;
            });
        } finally { fclose($guard); }
        if ($more) self::schedule();
    }
}
