<?php $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); ?>
<div class="panel">
    <div class="panel-heading">
        <div class="title-bar">
            <h3 class="title-bar__title"><?= lang('caravan_report') ?></h3>
            <div class="title-bar__extra-tools">
                <?php foreach ($files as $name => $url) : ?><a class="button button--default button--small" href="<?= $e($url) ?>"><?= $e($name) ?></a> <?php endforeach; ?>
            </div>
        </div>
    </div>
    <div class="panel-body typography">
        <?= $html !== '' ? $html : '<p>' . lang('caravan_no_report') . '</p>' ?>
    </div>
</div>
