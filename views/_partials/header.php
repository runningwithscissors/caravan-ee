<?php
/**
 * Page header (variables are prefixed: embedded views inherit the parent view's variables):
 * title, one line of context, actions on the right.
 *
 * @var string $header_title
 * @var string $header_context     optional, already-safe HTML (built from lang strings and escaped values)
 * @var array  $header_actions     optional, each ['label' => …, 'url' => …, 'style' => primary|default|danger, 'small' => bool]
 */
$e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<div class="panel-heading cv-header">
    <div class="title-bar">
        <div>
            <h3 class="title-bar__title"><?= $e($header_title) ?></h3>
            <?php if (! empty($header_context)) : ?><p class="cv-header__context"><?= $header_context ?></p><?php endif; ?>
        </div>
        <?php if (! empty($header_actions)) : ?>
            <div class="title-bar__extra-tools">
                <?php foreach ($header_actions as $a) : ?>
                    <a class="button button--<?= $e($a['style'] ?? 'default') ?><?= ! empty($a['small']) ? ' button--small' : '' ?>" href="<?= $e($a['url']) ?>"><?= $e($a['label']) ?></a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
