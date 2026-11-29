<?php
/**
 * Job status badge: icon and text, never colour alone.
 *
 * @var string $status planned|running|paused|failed|finished
 */
$map = [
    'planned'  => ['neutral', 'fa-clipboard-list'],
    'running'  => ['updated', 'fa-sync'],
    'paused'   => ['warning', 'fa-pause-circle'],
    'failed'   => ['removed', 'fa-exclamation-circle'],
    'finished' => ['created', 'fa-check-circle'],
];
[$tone, $icon] = $map[$status] ?? ['neutral', 'fa-circle'];
?>
<span class="cv-badge cv-badge--<?= $tone ?>"><i class="fal <?= $icon ?> fa-fw" aria-hidden="true"></i><?= htmlspecialchars(lang('caravan_status_' . $status), ENT_QUOTES, 'UTF-8') ?></span>
