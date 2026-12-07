<?php
$e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$dis = $planned ? '' : 'disabled';
$site = $manifest['site'] ?? [];
$on = fn ($v) => lang($v ? 'caravan_on' : 'caravan_off');
$dryArray = $dry ? $dry->toArray() : null;
$previews = $dry ? $dry->previews() : [];
$Summary = \BisonDigital\Caravan\Import\Summary::class;

$importedChannels = count(array_filter($plan['channels'], fn ($c) => ! empty($c['import'])));
$fieldCount = count(array_filter($fieldRows, fn ($r) => ! empty($r['spec']['type']) && ($r['spec']['import'] ?? true) !== false));
$warningCount = count($warnings) + ($reimport ? 1 : 0);

// Section list: id => [label, state shown in the nav]
$sections = ['summary' => [lang('caravan_summary'), '']];
$sections['warnings'] = [lang('caravan_warnings'), $warningCount ? (string) $warningCount : lang('caravan_none')];
$sections['channels'] = [lang('caravan_channels'), sprintf(lang('caravan_n_of'), $importedChannels, count($plan['channels']))];
$sections['fields'] = [lang('caravan_fields'), (string) $fieldCount];
$sections['statuses'] = [lang('caravan_statuses'), (string) count($plan['statuses'])];
$sections['members'] = [lang('caravan_members'), ''];
$sections['files'] = [lang('caravan_files'), $mediaFrom ? '' : lang('caravan_none')];
$sections['seo'] = [lang('caravan_seo'), $on(! empty($plan['seo']['enabled']))];
if (isset($plan['comments'])) {
    $sections['comments'] = [lang('caravan_comments'), $on(! empty($plan['comments']['import']))];
}
if (isset($plan['structure'])) {
    $sections['structure'] = [lang('caravan_structure'), $on(! empty($plan['structure']['enabled']))];
}
if (isset($plan['templates'])) {
    $sections['templates'] = [lang('caravan_templates_menus'), $on(! empty($plan['templates']['create']))];
}
$sections['content'] = [lang('caravan_content'), ''];
$sections['redirects'] = [lang('caravan_redirects'), $on(! empty($plan['redirects']['enabled']))];
$sections['planfile'] = [lang('caravan_plan_file'), ''];

// Dry-run previews shown inside the section they belong to.
$preview = function (string $label) use ($previews, $e) {
    if (empty($previews[$label])) {
        return '';
    }

    return '<div class="cv-dry"><b>' . $e(lang('caravan_dry_run')) . ': ' . $e($label) . '</b><ul class="cv-list">'
        . implode('', array_map(fn ($l) => '<li>' . $e($l) . '</li>', $previews[$label])) . '</ul></div>';
};
$exists = '<span class="cv-badge cv-badge--updated"><i class="fal fa-link fa-fw" aria-hidden="true"></i>' . $e(lang('caravan_exists_in_ee')) . '</span>';
?>
<div class="panel caravan">
    <?php $this->embed('caravan:_partials/header', [
        'header_title'   => lang('caravan_review_plan'),
        'header_context' => $e($site['name'] ?? '') . ' · <code>' . $e($site['home'] ?? '') . '</code> · Caravan ' . $e($manifest['format_version'] ?? '') . (! empty($manifest['options']['no_pii']) ? ' · ' . lang('caravan_no_pii_note') : ''),
    ]); ?>
    <div class="panel-body">
        <?php $this->embed('caravan:_partials/steps', ['current' => 'plan', 'job' => $context]); ?>
        <?= ee('CP/Alert')->get('caravan') ?>
        <?php if (! $planned) : ?>
            <?= ee('CP/Alert')->makeInline('caravan-locked')->asTip()->withTitle(lang('caravan_plan_locked'))->render() ?>
        <?php endif; ?>

        <div class="cv-plan">
            <div class="cv-plan__layout">
                <nav class="cv-plan__nav" aria-label="<?= $e(lang('caravan_plan_sections')) ?>">
                    <ol class="cv-list">
                        <?php foreach ($sections as $id => [$label, $state]) : ?>
                            <li><a href="#cv-<?= $id ?>" data-section="<?= $id ?>"><span><?= $e($label) ?></span><?php if ($state !== '') : ?><span class="cv-plan__count<?= $id === 'warnings' && $warningCount ? ' is-warning' : '' ?>"><?= $e($state) ?></span><?php endif; ?></a></li>
                        <?php endforeach; ?>
                    </ol>
                </nav>

                <div class="cv-plan__main">
                    <form method="post" action="<?= $action ?>" id="caravan-plan-form" class="caravan-plan-form">
                        <input type="hidden" name="csrf_token" value="<?= CSRF_TOKEN ?>">

                        <section class="cv-section" id="cv-summary">
                            <h4><?= lang('caravan_summary') ?></h4>
                            <ul class="cv-list cv-summary">
                                <?php foreach ($summary as $line) : ?><li><?= $e($line) ?></li><?php endforeach; ?>
                                <li><?= $mediaFrom ? sprintf(lang('caravan_media_from'), '<code>' . $e($mediaFrom) . '</code>') : '<b>' . lang('caravan_no_media') . '</b>' ?></li>
                            </ul>
                            <?php if ($dryArray) : ?>
                                <div class="cv-dry">
                                    <b><?= $e(sprintf(lang('caravan_dry_run_at'), $dryAt)) ?></b>
                                    <ul class="cv-list">
                                        <?php foreach ($dryArray['counts'] as $phase => $counts) : if (! $counts) { continue; } ?>
                                            <li><span class="cv-muted"><?= $e($Summary::label((string) $phase)) ?>:</span> <?= $e(ucfirst($Summary::sentence($counts))) ?>.</li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            <?php elseif ($planned) : ?>
                                <p class="cv-muted"><?= lang('caravan_not_checked') ?></p>
                            <?php endif; ?>
                        </section>

                        <section class="cv-section" id="cv-warnings">
                            <h4><?= lang('caravan_warnings') ?></h4>
                            <?php if ($reimport) : ?>
                                <?= ee('CP/Alert')->makeInline('caravan-reimport')->asWarning()->withTitle(lang('caravan_reimport_title'))->addToBody($e($reimport))->render() ?>
                            <?php endif; ?>
                            <?php foreach ($warnings as $w) : ?>
                                <?= ee('CP/Alert')->makeInline('caravan-warning')->asWarning()->withTitle(lang('caravan_warning'))->addToBody($e($w))->render() ?>
                            <?php endforeach; ?>
                            <?php if ($dry) : foreach ($Summary::notes($dry->notes(), 6) as $line) : ?>
                                <?= ee('CP/Alert')->makeInline('caravan-check')->asTip()->withTitle(lang('caravan_checks'))->addToBody($e($line))->render() ?>
                            <?php endforeach; endif; ?>
                            <?php if (! $warningCount && ! $dry) : ?><p class="cv-muted"><?= lang('caravan_none') ?></p><?php endif; ?>
                        </section>

                        <section class="cv-section" id="cv-channels">
                            <h4><?= lang('caravan_channels') ?></h4>
                            <div class="cv-table-scroll">
                            <table>
                                <thead><tr><th><?= lang('caravan_col_import') ?></th><th><?= lang('caravan_col_post_type') ?></th><th><?= lang('caravan_col_short_name') ?></th><th><?= lang('caravan_col_title') ?></th><th class="cv-num"><?= lang('caravan_col_entries') ?></th><th><?= lang('caravan_col_url_pattern') ?></th><th><?= lang('caravan_col_example') ?></th></tr></thead>
                                <tbody>
                                <?php foreach ($plan['channels'] as $i => $c) : ?>
                                    <tr<?= empty($c['import']) ? ' class="is-skipped"' : '' ?>>
                                        <td><input type="hidden" name="channels[<?= $i ?>][present]" value="1"><input type="checkbox" name="channels[<?= $i ?>][import]" value="y" aria-label="<?= $e(lang('caravan_col_import') . ' ' . $c['post_type']) ?>" <?= ! empty($c['import']) ? 'checked' : '' ?> <?= $dis ?>></td>
                                        <td><code><?= $e($c['post_type']) ?></code><?php if (! empty($c['import_note'])) : ?><span class="cv-hint"><?= $e($c['import_note']) ?></span><?php endif; ?></td>
                                        <td><input type="text" class="cv-mono" name="channels[<?= $i ?>][name]" value="<?= $e($c['name']) ?>" aria-label="<?= $e(lang('caravan_col_short_name')) ?>" <?= $dis ?>><?php if (isset($existingChannels[$c['name']])) : ?><div class="cv-cell-note"><?= $exists ?></div><?php endif; ?></td>
                                        <td><input type="text" name="channels[<?= $i ?>][title]" value="<?= $e($c['title']) ?>" aria-label="<?= $e(lang('caravan_col_title')) ?>" <?= $dis ?>></td>
                                        <td class="cv-num"><?= (int) $c['entries'] ?></td>
                                        <td><input type="text" class="cv-mono" name="channels[<?= $i ?>][url_pattern]" value="<?= $e($c['url_pattern'] ?? '') ?>" aria-label="<?= $e(lang('caravan_col_url_pattern')) ?>" <?= $dis ?>></td>
                                        <td><code><?= $e($examples[$i]) ?></code></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                            </div>
                            <p class="cv-hint"><?= lang('caravan_pattern_help') ?><?= $metacraft ? ' ' . lang('caravan_pattern_metacraft') : '' ?></p>
                        </section>

                        <section class="cv-section" id="cv-fields">
                            <h4><?= lang('caravan_fields') ?></h4>
                            <div class="cv-table-scroll">
                            <table>
                                <thead><tr><th><?= lang('caravan_col_import') ?></th><th><?= lang('caravan_col_group') ?></th><th><?= lang('caravan_col_short_name') ?></th><th><?= lang('caravan_col_label') ?></th><th>WordPress</th><th>ExpressionEngine</th><th><?= lang('caravan_col_notes') ?></th></tr></thead>
                                <tbody>
                                <?php foreach ($fieldRows as $row) : $s = $row['spec']; $k = md5($row['key']); ?>
                                    <?php if (empty($s['type'])) : ?>
                                        <tr class="is-skipped">
                                            <td><span class="cv-badge"><i class="fal fa-minus-circle fa-fw" aria-hidden="true"></i><?= lang('caravan_skipped') ?></span></td>
                                            <td><?= $e($row['group']) ?></td><td>—</td><td>—</td>
                                            <td><code><?= $e($s['acf_type'] ?? '') ?></code></td><td>—</td>
                                            <td><?= $e($s['skip'] ?? '') ?></td>
                                        </tr>
                                    <?php else : ?>
                                        <tr<?= ($s['import'] ?? true) === false ? ' class="is-skipped"' : '' ?>>
                                            <td><input type="checkbox" name="fields[<?= $k ?>][import]" value="y" aria-label="<?= $e(lang('caravan_col_import') . ' ' . $s['name']) ?>" <?= ($s['import'] ?? true) !== false ? 'checked' : '' ?> <?= $dis ?>></td>
                                            <td><?= $e($row['group']) ?><?= $row['layout'] ? ' › ' . $e($row['layout']) : '' ?></td>
                                            <td><input type="text" class="cv-mono" name="fields[<?= $k ?>][name]" value="<?= $e($s['name']) ?>" aria-label="<?= $e(lang('caravan_col_short_name')) ?>" <?= $dis ?>><?php if (isset($existingFields[$s['name']])) : ?><div class="cv-cell-note"><?= $exists ?></div><?php endif; ?></td>
                                            <td><input type="text" name="fields[<?= $k ?>][label]" value="<?= $e($s['label']) ?>" aria-label="<?= $e(lang('caravan_col_label')) ?>" <?= $dis ?>></td>
                                            <td><code><?= $e($s['acf_type'] ?? 'core') ?></code></td>
                                            <td><code><?= $e($s['type']) ?></code></td>
                                            <td><?= $e(! empty($s['fallback']) ? lang('caravan_fallback') . ': ' . $s['fallback'] : (! empty($s['columns']) ? implode(', ', array_column($s['columns'], 'name')) : (! empty($s['layouts']) ? implode(', ', array_column($s['layouts'], 'name')) : ''))) ?></td>
                                        </tr>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                            </div>
                            <?php if (! empty($plan['unassigned_field_groups'])) : ?>
                                <ul class="cv-list cv-hint"><?php foreach ($plan['unassigned_field_groups'] as $g) : ?><li><?= $e(sprintf(lang('caravan_unassigned_group'), $g['title'], $g['reason'])) ?></li><?php endforeach; ?></ul>
                            <?php endif; ?>
                        </section>

                        <section class="cv-section" id="cv-statuses">
                            <h4><?= lang('caravan_statuses') ?></h4>
                            <table class="cv-table-narrow">
                                <thead><tr><th>WordPress</th><th>ExpressionEngine</th></tr></thead>
                                <tbody>
                                <?php foreach ($plan['statuses'] as $wp => $ee) : ?>
                                    <tr><td><code><?= $e($wp) ?></code></td><td>
                                        <select name="statuses[<?= $e($wp) ?>]" aria-label="<?= $e('ExpressionEngine: ' . $wp) ?>" <?= $dis ?>>
                                            <?php foreach ($statusOptions as $opt) : ?><option value="<?= $e($opt) ?>" <?= $opt === $ee ? 'selected' : '' ?>><?= $e($opt) ?></option><?php endforeach; ?>
                                        </select>
                                    </td></tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </section>

                        <section class="cv-section" id="cv-members">
                            <h4><?= lang('caravan_members') ?></h4>
                            <p class="cv-hint"><?= lang('caravan_members_desc') ?></p>
                            <div class="cv-fields">
                                <label class="cv-field"><span><?= lang('caravan_members') ?></span>
                                    <select name="members[strategy]" <?= $dis ?>>
                                        <?php foreach (['match-or-assign', 'match-or-create'] as $opt) : ?><option value="<?= $opt ?>" <?= $plan['members']['strategy'] === $opt ? 'selected' : '' ?>><?= lang('caravan_' . str_replace('-', '_', $opt)) ?></option><?php endforeach; ?>
                                    </select></label>
                                <label class="cv-field"><span><?= lang('caravan_fallback_member') ?></span>
                                    <select name="members[fallback_member_id]" <?= $dis ?>>
                                        <?php foreach ($members as $mid => $mname) : ?><option value="<?= (int) $mid ?>" <?= (int) $plan['members']['fallback_member_id'] === (int) $mid ? 'selected' : '' ?>><?= $e($mname) ?></option><?php endforeach; ?>
                                    </select></label>
                                <label class="cv-field"><span><?= lang('caravan_member_role') ?></span>
                                    <select name="members[role_id]" <?= $dis ?>>
                                        <?php foreach ($roles as $rid => $rname) : ?><option value="<?= (int) $rid ?>" <?= (int) $plan['members']['role_id'] === (int) $rid ? 'selected' : '' ?>><?= $e($rname) ?></option><?php endforeach; ?>
                                    </select></label>
                            </div>
                        </section>

                        <section class="cv-section" id="cv-files">
                            <h4><?= lang('caravan_files') ?></h4>
                            <div class="cv-fields">
                                <label class="cv-field"><span><?= lang('caravan_upload_destination') ?></span>
                                    <select name="upload_destination" <?= $dis ?>>
                                        <?php foreach ($uploads as $uid => $uname) : ?><option value="<?= (int) $uid ?>" <?= (int) ($plan['upload_destination']['reuse_existing_id'] ?? 0) === (int) $uid ? 'selected' : '' ?>><?= $e($uname) ?></option><?php endforeach; ?>
                                    </select></label>
                            </div>
                        </section>

                        <section class="cv-section" id="cv-seo">
                            <h4><?= lang('caravan_seo') ?></h4>
                            <p class="cv-hint"><?= lang('caravan_seo_desc') ?></p>
                            <div class="cv-stack">
                                <label class="checkbox-label"><input type="checkbox" name="seo_enabled" value="y" <?= ! empty($plan['seo']['enabled']) ? 'checked' : '' ?> <?= $dis ?> <?= empty($plan['seo']['target']) ? 'disabled' : '' ?>><div class="checkbox-label__text"><?= lang('caravan_seo_enable') ?></div></label>
                                <label class="cv-field"><span><?= lang('caravan_seo_mode') ?></span>
                                    <select name="seo_mode" <?= $dis ?>>
                                        <?php foreach (['fill-empty', 'overwrite'] as $opt) : ?><option value="<?= $opt ?>" <?= ($plan['seo']['mode'] ?? '') === $opt ? 'selected' : '' ?>><?= lang('caravan_seo_' . str_replace('-', '_', $opt)) ?></option><?php endforeach; ?>
                                    </select></label>
                                <?php if (! empty($plan['seo']['fallback_entries'])) : ?>
                                    <input type="hidden" name="seo_fallback_present" value="1">
                                    <label class="checkbox-label"><input type="checkbox" name="seo_fallback" value="y" <?= ! empty($plan['seo']['fallbacks']) ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= sprintf(lang('caravan_seo_fallback'), $e(implode(', ', array_keys($plan['seo']['fallback_entries']))), (int) array_sum($plan['seo']['fallback_entries'])) ?></div></label>
                                <?php endif; ?>
                            </div>
                        </section>

                        <?php if (isset($plan['comments'])) : $cm = $plan['comments']; ?>
                        <section class="cv-section" id="cv-comments">
                            <input type="hidden" name="comments_present" value="1">
                            <h4><?= lang('caravan_comments') ?></h4>
                            <p class="cv-hint"><?= lang('caravan_comments_desc') ?></p>
                            <div class="cv-stack">
                                <label class="checkbox-label"><input type="checkbox" name="comments_import" value="y" <?= ! empty($cm['import']) ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= sprintf(lang('caravan_comments_import'), (int) ($cm['entries'] ?? 0)) ?></div></label>
                                <label class="checkbox-label"><input type="checkbox" name="comments_pending" value="y" <?= ($cm['statuses']['pending'] ?? null) ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_comments_pending') ?></div></label>
                            </div>
                            <?php if ($dryArray && ! empty($dryArray['counts']['comments'])) : ?>
                                <div class="cv-dry"><b><?= lang('caravan_dry_run') ?>:</b> <?= $e(ucfirst($Summary::sentence($dryArray['counts']['comments']))) ?>.</div>
                            <?php endif; ?>
                        </section>
                        <?php endif; ?>

                        <?php if (isset($plan['structure'])) : $st = $plan['structure']; $mm = $st['main_menu'] ?? null; ?>
                        <section class="cv-section" id="cv-structure">
                            <input type="hidden" name="structure_present" value="1">
                            <h4><?= lang('caravan_structure') ?></h4>
                            <p class="cv-hint"><?= lang('caravan_structure_desc') ?><?php if ($mm) : ?> <?= $e(($mm['why'] ?? '') === 'chosen in the control panel' ? sprintf(lang('caravan_structure_main_chosen'), $mm['name'] ?? '') : sprintf(lang('caravan_structure_main_why'), $mm['name'] ?? '', $mm['why'] ?? '')) ?><?php endif; ?></p>
                            <div class="cv-stack">
                                <label class="checkbox-label"><input type="checkbox" name="structure_enabled" value="y" <?= ! empty($st['enabled']) ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_structure_enable') ?></div></label>
                                <div class="cv-fields">
                                    <label class="cv-field"><span><?= lang('caravan_structure_main_menu') ?></span>
                                        <select name="structure_main_menu" <?= $dis ?>>
                                            <option value=""><?= lang('caravan_structure_no_menu') ?></option>
                                            <?php foreach ($menus as $key => $label) : ?><option value="<?= $e($key) ?>" <?= $mm && ($mm['source'] . ':' . $mm['id']) === $key ? 'selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
                                        </select></label>
                                    <label class="cv-field"><span><?= lang('caravan_structure_listing') ?></span>
                                        <select name="structure_listing_post" <?= $dis ?>>
                                            <option value="0"><?= lang('caravan_structure_no_listing') ?></option>
                                            <?php foreach ($pages as $id => $label) : ?><option value="<?= (int) $id ?>" <?= (int) (((array) ($st['listings'] ?? []))['post'] ?? 0) === (int) $id ? 'selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
                                        </select><span class="cv-hint"><?= lang('caravan_structure_listing_hint') ?></span></label>
                                    <label class="cv-field"><span><?= lang('caravan_structure_template') ?></span>
                                        <select name="structure_template_id" <?= $dis ?>>
                                            <?php foreach ($templates as $id => $label) : ?><option value="<?= $e($id) ?>" <?= (string) ($st['template_id'] ?? 0) === (string) $id ? 'selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
                                        </select></label>
                                </div>
                                <label class="checkbox-label"><input type="checkbox" name="structure_hide_unlisted" value="y" <?= ! empty($st['hide_unlisted']) ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_structure_hide') ?></div></label>
                            </div>
                            <?= $preview('Structure') ?>
                        </section>
                        <?php endif; ?>

                        <?php if (isset($plan['templates'])) : $tp = $plan['templates']; ?>
                        <section class="cv-section" id="cv-templates">
                            <input type="hidden" name="templates_present" value="1">
                            <h4><?= lang('caravan_templates_menus') ?></h4>
                            <p class="cv-hint"><?= lang('caravan_templates_desc') ?></p>
                            <div class="cv-stack">
                                <label class="checkbox-label"><input type="checkbox" name="templates_create" value="y" <?= ! empty($tp['create']) ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= sprintf(lang('caravan_templates_create'), '<code>' . $e($tp['group'] ?? 'site') . '</code>') ?></div></label>
                                <label class="checkbox-label"><input type="checkbox" name="menus_snippets" value="y" <?= ! empty($plan['menus']['snippets']) ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_menus_snippets') ?></div></label>
                            </div>
                            <?= $preview('Templates') ?><?= $preview('Menu snippets') ?>
                        </section>
                        <?php endif; ?>

                        <?php $content = $plan['content'] ?? []; ?>
                        <section class="cv-section" id="cv-content">
                            <h4><?= lang('caravan_content') ?></h4>
                            <p class="cv-hint"><?= lang('caravan_content_desc') ?></p>
                            <div class="cv-stack">
                                <?php if (! empty($content['builder_entries'])) : ?>
                                    <fieldset class="cv-option-group"><legend><?= sprintf(lang('caravan_builder_html'), (int) $content['builder_entries']) ?></legend>
                                    <?php foreach (['clean', 'keep'] as $opt) : ?>
                                        <label class="checkbox-label"><input type="radio" name="content_builder_html" value="<?= $opt ?>" <?= ($content['builder_html'] ?? 'clean') === $opt ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_builder_html_' . $opt) ?></div></label>
                                    <?php endforeach; ?></fieldset>
                                <?php endif; ?>
                                <?php if (\BisonDigital\Caravan\Import\Mason::installed() || ($content['body_editor'] ?? 'rte') === 'mason') : ?>
                                    <fieldset class="cv-option-group"><legend><?= lang('caravan_body_editor') ?></legend>
                                    <?php foreach (['mason', 'rte'] as $opt) : ?>
                                        <label class="checkbox-label"><input type="radio" name="content_body_editor" value="<?= $opt ?>" <?= ($content['body_editor'] ?? 'rte') === $opt ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_body_editor_' . $opt) ?></div></label>
                                    <?php endforeach; ?></fieldset>
                                <?php endif; ?>
                                <?php
                                $flexible = 0;
                                foreach ($plan['field_groups'] ?? [] as $g) {
                                    foreach ($g['fields'] ?? [] as $f) {
                                        $flexible += isset($f['layouts']) ? 1 : 0;
                                    }
                                }
                                ?>
                                <?php if ($flexible && (\BisonDigital\Caravan\Import\Mason::installed() || ($content['flexible'] ?? 'fluid') === 'mason')) : ?>
                                    <fieldset class="cv-option-group"><legend><?= sprintf(lang('caravan_flexible'), $flexible) ?></legend>
                                    <?php foreach (['fluid', 'mason'] as $opt) : ?>
                                        <label class="checkbox-label"><input type="radio" name="content_flexible" value="<?= $opt ?>" <?= ($content['flexible'] ?? 'fluid') === $opt ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_flexible_' . $opt) ?></div></label>
                                    <?php endforeach; ?></fieldset>
                                <?php endif; ?>
                                <?php if (\BisonDigital\Caravan\Import\PageCraft::installed() || ($content['builder_layout'] ?? 'none') === 'pagecraft') : ?>
                                    <fieldset class="cv-option-group"><legend><?= lang('caravan_builder_layout') ?></legend>
                                    <?php foreach (['pagecraft', 'none'] as $opt) : ?>
                                        <label class="checkbox-label"><input type="radio" name="content_builder_layout" value="<?= $opt ?>" <?= ($content['builder_layout'] ?? 'none') === $opt ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_builder_layout_' . $opt) ?></div></label>
                                    <?php endforeach; ?></fieldset>
                                <?php endif; ?>
                                <fieldset class="cv-option-group"><legend><?= lang('caravan_links') ?></legend>
                                <?php foreach (['rewrite', 'keep'] as $opt) : ?>
                                    <label class="checkbox-label"><input type="radio" name="content_links" value="<?= $opt ?>" <?= ($content['links'] ?? 'rewrite') === $opt ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_links_' . $opt) ?></div></label>
                                <?php endforeach; ?></fieldset>
                                <?php if (! empty($content['form_entries'])) : ?>
                                    <fieldset class="cv-option-group"><legend><?= sprintf(lang('caravan_forms'), (int) $content['form_entries']) ?></legend>
                                    <?php foreach (['keep', 'remove'] as $opt) : ?>
                                        <label class="checkbox-label"><input type="radio" name="content_forms" value="<?= $opt ?>" <?= ($content['forms'] ?? 'keep') === $opt ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_forms_' . $opt) ?></div></label>
                                    <?php endforeach; ?></fieldset>
                                <?php endif; ?>
                            </div>
                        </section>

                        <section class="cv-section" id="cv-redirects">
                            <h4><?= lang('caravan_redirects') ?></h4>
                            <?php if (! empty($plan['redirects']['note'])) : ?><p class="cv-hint"><?= $e($plan['redirects']['note']) ?></p><?php endif; ?>
                            <label class="checkbox-label"><input type="checkbox" name="redirects_enabled" value="y" <?= ! empty($plan['redirects']['enabled']) ? 'checked' : '' ?> <?= $dis ?>><div class="checkbox-label__text"><?= lang('caravan_redirects_enable') ?></div></label>
                        </section>
                    </form>

                    <section class="cv-section" id="cv-planfile">
                        <h4><?= lang('caravan_plan_file') ?></h4>
                        <div class="cv-stack">
                            <p><a class="button button--default button--small" href="<?= $downloadUrl ?>"><?= lang('caravan_download_plan') ?></a></p>
                            <?php if ($planned) : ?>
                                <form method="post" action="<?= $action ?>" enctype="multipart/form-data" class="caravan-plan-upload">
                                    <input type="hidden" name="csrf_token" value="<?= CSRF_TOKEN ?>">
                                    <input type="hidden" name="action" value="upload">
                                    <label class="cv-field"><span><?= lang('caravan_upload_plan') ?></span>
                                        <span class="cv-row"><input type="file" name="plan_file" accept=".json"> <button class="button button--default button--small" type="submit"><?= lang('caravan_upload') ?></button></span>
                                        <span class="cv-hint"><?= lang('caravan_upload_plan_desc') ?></span></label>
                                </form>
                            <?php endif; ?>
                        </div>
                    </section>

                    <?php if ($planned) : ?>
                        <div class="cv-actionbar">
                            <button class="button button--default" type="submit" form="caravan-plan-form" name="action" value="save"><?= lang('caravan_save_plan') ?></button>
                            <button class="button button--default" type="submit" form="caravan-plan-form" name="action" value="dry_run"><?= lang('caravan_save_and_dry_run') ?></button>
                            <?php if ($reimport) : ?>
                                <button class="button button--primary m-link" type="button" rel="modal-caravan-reimport"><?= lang('caravan_save_and_run') ?></button>
                            <?php else : ?>
                                <button class="button button--primary" type="submit" form="caravan-plan-form" name="action" value="save_run"><?= lang('caravan_save_and_run') ?></button>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>
<?php if ($planned && $reimport) : ?>
    <?php $this->embed('caravan:_partials/confirm', [
        'confirm_name'   => 'modal-caravan-reimport',
        'confirm_title'  => lang('caravan_reimport_title'),
        'confirm_body'   => $e($reimport),
        'confirm_button' => '<button class="button button--danger" type="submit" form="caravan-plan-form" name="action" value="save_run">' . lang('caravan_reimport_confirm') . '</button>',
    ]); ?>
<?php endif; ?>
