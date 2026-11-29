<?php $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); ?>
<div class="panel caravan">
    <?php $this->embed('caravan:_partials/header', ['header_title' => lang('caravan_report')]); ?>
    <div class="panel-body">
        <?php $this->embed('caravan:_partials/steps', ['current' => 'report', 'job' => $context]); ?>
        <?php if ($files) : ?>
            <div class="cv-row" role="group" aria-label="<?= $e(lang('caravan_downloads')) ?>">
                <span class="cv-muted"><?= lang('caravan_downloads') ?></span>
                <?php foreach ($files as $name => $url) : ?><a class="button button--default button--small cv-mono" href="<?= $e($url) ?>"><?= $e($name) ?></a><?php endforeach; ?>
            </div>
        <?php endif; ?>
        <div class="typography cv-report">
            <?= $html !== '' ? $html : '<p>' . lang('caravan_no_report') . '</p>' ?>
        </div>
    </div>
</div>
