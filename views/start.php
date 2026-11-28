<?php $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); ?>
<?php include __DIR__ . '/_styles.php'; ?>
<div class="panel">
    <div class="panel-heading"><h3><?= lang('caravan_nav_new') ?></h3></div>
    <form class="settings caravan-form" method="post" action="<?= $action ?>" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= CSRF_TOKEN ?>">
        <div class="panel-body">
            <?= ee('CP/Alert')->get('caravan') ?>
            <p><?= lang('caravan_start_intro') ?></p>

            <fieldset>
                <div class="field-instruct">
                    <label><?= lang('caravan_bundle') ?></label>
                    <em><?= sprintf(lang('caravan_bundle_desc'), $e($uploadLimit)) ?></em>
                </div>
                <div class="field-control">
                    <label class="checkbox-label"><input type="radio" name="source" value="upload" <?= $values['source'] !== 'path' ? 'checked' : '' ?>><div class="checkbox-label__text"><?= lang('caravan_upload') ?></div></label>
                    <input type="file" name="bundle_file" accept=".zip">
                    <label class="checkbox-label"><input type="radio" name="source" value="path" <?= $values['source'] === 'path' ? 'checked' : '' ?>><div class="checkbox-label__text"><?= lang('caravan_server_path') ?></div></label>
                    <input type="text" name="bundle_path" value="<?= $e($values['bundle_path']) ?>" placeholder="/var/www/html/import/caravan-site.zip">
                </div>
            </fieldset>

            <fieldset>
                <div class="field-instruct">
                    <label for="media_path"><?= lang('caravan_media_path') ?></label>
                    <em><?= lang('caravan_media_path_desc') ?></em>
                </div>
                <div class="field-control">
                    <input type="text" id="media_path" name="media_path" value="<?= $e($values['media_path']) ?>" placeholder="/var/www/html/import-media">
                </div>
            </fieldset>

            <p class="meta-info"><?= lang('caravan_allowed_roots') ?> <code><?= $e(implode(', ', $roots)) ?></code></p>
        </div>
        <div class="panel-footer">
            <div class="form-btns">
                <button class="button button--primary" type="submit"><?= lang('caravan_verify_and_plan') ?></button>
            </div>
        </div>
    </form>
</div>
