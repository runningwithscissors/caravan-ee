<?php $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); ?>
<div class="panel caravan">
    <?php $this->embed('caravan:_partials/header', [
        'header_title'   => lang('caravan_nav_new'),
        'header_context' => $e(lang('caravan_start_context')),
    ]); ?>
    <form class="settings" method="post" action="<?= $action ?>" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= CSRF_TOKEN ?>">
        <div class="panel-body cv-start-form">
            <?php $this->embed('caravan:_partials/steps', ['current' => 'bundle', 'job' => null]); ?>
            <?= ee('CP/Alert')->get('caravan') ?>

            <div>
                <fieldset>
                    <div class="field-instruct">
                        <label><?= lang('caravan_bundle') ?></label>
                        <em><?= sprintf(lang('caravan_bundle_desc'), $e($uploadLimit)) ?></em>
                    </div>
                    <div class="field-control">
                        <div class="cv-option-group">
                            <label class="checkbox-label"><input type="radio" name="source" value="upload" <?= $values['source'] !== 'path' ? 'checked' : '' ?>><div class="checkbox-label__text"><?= lang('caravan_upload') ?></div></label>
                            <input type="file" class="cv-option-input" name="bundle_file" accept=".zip" aria-label="<?= $e(lang('caravan_upload')) ?>" <?= $values['source'] === 'path' ? 'disabled' : '' ?>>
                        </div>
                        <div class="cv-option-group">
                            <label class="checkbox-label"><input type="radio" name="source" value="path" <?= $values['source'] === 'path' ? 'checked' : '' ?>><div class="checkbox-label__text"><?= lang('caravan_server_path') ?></div></label>
                            <input type="text" class="cv-mono cv-option-input" name="bundle_path" value="<?= $e($values['bundle_path']) ?>" placeholder="/var/www/html/import/caravan-site.zip" aria-label="<?= $e(lang('caravan_server_path')) ?>" <?= $values['source'] !== 'path' ? 'disabled' : '' ?>>
                        </div>
                    </div>
                </fieldset>

                <fieldset>
                    <div class="field-instruct">
                        <label for="media_path"><?= lang('caravan_media_path') ?></label>
                        <em><?= lang('caravan_media_path_desc') ?></em>
                    </div>
                    <div class="field-control">
                        <input type="text" class="cv-mono" id="media_path" name="media_path" value="<?= $e($values['media_path']) ?>" placeholder="/var/www/html/import-media">
                    </div>
                </fieldset>
            </div>

            <div>
                <p class="cv-muted"><?= lang('caravan_allowed_roots') ?></p>
                <ul class="cv-list cv-muted"><?php foreach ($roots as $root) : ?><li><code><?= $e($root) ?></code></li><?php endforeach; ?></ul>
            </div>
        </div>
        <div class="panel-footer">
            <div class="form-btns">
                <button class="button button--primary" type="submit"><?= lang('caravan_verify_and_plan') ?></button>
            </div>
        </div>
    </form>
</div>
