<?php
/**
 * Plugin Name: Синхронизация с 1С
 * Plugin URI: https://github.com/perfectinn/woocommerce-1c-prices-stock
 * Description: Бесплатный плагин для синхронизации остатков и цен из 1С с WooCommerce. CommerceML, выбор складов, защита от обнуления, откат, черновики, заказы и уведомления Telegram.
 * Version: 1.4.1
 * Author: NikitaWebTeamLead
 * Author URI: https://t.me/NikitaWebTeamLead
 * Requires PHP: 8.1
 * Requires at least: 6.1
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 */
declare(strict_types=1);
namespace WC1CSync;

defined('ABSPATH') || exit;

require_once __DIR__.'/Compatibility.php';

// A second installation must never replace a specialised exchange handler.
if (defined(__NAMESPACE__.'\\FILE') || Compatibility::specialEdition()) {
    $message='Обнаружена другая сборка синхронизации. Перед переходом перенесите её настройки и отключите прежний обработчик.';
    register_activation_hook(__FILE__,static function() use ($message) { wp_die(esc_html($message)); });
    add_action('admin_notices',static function() use ($message) {
        echo '<div class="notice notice-error"><p>'.esc_html($message).'</p></div>';
    });
    return;
}
define(__NAMESPACE__.'\\FILE',__FILE__);
register_activation_hook(__FILE__,[Compatibility::class,'activate']);
require __DIR__.'/bootstrap.php';
