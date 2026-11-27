<div class="panel">
    <div class="panel-heading">
        <div class="title-bar">
            <h3 class="title-bar__title"><?= lang('caravan_nav_imports') ?></h3>
            <div class="title-bar__extra-tools">
                <a class="button button--primary" href="<?= $newUrl ?>"><?= lang('caravan_nav_new') ?></a>
            </div>
        </div>
    </div>
    <div class="panel-body">
        <?= ee('CP/Alert')->get('caravan') ?>
        <p><?= lang('caravan_imports_intro') ?></p>
        <?php $this->embed('ee:_shared/table', $table); ?>
    </div>
</div>
