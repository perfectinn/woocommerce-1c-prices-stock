<?php
namespace WC1CSync;
defined('ABSPATH') || exit;
?>
    <?php self::form('connect'); ?>
    <input type="hidden" name="source" value="<?=$mode?>">
    <?php if ($legacy) { ?>
        <h2>Использовать действующее подключение</h2>
        <p>На сайте уже работает совместимый модуль обмена. Сохраним его адрес и пароль. Он продолжит обновлять остатки и выгружать заказы, а этот модуль возьмёт цены из того же файла.</p>
        <p class="wc1c-tip"><?= $latest ? 'Проверим последний файл '.esc_html($latest).' без записи цен.' : 'После подключения запустите обычную выгрузку из 1С.' ?></p>
        <button class="button button-primary" <?=disabled($busy,true,false)?>>Подключить и проверить файл</button>
        <details><summary>Как перейти на отдельный обмен?</summary>
        <p>Самостоятельный режим принимает цены и остатки для существующих товаров. Проверьте, как будут создаваться карточки и передаваться заказы, до отключения прежнего модуля.</p></details>
    <?php } else { ?>
        <h2>Реквизиты для 1С</h2>
        <p>Перенесите адрес, логин и пароль в настройки обмена с сайтом в 1С.</p>
        <?php if (!is_ssl() && wp_get_environment_type()!=='local') { ?><p class="wc1c-warning">Для обмена требуется HTTPS. Проверьте адрес сайта в настройках WordPress.</p><?php } ?>
        <?php foreach (['url'=>['Адрес сайта для обмена',home_url(get_option('permalink_structure') ? '/wc-1c-sync/' : '/?wc1csync=1')],'login'=>['Имя пользователя','wc1csync']] as $id=>[$title,$value]) { ?>
            <label for="wc1c-<?=$id?>"><?=esc_html($title)?></label>
            <div class="wc1c-input"><input type="text" id="wc1c-<?=$id?>" value="<?=esc_attr($value)?>" readonly>
                <button type="button" class="button wc1c-js" data-copy="wc1c-<?=$id?>" aria-label="Скопировать поле <?=esc_attr($title)?>" title="Копировать"><?=$icon('copy')?></button></div>
        <?php } ?>
        <label for="wc1c-pass"><?= $hasPassword ? 'Заменить пароль обмена' : 'Пароль обмена' ?></label>
        <div class="wc1c-input"><input id="wc1c-pass" type="password" name="pass" autocomplete="new-password" minlength="16" maxlength="72" <?= $hasPassword?'':'required' ?> placeholder="<?= $hasPassword?'Оставьте пустым, чтобы сохранить текущий':'Создайте пароль для 1С' ?>">
            <button type="button" id="wc1c-create" class="button wc1c-js">Создать</button>
            <button type="button" class="button wc1c-js" id="wc1c-show" aria-label="Показать пароль" aria-pressed="false" title="Показать пароль"><?=$icon('eye')?></button>
            <button type="button" class="button wc1c-js" data-copy="wc1c-pass" aria-label="Скопировать пароль" disabled title="Копировать"><?=$icon('copy')?></button>
        </div>
        <p class="description">Скопируйте пароль до сохранения. Позже его можно только заменить. Для своего пароля используйте 16–72 символа.</p>
        <div role="status" id="wc1c-feedback"></div>
        <div class="wc1c-actions"><button class="button button-primary" <?=disabled($busy,true,false)?>>Сохранить и продолжить <?=$icon('next')?></button></div>

    <?php } ?>
    </form>
