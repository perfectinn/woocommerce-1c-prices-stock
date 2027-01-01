<?php
declare(strict_types=1);
namespace WC1CSync;
defined('ABSPATH') || exit;

final class Monitor {
    private const WATCH='wc1csync_watch';
    private const SEND='wc1csync_notify';
    private const EVENTS=[
        'inventory'=>'В полном файле нет части ожидаемых остатков. Откройте Инструменты → Контроль полноты.',
        'odata'=>'Расхождения или ошибка сверки OData. Откройте Инструменты → Сверка с 1С.',
        'test'=>'Проверка уведомлений. Бот подключён.',
        'idle'=>'Давно не было успешного обмена. Проверьте расписание 1С и очередь WooCommerce.',
        'orders'=>'Ошибка при выгрузке заказов. Проверьте связи товаров и отчёт.',
        'catalog'=>'Не удалось обработать файл полностью. Проверьте отчёт и защиту от обнуления.',
        'transport'=>'Ошибка при передаче файла 1С. Проверьте журнал обмена.',
        'queue'=>'Очередь не продвигается. Проверьте запланированные действия WooCommerce.',
    ];

    public static function init(): void {
        add_action(self::WATCH,[self::class,'watch']);
        add_action(self::SEND,[self::class,'send']);
        $sale=static function($old,$report) {
            if (!empty($report['errors'])) self::alert('orders');
        };
        add_action('add_option_wc1csync_sale_report',$sale,10,2);
        add_action('update_option_wc1csync_sale_report',$sale,10,2);
    }

    public static function clear(): void {
        wp_clear_scheduled_hook(self::WATCH);
        foreach (array_keys(self::EVENTS) as $event) {
            wp_clear_scheduled_hook(self::SEND,[$event]);
            delete_transient('wc1csync_sent_'.$event);
        }
        delete_option('wc1csync_telegram');
        delete_option('wc1csync_delivery');
    }

    private static function key(): string {
        return hash('sha256','wc1csync|'.get_current_blog_id().'|'.wp_salt('auth'),true);
    }

    private static function token(array $settings): string {
        if (defined('WC1CSYNC_BOT_TOKEN')) return (string)WC1CSYNC_BOT_TOKEN;
        if (empty($settings['secret']) || !function_exists('sodium_crypto_secretbox_open')) return '';
        $raw=base64_decode($settings['secret'],true);
        if (!$raw || strlen($raw)<41) return '';
        return (string)sodium_crypto_secretbox_open(substr($raw,24),substr($raw,0,24),self::key());
    }

    public static function save(array $data): string {
        $settings=get_option('wc1csync_telegram',[]);
        $chat=trim((string)($data['chat'] ?? ''));
        $hours=(int)($data['hours'] ?? 0);
        if (!preg_match('/^(?:-?[1-9]\d{0,18}|@[a-zA-Z0-9_]{5,32})$/D',$chat) || $hours<1 || $hours>168 || empty($data['consent'])) {
            throw new \RuntimeException('Укажите ID чата, интервал от 1 до 168 часов и подтвердите отправку.');
        }
        $token=trim((string)($data['token'] ?? ''));
        if (defined('WC1CSYNC_BOT_TOKEN')) unset($settings['secret']);
        elseif ($token!=='') {
            if (!is_ssl() && wp_get_environment_type()!=='local') throw new \RuntimeException('Откройте настройки через HTTPS.');
            if (!function_exists('sodium_crypto_secretbox')) throw new \RuntimeException('Включите Sodium или задайте WC1CSYNC_BOT_TOKEN в wp-config.php.');
            $nonce=random_bytes(24);
            $settings['secret']=base64_encode($nonce.sodium_crypto_secretbox($token,$nonce,self::key()));
        }
        if (!preg_match('/^\d{4,20}:[A-Za-z0-9_-]{20,100}$/D',self::token($settings))) {
            throw new \RuntimeException('Проверьте токен от BotFather.');
        }
        $settings['chat']=$chat;
        $settings['hours']=$hours;
        $settings['since']=time();
        if (!wp_next_scheduled(self::WATCH) && !wp_schedule_event(time()+300,'hourly',self::WATCH)) {
            throw new \RuntimeException('Проверьте работу WP-Cron.');
        }
        if (!update_option('wc1csync_telegram',$settings,false) && get_option('wc1csync_telegram')!==$settings) {
            throw new \RuntimeException('Не удалось сохранить уведомления.');
        }
        if (!self::send('test')) throw new \RuntimeException('Настройки сохранены, но тест не доставлен. Проверьте токен, доступ к Telegram и ID чата.');
        return 'Telegram подключён. Тестовое сообщение отправлено.';
    }

    public static function record(array $r): void {
        if (!$r['write']) return;
        $s=$r['stats'];
        if (!empty($r['error']) || $s['errors'] || !empty($s['conflicts'])) {
            self::alert('catalog');
            return;
        }
        if (isset($r['undo'])) return;
        if ($s['blocked'] || $s['ambiguous'] || !empty($r['counts']['invalid'])) self::alert('catalog');
        if (!$s['valid_prices'] && !$s['valid_stock'] && empty($s['drafts'])) {
            if (($r['cfg']['stock'] && !empty($r['counts']['with_stock'])) ||
                ($r['cfg']['type']!=='' && !empty($r['counts']['with_price']))) self::alert('catalog');
            return;
        }
        update_option('wc1csync_success',time(),false);
        delete_transient('wc1csync_sent_idle');

    }

    public static function alert(string $event): void {
        if (!get_option('wc1csync_telegram') || !isset(self::EVENTS[$event]) || get_transient('wc1csync_sent_'.$event)) return;
        if (!wp_next_scheduled(self::SEND,[$event])) wp_schedule_single_event(time()+1,self::SEND,[$event]);
    }

    public static function watch(): void {
        $settings=get_option('wc1csync_telegram');
        if (!$settings || !config()['live']) return;
        $last=max($settings['since'],(int)get_option('wc1csync_success'),(int)get_option('wc1csync_enabled_at'));
        if (time()-$last>=$settings['hours']*HOUR_IN_SECONDS) self::alert('idle');
        $job=get_option('wc1csync_queue',[])[0] ?? null;
        if ($job && time()-($job['touched'] ?? $job['started'])>1800) self::alert('queue');
    }

    public static function send(string $event): bool {
        $settings=get_option('wc1csync_telegram');
        if (!$settings || !isset(self::EVENTS[$event])) return false;
        if ($event==='idle' && (!config()['live'] || time()-max($settings['since'],(int)get_option('wc1csync_success'),
            (int)get_option('wc1csync_enabled_at'))<$settings['hours']*HOUR_IN_SECONDS)) return false;
        $ok=false;
        try {
            $token=self::token($settings);
            if ($token!=='') {
                $text=wp_parse_url(home_url(),PHP_URL_HOST).' · 1С · '.self::EVENTS[$event];
                $response=wp_remote_post('https://api.telegram.org/bot'.$token.'/sendMessage',[
                    'redirection'=>0,'timeout'=>8,'body'=>['chat_id'=>$settings['chat'],'text'=>$text],
                ]);
                $ok=!is_wp_error($response) && wp_remote_retrieve_response_code($response)===200
                    && (json_decode(wp_remote_retrieve_body($response),true)['ok'] ?? false)===true;
            }
        } catch (\Throwable $e) { /* Do not expose the request URL or token. */ }
        update_option('wc1csync_delivery',['time'=>time(),'ok'=>$ok],false);
        if ($ok) set_transient('wc1csync_sent_'.$event,1,($event==='idle'?24:1)*HOUR_IN_SECONDS);
        return $ok;
    }

    public static function checks(bool $connected): array {
        $checks=[
            'PHP '.PHP_VERSION=>version_compare(PHP_VERSION,'8.1','>='),
            'WooCommerce '.WC_VERSION=>version_compare(WC_VERSION,'8','>='),
            'XMLReader и DOM'=>class_exists('XMLReader') && class_exists('DOMElement'),
            'XMLWriter для заказов'=>class_exists('XMLWriter'),
            'HTTPS сайта'=>wp_parse_url(home_url(),PHP_URL_SCHEME)==='https',
            'Настройки подключения'=>$connected,
            'Получена авторизация 1С'=>legacy() ? (bool)Compatibility::lastFile() : (bool)get_option('wc1csync_auth_time'),
            'Планировщик WooCommerce'=>function_exists('as_enqueue_async_action') && function_exists('as_schedule_single_action'),
        ];
        try { $checks['Рабочая папка доступна для записи']=is_writable(Queue::dir()); }
        catch (\Throwable $e) { $checks['Рабочая папка доступна для записи']=false; }
        $job=get_option('wc1csync_queue',[])[0] ?? null;
        $checks['Нет зависших заданий']=!$job || time()-($job['touched'] ?? $job['started'])<1800;
        if (get_option('wc1csync_telegram')) {
            $checks['Проверка уведомлений по расписанию']=(bool)wp_next_scheduled(self::WATCH);
            $checks['Последняя отправка в Telegram']=!empty(get_option('wc1csync_delivery',[])['ok']);
        }
        return $checks;
    }
}
