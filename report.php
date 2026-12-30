<?php
namespace WC1CSync;
defined('ABSPATH') || exit;
?>
    <div class="wc1c-report" id="wc1c-report"><h3>Последний отчёт</h3>
    <?php if (!$cfg['live'] && $last['cfg']!==$cfg) echo '<p class="wc1c-warning">Этот отчёт относится к предыдущим настройкам.</p>';
    self::report($last);
    if (!empty($last['suggestions']) && empty($last['error'])) require __DIR__.'/suggestions.php';
    if (empty($last['error']) && !empty($last['counts']['offers']) && empty($last['stats']['drafts']) && !$last['stats']['found'] && ($last['cfg']['type'] || $last['cfg']['stock'])) {
        echo '<p class="wc1c-warning">Нет совпадений. В карточке товара откройте «Запасы» и проверьте выбранный идентификатор. Каждой вариации нужен свой код.</p>';
    }
    if (empty($last['error']) && !empty($last['counts']['offers']) && !$last['counts']['with_price']) {
        echo '<p>В файле нет цен. Для их обновления выгрузите цены из 1С отдельным пакетом.</p>';
    } ?>
    </div>
