<?php
namespace WC1CSync;
defined('ABSPATH') || exit;
$success=(int)get_option('wc1csync_success');
$stats=$last['stats'] ?? [];
$hasData=$last && empty($last['undo']) && isset($last['counts']);
$issues=($stats['errors'] ?? 0)+($stats['conflicts'] ?? 0)+($stats['ambiguous'] ?? 0)+($stats['blocked'] ?? 0)+($last['counts']['invalid'] ?? 0)+(int)!empty($last['error']);
?>
<section class="wc1c-overview">
    <div class="wc1c-heading">
        <h2>Обзор обмена</h2>
        <span>Последняя успешная обработка в режиме записи · <?= $success?esc_html(wp_date('d.m.Y H:i',$success)):'пока нет данных' ?></span>
    </div>
    <?php if ($last) { ?>
        <p><?=esc_html($last['file'])?> · <?=esc_html($last['time'])?> · <?=!empty($last['undo'])?'Откат':($last['write']?'Запись':'Предпросмотр')?></p>
        <dl>
        <?php foreach ([
            'Предложений'=>$hasData?$last['counts']['offers']:null,
            'Сопоставлено'=>$hasData?$stats['found']:null,
            'Без связи'=>$hasData?$stats['missing']:null,
            $last['write']?'Изменено цен':'Изменится цен'=>$stats['prices'],
            $last['write']?'Остатков изменено':'Остатков к изменению'=>$stats['stock'],
            'Ошибки и конфликты'=>$issues
        ] as $caption=>$number) { ?>
            <div><dt><?=esc_html($caption)?></dt><dd class="<?=$number && in_array($caption,['Без связи','Ошибки и конфликты'],true)?'wc1c-alert':''?>"><?=$number===null?'—':esc_html(number_format_i18n($number))?></dd></div>
        <?php } ?>
        </dl>
        <?php if (!empty($last['error'])) { ?><p class="wc1c-warning"><?=esc_html($last['error'])?></p><?php } ?>
    <?php } else { ?><p>После первого файла здесь появится статистика по ценам, остаткам и связям товаров.</p><?php } ?>
    <div class="wc1c-actions">
        <?php if ($last && !$busy) { ?><a href="#wc1c-report">Посмотреть изменения</a><?php } ?>
        <a href="<?=$tabUrl('tools')?>#wc1c-health">Диагностика</a>
        <a href="<?=$tabUrl('tools')?>#wc1c-undo">Откат</a>
        <a href="<?=$tabUrl('tools')?>#wc1c-notify">Уведомления</a>
    </div>
</section>
