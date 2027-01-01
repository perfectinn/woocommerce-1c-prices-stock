<?php
namespace WC1CSync;
defined('ABSPATH') || exit;
$hasPassword = (bool)get_option('wc1csync_password');
$legacy = legacy();
$last = $reports[0] ?? null;
$busy = (bool)$queue;
$mode = $legacy ? 'legacy' : 'direct';
$tabs=['setup'=>'Настройка','overview'=>'Обзор','history'=>'История','orders'=>'Заказы','tools'=>'Инструменты'];
$view=$_GET['view'] ?? ($cfg['live']?'overview':'setup');
if (!is_string($view) || !isset($tabs[$view])) $view='setup';
$tabUrl=static fn(string $name)=>esc_url(add_query_arg('view',$name,self::url()));
$url=static fn(int $i)=>esc_url(add_query_arg([
    'step'=>[1=>1,2=>2,3=>2,4=>3][$i],
    'stage'=>[1=>'connect',2=>'upload',3=>'rules',4=>'review'][$i]
],self::url()));
$proof=get_option('wc1csync_proof',[]);
$hasFile=($proof['expires'] ?? 0)>time() && $last && !$last['write'] && empty($last['undo']) && empty($last['error'])
    && ($last['cfg']['source'] ?? '')===$cfg['source'] && !empty($last['counts']['offers']);
$stage=$_GET['stage'] ?? '';
$phase=$step===1?1:($step===3?4:($stage==='upload' || ($stage!=='rules' && !$hasFile && !$types && !$warehouses)?2:3));
$poll=$busy || ($connected && !$cfg['live'] && $view==='setup' && ($step===2 || ($step===3 && !$ready)));
$icon=static function(string $key): string {
    $path=[
        'sync'=>'M3 11a9 9 0 0 1 15-6l3 3m0-5v5h-5M21 13a9 9 0 0 1-15 6l-3-3m0 5v-5h5',
        'copy'=>'M9 9h12v12H9zM15 5V3H3v12h2',
        'eye'=>'M2 12Q12 -3 22 12Q12 27 2 12ZM15 12a3 3 0 1 1-6 0 3 3 0 1 1 6 0',
        'next'=>'M4 12h16m-7-7 7 7-7 7','ok'=>'m5 12 5 5 9-10',
        'setup'=>'M4 6h7m4 0h5M4 12h2m4 0h10M4 18h10m4 0h2M11 4v4m-5 2v4m8 2v4',
        'overview'=>'M3 3h7v10H3zM14 3h7v6h-7zM3 17h7v4H3zM14 13h7v8h-7z',
        'history'=>'M3 4v5h5M3 9a9 9 0 1 1 0 6m9-8v5l3 2',
        'orders'=>'M3 7l9-4 9 4v10l-9 4-9-4zM3 7l9 4 9-4m-9 4v10M8 5l9 4',
        'tools'=>'M21 5l-4 4-2-2 4-4a6 6 0 0 0-8 7l-8 8a2 2 0 0 0 3 3l8-8a6 6 0 0 0 7-8Z',
        'help'=>'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0M9 9a3 3 0 1 1 4 3l-1 1v1m0 3h.01'
    ][$key];
    return '<svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="'.$path.'"/></svg>';
};
?>
<div class="wrap wc1csync">
<header>
<div class="wc1c-brand">
    <svg aria-hidden="true" width="56" height="56" viewBox="0 0 56 56" fill="none" stroke="#bd2019" stroke-width="5.5" stroke-linejoin="round" stroke-linecap="round">
        <path d="M5 23 19 9h29L35 22H19L8 33M51 33 37 47H8l13-13h16l11-11"/>
    </svg>
    <div><h1>Синхронизация с 1С</h1><span>WooCommerce <i aria-hidden="true">/</i> CommerceML</span></div>
</div>
<a href="https://t.me/NikitaWebTeamLead" target="_blank" rel="noopener noreferrer"><?=$icon('help')?> Поддержка</a></header>
<nav class="wc1c-tabs" aria-label="Разделы плагина">
<?php foreach ($tabs as $name=>$title) { ?>
    <a href="<?=$tabUrl($name)?>" <?=$view===$name?'aria-current="page"':''?>><?=$icon($name)?><?=esc_html($title)?></a>
<?php } ?>
</nav>
<?php ReleaseNotice::render(); ?>
<?php if ($notice) echo '<div role="status" class="wc1c-message '.($notice[0]==='error'?'wc1c-warning':'').'">'.esc_html($notice[1]).'</div>'; ?>
<?php if ($warning=get_option('wc1csync_warning')) echo '<p class="wc1c-warning">'.esc_html($warning).'</p>'; ?>
<?php if (!StockPull::active() && $view==='setup' && $phase===1) { ?>
<p class="wc1c-tip">Получать остатки напрямую из 1С? <a href="<?=$tabUrl('tools')?>#wc1c-odata">Подключить OData</a></p>
<?php } ?>
<?php if (StockPull::active()) { ?>
<p class="wc1c-tip">Разрешена запись остатков из OData · <a href="<?=$tabUrl('tools')?>#wc1c-odata">Управление записью</a></p>
<?php } ?>
<div class="wc1c-bar" data-status="<?=esc_attr(wp_json_encode($status))?>" data-poll="<?=(int)$poll?>">
    <strong class="<?= $cfg['live'] && $connected ? 'wc1c-live':'' ?>"><?= $cfg['live'] ? ($connected?'Запись включена':'Подключение недоступно'):(StockPull::active()?'CommerceML без записи':'Без записи в каталог') ?></strong>
    <a href="<?=$view==='setup' && !$cfg['live']?$url($phase):$tabUrl($view)?>"><?=$icon('sync')?> Обновить статус</a>
</div>
<?php if ($busy) { ?>
<section class="wc1c-progress" aria-live="polite">
    <?php if (($queue[0]['phase'] ?? '')==='apply') { ?><p>Запись · обработано частей <?=(int)$queue[0]['part']?> из <?=(int)$queue[0]['parts']?></p><?php } ?>
    <strong>Обрабатываем <?= esc_html($queue[0]['file']) ?></strong>
    <p>В очереди <?=count($queue)?> · Проверено строк <span id="wc1c-count"><?=(int)$status['rows']?></span>. Отчёт обновится автоматически.</p>
    <details><summary>Обработка остановилась?</summary><p>Проверьте запланированные действия WooCommerce по имени wc1csync_run.</p>
        <?php self::form('run'); ?><button class="button">Повторить запуск очереди</button></form>
    </details>
</section>
<?php } ?>

<?php if ($view==='tools') require __DIR__.'/tools.php';
elseif ($view==='orders') require __DIR__.'/sales.php';
elseif ($view==='history') { ?>
<section><h2>История обмена</h2>
<?php if (!$reports) echo '<p>Здесь появятся проверки, записи и откаты после первого обмена.</p>';
foreach ($reports as $r) {
    $kind=!empty($r['undo'])?'Откат':($r['write']?'Запись':'Проверка');
    echo '<details><summary>'.esc_html($r['time'].' · '.$r['file'].' · '.$kind.(!empty($r['error'])?' · Ошибка':'')).'</summary>';
    self::report($r);
    echo '</details>';
} ?></section>
<?php } elseif ($view==='overview' || $cfg['live']) {
    if ($view==='overview') require __DIR__.'/dashboard.php'; ?>
<section>
<?php if ($cfg['live']) { ?>
    <h2><?= $connected?'Автоматический обмен включён':'Проверьте подключение' ?></h2>
    <p><?= $cfg['source']==='legacy'?'Цены обновляются после обмена действующего модуля. Остатки и заказы остаются в его ведении.':'Обмен запускается по расписанию в 1С. После загрузки файла WooCommerce обрабатывает его в фоне.' ?></p>
    <?php if (!$connected) { ?><p class="wc1c-warning">Доступность старого модуля изменилась. Остановите запись и заново выберите источник.</p><?php } ?>
    <?php self::form('stop'); ?><button class="button">Остановить запись</button></form>
    <p class="description">Чтобы изменить параметры, остановите запись. Уже выполненные изменения сохранятся.</p>

<?php } else { ?>
<h2>Настройка обмена</h2>
<a class="button button-primary" href="<?=$tabUrl('setup')?>">Продолжить настройку <?=$icon('next')?></a>
<?php } ?>
<?php if ($last && !$busy) require __DIR__.'/report.php'; ?>
</section>
<?php } else { ?>
<section class="wc1c-wizard">
<nav class="wc1c-steps" aria-label="Шаги настройки">
<?php foreach ([1=>'Подключение',2=>'Выгрузка',3=>'Цены и остатки',4=>'Запуск'] as $i=>$text) {
    $done=($i===1 && $connected) || ($i===2 && $hasFile) || ($i===3 && $ready);
    $label='<span>'.($done && $phase!==$i?$icon('ok'):'0'.$i).'</span>'.esc_html($text);
    if ($i===$phase) echo '<strong aria-current="step">'.$label.'</strong>';
    elseif (!$busy && $connected && ($i<4 || $ready)) echo '<a href="'.$url($i).'">'.$label.'</a>';
    else echo '<div>'.$label.'</div>';
} ?>
</nav>
<div class="wc1c-layout">
<div class="wc1c-content">
<?php if ($phase===1) require __DIR__.'/connection.php';
elseif ($phase===2) { ?>
    <h2>Первая выгрузка</h2>
    <p><?= $legacy?'Запустите обмен в действующем модуле.':'В 1С проверьте соединение и выгрузите предложения с ценами и остатками.' ?></p>
    <?php if (!$legacy) { ?>
    <p class="wc1c-line"><b>Пароль сохранён</b><span id="wc1c-auth"><?=$status['auth']?'1С прошла авторизацию '.esc_html(wp_date('d.m.Y в H:i',$status['auth'])):'Ожидаем первое подключение'?></span></p>
    <?php } ?>
    <?php if (!$busy) { ?>
    <?php if ($hasFile) { ?>
        <p class="wc1c-message">Последняя проверка · <?=esc_html($last['file'])?> · Предложений <?=(int)$last['counts']['offers']?> · <?=esc_html($last['time'])?></p>
    <?php } elseif (!empty($last['error'])) { ?><p class="wc1c-warning"><?=esc_html($last['error'])?></p>
    <?php } else { ?><p class="wc1c-tip">Ждём файл предложений. Статус обновляется автоматически в течение 15 минут.</p><?php } ?>
        <details <?= !$types && !$warehouses?'open':'' ?>><summary>Проверить файл вручную</summary>
            <?php self::form('preview'); ?>
            <p><?= $legacy && $latest ? 'Чтобы проверить '.esc_html($latest).', оставьте поле пустым.' : 'Выберите файл CommerceML из 1С, например offers.xml. Для import.xml сначала включите создание черновиков на шаге «Цены и остатки».' ?></p>
            <input type="file" name="xml" accept=".xml" <?= $legacy && $latest?'':'required' ?> aria-label="Файл предложений XML">
            <p class="description">До <?=esc_html(size_format(min(Queue::MAX,wp_max_upload_size())))?>. Проверка не изменяет товары.</p>
            <button class="button">Проверить XML</button></form>
        </details>

    <div class="wc1c-actions"><a class="button button-primary" href="<?=$url(3)?>"><?=$hasFile?'Выбрать данные':'Настроить вручную'?> <?=$icon('next')?></a><a href="<?=$url(1)?>">Назад</a></div>
    <?php } ?>
<?php } elseif ($phase===3) { ?>
    <h2>Что обновлять в магазине</h2>
    <p><?=$legacy?'Остатки продолжит обновлять действующий модуль.':'Укажите, как найти товары и какие данные взять из 1С.'?></p>
    <?php if (!$legacy && $status['auth']) { ?><p id="wc1c-auth">1С прошла авторизацию <?=esc_html(wp_date('d.m.Y в H:i',$status['auth']))?></p><?php } ?>
    <?php if (!$busy) require __DIR__.'/settings.php'; ?>
<?php } else { ?>
    <h2>Проверьте изменения перед запуском</h2>
    <?php if (!$ready && !$busy) { ?>
        <p class="wc1c-warning">Запись выключена. Нужна успешная проверка с выбранными параметрами. Запустите новую выгрузку из 1С или выберите XML на шаге «Выгрузка».</p>
        <a class="button" href="<?=$url(2)?>">К выгрузке</a> <a href="<?=$url(3)?>">Изменить параметры</a>
    <?php } ?>

<?php } ?>
<?php if ($last && $phase>=3 && !$busy && ($last['cfg']['source'] ?? '')===$cfg['source']) require __DIR__.'/report.php'; ?>
<?php if ($step===3 && $ready) { ?>
    <?php if (!$legacy && !$status['auth']) { ?>
        <p class="wc1c-warning">Файл проверен вручную. Соединение с 1С ещё не подтверждено. В 1С запустите проверку связи.</p>
    <?php } ?>
    <?php if (!empty($last['stats']['drafts']) && !$last['stats']['found']) { ?>
        <p class="wc1c-warning">Совпадений пока нет. После создания черновиков следующие выгрузки будут обновлять их цены и остатки. Проверьте их вручную перед публикацией.</p>
    <?php } self::form('enable'); ?>
    <p><b>Со следующей выгрузки</b> <?=esc_html(implode(' · ',array_filter([
        $cfg['type']!==''?'Цена — '.(($types[$cfg['type']]['name'] ?? '') ?: $cfg['type']):'',
        $cfg['stock']?'Остатки — '.(empty($cfg['stores']) ? ($cfg['warehouse']!==''?(($warehouses[$cfg['warehouse']]['name'] ?? '') ?: $cfg['warehouse']):'все склады') :
            (($cfg['scope']==='include'?'только ':'кроме ').implode(', ',$cfg['stores']))):'',
        !empty($cfg['reserve']) && $cfg['stock']?'Резерв '.$cfg['reserve']:'',
        !empty($cfg['drafts'])?'Создание черновиков включено':''
    ])))?></p>
    <label><input type="checkbox" name="accept" required> Я проверил данные и разрешаю обновление каталога.</label>
    <div class="wc1c-actions"><button class="button button-primary">Включить запись</button><a href="<?=$url(3)?>">Изменить параметры</a></div></form>
<?php } ?>

</div>
<?php require __DIR__.'/guide.php'; ?>
</div>
</section>
<?php } ?>
<footer><strong>Связаться с разработчиком</strong>
<a href="https://t.me/NikitaWebTeamLead" target="_blank" rel="noopener noreferrer">@NikitaWebTeamLead</a>
<a href="mailto:info@perfinn.ru">info@perfinn.ru</a><span>Версия <?=esc_html(VERSION)?></span></footer>
</div>
