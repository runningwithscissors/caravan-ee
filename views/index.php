<div class="panel caravan">
    <?php $this->embed('caravan:_partials/header', [
        'header_title'   => lang('caravan_nav_imports'),
        'header_context' => sprintf(lang('caravan_imports_context'), '<code>caravan:resume &lt;job&gt;</code>'),
        'header_actions' => [['label' => lang('caravan_nav_new'), 'url' => $newUrl, 'style' => 'primary']],
    ]); ?>
    <div class="panel-body">
        <?= ee('CP/Alert')->get('caravan') ?>
        <?php $this->embed('ee:_shared/table', $table); ?>
        <?= $pagination ?? '' ?>
    </div>
</div>
