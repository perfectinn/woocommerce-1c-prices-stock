<?php
namespace WC1CSync;
defined('ABSPATH') || exit;
?>
<?php if (($connected && !$legacy) || Orders::settings()) { ?>
<section>
    <?php $sales=Orders::settings(); $saleReport=get_option('wc1csync_sale_report',[]); ?>
    <h2>Заказы в 1С</h2>
    <?php if ($sales) { ?>
        <p>Выгрузка <?= $connected && !$legacy ? 'включена':'недоступна' ?> · С <?=esc_html(wp_date('d.m.Y H:i:s',$sales['since']))?> · <?=esc_html(implode(', ',array_intersect_key(wc_get_order_statuses(),array_flip($sales['statuses']))))?></p>
        <?php if ($saleReport) { ?>
            <p><?=esc_html($saleReport['time'])?> · В XML <?=(int)$saleReport['count']?> · Подтверждено <?=is_null($saleReport['confirmed'])?'ожидается':(int)$saleReport['confirmed']?> · Ошибок <?=(int)$saleReport['errors']?></p>
            <?php if ($saleReport['failed']) echo '<p class="wc1c-warning">Проверьте связи товаров в заказах № '.esc_html(implode(', ',$saleReport['failed'])).'</p>'; ?>
        <?php } else { ?><p>Ожидаем запрос заказов из 1С.</p><?php } ?>
        <?php self::form('sales_off'); ?><button class="button">Отключить выгрузку заказов</button></form>
    <?php } elseif (!class_exists('XMLWriter')) { ?>
        <p>Выгрузка выключена. Для неё требуется PHP XMLWriter.</p>
    <?php } else { ?>
        <details><summary>Выгрузка выключена · Настроить</summary>
        <p>Только новые заказы после включения. Уже созданные заказы пропускаются, в том числе при повторном включении. Статусы на сайте не меняются.</p>
        <p>Используйте в 1С тот же адрес и пароль. Нужен обмен заказами CommerceML с cookie. Товары сопоставляются по <?=!empty($cfg['sku'])?'артикулу':'полному GUID'?>. Эта настройка действует независимо от записи цен и остатков.</p>
        <?php self::form('sales_on'); ?>
        <fieldset><legend><b>Какие заказы передавать</b></legend>
        <?php foreach (wc_get_order_statuses() as $key=>$label) { ?>
        <label><input type="checkbox" name="statuses[]" value="<?=esc_attr($key)?>" <?=checked($key,'wc-processing',false)?>> <?=esc_html($label)?></label>
        <?php } ?></fieldset>
        <label><input type="checkbox" name="accept_sales" value="1" required> Разрешаю передавать в 1С имя покупателя, идентификатор клиента, состав и суммы новых заказов.</label>
        <div class="wc1c-actions"><button class="button">Включить выгрузку заказов</button></div></form></details>
    <?php } ?>
</section>
<?php } else { ?>
<section><h2>Заказы в 1С</h2><p><?= $legacy?'Заказы обрабатывает действующий модуль обмена.':'Сначала сохраните реквизиты подключения. Затем здесь можно выбрать статусы новых заказов.' ?></p>
<a class="button" href="<?=$url(1)?>">К подключению</a></section>
<?php } ?>
