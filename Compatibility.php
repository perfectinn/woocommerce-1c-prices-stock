<?php
declare(strict_types=1);
namespace WC1CSync;
defined('ABSPATH') || exit;

/** Existing installations only. Keep the old storage keys and external hooks here. */
final class Compatibility {
    private const MIGRATED = 'wc1csync_migrated';
    private const PROFILE = 'wc1csync_previous_prefix';

    // Old releases used a vendor prefix. Read it from the installed plugin, never from a request.
    private static function installed(string $kind): ?array {
        $plugins=(array)get_option('active_plugins',[]);
        if (function_exists('is_multisite') && is_multisite()) {
            $plugins=array_merge($plugins,array_keys(get_site_option('active_sitewide_plugins',[])));
        }
        foreach ($plugins as $plugin) {
            $base=basename($plugin,'.php');
            if (preg_match('/^([a-z][a-z0-9]{1,23})-1c-'.$kind.'$/D',$base,$m)) {
                return ['prefix'=>$m[1],'file'=>$plugin];
            }
        }
        return null;
    }

    private static function profile(): string {
        if (!get_option(self::MIGRATED)) return '';
        $prefix=get_option(self::PROFILE,'');
        if (is_string($prefix) && preg_match('/^[a-z][a-z0-9]{1,23}$/D',$prefix)) return $prefix;

        // Upgrades from releases that only kept a boolean migration marker.
        global $wpdb;
        $suffix='prices_config';
        $names=$wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            '%'.$wpdb->esc_like($suffix)));
        $matches=[];
        foreach ($names as $name) {
            if (!preg_match('/^([a-z][a-z0-9]{1,23})prices_config$/D',$name,$m)) continue;
            $config=get_option($name);
            if (is_array($config) && isset($config['source'],$config['stock'],$config['type'],$config['live'])) $matches[]=$m[1];
        }
        if (count($matches)!==1) return '';
        update_option(self::PROFILE,$matches[0],false);
        return $matches[0];
    }

    public static function specialEdition(): bool {
        $module=self::installed('prices');
        return $module && get_option($module['prefix'].'prices_store_enabled')==='yes';
    }

    private static function stockPrefix(): string {
        $module=self::installed('stock-sync');
        return $module && defined(strtoupper($module['prefix']).'SS_VERSION') ? $module['prefix'] : '';
    }

    public static function stockModule(): bool {
        return self::stockPrefix()!=='';
    }

    public static function stockEnabled(): bool {
        $prefix=self::stockPrefix();
        return $prefix!=='' && !empty(get_option($prefix.'ss_settings',['enabled'=>1])['enabled']);
    }

    public static function lastFile(): string {
        $prefix=self::stockPrefix();
        return $prefix==='' ? '' : (string)(get_option($prefix.'ss_status',[])['last_file'] ?? '');
    }

    public static function listen(callable $receive): void {
        $prefix=self::stockPrefix();
        if ($prefix==='') return;
        add_action('update_option_'.$prefix.'ss_status',$receive,10,2);
        add_action('add_option_'.$prefix.'ss_status',$receive,10,2);
    }

    public static function guidKey(): string {
        $prefix=self::profile() ?: self::stockPrefix();
        return $prefix!=='' ? '_'.$prefix.'_guid' : '_wc1c_guid';
    }

    public static function confirmed(\WC_Order $order): bool {
        $prefix=self::profile();
        return $prefix!=='' && $order->get_meta('_'.$prefix.'prices_confirmed_at');
    }

    public static function login(?string $login): bool {
        $prefix=self::profile();
        return $prefix!=='' && $login===$prefix.'prices';
    }

    public static function route($path): bool {
        $prefix=self::profile();
        if ($prefix==='') return false;
        $url=wp_parse_url(home_url('/'.$prefix.'-prices-1c/'),PHP_URL_PATH);
        return ($_GET[$prefix.'ps'] ?? '')==='1' || ($path && untrailingslashit($path)===untrailingslashit($url));
    }

    public static function conflict(): bool {
        if (!self::installed('prices') && (!get_option(self::MIGRATED) || self::profile()!=='')) return false;
        add_action('admin_notices',static function() {
            echo '<div class="notice notice-error"><p>Проверьте предыдущую установку синхронизации с 1С. Обмен остановлен из-за второй активной версии или неполного переноса настроек. Обратитесь в поддержку.</p></div>';
        });
        return true;
    }

    public static function activate(bool $network): void {
        $module=self::installed('prices');
        if (!$module) return;
        $previous=$module['file'];
        $prefix=$module['prefix'];
        $namespace=strtoupper($prefix).'Prices\\';
        $header=get_plugin_data(WP_PLUGIN_DIR.'/'.$previous,false,false);
        if ($network || is_plugin_active_for_network($previous) || !is_plugin_active($previous)
            || $header['Author']!=='NikitaWebTeamLead' || !defined($namespace.'FILE')
            || plugin_basename(constant($namespace.'FILE'))!==$previous
            || !defined($namespace.'VERSION') || !in_array(constant($namespace.'VERSION'),['1.2.0','1.2.1'],true)
            || self::specialEdition() || get_option(self::MIGRATED) || get_option('wc1csync_config')) {
            wp_die('Обнаружена другая сборка или существующая настройка обмена. Автоматический перенос остановлен.');
        }
        $batch=get_option($prefix.'prices_sale_batch',[]);
        if (get_option($prefix.'prices_queue') || ($batch && empty($batch['done']))) {
            wp_die('Дождитесь обработки очереди и подтверждения выгрузки заказов. Затем повторите активацию.');
        }

        // Copy only persistent settings. Sessions, uploads and preview approvals expire.
        $copied=[];
        foreach (['password','auth_time','types','warehouses','reports','sales_config','sale_report','config'] as $name) {
            $value=get_option($prefix.'prices_'.$name,null);
            if ($value===null) continue;
            $key='wc1csync_'.$name;
            $added=add_option($key,$value,'',false);
            if ($added) $copied[]=$key;
            if (!$added || get_option($key)!==$value) {
                foreach ($copied as $option) delete_option($option);
                wp_die('Не удалось перенести настройки 1С. Прежняя версия осталась активной.');
            }
        }
        update_option(self::PROFILE,$prefix,false);
        if (get_option(self::PROFILE)!==$prefix || !add_option(self::MIGRATED,'yes','',false)) {
            foreach ($copied as $option) delete_option($option);
            wp_die('Не удалось завершить перенос. Прежняя версия осталась активной.');
        }
        // The previous deactivation hook deletes its configuration. Keep it for rollback.
        add_action('activated_plugin',static function($plugin) use ($previous) {
            if ($plugin===plugin_basename(FILE)) deactivate_plugins($previous,true,false);
        },1);
    }
}
