<?php $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); ?>
<div class="panel caravan caravan-undo"
     data-slice-url="<?= $e($sliceUrl) ?>"
     data-csrf="<?= $e(CSRF_TOKEN) ?>"
     data-source="<?= $e($source) ?>"
     data-strings="<?= $e(json_encode($strings)) ?>">
    <?php $this->embed('caravan:_partials/header', ['header_title' => lang('caravan_nav_undo'), 'header_context' => $source !== '' ? sprintf($e(lang('caravan_undo_context')), '<code>' . $e($host) . '</code>') : '']); ?>
    <div class="panel-body">
        <?= ee('CP/Alert')->get('caravan') ?>
        <?php if (count($sources) > 1) : ?>
            <div class="cv-row">
                <span><?= lang('caravan_choose_source') ?></span>
                <?php foreach ($sources as $s) : ?><a class="button button--small <?= $s === $source ? 'button--primary' : 'button--default' ?>" href="<?= $e($pageUrl . (str_contains($pageUrl, '?') ? '&' : '?') . 'source=' . rawurlencode($s)) ?>"><span class="cv-mono"><?= $e(parse_url($s, PHP_URL_HOST) ?: $s) ?></span></a><?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($source !== '') : ?>
            <?php if ($deletes) : ?>
                <div class="cv-undo-summary">
                    <h4><?= lang('caravan_undo_will_delete') ?></h4>
                    <p><?= $e(implode(', ', $deletes)) ?>.</p>
                    <?php if ($keeps) : ?><p class="cv-muted"><?= $e(sprintf(lang('caravan_undo_will_keep'), implode(', ', $keeps))) ?></p><?php endif; ?>
                    <p class="cv-muted"><?= lang('caravan_undo_edited_kept') ?></p>
                </div>
            <?php endif; ?>
            <details class="cv-details cv-undo-counts">
                <summary><?= lang('caravan_undo_by_kind') ?></summary>
                <?php $this->embed('ee:_shared/table', $table); ?>
            </details>
            <?php if ($hasItems) : ?>
                <div class="cv-undo-confirm cv-stack">
                    <label class="cv-field" for="caravan-confirm">
                        <span><?= sprintf(lang('caravan_undo_confirm'), '<code>' . $e($host) . '</code>') ?></span>
                        <input type="text" id="caravan-confirm" autocomplete="off" spellcheck="false" aria-describedby="caravan-confirm-hint">
                        <span class="cv-hint" id="caravan-confirm-hint"><?= lang('caravan_undo_confirm_hint') ?></span>
                    </label>
                    <div class="form-btns">
                        <button type="button" class="button button--danger caravan-undo-start" disabled><?= $e(sprintf(lang('caravan_undo_button'), $host)) ?></button>
                    </div>
                </div>
                <div class="cv-run-locked" hidden>
                    <?= ee('CP/Alert')->makeInline('caravan-undo-locked')->asTip()->cannotClose()->addToBody(lang('caravan_locked_elsewhere'))->render() ?>
                </div>
                <p class="cv-run-live" aria-live="polite"></p>
                <div class="cv-undo-kept" hidden>
                    <h4><?= lang('caravan_undo_kept') ?></h4>
                    <ul class="cv-list cv-summary"></ul>
                </div>
                <details class="cv-details cv-undo-details" hidden>
                    <summary><?= lang('caravan_show_details') ?></summary>
                    <pre class="caravan-log"></pre>
                </details>
            <?php endif; ?>
        <?php elseif (! $sources) : ?>
            <p><?= lang('caravan_nothing_to_undo') ?></p>
        <?php endif; ?>
    </div>
</div>
