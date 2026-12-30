<?php
namespace WC1CSync;
defined('ABSPATH') || exit;
?>
        <?php self::form('rules'); ?>
        <?php if (!$legacy) { ?>
        <label for="wc1c-match">Как найти товар из файла</label>
        <select id="wc1c-match" name="match">
            <option value="guid">По полному GUID 1С</option>
            <option value="sku" <?=selected(!empty($cfg['sku']),true,false)?>>По артикулу 1С и SKU WooCommerce</option>
        </select>
        <p class="description">Выберите артикул, только если он уникален для каждого размера и цвета. При поиске по GUID нужна вся строка с характеристикой после #. Конфликты пропускаются.</p>
        <?php } ?>
        <label for="wc1c-type">Обычная цена</label>
        <select id="wc1c-type" name="type">
            <option value="">Не обновлять цены</option>
            <?php foreach ($types as $id=>$t) {
                $label = ($t['name'] ?: (string)$id).' '.$t['currency'].' · '.$t['count'].' цен';
                if ($t['name']) $label .= ' · '.$id;
                echo '<option value="'.esc_attr((string)$id).'" '.selected($cfg['type'],(string)$id,false).'>'.esc_html($label).'</option>';
            } ?>
        </select>
        <p class="description"><?= $types?'Выберите розничную цену из 1С. Акционные цены сохранятся, нулевые значения пропустим.':'Список появится после выгрузки цен из 1С или проверки XML.' ?></p>
        <details <?= !empty($cfg['markup']) || !empty($cfg['round']) || !empty($cfg['floor'])?'open':'' ?>><summary>Правила расчёта цены</summary>
        <div class="wc1c-fields">
        <?php foreach (['markup'=>['Наценка, %',1000],'floor'=>['Минимум, '.get_woocommerce_currency(),999999999],'round'=>['Шаг округления вверх',100000]] as $key=>[$title,$max]) { ?>
            <label><?=esc_html($title)?><input type="number" step="0.0001" min="0" max="<?=$max?>" name="<?=$key?>" value="<?=esc_attr($cfg[$key] ?? 0)?>" required></label>
        <?php } ?>
        </div><p class="description">Сначала применяем наценку, затем минимум и округление вверх. Ноль отключает правило. Например, при наценке 10% и шаге 50 цена 910 станет 1 050.</p></details>
        <?php if (!$legacy) { ?>
            <label><input id="wc1c-stock" type="checkbox" name="stock" value="1" <?=checked($cfg['stock'],true,false)?>> Обновлять остатки</label>
            <div id="wc1c-warehouse-row">
            <?php $scope=$cfg['scope'] ?? 'single'; ?>
            <label for="wc1c-scope">Какие склады учитывать</label>
            <select id="wc1c-scope" name="scope">
            <?php foreach (['single'=>'Все склады или один','include'=>'Только отмеченные','exclude'=>'Все, кроме отмеченных'] as $key=>$text) { ?>
                <option value="<?=$key?>" <?=selected($scope,$key,false)?>><?=$text?></option>
            <?php } ?>
            </select>
            <div id="wc1c-single"><label for="wc1c-warehouse">Склад</label>
            <select id="wc1c-warehouse" name="warehouse"><option value="">Сумма по всем складам</option>
            <?php foreach ($warehouses as $id=>$w) {
                $label = ($w['name'] ?: 'Склад').' · '.$id.' · '.$w['count'].' позиций';
                echo '<option value="'.esc_attr((string)$id).'" '.selected($cfg['warehouse'],(string)$id,false).'>'.esc_html($label).'</option>';
            } ?>
            </select></div>
            <div class="wc1c-list" id="wc1c-multi">
            <?php if (!$warehouses) echo '<p>Сначала загрузите XML с остатками по складам.</p>';
            foreach ($warehouses as $id=>$w) { ?>
            <label><input type="checkbox" name="stores[]" value="<?=esc_attr((string)$id)?>" <?=checked(in_array((string)$id,$cfg['stores'] ?? [],true),true,false)?>> <?=esc_html(($w['name'] ?: 'Склад').' · '.$id)?></label>
            <?php } ?></div>
            <p class="description">Если в предложении нет одного из включённых складов, сохраняем остаток магазина. Для исключений нужны данные по складам.</p>
            <details><summary>Резерв и защита от обнуления</summary><div class="wc1c-fields">
            <label>Резерв, шт.<input type="number" name="reserve" min="0" max="1000000" value="<?=(int)($cfg['reserve'] ?? 0)?>" required></label>
            <label>Порог обнулений, %<input type="number" name="threshold" min="1" max="100" value="<?=(int)($cfg['threshold'] ?? 50)?>" required></label>
            <label>Минимум обнулений, шт.<input type="number" name="minimum" min="1" max="1000000" value="<?=(int)($cfg['minimum'] ?? 5)?>" required></label>
            </div>
            <p class="description">Вычитаем резерв один раз из суммы по позиции. Если число новых обнулений достигнет обоих порогов, отклоним весь файл до записи. Процент считается от сопоставленных позиций с корректным количеством в файле.</p></details></div>
            <div id="wc1c-drafts">
            <label><input type="checkbox" name="drafts" value="1" <?=checked(!empty($cfg['drafts']),true,false)?>> Создавать простые товары как черновики</label>
            <p class="description">Только в режиме GUID. Нужны название и Ид без # в offers.xml или import.xml. Совпадения по артикулу или штрихкоду проверяются вручную. До 100 новых карточек на файл. Цена и остаток загрузятся при следующем обмене. Публикация вручную.</p></div>
        <?php } ?>
        <div class="wc1c-actions"><button class="button button-primary">Сохранить и проверить</button><a href="<?=$url(2)?>">К выгрузке</a></div>
        </form>
