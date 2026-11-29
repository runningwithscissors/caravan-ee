<?php $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); ?>
<div class="panel caravan">
    <?php $this->embed('caravan:_partials/header', [
        'header_title'   => lang('caravan_nav_redirects'),
        'header_context' => $e(lang('caravan_redirects_context')),
        'header_actions' => array_map(fn ($label, $url) => ['label' => $label, 'url' => $url, 'small' => true], array_keys($downloads), $downloads),
    ]); ?>
    <div class="panel-body">
        <?= ee('CP/Alert')->get('caravan') ?>
        <?php if (! $serving) : ?>
            <?= ee('CP/Alert')->makeInline('caravan-serving')->asTip()->withTitle(lang('caravan_redirects_off'))->render() ?>
        <?php endif; ?>
        <form method="get" action="<?= $e($action) ?>" class="filter-search-bar cv-row">
            <?php parse_str((string) parse_url($action, PHP_URL_QUERY), $q); foreach ($q as $k => $v) : ?><input type="hidden" name="<?= $e($k) ?>" value="<?= $e($v) ?>"><?php endforeach; ?>
            <input type="text" name="search" value="<?= $e($search) ?>" placeholder="<?= lang('caravan_search') ?>" aria-label="<?= $e(lang('caravan_search')) ?>">
            <button class="button button--default button--small" type="submit"><?= lang('caravan_search') ?></button>
        </form>
        <form method="post" action="<?= $e($action) ?>">
            <input type="hidden" name="csrf_token" value="<?= CSRF_TOKEN ?>">
            <?php $this->embed('ee:_shared/table', $table); ?>
            <?= $pagination ?>
            <?php if ($total) : ?>
                <div class="form-btns">
                    <select name="bulk_action" aria-label="<?= $e(lang('caravan_with_selected')) ?>"><option value=""><?= lang('caravan_with_selected') ?></option><option value="remove"><?= lang('caravan_delete') ?></option></select>
                    <button class="button button--default button--small" type="submit"><?= lang('caravan_apply') ?></button>
                </div>
            <?php endif; ?>
        </form>
    </div>
</div>
