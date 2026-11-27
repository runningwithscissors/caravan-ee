<?php $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); ?>
<div class="panel caravan-run"
     data-slice-url="<?= $e($sliceUrl) ?>"
     data-report-url="<?= $e($reportUrl) ?>"
     data-csrf="<?= $e(CSRF_TOKEN) ?>"
     data-status="<?= $e($status) ?>"
     data-strings="<?= $e(json_encode($strings)) ?>">
    <div class="panel-heading"><h3><?= lang('caravan_run_title') ?></h3></div>
    <div class="panel-body">
        <?= ee('CP/Alert')->get('caravan') ?>
        <p><?= lang('caravan_run_intro') ?></p>
        <ol class="caravan-phases">
            <?php foreach ($phases as $i => $phase) : ?>
                <li data-phase="<?= $e($phase) ?>" class="<?= $i < $index ? 'done' : ($i === $index ? 'current' : '') ?>"><?= $e($phase) ?><?= $i < $index ? ' ✓' : '' ?></li>
            <?php endforeach; ?>
        </ol>
        <div class="progress-bar"><div class="progress" style="width: <?= $phases ? (int) round(100 * min($index, count($phases)) / count($phases)) : 0 ?>%"></div></div>
        <p class="caravan-live" aria-live="polite"><?= $e(lang('caravan_status_' . $status)) ?></p>
        <pre class="caravan-counts"></pre>
        <div class="form-btns">
            <?php if ($status !== 'finished') : ?>
                <button type="button" class="button button--primary caravan-start"><?= lang($status === 'planned' ? 'caravan_run' : 'caravan_resume') ?></button>
            <?php endif; ?>
            <a class="button button--default caravan-report" href="<?= $e($reportUrl) ?>" <?= $status === 'finished' ? '' : 'hidden' ?>><?= lang('caravan_report') ?></a>
            <a class="button button--default" href="<?= $e($listUrl) ?>"><?= lang('caravan_nav_imports') ?></a>
        </div>
    </div>
</div>
