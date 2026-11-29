<?php
/**
 * Workflow steps (Bundle → Plan → Run → Report) and, when there is a job, which one.
 *
 * @var string     $current bundle|plan|run|report
 * @var array|null $job     from Page::jobContext(): site, bundle, created, status
 */
$e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$order = ['bundle', 'plan', 'run', 'report'];
$status = $job['status'] ?? '';
// What is done follows the job, not only the screen: a finished job has run, whichever screen shows it.
$reached = match ($status) {
    'finished'                      => 3,
    'running', 'paused', 'failed'   => 2,
    'planned'                       => 1,
    default                         => 0,
};
$currentIndex = (int) array_search($current, $order, true);
?>
<div class="cv-context">
    <ol class="cv-steps" aria-label="<?= $e(lang('caravan_steps_label')) ?>">
        <?php foreach ($order as $i => $step) :
            $isCurrent = $i === $currentIndex;
            $isDone = ! $isCurrent && $i < max($reached, $currentIndex);
            ?>
            <li class="cv-steps__step<?= $isCurrent ? ' is-current' : ($isDone ? ' is-done' : '') ?>"<?= $isCurrent ? ' aria-current="step"' : '' ?>>
                <i class="fal <?= $isDone ? 'fa-check-circle' : ($isCurrent ? 'fa-dot-circle' : 'fa-circle') ?> fa-fw" aria-hidden="true"></i>
                <?= $e(lang('caravan_step_' . $step)) ?>
                <?php if ($isDone) : ?><span class="cv-sr-only">(<?= $e(lang('caravan_step_done')) ?>)</span><?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ol>
    <?php if (! empty($job)) : ?>
        <dl class="cv-job">
            <div><dt><?= $e(lang('caravan_job_site')) ?></dt><dd class="cv-mono"><?= $e($job['site']) ?></dd></div>
            <div><dt><?= $e(lang('caravan_job_bundle')) ?></dt><dd class="cv-mono"><?= $e($job['bundle']) ?></dd></div>
            <div><dt><?= $e(lang('caravan_job_created')) ?></dt><dd><?= $e($job['created']) ?></dd></div>
            <div><dt><?= $e(lang('caravan_job_status')) ?></dt><dd><?php $this->embed('caravan:_partials/badge', ['status' => $status]); ?></dd></div>
        </dl>
    <?php endif; ?>
</div>
