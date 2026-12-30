<?php
namespace WC1CSync;
defined('ABSPATH') || exit;
?>
<details open><summary>Возможные связи товаров · <?=count($last['suggestions'])?></summary>
<p>Привязывайте GUID только после сверки карточки и вариации. Показано до 20 предложений. Для подтверждения остановите запись.</p>
<?php foreach ($last['suggestions'] as $index=>$link) {
    $pid=(int)$link['pid'];
    if (!current_user_can('edit_post',$pid) || Sync::identifier($pid,false)!=='') continue;
    $product=wc_get_product($pid);
    if (!$product) continue;
    $edit=get_edit_post_link($product->get_parent_id() ?: $pid);
    $m=$link['meta'];
?>
<div class="wc1c-link">
    <div><b><?=esc_html($m['name'])?></b> <code><?=esc_html($link['guid'])?></code>
        <br><?=esc_html(implode(' · ',array_filter([$m['sku'],$m['barcode']])))?>
        <br>Совпадение по полю «<?=esc_html($link['via'])?>» → <a href="<?=esc_url($edit)?>" target="_blank" rel="noopener">#<?=$pid?> <?=esc_html($product->get_name())?></a>
    </div>
    <?php if (!$cfg['live'] && empty($cfg['sku'])) { self::form('link'); ?>
    <input type="hidden" name="report" value="<?=esc_attr($last['id'])?>">
    <input type="hidden" name="index" value="<?=(int)$index?>">
    <button class="button">Подтвердить связь</button></form>
    <?php } ?>
</div>
<?php } ?></details>
