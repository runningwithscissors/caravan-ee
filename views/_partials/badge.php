<?php
/**
 * Job status badge: icon and text, never colour alone.
 *
 * @var string $status planned|running|paused|failed|finished
 */
$map = \BisonDigital\Caravan\ControlPanel\Page::BADGES;
[$tone, $icon] = $map[$status] ?? ['neutral', 'fa-circle'];
?>
<span class="cv-badge cv-badge--<?= $tone ?>"><i class="fal <?= $icon ?> fa-fw" aria-hidden="true"></i><?= htmlspecialchars(lang('caravan_status_' . $status), ENT_QUOTES, 'UTF-8') ?></span>
