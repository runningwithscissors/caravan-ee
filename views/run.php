<?php $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); ?>
<div class="panel corral-run"
     data-slice-url="<?= $e($sliceUrl) ?>"
     data-report-url="<?= $e($reportUrl) ?>"
     data-csrf="<?= $e(CSRF_TOKEN) ?>"
     data-status="<?= $e($status) ?>"
     data-strings="<?= $e(json_encode($strings)) ?>">
    <div class="panel-heading"><h3><?= lang('corral_run_title') ?></h3></div>
    <div class="panel-body">
        <?= ee('CP/Alert')->get('corral') ?>
        <p><?= lang('corral_run_intro') ?></p>
        <ol class="corral-phases">
            <?php foreach ($phases as $i => $phase) : ?>
                <li data-phase="<?= $e($phase) ?>" class="<?= $i < $index ? 'done' : ($i === $index ? 'current' : '') ?>"><?= $e($phase) ?><?= $i < $index ? ' ✓' : '' ?></li>
            <?php endforeach; ?>
        </ol>
        <div class="progress-bar"><div class="progress" style="width: <?= $phases ? (int) round(100 * min($index, count($phases)) / count($phases)) : 0 ?>%"></div></div>
        <p class="corral-live" aria-live="polite"><?= $e(lang('corral_status_' . $status)) ?></p>
        <pre class="corral-counts"></pre>
        <div class="form-btns">
            <?php if ($status !== 'finished') : ?>
                <button type="button" class="button button--primary corral-start"><?= lang($status === 'planned' ? 'corral_run' : 'corral_resume') ?></button>
            <?php endif; ?>
            <a class="button button--default corral-report" href="<?= $e($reportUrl) ?>" <?= $status === 'finished' ? '' : 'hidden' ?>><?= lang('corral_report') ?></a>
            <a class="button button--default" href="<?= $e($listUrl) ?>"><?= lang('corral_nav_imports') ?></a>
        </div>
    </div>
</div>
