<?php
declare(strict_types=1);
namespace WC1CSync;
defined('ABSPATH') || exit;

final class Admin {
    public static function init(): void {
        require_once __DIR__.'/ReleaseNotice.php';
        ReleaseNotice::init();
        add_filter('plugin_action_links_'.plugin_basename(FILE),static function($links) {
            if (current_user_can('manage_options')) array_unshift($links,'<a href="'.esc_url(self::url()).'">Настроить</a>');
            $links[] = '<a href="https://t.me/NikitaWebTeamLead" target="_blank" rel="noopener noreferrer">Поддержка</a>';
            return $links;
        });
        add_action('wp_ajax_wc1csync_poll',static function(){
            check_ajax_referer('wc1csync_poll','nonce');
            if (!current_user_can('manage_options')) wp_send_json_error(null,403);
            wp_send_json_success(self::status());
        });
        add_action('admin_notices',static function(){
            if (!current_user_can('manage_options') || get_current_screen()->id!=='plugins' || config()['source']!=='off') return;
            echo '<div class="notice notice-info is-dismissible"><p><b>Синхронизация с 1С</b> · Настройте обмен ценами и остатками. <a href="'.esc_url(self::url()).'">Открыть мастер подключения</a></p></div>';
        });
        add_action('admin_menu',static function(){
            $page = add_submenu_page('woocommerce','Синхронизация с 1С','Синхронизация с 1С','manage_options','wc1csync',[self::class,'screen']);
            add_action('load-'.$page, static function() {
                wp_enqueue_style('wc1csync',plugins_url('admin.css',__FILE__),[],VERSION);
                wp_enqueue_script('wc1csync',plugins_url('admin.js',__FILE__),[],VERSION,true);
                wp_localize_script('wc1csync','wc1cSyncUI',['nonce'=>wp_create_nonce('wc1csync_poll')]);
            });
        },90);
        add_action('admin_post_wc1csync',[self::class,'post']);
        if (Compatibility::stockModule()) return;
        add_action('woocommerce_product_options_inventory_product_data',static function(){
            woocommerce_wp_text_input(['id'=>'_wc1c_guid','value'=>get_post_meta(get_the_ID(),Compatibility::guidKey(),true),'label'=>'GUID 1С','description'=>'При пустом поле используется _id_1c.']);
        });
        add_action('woocommerce_variation_options_pricing',static function($i,$data,$v) {
            woocommerce_wp_text_input(['id'=>'wc1csync_guid_'.$i,'name'=>"wc1csync_guid[$i]",'label'=>'GUID 1С с характеристикой',
                'value'=>get_post_meta($v->ID,Compatibility::guidKey(),true),'wrapper_class'=>'form-row form-row-full']);
        },20,3);
        add_action('woocommerce_admin_process_product_object',static fn($p)=>self::setGuid($p,$_POST['_wc1c_guid'] ?? null));
        add_action('woocommerce_admin_process_variation_object',static fn($p,$i)=>self::setGuid($p,$_POST['wc1csync_guid'][$i] ?? null),10,2);
    }

    private static function setGuid($p,$raw): void {
        if (is_string($raw) && current_user_can('edit_post',$p->get_id())) {
            $p->update_meta_data(Compatibility::guidKey(),sanitize_text_field(wp_unslash($raw)));
        }
    }

    private static function url(): string { return admin_url('admin.php?page=wc1csync'); }

    private static function status(): array {
        $reports = get_option('wc1csync_reports',[]);
        $queue = get_option('wc1csync_queue',[]);
        return ['auth'=>(int)get_option('wc1csync_auth_time',0),'jobs'=>count($queue),
            'last'=>md5(serialize($reports[0] ?? [])),'rows'=>(int)($queue[0]['stats']['read'] ?? 0)];
    }

    private static function ready(array $cfg): bool {
        return !$cfg['live'] && $cfg['source']!=='off' && $cfg===get_option('wc1csync_checked')
            && (get_option('wc1csync_proof',[])['expires'] ?? 0)>time() && !get_option('wc1csync_queue',[])
            && ($cfg['source']==='legacy' ? legacy() : !legacy() && get_option('wc1csync_password'));
    }

    private static function task(): string {
        $task = $_POST['task'] ?? '';
        $cfg = config();
        if (in_array($task,['inventory_csv','odata_csv','sample_csv','pull_list'],true)) Inventory::csv($task);
        if (in_array($task,['inventory_set','inventory_off'],true)) return Inventory::configure(wp_unslash($_POST));
        if ($task==='odata') return OData::schedule($_POST['interval']??'');
        if ($task==='pull_enable') return StockPull::enable(wp_unslash($_POST));
        if ($task==='pull_stop') return StockPull::stop();
        if ($task==='odata_run' || $task==='pull_now') {
            if ($task==='pull_now' && (!current_user_can('manage_woocommerce') || !current_user_can('edit_products')))
                throw new \RuntimeException('Недостаточно прав для записи.');
            $result=OData::run($task==='pull_now');
            if (str_starts_with($result,'Сверка не выполнена')) throw new \RuntimeException($result);
            return $result;
        }
        if ($task==='notify') return Monitor::save(wp_unslash($_POST));
        if ($task==='mute') {
            Monitor::clear();
            return 'Уведомления отключены. Настройки Telegram удалены.';
        }
        if ($task==='undo') return Journal::request((string)($_POST['batch'] ?? ''));
        if ($task==='link') return Links::confirm((string)($_POST['report'] ?? ''),(int)($_POST['index'] ?? -1));
        if ($task==='sales_off') {
            Orders::disable();
            return 'Выгрузка заказов отключена.';
        }
        if ($task==='sales_on') {
            if (empty($_POST['accept_sales']) || $cfg['source']!=='direct' || !get_option('wc1csync_password') || legacy()
                || !current_user_can('manage_woocommerce')) throw new \RuntimeException('Проверьте подключение и разрешите передачу новых заказов.');
            $keys=array_filter((array)($_POST['statuses'] ?? []),'is_string');
            Orders::enable($keys);
            return 'Выгрузка включена только для новых заказов. В 1С запустите обмен заказами.';
        }
        if ($task==='connect' || $task==='rules') {
            if ($cfg['live']) throw new \RuntimeException('Остановите запись перед изменением настроек.');
            if (get_option('wc1csync_queue',[])) throw new \RuntimeException('Дождитесь обработки текущего файла.');
            if ($task==='connect') {
                $source = $_POST['source'] ?? '';
                if (!in_array($source,['direct','legacy'],true) || ($source==='legacy')!==legacy()) {
                    throw new \RuntimeException('Состав активных модулей изменился. Обновите страницу.');
                }
                if ($source==='direct' && !is_ssl() && wp_get_environment_type()!=='local') {
                    throw new \RuntimeException('Для прямого обмена откройте админку по HTTPS.');
                }
                $pass = wp_unslash($_POST['pass'] ?? '');
                if ($source==='direct' && !$pass && !get_option('wc1csync_password')) {
                    throw new \RuntimeException('Создайте пароль, скопируйте его для 1С и сохраните подключение.');
                }
                if ($source==='direct' && $pass!=='') {
                    if (strlen($pass)<16 || strlen($pass)>72 || trim($pass)!==$pass) {
                        throw new \RuntimeException('Введите от 16 до 72 латинских символов и цифр без пробелов по краям.');
                    }
                    update_option('wc1csync_password',password_hash($pass,PASSWORD_DEFAULT),false);
                    delete_option('wc1csync_auth_time');
                    Queue::clearSamples();
                }
                if ($cfg['source']!==$source) {
                    Orders::disable();
                    $cfg=['source'=>$source,'type'=>'','stock'=>false,'live'=>false,'warehouse'=>''];
                    delete_option('wc1csync_types');
                    delete_option('wc1csync_warehouses');
                    Queue::clearSamples();
                }
                delete_option('wc1csync_warning');
            } else {
                if ($cfg['source']==='off') throw new \RuntimeException('Сначала сохраните подключение.');
                $sku=$cfg['source']==='direct' && ($_POST['match'] ?? '')==='sku';
                if (Orders::settings() && !empty($cfg['sku'])!==$sku) throw new \RuntimeException('Перед сменой идентификатора отключите выгрузку заказов.');
                if ($sku) $cfg['sku']=true;
                else unset($cfg['sku']);
                $cfg['type']=CommerceML::guid(sanitize_text_field(wp_unslash($_POST['type'] ?? '')));
                $cfg['stock']=$cfg['source']==='direct' && !empty($_POST['stock']);
                $cfg['warehouse']=$cfg['stock'] ? CommerceML::guid(sanitize_text_field(wp_unslash($_POST['warehouse'] ?? ''))) : '';
                $cfg=Rules::read($cfg,wp_unslash($_POST),get_option('wc1csync_warehouses',[]));
                if ($cfg['drafts'] && !current_user_can('edit_products')) throw new \RuntimeException('Для создания черновиков нужны права на товары.');
                if ($cfg['type']==='' && !$cfg['stock']) throw new \RuntimeException('Выберите тип цены или включите обновление остатков.');
                if ($cfg['type']!=='' && !isset(get_option('wc1csync_types',[])[$cfg['type']])) throw new \RuntimeException('Выберите тип цены из последней выгрузки.');
                if ($cfg['warehouse']!=='' && !isset(get_option('wc1csync_warehouses',[])[$cfg['warehouse']])) throw new \RuntimeException('Склад отсутствует в последней выгрузке.');
            }
            delete_option('wc1csync_checked');
            delete_option('wc1csync_proof');
            if (StockPull::active() && (!empty($cfg['sku'])!==StockPull::active()['sku'] || $cfg['stock'])) {
                throw new \RuntimeException('Для смены идентификатора или передачи остатков через XML выключите запись OData.');
            }
            update_option('wc1csync_config',$cfg,false);
            if (($task==='rules' || $cfg['source']==='legacy') && Queue::recheck($cfg)) {
                return 'Настройки сохранены. Проверяем файл без изменения каталога.';
            }
            return 'Настройки сохранены. Запустите обмен из 1С или выберите XML для проверки.';
        }
        if ($task==='run') {
            Queue::schedule();
            return 'Запрошен запуск очереди.';
        }
        if ($task==='preview') {
            if (isset($_FILES['xml']) && $_FILES['xml']['error']!==UPLOAD_ERR_NO_FILE) {
                $file = $_FILES['xml'];
                if ($file['error']!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) ||
                    !preg_match('/\.xml$/iD',$file['name'])) throw new \RuntimeException('Выберите XML в пределах лимита загрузки PHP.');
                Queue::enqueue($file['tmp_name'],$file['name'],true);
            } else {
                if ($cfg['source']!=='legacy' || !legacy()) throw new \RuntimeException('Выберите XML из 1С.');
                $file = Compatibility::lastFile();
                Queue::enqueue(Queue::legacyFile($file),$file,true);
            }
            return 'Проверка добавлена в очередь. Через минуту обновите отчёт.';
        }
        if ($task==='stop') {
            $cfg['live'] = false;
            update_option('wc1csync_config',$cfg,false);
            delete_option('wc1csync_checked');
            delete_option('wc1csync_proof');
            return 'Запись остановлена. Уже обработанные изменения сохранены.';
        }
        if ($task==='enable' && !empty($_POST['accept']) && self::ready($cfg)) {
            if ($cfg['stock'] && StockPull::active()) throw new \RuntimeException('Сначала отключите запись остатков из OData в Инструментах.');
            if (!empty($cfg['drafts']) && !current_user_can('edit_products')) throw new \RuntimeException('Для создания черновиков нужны права на товары.');
            if ($cfg['source']==='off' || ($cfg['source']==='legacy' && !legacy())) throw new \RuntimeException('Нужен работающий источник обмена.');
            if ($cfg['source']==='direct' && (legacy() || !get_option('wc1csync_password'))) throw new \RuntimeException('Проверьте пароль и отключите старый приёмник перед отдельным обменом.');
            if (get_option('wc1csync_queue',[])) throw new \RuntimeException('Дождитесь завершения проверок.');
            Queue::clearSamples();
            $cfg['live'] = true;
            update_option('wc1csync_enabled_at',time(),false);
            update_option('wc1csync_config',$cfg,false);
            delete_option('wc1csync_checked');
            delete_option('wc1csync_proof');
            return 'Запись включена для новых выгрузок 1С.';
        }
        throw new \RuntimeException('Сначала проверьте настройки на XML и подтвердите включение.');
    }

    public static function post(): void {
        if (!current_user_can('manage_options')) wp_die('Доступ запрещён.');
        check_admin_referer('wc1csync');
        try { $message = ['success',self::task()]; }
        catch (\Throwable $e) { $message = ['error',$e instanceof \RuntimeException ? $e->getMessage():'Ошибка. Проверьте PHP и WooCommerce.']; }
        set_transient('wc1csync_notice_'.get_current_user_id(),$message,90);
        $step = absint($_POST['step'] ?? 0);
        if ($message[0]==='success') {
            $step = match ($_POST['task'] ?? '') {
                'connect'=>2, 'rules','enable'=>3, 'stop'=>2, default=>0
            };
        }
        $target=$step ? add_query_arg('step',$step,self::url()) : self::url();
        $task=$_POST['task'] ?? '';
        if (in_array($task,['sales_on','sales_off'],true)) $target=add_query_arg('view','orders',self::url());
        if (in_array($task,['notify','mute'],true)) $target=add_query_arg('view','tools',self::url()).'#wc1c-notify';
        if (in_array($task,['inventory_set','inventory_off','odata','odata_run','pull_enable','pull_stop','pull_now'],true)) {
            $target=add_query_arg('view','tools',self::url()).(!str_starts_with($task,'inventory')?'#wc1c-odata':'#wc1c-inventory');
        }
        if ($task==='connect' && $message[0]==='success') $target=add_query_arg('stage','upload',$target);
        if ($task==='rules' && $message[0]==='error') $target=add_query_arg(['step'=>2,'stage'=>'rules'],self::url());
        if ($task==='preview') $target=add_query_arg(['step'=>2,'stage'=>'upload'],self::url());
        wp_safe_redirect($target);
        exit;
    }

    private static function form(string $task): void {
        echo '<form method="post" enctype="multipart/form-data" action="'.esc_url(admin_url('admin-post.php')).'">
        <input type="hidden" name="action" value="wc1csync"><input type="hidden" name="task" value="'.esc_attr($task).'">';
        echo '<input type="hidden" name="step" value="'.(int)($_GET['step'] ?? 0).'">';
        wp_nonce_field('wc1csync');
    }

    private static function report(array $r): void {
        if (!empty($r['inventory'])) echo '<p>'.esc_html($r['inventory']).'</p>';
        $s = $r['stats'];
        $c = $r['counts'] ?? [];
        echo '<p><b>'.esc_html($r['file']).'</b> · '.esc_html($r['time']).' · '.($r['write']?'Запись':'Проверка').'</p>';
        if (!empty($r['error'])) echo '<p class="wc1c-warning">'.esc_html($r['error']).'</p>';
        echo '<p>Предложений '.(int)($c['offers'] ?? 0).' · С ценами '.(int)($c['with_price'] ?? 0).' · С остатками '.(int)($c['with_stock'] ?? 0).' · Найдено в магазине '.$s['found'].'</p>';
        echo '<p><strong>'.($r['write']?'Обновлено':'Изменится').' цен '.$s['prices'].' · Остатков '.$s['stock'].'</strong></p>';
        echo '<p>Нет соответствия '.$s['missing'].' · Неоднозначных идентификаторов '.$s['ambiguous'].' · Пропущено карточек '.$s['skipped'].' · Некорректных значений '.(int)($c['invalid'] ?? 0).' · Заблокировано цен '.$s['blocked'].' · Ошибок записи в карточки '.$s['errors'].'</p>';
        if (!empty($s['zeroed'])) echo '<p>Потенциальных обнулений по расчёту — '.(int)$s['zeroed'].'.</p>';
        if (!empty($s['conflicts'])) echo '<p class="wc1c-warning">Пропущено из-за конфликтов или более поздних изменений — '.(int)$s['conflicts'].'. Проверьте карточки перед повторным обменом.</p>';
        if (!empty($s['drafts'])) echo '<p>'.($r['write']?'Создано черновиков':'Будет создано черновиков').' — '.(int)$s['drafts'].'. '.esc_html(implode(', ',$r['draft_names'] ?? [])).'</p>';
        if (isset($r['coverage']) && empty($r['error'])) {
            $a=$r['coverage'];
            echo '<p>Поиск по '.(!empty($r['cfg']['sku'])?'артикулу':'полному GUID').' · В наличии в файле без связи с магазином '.(int)$a['available'].' · Совпала только часть до # '.(int)$a['base'].'</p>';
            if ($a['total']) {
                echo '<p>Опубликованных вариаций с точным совпадением в этом файле '.(int)$a['covered'].' из '.(int)$a['total'].'. В частичной выгрузке могут отсутствовать товары без изменений.</p>';
                if ($a['examples']) echo '<details><summary>Примеры ID вариаций без совпадения</summary>'.esc_html(implode(', ',$a['examples'])).'</details>';
            }
            if ($a['conflicts']) echo '<details><summary>Повторяющиеся идентификаторы в магазине</summary>'.esc_html(implode(', ',$a['conflicts'])).'</details>';
        }
        if (!empty($c['zero_prices'])) echo '<p>Нулевых цен пропущено — '.(int)$c['zero_prices'].'. Прежние цены сохранены.</p>';
        if (!empty($c['negative'])) echo '<p>Отрицательных остатков — '.(int)$c['negative'].'. При импорте остатков они считаются нулевыми.</p>';
        if (!empty($c['other_warehouse'])) echo '<p>Нет данных по выбранному складу — '.(int)$c['other_warehouse'].'. Для этих предложений запасы сохранены.</p>';
        if ($s['blocked']) echo '<p class="wc1c-warning">Проверьте валюту и акционные цены. Новая обычная цена должна быть выше акционной.</p>';
        if ($r['missing_ids']) echo '<details><summary>Примеры ненайденных идентификаторов</summary>'.esc_html(implode(', ',$r['missing_ids'])).'</details>';
        if ($r['fail_ids']) echo '<p>Ошибки в карточках № '.esc_html(implode(', ',$r['fail_ids'])).'</p>';
        if (!$r['sample']) return;
        echo '<div class="wc1c-scroll"><table class="widefat striped"><thead><tr><th>Товар</th><th>Цена</th><th>Акция</th><th>Остаток</th></tr></thead><tbody>';
        foreach ($r['sample'] as [$id,$name,$price,$qty,$sale]) {
            echo '<tr><td>#'.(int)$id.' '.esc_html($name).'</td><td>'.esc_html($price ? implode(' → ',$price):'—').'</td><td>'.esc_html($sale===''?'—':$sale).'</td><td>'.esc_html($qty ? implode(' → ',$qty):'—').'</td></tr>';
        }
        echo '</tbody></table></div><p class="description">В таблице показано до 12 изменений.</p>';
    }

    public static function screen(): void {
        if (!current_user_can('manage_options')) return;
        $cfg = config();
        $warehouses = get_option('wc1csync_warehouses',[]);
        $types = get_option('wc1csync_types',[]);
        $reports = get_option('wc1csync_reports',[]);
        $queue = get_option('wc1csync_queue',[]);
        $latest = Compatibility::lastFile();
        $notice = get_transient('wc1csync_notice_'.get_current_user_id());
        delete_transient('wc1csync_notice_'.get_current_user_id());
        $ready = self::ready($cfg);
        $connected = $cfg['source']!=='off' && ($cfg['source']==='legacy' ? legacy() : !legacy() && get_option('wc1csync_password'));
        $active = !$connected ? 1 : (($ready || $cfg['live']) ? 3 : 2);
        $step = (int)($_GET['step'] ?? $active);
        if (!$connected || $cfg['live'] || !in_array($step,[1,2,3],true)) $step=$active;
        $status = self::status();
        require __DIR__.'/screen.php';
    }
}
