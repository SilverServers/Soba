<?php

declare(strict_types=1);

use Cms\Site\Words;

/**
 * THE ACCOUNT PAGES' SHARED PARTS — required by each `account/*.php`, and by
 * a theme's own copy of one if it likes:
 *
 *   $accountField(key, label, type, old, errors, autocomplete, help)
 *       one field with its label, what was typed and its error
 *   $accountError(errors)
 *       the form's own error, above its fields
 *   $passkeyWords()
 *       what passkeys.js says for the browser, in the site's own words, as the
 *       attribute its form carries
 *   $accountNav(view, links, csrf)
 *       the account's menu: its front page, purchases, settings, signing out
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

$passkeyWords = static fn (): string => 'data-passkey-words="' . htmlspecialchars((string) json_encode([
    'expired' => Words::of('account_expired'),
    'held'    => Words::of('passkey_held'),
    'address' => Words::of('passkey_address'),
    'cannot'  => Words::of('passkey_cannot'),
    'none'    => Words::of('passkey_none'),
    'unmade'  => Words::of('passkey_unmade'),
    'silent'  => Words::of('passkey_silent'),
], JSON_UNESCAPED_UNICODE)) . '"';

$accountNav = static function (string $view, array $links, string $csrf): void {
    $items = [
        'home'      => [Words::of('account'), $links['account']],
        'purchases' => [Words::of('account_purchases'), $links['purchases']],
        'settings'  => [Words::of('account_settings'), $links['settings']],
    ];
    ?>
    <nav class="account-nav" aria-label="<?= Words::say('account') ?>" data-member-nav>
        <ul class="account-nav__list">
            <?php foreach ($items as $key => [$label, $href]): ?>
                <li><a class="account-nav__link<?= $key === $view ? ' is-current' : '' ?>" href="<?= htmlspecialchars($href) ?>"<?= $key === $view ? ' aria-current="page"' : '' ?>><?= htmlspecialchars($label) ?></a></li>
            <?php endforeach; ?>
        </ul>
        <form class="account-nav__out" method="post" action="<?= htmlspecialchars($links['sign_out']) ?>" data-member-sign-out>
            <?= $csrf ?>
            <button type="submit" class="shop-btn shop-btn--quiet"><?= Words::say('sign_out') ?></button>
        </form>
    </nav>
    <?php
};
