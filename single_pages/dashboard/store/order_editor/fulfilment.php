<?php
defined('C5_EXECUTE') or die("Access Denied.");
use Concrete\Core\Support\Facade\Url;

$base = Url::to('/dashboard/store/order_editor');
$manual = ['' => t('Manual fulfilment (stays at "%s")', $startingStatus ? t($startingStatus->getName()) : t('starting status'))];
?>
<div class="ccm-dashboard-header-buttons">
    <a href="<?= $base ?>" class="btn btn-secondary"><?= t('Back to list') ?></a>
</div>

<p class="text-muted">
    <?= t('New orders get the starting status and the store never moves them on by itself. Here every product type can name the status its items reach once the order is paid, e.g. "Delivered" for tickets that need no handing out.') ?>
    <?= t('With "already when ordered" the status is set as soon as the order is placed, paid or not, e.g. for fees and debts: nothing to hand out, the payment state is shown on its own.') ?>
    <?= t('An order that still has the starting status moves on only when every item has such a status; mixed orders take the least advanced one. Orders with an item that needs manual fulfilment stay where they are, so the starting status remains a to-do list.') ?>
</p>

<form method="post" action="<?= $base ?>/fulfilment_save">
    <?php $token->output($tokenName) ?>
    <div class="card mb-4">
        <div class="card-header"><strong><?= t('Rules') ?></strong></div>
        <table class="table mb-0">
            <thead>
                <tr><th><?= t('Product type') ?></th><th style="width: 45%"><?= t('Status after payment') ?></th><th><?= t('Already when ordered') ?></th></tr>
            </thead>
            <tbody>
                <?php foreach ($productTypes as $type) { $id = (int) $type->getTypeID(); ?>
                    <tr>
                        <td><?= h($type->getTypeName()) ?></td>
                        <td><?= $form->select('rules[' . $id . ']', $manual + $statuses, $rules[$id] ?? '') ?></td>
                        <td><input type="checkbox" class="form-check-input" name="onPlacement[]" value="<?= $id ?>" <?= in_array($id, $onPlacement, true) ? 'checked' : '' ?>></td>
                    </tr>
                <?php } ?>
                <tr>
                    <td>
                        <?= t('Without product type') ?>
                        <small class="text-muted d-block"><?= t('Products without a type, deleted products and free-text lines') ?></small>
                    </td>
                    <td><?= $form->select('rules[' . $noType . ']', $manual + $statuses, $rules[$noType] ?? '') ?></td>
                    <td><input type="checkbox" class="form-check-input" name="onPlacement[]" value="<?= $noType ?>" <?= in_array($noType, $onPlacement, true) ? 'checked' : '' ?>></td>
                </tr>
            </tbody>
        </table>
        <div class="card-footer text-end">
            <button type="submit" class="btn btn-primary"><?= t('Save') ?></button>
        </div>
    </div>
</form>

<div class="card mb-4">
    <div class="card-header"><strong><?= t('Existing orders') ?></strong></div>
    <div class="card-body d-flex justify-content-between align-items-center">
        <span>
            <?= t2('%d order still has the starting status and would move on with the saved rules.', '%d orders still have the starting status and would move on with the saved rules.', $pendingCount) ?>
            <small class="text-muted d-block"><?= t('Unpaid orders count only where every item is set to "already when ordered"; the others move on as soon as they are paid.') ?></small>
        </span>
        <form method="post" action="<?= $base ?>/fulfilment_apply" onsubmit="return confirm(<?= h(json_encode(t('Move %d orders on now?', $pendingCount))) ?>)">
            <?php $token->output($tokenName) ?>
            <button type="submit" class="btn btn-secondary" <?= $pendingCount ? '' : 'disabled' ?>><?= t('Apply to existing orders') ?></button>
        </form>
    </div>
</div>
