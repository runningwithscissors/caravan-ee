<?php $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); ?>
<div class="panel caravan-undo"
     data-slice-url="<?= $e($sliceUrl) ?>"
     data-csrf="<?= $e(CSRF_TOKEN) ?>"
     data-source="<?= $e($source) ?>"
     data-strings="<?= $e(json_encode($strings)) ?>">
    <div class="panel-heading"><h3><?= lang('caravan_nav_undo') ?></h3></div>
    <div class="panel-body">
        <?= ee('CP/Alert')->get('caravan') ?>
        <?php if (count($sources) > 1) : ?>
            <p><?= lang('caravan_choose_source') ?>
            <?php foreach ($sources as $s) : ?><a class="button button--small button--default" href="<?= $e($pageUrl . (str_contains($pageUrl, '?') ? '&' : '?') . 'source=' . rawurlencode($s)) ?>"><?= $e($s) ?></a> <?php endforeach; ?></p>
        <?php endif; ?>
        <?php if ($source !== '') : ?>
            <p><?= sprintf(lang('caravan_undo_intro'), '<b>' . $e($source) . '</b>') ?></p>
            <?php $this->embed('ee:_shared/table', $table); ?>
            <?php if ($hasItems) : ?>
                <fieldset>
                    <div class="field-instruct"><label for="caravan-confirm"><?= sprintf(lang('caravan_undo_confirm'), '<code>' . $e($host) . '</code>') ?></label></div>
                    <div class="field-control"><input type="text" id="caravan-confirm" autocomplete="off"></div>
                </fieldset>
                <div class="form-btns"><button type="button" class="button button--danger caravan-undo-start"><?= lang('caravan_undo_button') ?></button></div>
                <p class="caravan-live" aria-live="polite"></p>
                <pre class="caravan-log"></pre>
            <?php endif; ?>
        <?php elseif (! $sources) : ?>
            <p><?= lang('caravan_nothing_to_undo') ?></p>
        <?php endif; ?>
    </div>
</div>
