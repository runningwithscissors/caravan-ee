<?php $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); ?>
<div class="panel">
    <div class="panel-heading">
        <div class="title-bar">
            <h3 class="title-bar__title"><?= lang('corral_nav_redirects') ?> (<?= (int) $total ?>)</h3>
            <div class="title-bar__extra-tools">
                <?php foreach ($downloads as $label => $url) : ?><a class="button button--default button--small" href="<?= $e($url) ?>"><?= $e($label) ?></a> <?php endforeach; ?>
            </div>
        </div>
    </div>
    <div class="panel-body">
        <?= ee('CP/Alert')->get('corral') ?>
        <p><?= lang('corral_redirects_intro') ?><?= $serving ? '' : ' <b>' . lang('corral_redirects_off') . '</b>' ?></p>
        <form method="get" action="<?= $e($action) ?>" class="filter-search-bar">
            <?php parse_str((string) parse_url($action, PHP_URL_QUERY), $q); foreach ($q as $k => $v) : ?><input type="hidden" name="<?= $e($k) ?>" value="<?= $e($v) ?>"><?php endforeach; ?>
            <input type="text" name="search" value="<?= $e($search) ?>" placeholder="<?= lang('corral_search') ?>">
            <button class="button button--default button--small" type="submit"><?= lang('corral_search') ?></button>
        </form>
        <form method="post" action="<?= $e($action) ?>">
            <input type="hidden" name="csrf_token" value="<?= CSRF_TOKEN ?>">
            <?php $this->embed('ee:_shared/table', $table); ?>
            <?= $pagination ?>
            <?php if ($total) : ?>
                <div class="form-btns">
                    <select name="bulk_action"><option value=""><?= lang('corral_with_selected') ?></option><option value="remove"><?= lang('corral_delete') ?></option></select>
                    <button class="button button--default button--small" type="submit"><?= lang('corral_apply') ?></button>
                </div>
            <?php endif; ?>
        </form>
    </div>
</div>
