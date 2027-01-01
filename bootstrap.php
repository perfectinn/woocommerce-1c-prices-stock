<?php
declare(strict_types=1);
namespace WC1CSync;
defined('ABSPATH') || exit;

const VERSION = '1.6.0';

foreach (['CommerceML','Inventory','StockPull','OData','Rules','Links','Journal','Monitor','Sync','Queue','Exchange','Orders','Admin'] as $module) require_once __DIR__.'/'.$module.'.php';

function config(): array {
    return array_replace(['source'=>'off','type'=>'','stock'=>false,'live'=>false,'warehouse'=>''],get_option('wc1csync_config',[]));
}

function legacy(): bool {
    return Compatibility::stockEnabled();
}

add_action('before_woocommerce_init',static function() {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables',FILE,true);
    }
});

add_action('plugins_loaded',static function() {
    if (Compatibility::conflict()) return;
    if (!class_exists('WooCommerce') || !class_exists('XMLReader') || !class_exists('DOMElement')) {
        add_action('admin_notices',static function(){
            echo '<div class="notice notice-error"><p>Для обмена с 1С включите WooCommerce, XMLReader и DOM.</p></div>';
        });
        return;
    }
    Monitor::init();
    add_action('wc1csync_compare_run',[OData::class,'tick']);
    add_action('parse_request',[Exchange::class,'route'],0);
    add_action('wc1csync_discard',[Queue::class,'discard']);
    add_action(Queue::ACTION,[Queue::class,'run']);
    // Событие после завершения ImportRunner версии 1.0.0. Цены обрабатываем отдельно от остатков.
    $receive = static function($old,$new) {
        if (!legacy() || config()['source']!=='legacy') return;
        if (!empty($new['last_errors'])) {
            update_option('wc1csync_warning','Старый модуль сообщил об ошибках. Импорт цен для этого пакета пропущен.',false);
            return;
        }
        try {
            $file = (string)($new['last_file'] ?? '');
            Queue::enqueue(Queue::legacyFile($file),$file);
            delete_option('wc1csync_warning');
        } catch (\Throwable $e) {
            update_option('wc1csync_warning','Не удалось принять файл от старого модуля. Проверьте очередь и каталог обмена.',false);
        }
    };
    Compatibility::listen($receive);
    if (is_admin()) Admin::init();
},25);

register_deactivation_hook(FILE,static function() {
    wp_clear_scheduled_hook('wc1csync_compare_run');
    delete_option(StockPull::KEY);
    delete_option(Inventory::KEY);
    delete_option(Inventory::SAMPLE);
    delete_option('wc1csync_compare');
    delete_option('wc1csync_compare_error');
    Monitor::clear();
    delete_option('wc1csync_enabled_at');
    delete_option('wc1csync_success');
    delete_option('wc1csync_checked');
    delete_option('wc1csync_proof');
    delete_option('wc1csync_config');
    Orders::disable();
    delete_option('wc1csync_password');
    delete_option('wc1csync_auth_time');
    delete_option('wc1csync_samples');
    if (function_exists('as_unschedule_all_actions')) as_unschedule_all_actions(Queue::ACTION);
    try {
        Queue::locked(static function() {
            foreach (get_option('wc1csync_queue',[]) as $pending) {
                if (isset($pending['parts']) && !isset($pending['undo'])) Journal::finish($pending);
            }
            delete_option('wc1csync_queue');
            foreach (glob(Queue::dir().'/*') ?: [] as $path) {
                if (!str_ends_with($path,'.lock')) @unlink($path);
            }
        });
    } catch (\Throwable $e) { delete_option('wc1csync_queue'); }
});
