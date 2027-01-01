<?php
namespace WC1CSync;
defined('ABSPATH') || exit;
$batch=Journal::history()[0] ?? null;
$telegram=get_option('wc1csync_telegram',[]);
$delivery=get_option('wc1csync_delivery',[]);
$auth=(int)get_option('wc1csync_auth_time');
?>
<section class="wc1c-tools">
<h2>Контроль обмена</h2>
<?php require __DIR__.'/inventory-view.php'; ?>
<details id="wc1c-health">
    <summary>Самодиагностика</summary>
    <p>Проверки выполняются при открытии страницы. Для проверки внешнего доступа запустите обмен из 1С и сверьте время авторизации и отчёта.</p>
    <?php foreach (Monitor::checks($connected) as $label=>$ok) { ?>
    <div class="wc1c-line"><span><?=esc_html($label)?></span><strong class="<?=$ok?'wc1c-ok':'wc1c-alert'?>"><?=$ok?'Готово':'Проверить'?></strong></div>
    <?php } ?>
    <?php if (!$legacy) { ?><p>Последняя авторизация каталога · <?= $auth?esc_html(wp_date('d.m.Y H:i',$auth)):'нет данных' ?></p><?php } ?>
    <p>Файлов в очереди · <?=count($queue)?>. Если обработка зависла, проверьте WP-Cron и задания <code>wc1csync_run</code> в WooCommerce → Статус → Запланированные действия.</p>
    <a class="button" href="<?=$tabUrl('tools')?>#wc1c-health">Проверить повторно</a>
</details>
<details id="wc1c-undo">
    <summary>Откатить изменения цен и остатков</summary>
    <?php if ($batch) { ?>
    <p><b><?=esc_html($batch['file'])?></b> · <?=esc_html($batch['time'])?> · Записей в журнале <?=(int)$batch['items']?></p>
    <p>Хранятся три последних пакета с изменениями. Откат идёт от нового к старому. Пропускаем изменённые после обмена цены или остатки и карточки с другой связью. Черновики и заказы остаются. После отката проверьте отчёт.</p>
    <?php if ($cfg['live'] || $busy) { ?><p class="wc1c-warning">Остановите запись в мастере и дождитесь завершения очереди.</p>
    <?php } else { self::form('undo'); ?>
        <input type="hidden" name="batch" value="<?=esc_attr($batch['id'])?>">
        <label><input type="checkbox" name="accept" value="1" required> Вернуть значения до этого пакета. Я приостановил обмен в 1С.</label>
        <button class="button">Откатить последний пакет</button></form>
    <?php } } else { ?><p>Пока нет записанных изменений для отката. Проверки XML не меняют каталог.</p><?php } ?>
</details>
<details id="wc1c-notify">
    <summary>Telegram · <?=$telegram?'уведомления включены':'настроить уведомления'?></summary>
    <p>Создайте бота в <a href="https://t.me/BotFather" target="_blank" rel="noopener">BotFather</a>, начните с ним диалог или добавьте в чат с правом отправки. Укажите ID чата или @имя канала.</p>
    <?php self::form('notify'); if (!defined('WC1CSYNC_BOT_TOKEN')) { ?>
        <label for="wc1c-token">Токен бота</label>
        <input id="wc1c-token" name="token" autocomplete="new-password" type="password" class="regular-text" <?=empty($telegram['secret'])?'required':''?> placeholder="<?=empty($telegram['secret'])?'Токен от BotFather':'Оставьте пустым, чтобы сохранить токен'?>">
    <?php } else { ?><p>Токен задан в wp-config.php.</p><?php } ?>
    <label for="wc1c-chat">ID чата или канал</label>
    <input id="wc1c-chat" type="text" name="chat" class="regular-text" required value="<?=esc_attr($telegram['chat'] ?? '')?>">
    <label for="wc1c-hours">Предупредить, если успешной обработки нет указанное число часов</label>
    <input id="wc1c-hours" type="number" name="hours" min="1" max="168" required value="<?=(int)($telegram['hours'] ?? 24)?>">
    <p class="description">Проверяем раз в час при включённой записи. Для работы нужен WP-Cron. При полной остановке планировщика сайт не сможет отправить уведомление.</p>
    <label><input type="checkbox" name="consent" value="1" required> Отправлять в Telegram домен сайта и тип события без данных покупателей и товаров.</label>
    <button class="button">Сохранить и отправить тест</button></form>
    <?php if ($delivery) { ?><p>Последняя отправка · <?=esc_html(wp_date('d.m.Y H:i',$delivery['time']))?> · <?=$delivery['ok']?'принято Telegram':'ошибка, проверьте настройки'?></p><?php } ?>
    <?php if ($telegram) { self::form('mute'); ?><button class="button">Отключить и удалить настройки Telegram</button></form><?php } ?>
</details>
</section>
