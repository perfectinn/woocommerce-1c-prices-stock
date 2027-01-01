<?php
namespace WC1CSync;
defined('ABSPATH') || exit;
$ref=get_option(Inventory::KEY,[]);
$candidate=get_option(Inventory::SAMPLE,[]);
$result=get_option('wc1csync_compare',[]);
$period=wp_get_schedule(OData::HOOK)?:'off';
$loss=$ref['report']??[];
?>
<details id="wc1c-inventory" <?=!empty($loss['missing'])?'open':''?>>
    <summary>Контроль полноты остатков · <?=$ref?'включён':'выключен'?></summary>
    <p>Плагин сравнивает идентификаторы в полном файле с подтверждённым списком. Пропущенные позиции сохраняют остаток. Явный ноль учитывается как полученная строка.</p>
    <?php if ($ref) { ?>
        <p>Эталон <b><?=esc_html($ref['file'])?></b> · <?=count($ref['seen'])?> позиций · остановка при потере от <?=(int)$ref['limit']?>%</p>
        <p><?=$ref['unmarked']?'Файлы без признака изменений считаются полными.':'Для сравнения нужен явный признак полной выгрузки.'?></p>
        <?php if ($loss) { ?>
            <p class="<?=$loss['blocked']?'wc1c-warning':'wc1c-tip'?>"><?=esc_html(wp_date('d.m.Y H:i',$loss['time']))?> · <?=$loss['preview']?'Проверка':'Обмен'?> · Пропущено <?=count($loss['missing'])?> · <?=$loss['blocked']?'Порог достигнут. Запись заблокирована.':'В пределах порога.'?></p>
            <?php if ($loss['missing']) { ?>
                <p>Первые пропуски</p>
                <ul><?php foreach (array_slice($loss['missing'],0,10) as $id) { ?>
                    <li><code><?=esc_html((string)$id)?></code> · <?=$ref['seen'][$id]?esc_html(wp_date('d.m.Y H:i',$ref['seen'][$id])):'нет даты успешного пакета'?></li>
                <?php } ?></ul>
            <?php } ?>
        <?php } ?>
        <?php self::form('inventory_csv'); ?><button class="button">Скачать список и даты в CSV</button></form>
        <?php if (!$busy && !$cfg['live']) { self::form('inventory_off'); ?>
        <label><input type="checkbox" required name="remove" value="1"> Удалить эталон и отчёт</label> <button class="button">Отключить контроль</button></form>
        <?php } ?>
    <?php } ?>
    <?php if ($busy || $cfg['live']) { ?>
        <p>Для смены эталона остановите запись и дождитесь завершения очереди.</p>
    <?php } elseif (!$candidate || $candidate['time']<time()-7200 || $candidate['scope']!==Inventory::scope($cfg)) { ?>
        <p>Чтобы создать эталон, выберите прямой обмен и обновление остатков. На шаге «Выгрузка» проверьте один полный файл со стабильным именем. Пакеты из нескольких частей для этой проверки не подходят.</p>
    <?php } else { self::form('sample_csv'); ?>
        <input type="hidden" name="sample" value="<?=esc_attr($candidate['id'])?>">
        <button class="button">Скачать проверяемый список в CSV</button></form>
        <?php self::form('inventory_set'); ?>
        <input type="hidden" name="sample" value="<?=esc_attr($candidate['id'])?>">
        <h3><?=esc_html($candidate['file'])?> · <?=count($candidate['ids'])?> позиций · <?=esc_html(wp_date('d.m.Y H:i',$candidate['time']))?></h3>
        <p><label>Остановить пакет, если пропало не менее <input type="number" min="1" max="100" name="limit" value="<?=intval($ref['limit']??10)?>" required> % позиций</label></p>
        <?php if ($candidate['kind']==='unknown') { ?>
        <p class="wc1c-warning">Файл без признака полноты. Для такого потока нужен отдельный файл только для полных остатков. Если 1С передаёт изменения под тем же именем без маркировки, оставьте контроль выключенным.</p>
        <?php } ?>
        <p><label><input type="checkbox" name="unmarked" value="1" <?= $candidate['kind']==='unknown'?'required':'' ?>> Считать файлы с этим именем без признака изменений полными. Включайте только для гарантированно полных файлов.</label></p>
        <p><label><input type="checkbox" name="accept" required value="1"> Я сверил список с 1С. Это полный файл для выбранных складов.</label></p>
        <button class="button button-primary"><?=$ref?'Заменить эталон':'Сохранить эталон'?></button></form>
    <?php } ?>
</details>
<details id="wc1c-odata">
    <?php $pull=StockPull::active(); ?>
    <summary>Сверка с 1С по OData · <?=$pull?'разрешена запись остатков':'только чтение'?></summary>
    <p>Сравниваем доступные остатки из 1С с количеством в карточках WooCommerce. Для отсутствующих в ответе строк нужен эталон. Кнопка «Сверить сейчас» не меняет каталог. Запись включается отдельно и затрагивает только остатки.</p>
    <?php if ($err=get_option('wc1csync_compare_error')) { ?><p class="wc1c-warning"><?=esc_html($err)?></p><?php } ?>
    <?php if ($result) { ?>
        <p>Последняя успешная сверка · <?=esc_html(wp_date('d.m.Y H:i',$result['time']))?> · Из 1С <?=(int)$result['count']?> · Расхождений <?=count($result['rows'])?></p>
        <?php if ($result['rows']) { ?>
            <table class="widefat striped"><thead><tr><th>Идентификатор</th><th>1С</th><th>WooCommerce</th></tr></thead><tbody>
            <?php foreach (array_slice($result['rows'],0,10,true) as $id=>$row) { ?>
                <tr><td><?=esc_html((string)$id)?></td><td><?=esc_html((string)$row[0])?></td><td><?=esc_html((string)$row[1])?></td></tr>
            <?php } ?></tbody></table>
            <?php self::form('odata_csv'); ?><button class="button">Скачать расхождения в CSV</button></form>
        <?php } ?>
    <?php } ?>
    <?php if ($pull) { ?>
        <h3>Запись остатков · <?=count($pull['map'])?> позиций</h3>
        <p>Если пропадёт подтверждённая позиция или изменится её связь с товаром, пакет остановится. Новые позиции требуют повторного подтверждения. Результат каждой записи ищите в истории.</p>
        <?php self::form('pull_stop'); ?><button class="button">Остановить запись OData</button></form>
        <?php if (!$busy && defined('WC1CSYNC_ODATA')) { self::form('pull_now'); ?>
        <button class="button button-primary">Получить и записать остатки сейчас</button></form>
        <?php } ?>
    <?php } ?>
    <?php if (!defined('WC1CSYNC_ODATA')) { ?>
        <p>Добавьте WC1CSYNC_ODATA в wp-config.php. Понадобятся HTTPS-адрес, отдельная учётная запись для чтения и имена полей вашей базы.</p>
        <a href="https://github.com/perfectinn/woocommerce-1c-prices-stock/blob/main/docs/inventory.md">Как подключить OData</a>
    <?php } else { self::form('odata_run'); ?><button class="button button-primary">Сверить сейчас</button></form><?php } ?>
    <?php if (defined('WC1CSYNC_ODATA') || $period!=='off') { self::form('odata'); ?>
        <label><?=$pull?'Автозапись остатков':'Автосверка'?> <select name="interval"><?php foreach (['off'=>'Выключена','hourly'=>'Каждый час','daily'=>'Каждые сутки'] as $value=>$label) { ?>
        <option value="<?=$value?>" <?php selected($value,$period); ?>><?=$label?></option><?php } ?></select></label>
        <button class="button">Сохранить расписание</button></form>
    <?php } ?>
    <?php if (!$pull && defined('WC1CSYNC_ODATA')) { ?>
        <h3>Автоматическая запись остатков</h3>
        <?php if (!StockPull::available()) { ?>
            <p>Сначала остановите другой источник остатков. При активном старом модуле доступна только сверка.</p>
        <?php } elseif (!$busy && !$err && !empty($result['eligible']) && $result['time']>=time()-StockPull::AGE && $result['signature']===StockPull::signature()) { ?>
            <p>Доступно для записи <?=count($result['eligible'])?> из <?=(int)$result['count']?> строк 1С. Только карточки с однозначной связью и собственным учётом остатков.</p>
            <?php self::form('pull_list'); ?>
            <input type="hidden" name="preview" value="<?=esc_attr($result['preview'])?>">
            <button class="button">Скачать список для подтверждения</button></form>
            <?php self::form('pull_enable'); ?>
            <input type="hidden" name="preview" value="<?=esc_attr($result['preview'])?>">
            <p><label><input type="checkbox" name="confirm" required value="1"> Проверил список, склады и резерв. Разрешаю заменять остатки в WooCommerce свежими данными 1С. <?=$period==='off'?'Запуск вручную до включения расписания.':($period==='daily'?'Запись каждые сутки.':'Запись каждый час.')?></label></p>
            <button class="button button-primary">Разрешить запись OData</button></form>
        <?php } else { ?><p>Запустите сверку. Для подтверждения списка есть 15 минут. Нужна хотя бы одна связанная позиция с собственным учётом остатков.</p><?php } ?>
    <?php } ?>
</details>
