<?php
$e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$finished = $status === 'finished';
$failed = $status === 'failed';
// A phase's state: done, current (or failed), pending. Icon and text, never colour alone.
$state = fn (int $i) => $finished || $i < $index ? 'done' : ($i === $index ? ($failed ? 'failed' : 'current') : 'pending');
$icons = ['done' => 'fa-check-circle', 'current' => 'fa-arrow-circle-right', 'failed' => 'fa-times-circle', 'pending' => 'fa-circle'];
?>
<div class="panel caravan caravan-run"
     data-slice-url="<?= $e($sliceUrl) ?>"
     data-report-url="<?= $e($reportUrl) ?>"
     data-csrf="<?= $e(CSRF_TOKEN) ?>"
     data-status="<?= $e($status) ?>"
     data-weights="<?= $e(json_encode($weights)) ?>"
     data-strings="<?= $e(json_encode($strings)) ?>">
    <?php $this->embed('caravan:_partials/header', ['header_title' => lang('caravan_run_title'), 'header_context' => $finished ? '' : $e(lang('caravan_run_context'))]); ?>
    <div class="panel-body">
        <?php $this->embed('caravan:_partials/steps', ['current' => 'run', 'job' => $context]); ?>
        <?= ee('CP/Alert')->get('caravan') ?>

        <div class="cv-run-failed" <?= $failed ? '' : 'hidden' ?>>
            <?= ee('CP/Alert')->makeInline('caravan-run-failed')->asIssue()->cannotClose()
                ->withTitle(lang('caravan_failed_title'))
                ->addToBody('<span class="cv-run-failed__text">' . ($failed ? $e(sprintf(lang('caravan_failed_in'), \BisonDigital\Caravan\Import\Summary::phaseLabel((string) ($phases[$index] ?? '')))) . ' ' . $e($error) : '') . '</span>')
                ->addToBody(lang('caravan_failed_resume'))
                ->render() ?>
        </div>
        <div class="cv-run-locked" hidden>
            <?= ee('CP/Alert')->makeInline('caravan-run-locked')->asTip()->cannotClose()->addToBody(lang('caravan_locked_elsewhere'))->render() ?>
        </div>

        <div class="cv-run-progress">
            <p class="cv-run-live" aria-live="polite"><?= $e(lang('caravan_status_' . $status)) ?></p>
            <div class="progress-bar"><div class="progress" style="width: <?= $finished ? 100 : (int) round(100 * array_sum(array_slice($weights, 0, $index))) ?>%"></div></div>
        </div>

        <ol class="cv-run-steps">
            <?php foreach ($phases as $i => $phase) : $st = $state($i); ?>
                <li class="cv-run-steps__step is-<?= $st ?>" data-phase="<?= $e($phase) ?>">
                    <i class="fal <?= $icons[$st] ?>" aria-hidden="true"></i>
                    <span class="cv-run-steps__label"><?= $e($labels[$i] ?? $phase) ?></span>
                    <span class="cv-sr-only cv-run-steps__state"><?= lang('caravan_phase_' . $st) ?></span>
                    <span class="cv-run-steps__count cv-muted"></span>
                </li>
            <?php endforeach; ?>
        </ol>

        <div class="cv-run-summary" <?= $summary ? '' : 'hidden' ?>>
            <h4><?= lang('caravan_run_summary') ?></h4>
            <ul class="cv-list cv-summary">
                <?php foreach ($summary as $line) : ?><li><?= $e($line) ?></li><?php endforeach; ?>
            </ul>
        </div>

        <div class="form-btns">
            <?php if (! $finished) : ?>
                <button type="button" class="button button--primary caravan-start"><?= lang($status === 'planned' ? 'caravan_run' : 'caravan_resume') ?></button>
            <?php endif; ?>
            <a class="button button--primary caravan-report" href="<?= $e($reportUrl) ?>" <?= $finished ? '' : 'hidden' ?>><?= lang('caravan_view_report') ?></a>
            <a class="button button--default" href="<?= $e($listUrl) ?>"><?= lang('caravan_nav_imports') ?></a>
        </div>
    </div>
</div>
