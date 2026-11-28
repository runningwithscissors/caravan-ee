<?php
$e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$dis = $planned ? '' : 'disabled';
$site = $manifest['site'] ?? [];
?>
<?php include __DIR__ . '/_styles.php'; ?>
<div class="panel">
    <div class="panel-heading">
        <div class="title-bar">
            <h3 class="title-bar__title"><?= lang('caravan_review_plan') ?>: <?= $e($site['name'] ?? '') ?></h3>
            <div class="title-bar__extra-tools">
                <a class="button button--default" href="<?= $downloadUrl ?>"><?= lang('caravan_download_plan') ?></a>
                <?php if ($planned) : ?><a class="button button--primary" href="<?= $runUrl ?>"><?= lang('caravan_run') ?></a><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="panel-body">
        <?= ee('CP/Alert')->get('caravan') ?>
        <?php foreach ($warnings as $w) : ?>
            <?= ee('CP/Alert')->makeInline('caravan-warning')->asWarning()->withTitle(lang('caravan_warning'))->addToBody($e($w))->render() ?>
        <?php endforeach; ?>
        <p>
            <?= $e($site['home'] ?? '') ?> · Caravan <?= $e($manifest['format_version'] ?? '') ?> · <?= $e($manifest['generated_at'] ?? '') ?>
            <?php if (! empty($manifest['options']['no_pii'])) : ?> · <?= lang('caravan_no_pii_note') ?><?php endif; ?>
        </p>
        <p><?= $mediaFrom ? sprintf(lang('caravan_media_from'), '<code>' . $e($mediaFrom) . '</code>') : '<b>' . lang('caravan_no_media') . '</b>' ?></p>
        <?php if (! $planned) : ?><p><b><?= lang('caravan_plan_locked') ?></b></p><?php endif; ?>

        <?php if ($dry) : ?>
            <h4><?= lang('caravan_dry_run') ?></h4>
            <table class="table">
                <thead><tr><th><?= lang('caravan_col_phase') ?></th><th><?= lang('caravan_col_result') ?></th></tr></thead>
                <tbody>
                <?php foreach ($dry->toArray()['counts'] as $phase => $counts) : if (! $counts) { continue; } ?>
                    <tr><td><?= $e(\BisonDigital\Caravan\Import\Summary::label((string) $phase)) ?></td><td><?= $e(ucfirst(\BisonDigital\Caravan\Import\Summary::sentence($counts))) ?>.</td></tr>
                <?php endforeach; ?>
                <?php foreach ($dry->previews() as $label => $lines) : ?>
                    <tr><td><?= $e($label) ?></td><td><?= implode('<br>', array_map($e, $lines)) ?></td></tr>
                <?php endforeach; ?>
                <?php foreach (\BisonDigital\Caravan\Import\Summary::notes($dry->notes(), 6) as $line) : ?>
                    <tr><td><?= lang('caravan_col_check') ?></td><td><?= $e($line) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <form method="post" action="<?= $action ?>" class="caravan-plan-form caravan-form">
            <input type="hidden" name="csrf_token" value="<?= CSRF_TOKEN ?>">

            <h4><?= lang('caravan_channels') ?></h4>
            <table class="table">
                <thead><tr><th><?= lang('caravan_col_import') ?></th><th><?= lang('caravan_col_post_type') ?></th><th><?= lang('caravan_col_short_name') ?></th><th><?= lang('caravan_col_title') ?></th><th><?= lang('caravan_col_entries') ?></th><th><?= lang('caravan_col_url_pattern') ?></th><th><?= lang('caravan_col_example') ?></th></tr></thead>
                <tbody>
                <?php foreach ($plan['channels'] as $i => $c) : ?>
                    <tr>
                        <td><input type="hidden" name="channels[<?= $i ?>][present]" value="1"><input type="checkbox" name="channels[<?= $i ?>][import]" value="y" <?= ! empty($c['import']) ? 'checked' : '' ?> <?= $dis ?>></td>
                        <td><code><?= $e($c['post_type']) ?></code><?php if (! empty($c['import_note'])): ?><br><em class="meta-info"><?= $e($c['import_note']) ?></em><?php endif; ?></td>
                        <td><input type="text" name="channels[<?= $i ?>][name]" value="<?= $e($c['name']) ?>" <?= $dis ?>></td>
                        <td><input type="text" name="channels[<?= $i ?>][title]" value="<?= $e($c['title']) ?>" <?= $dis ?>></td>
                        <td><?= (int) $c['entries'] ?></td>
                        <td><input type="text" name="channels[<?= $i ?>][url_pattern]" value="<?= $e($c['url_pattern'] ?? '') ?>" <?= $dis ?>></td>
                        <td><code><?= $e($examples[$i]) ?></code></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="meta-info"><?= lang('caravan_pattern_help') ?><?= $metacraft ? ' ' . lang('caravan_pattern_metacraft') : '' ?></p>

            <h4><?= lang('caravan_fields') ?></h4>
            <table class="table">
                <thead><tr><th><?= lang('caravan_col_import') ?></th><th><?= lang('caravan_col_group') ?></th><th><?= lang('caravan_col_short_name') ?></th><th><?= lang('caravan_col_label') ?></th><th><?= lang('caravan_col_type') ?></th><th><?= lang('caravan_col_notes') ?></th></tr></thead>
                <tbody>
                <?php foreach ($fieldRows as $row) : $s = $row['spec']; $k = md5($row['key']); ?>
                    <tr>
                        <?php if (empty($s['type'])) : ?>
                            <td>—</td><td><?= $e($row['group']) ?></td><td colspan="3"><code><?= $e($s['acf_type'] ?? '') ?></code></td><td><?= $e(lang('caravan_skipped') . ': ' . ($s['skip'] ?? '')) ?></td>
                        <?php else : ?>
                            <td><input type="checkbox" name="fields[<?= $k ?>][import]" value="y" <?= ($s['import'] ?? true) !== false ? 'checked' : '' ?> <?= $dis ?>></td>
                            <td><?= $e($row['group']) ?><?= $row['layout'] ? ' › ' . $e($row['layout']) : '' ?></td>
                            <td><input type="text" name="fields[<?= $k ?>][name]" value="<?= $e($s['name']) ?>" <?= $dis ?>></td>
                            <td><input type="text" name="fields[<?= $k ?>][label]" value="<?= $e($s['label']) ?>" <?= $dis ?>></td>
                            <td><code><?= $e(($s['acf_type'] ?? 'core') . ' → ' . $s['type']) ?></code></td>
                            <td><?= $e(! empty($s['fallback']) ? lang('caravan_fallback') . ': ' . $s['fallback'] : (! empty($s['columns']) ? implode(', ', array_column($s['columns'], 'name')) : (! empty($s['layouts']) ? implode(', ', array_column($s['layouts'], 'name')) : ''))) ?></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h4><?= lang('caravan_statuses') ?></h4>
            <table class="table">
                <thead><tr><th>WordPress</th><th>ExpressionEngine</th></tr></thead>
                <tbody>
                <?php foreach ($plan['statuses'] as $wp => $ee) : ?>
                    <tr><td><code><?= $e($wp) ?></code></td><td>
                        <select name="statuses[<?= $e($wp) ?>]" <?= $dis ?>>
                            <?php foreach ($statusOptions as $opt) : ?><option value="<?= $e($opt) ?>" <?= $opt === $ee ? 'selected' : '' ?>><?= $e($opt) ?></option><?php endforeach; ?>
                        </select>
                    </td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <fieldset>
                <div class="field-instruct"><label><?= lang('caravan_members') ?></label><em><?= lang('caravan_members_desc') ?></em></div>
                <div class="field-control">
                    <select name="members[strategy]" <?= $dis ?>>
                        <?php foreach (['match-or-assign', 'match-or-create'] as $opt) : ?><option value="<?= $opt ?>" <?= $plan['members']['strategy'] === $opt ? 'selected' : '' ?>><?= lang('caravan_' . str_replace('-', '_', $opt)) ?></option><?php endforeach; ?>
                    </select>
                    <label><?= lang('caravan_fallback_member') ?></label>
                    <select name="members[fallback_member_id]" <?= $dis ?>>
                        <?php foreach ($members as $mid => $mname) : ?><option value="<?= (int) $mid ?>" <?= (int) $plan['members']['fallback_member_id'] === (int) $mid ? 'selected' : '' ?>><?= $e($mname) ?></option><?php endforeach; ?>
                    </select>
                    <label><?= lang('caravan_member_role') ?></label>
                    <select name="members[role_id]" <?= $dis ?>>
                        <?php foreach ($roles as $rid => $rname) : ?><option value="<?= (int) $rid ?>" <?= (int) $plan['members']['role_id'] === (int) $rid ? 'selected' : '' ?>><?= $e($rname) ?></option><?php endforeach; ?>
                    </select>
                </div>
            </fieldset>

            <fieldset>
                <div class="field-instruct"><label><?= lang('caravan_files') ?></label></div>
                <div class="field-control">
                    <select name="upload_destination" <?= $dis ?>>
                        <?php foreach ($uploads as $uid => $uname) : ?><option value="<?= (int) $uid ?>" <?= (int) ($plan['upload_destination']['reuse_existing_id'] ?? 0) === (int) $uid ? 'selected' : '' ?>><?= $e($uname) ?></option><?php endforeach; ?>
                    </select>
                </div>
            </fieldset>

            <fieldset>
                <div class="field-instruct"><label><?= lang('caravan_seo') ?></label><em><?= lang('caravan_seo_desc') ?></em></div>
                <div class="field-control">
                    <label class="checkbox-label"><input type="checkbox" name="seo_enabled" value="y" <?= ! empty($plan['seo']['enabled']) ? 'checked' : '' ?> <?= $dis ?> <?= empty($plan['seo']['target']) ? 'disabled' : '' ?>><div class="checkbox-label__text"><?= lang('caravan_seo_enable') ?></div></label>
                    <select name="seo_mode" <?= $dis ?>>
                        <?php foreach (['fill-empty', 'overwrite'] as $opt) : ?><option value="<?= $opt ?>" <?= ($plan['seo']['mode'] ?? '') === $opt ? 'selected' : '' ?>><?= lang('caravan_seo_' . str_replace('-', '_', $opt)) ?></option><?php endforeach; ?>
                    </select>
                    <?php if (! empty($plan['seo']['fallback_entries'])) : ?>
                        <input type="hidden" name="seo_fallback_present" value="1">
                        <label class="checkbox-label"><input type="checkbox" name="seo_fallback" value="y" <?= ! empty($plan['seo']['fallbacks']) ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= sprintf(lang('caravan_seo_fallback'), $e(implode(', ', array_keys($plan['seo']['fallback_entries']))), (int) array_sum($plan['seo']['fallback_entries'])) ?></div></label>
                    <?php endif; ?>
                </div>
            </fieldset>

            <?php if (isset($plan['comments'])) : $cm = $plan['comments']; ?>
            <fieldset>
                <input type="hidden" name="comments_present" value="1">
                <div class="field-instruct"><label><?= lang('caravan_comments') ?></label><em><?= lang('caravan_comments_desc') ?></em></div>
                <div class="field-control">
                    <label class="checkbox-label"><input type="checkbox" name="comments_import" value="y" <?= ! empty($cm['import']) ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= sprintf(lang('caravan_comments_import'), (int) ($cm['entries'] ?? 0)) ?></div></label>
                    <label class="checkbox-label"><input type="checkbox" name="comments_pending" value="y" <?= ($cm['statuses']['pending'] ?? null) ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_comments_pending') ?></div></label>
                </div>
            </fieldset>
            <?php endif; ?>

            <?php if (isset($plan['structure'])) : $st = $plan['structure']; $mm = $st['main_menu'] ?? null; ?>
            <fieldset>
                <input type="hidden" name="structure_present" value="1">
                <div class="field-instruct"><label><?= lang('caravan_structure') ?></label><em><?= lang('caravan_structure_desc') ?><?php if ($mm) : ?><br><?= $e(($mm['why'] ?? '') === 'chosen in the control panel' ? sprintf(lang('caravan_structure_main_chosen'), $mm['name'] ?? '') : sprintf(lang('caravan_structure_main_why'), $mm['name'] ?? '', $mm['why'] ?? '')) ?><?php endif; ?></em></div>
                <div class="field-control">
                    <label class="checkbox-label"><input type="checkbox" name="structure_enabled" value="y" <?= ! empty($st['enabled']) ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_structure_enable') ?></div></label>
                    <p><?= lang('caravan_structure_main_menu') ?><br><select name="structure_main_menu" <?= $dis ?>>
                        <option value=""><?= lang('caravan_structure_no_menu') ?></option>
                        <?php foreach ($menus as $key => $label) : ?><option value="<?= $e($key) ?>" <?= $mm && ($mm['source'] . ':' . $mm['id']) === $key ? 'selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
                    </select></p>
                    <p><?= lang('caravan_structure_listing') ?><br><select name="structure_listing_post" <?= $dis ?>>
                        <option value="0"><?= lang('caravan_structure_no_listing') ?></option>
                        <?php foreach ($pages as $id => $label) : ?><option value="<?= (int) $id ?>" <?= (int) (((array) ($st['listings'] ?? []))['post'] ?? 0) === (int) $id ? 'selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
                    </select><br><em class="caravan-hint"><?= lang('caravan_structure_listing_hint') ?></em></p>
                    <p><?= lang('caravan_structure_template') ?><br><select name="structure_template_id" <?= $dis ?>>
                        <?php foreach ($templates as $id => $label) : ?><option value="<?= $e($id) ?>" <?= (string) ($st['template_id'] ?? 0) === (string) $id ? 'selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
                    </select></p>
                    <label class="checkbox-label"><input type="checkbox" name="structure_hide_unlisted" value="y" <?= ! empty($st['hide_unlisted']) ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_structure_hide') ?></div></label>
                </div>
            </fieldset>
            <?php endif; ?>

            <?php if (isset($plan['templates'])) : $tp = $plan['templates']; ?>
            <fieldset>
                <input type="hidden" name="templates_present" value="1">
                <div class="field-instruct"><label><?= lang('caravan_templates') ?></label><em><?= lang('caravan_templates_desc') ?></em></div>
                <div class="field-control">
                    <label class="checkbox-label"><input type="checkbox" name="templates_create" value="y" <?= ! empty($tp['create']) ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= sprintf(lang('caravan_templates_create'), '<code>' . $e($tp['group'] ?? 'site') . '</code>') ?></div></label>
                    <label class="checkbox-label"><input type="checkbox" name="menus_snippets" value="y" <?= ! empty($plan['menus']['snippets']) ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_menus_snippets') ?></div></label>
                </div>
            </fieldset>
            <?php endif; ?>

            <?php $content = $plan['content'] ?? []; ?>
            <fieldset>
                <div class="field-instruct"><label><?= lang('caravan_content') ?></label><em><?= lang('caravan_content_desc') ?></em></div>
                <div class="field-control">
                    <?php if (! empty($content['builder_entries'])) : ?>
                        <div><b><?= sprintf(lang('caravan_builder_html'), (int) $content['builder_entries']) ?></b>
                        <?php foreach (['clean', 'keep'] as $opt) : ?>
                            <label class="checkbox-label"><input type="radio" name="content_builder_html" value="<?= $opt ?>" <?= ($content['builder_html'] ?? 'clean') === $opt ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_builder_html_' . $opt) ?></div></label>
                        <?php endforeach; ?></div>
                    <?php endif; ?>
                    <div><b><?= lang('caravan_links') ?></b>
                    <?php foreach (['rewrite', 'keep'] as $opt) : ?>
                        <label class="checkbox-label"><input type="radio" name="content_links" value="<?= $opt ?>" <?= ($content['links'] ?? 'rewrite') === $opt ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_links_' . $opt) ?></div></label>
                    <?php endforeach; ?></div>
                    <?php if (! empty($content['form_entries'])) : ?>
                        <div><b><?= sprintf(lang('caravan_forms'), (int) $content['form_entries']) ?></b>
                        <?php foreach (['keep', 'remove'] as $opt) : ?>
                            <label class="checkbox-label"><input type="radio" name="content_forms" value="<?= $opt ?>" <?= ($content['forms'] ?? 'keep') === $opt ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_forms_' . $opt) ?></div></label>
                        <?php endforeach; ?></div>
                    <?php endif; ?>
                </div>
            </fieldset>

            <fieldset>
                <div class="field-instruct"><label><?= lang('caravan_redirects') ?></label><em><?= $e($plan['redirects']['note'] ?? '') ?></em></div>
                <div class="field-control">
                    <label class="checkbox-label"><input type="checkbox" name="redirects_enabled" value="y" <?= ! empty($plan['redirects']['enabled']) ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_redirects_enable') ?></div></label>
                </div>
            </fieldset>

            <?php if (! empty($plan['unassigned_field_groups'])) : ?>
                <p class="meta-info"><?php foreach ($plan['unassigned_field_groups'] as $g) : ?><?= $e(sprintf(lang('caravan_unassigned_group'), $g['title'], $g['reason'])) ?><br><?php endforeach; ?></p>
            <?php endif; ?>

            <?php if ($planned) : ?>
                <div class="form-btns">
                    <button class="button button--default" type="submit" name="action" value="save"><?= lang('caravan_save_plan') ?></button>
                    <button class="button button--default" type="submit" name="action" value="dry_run"><?= lang('caravan_save_and_dry_run') ?></button>
                </div>
            <?php endif; ?>
        </form>

        <?php if ($planned) : ?>
            <form method="post" action="<?= $action ?>" enctype="multipart/form-data" class="caravan-plan-upload">
                <input type="hidden" name="csrf_token" value="<?= CSRF_TOKEN ?>">
                <input type="hidden" name="action" value="upload">
                <fieldset>
                    <div class="field-instruct"><label><?= lang('caravan_upload_plan') ?></label><em><?= lang('caravan_upload_plan_desc') ?></em></div>
                    <div class="field-control"><input type="file" name="plan_file" accept=".json"> <button class="button button--default" type="submit"><?= lang('caravan_upload') ?></button></div>
                </fieldset>
            </form>
        <?php endif; ?>
    </div>
</div>
