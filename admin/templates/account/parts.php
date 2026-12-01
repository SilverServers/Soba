<?php

declare(strict_types=1);

/**
 * THE ACCOUNT PAGES' SHARED PARTS — required by each `account/*.php`, and by
 * a theme's own copy of one if it likes:
 *
 *   $accountField(key, label, type, old, errors, autocomplete, help)
 *       one field with its label, what was typed and its error
 *   $accountError(errors)
 *       the form's own error, above its fields
 *   $accountNav(view, links, csrf)
 *       the account's menu: its front page, purchases, settings, signing out
 *
 * Their words are the system labelling its own parts, and are marked so at
 * each line.
 */

$accountField = static function (string $key, string $label, string $type, array $old, array $errors,
                                 string $autocomplete = '', string $help = ''): void {
    $id      = 'account-' . str_replace('_', '-', $key);
    $message = (string) ($errors[$key] ?? '');
    $value   = $type === 'password' ? '' : (string) ($old[$key] ?? '');
    $describe = array_filter([$help !== '' ? $id . '-help' : '', $message !== '' ? $id . '-err' : '']);
    ?>
    <div class="shop-field<?= $message !== '' ? ' shop-field--error' : '' ?>">
        <label class="shop-field__label" for="<?= htmlspecialchars($id) ?>"><?= htmlspecialchars($label) ?></label>
        <input class="shop-field__input" type="<?= htmlspecialchars($type) ?>" id="<?= htmlspecialchars($id) ?>"
               name="<?= htmlspecialchars($key) ?>" value="<?= htmlspecialchars($value) ?>"
               <?= $autocomplete !== '' ? 'autocomplete="' . htmlspecialchars($autocomplete) . '"' : '' ?>
               <?= $message !== '' ? 'aria-invalid="true"' : '' ?>
               <?= $describe !== [] ? 'aria-describedby="' . htmlspecialchars(implode(' ', $describe)) . '"' : '' ?>>
        <?php if ($help !== ''): ?>
            <p class="shop-account__note" id="<?= htmlspecialchars($id) ?>-help"><?= htmlspecialchars($help) ?></p>
        <?php endif; ?>
        <?php if ($message !== ''): ?>
            <p class="shop-field__error" id="<?= htmlspecialchars($id) ?>-err" data-member-field-error="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($message) ?></p>
        <?php endif; ?>
    </div>
    <?php
};

$accountError = static function (array $errors): void {
    if (($errors['form'] ?? '') === '') {
        return;
    }
    ?>
    <div class="cms-alert cms-alert--error" role="alert" data-member-error><?= htmlspecialchars((string) $errors['form']) ?></div>
    <?php
};

$accountNav = static function (string $view, array $links, string $csrf): void {
    $items = [
        'home'      => ['Your account', $links['account']],   // audit-ok: the name of the page it opens
        'purchases' => ['Purchases', $links['purchases']],    // audit-ok: the name of the page it opens
        'settings'  => ['Settings', $links['settings']],      // audit-ok: the name of the page it opens
    ];
    ?>
    <nav class="account-nav" aria-label="Your account" data-member-nav><?php /* audit-ok: the menu's name for screen readers */ ?>
        <ul class="account-nav__list">
            <?php foreach ($items as $key => [$label, $href]): ?>
                <li><a class="account-nav__link<?= $key === $view ? ' is-current' : '' ?>" href="<?= htmlspecialchars($href) ?>"<?= $key === $view ? ' aria-current="page"' : '' ?>><?= htmlspecialchars($label) ?></a></li>
            <?php endforeach; ?>
        </ul>
        <form class="account-nav__out" method="post" action="<?= htmlspecialchars($links['sign_out']) ?>" data-member-sign-out>
            <?= $csrf ?>
            <button type="submit" class="shop-btn shop-btn--quiet">Sign out</button><?php /* audit-ok: the button names what it does */ ?>
        </form>
    </nav>
    <?php
};
