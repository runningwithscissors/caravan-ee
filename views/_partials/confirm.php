<?php
/**
 * Confirmation dialog (EE's dialog markup, registered through ee('CP/Modal') so it renders with
 * the CP's other modals). Opened by an element with class m-link and rel="<confirm_name>".
 *
 * @var string $confirm_name   modal class, e.g. modal-caravan-reimport
 * @var string $confirm_title
 * @var string $confirm_body   already-safe HTML
 * @var string $confirm_button already-safe HTML: the button that carries out the action
 */
ob_start();
?>
<div class="modal-wrap modal-wrap--small <?= htmlspecialchars($confirm_name, ENT_QUOTES, 'UTF-8') ?> hidden">
    <div class="modal modal--no-padding dialog dialog--warning" role="dialog" aria-modal="true" aria-labelledby="<?= htmlspecialchars($confirm_name, ENT_QUOTES, 'UTF-8') ?>-title">
        <div class="dialog__header">
            <div class="dialog__icon"><i class="fal fa-exclamation-triangle" aria-hidden="true"></i></div>
            <h2 class="dialog__title" id="<?= htmlspecialchars($confirm_name, ENT_QUOTES, 'UTF-8') ?>-title"><?= htmlspecialchars($confirm_title, ENT_QUOTES, 'UTF-8') ?></h2>
            <div class="dialog__close js-modal-close"><i class="fal fa-times" aria-hidden="true"></i><span class="sr-only"><?= lang('caravan_cancel') ?></span></div>
        </div>
        <div class="dialog__body"><p><?= $confirm_body ?></p></div>
        <div class="dialog__actions">
            <div class="dialog__buttons">
                <div class="form-btns">
                    <button type="button" class="button button--default js-modal-close"><?= lang('caravan_cancel') ?></button>
                    <?= $confirm_button ?>
                </div>
            </div>
        </div>
    </div>
</div>
<?php
ee('CP/Modal')->addModal($confirm_name, ob_get_clean());
