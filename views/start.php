<?php $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); ?>
<div class="panel">
    <div class="panel-heading"><h3><?= lang('corral_nav_new') ?></h3></div>
    <form class="settings" method="post" action="<?= $action ?>" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= CSRF_TOKEN ?>">
        <div class="panel-body">
            <?= ee('CP/Alert')->get('corral') ?>
            <p><?= lang('corral_start_intro') ?></p>

            <fieldset>
                <div class="field-instruct">
                    <label><?= lang('corral_bundle') ?></label>
                    <em><?= sprintf(lang('corral_bundle_desc'), $e($uploadLimit)) ?></em>
                </div>
                <div class="field-control">
                    <label class="checkbox-label"><input type="radio" name="source" value="upload" <?= $values['source'] !== 'path' ? 'checked' : '' ?>> <?= lang('corral_upload') ?></label>
                    <input type="file" name="bundle_file" accept=".zip">
                    <label class="checkbox-label"><input type="radio" name="source" value="path" <?= $values['source'] === 'path' ? 'checked' : '' ?>> <?= lang('corral_server_path') ?></label>
                    <input type="text" name="bundle_path" value="<?= $e($values['bundle_path']) ?>" placeholder="/var/www/html/import/caravan-site.zip">
                </div>
            </fieldset>

            <fieldset>
                <div class="field-instruct">
                    <label for="media_path"><?= lang('corral_media_path') ?></label>
                    <em><?= lang('corral_media_path_desc') ?></em>
                </div>
                <div class="field-control">
                    <input type="text" id="media_path" name="media_path" value="<?= $e($values['media_path']) ?>" placeholder="/var/www/html/import-media">
                </div>
            </fieldset>

            <p class="meta-info"><?= lang('corral_allowed_roots') ?> <code><?= $e(implode(', ', $roots)) ?></code></p>
        </div>
        <div class="panel-footer">
            <div class="form-btns">
                <button class="button button--primary" type="submit"><?= lang('corral_verify_and_plan') ?></button>
            </div>
        </div>
    </form>
</div>
