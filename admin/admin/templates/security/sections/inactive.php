<?php

declare(strict_types=1);

use Cms\Helpers\Dates;
use Cms\Helpers\Url;
use Cms\Models\User;
use Cms\Security\Accounts;
use Cms\Security\Csrf;
use Cms\Ui\SecurityScreens;

/**
 * PEOPLE AND ACCESS → INACTIVE AND SUSPENDED ACCOUNTS: the rule that suspends an
 * account nobody uses (`Security\Accounts`), and every account suspended now, by
 * the rule or by an administrator. A restore is not part of saving the rule.
 *
 * @var array<string, mixed>       $inactive  Accounts::settings() (or as typed, after a refused save)
 * @var list<array<string, mixed>> $suspended Accounts::suspended()
 * @var bool                       $typed
 */
?>
<form method="post" action="<?= h(SecurityScreens::href('inactive')) ?>"<?= $typed ? ' data-typed' : '' ?>>
    <?= Csrf::field() ?>
    <div class="form-card__section">
        <div class="field">
            <label class="check-list__row" for="f-inactive-on">
                <input type="checkbox" id="f-inactive-on" name="enabled" value="1"
                       <?= $inactive['enabled'] ? 'checked' : '' ?>>
                <span>Suspend an account nobody has used</span>
            </label>
        </div>

        <div class="field">
            <label class="label" for="f-inactive-days">After this many days</label>
            <input class="input input--count" type="number" id="f-inactive-days" name="days"
                   min="<?= Accounts::DAYS_LIMITS[0] ?>" max="<?= Accounts::DAYS_LIMITS[1] ?>"
                   value="<?= h((string) $inactive['days']) ?>" inputmode="numeric">
            <p class="form-help">Counted from its last sign-in, or the last day it was in use — and never
                from before this rule was switched on.</p>
        </div>

        <div class="field">
            <span class="label">Whose accounts</span>
            <div class="check-list">
                <?php foreach (Accounts::ROLES as $role => $label): ?>
                    <label class="check-list__row">
                        <input type="checkbox" name="roles[]" value="<?= h($role) ?>"
                               <?= in_array($role, (array) $inactive['roles'], true) ? 'checked' : '' ?>>
                        <span class="check-list__name">
                            <?= icon($role === 'editor' ? 'pen-to-square' : 'pen', 'check-list__glyph icon') ?><?= h($label) ?>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
            <?php // Accounts::ROLES has no `admin`, on purpose. ?>
            <p class="form-help">Never administrators: on most sites that is the owner, who would be shut out of
                their own site by a long holiday.</p>
        </div>
    </div>

    <div class="form-card__section form-actions">
        <div class="form-actions__spacer"></div>
        <button type="submit" class="btn btn--primary">Save changes</button>
    </div>
</form>

<?php // EVERY SUSPENDED ACCOUNT, by the rule or by an administrator,
      // swept just before this was drawn. `--bleed` against the
      // heading, so no band of card shows round the list in its
      // own tone. ?>
    <div class="form-card__section">
        <?= panel_title('Suspended accounts', 'suspended') ?>
        <?php if ($suspended === []): ?>
            <p class="form-help">None. A suspended account is listed here, and on Users.</p>
        <?php else: ?>
            <div class="list list--bleed entry-list">
                <?php foreach ($suspended as $row): ?>
                    <div class="list__row">
                        <div class="entry-list__main">
                            <a class="list__row-link list__row-title"
                               href="<?= h(Url::admin('users/' . (int) $row['id'] . '/edit')) ?>"><?= h(User::displayName($row)) ?></a>
                            <div class="list__row-sub"><?= h(Accounts::why($row)) ?></div>
                        </div>
                        <div><span class="status status--phrase"><?= icon('pause', 'status__icon') ?>Suspended</span></div>
                        <div class="list__row-meta">
                            <span><?= h(Dates::short((string) $row['suspended_at'])) ?></span>
                        </div>
                        <div class="list__row-actions">
                            <button type="submit" class="btn btn--sm" form="restore-<?= (int) $row['id'] ?>">Restore</button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
<?php foreach ($suspended as $row): ?>
    <form id="restore-<?= (int) $row['id'] ?>" method="post" hidden
          action="<?= h(Url::admin('users/' . (int) $row['id'] . '/restore')) ?>"><?= Csrf::field() ?><input type="hidden" name="back" value="inactive"></form>
<?php endforeach; ?>
