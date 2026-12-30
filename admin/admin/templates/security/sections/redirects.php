<?php

declare(strict_types=1);

use Cms\Models\User;
use Cms\Security\Csrf;
use Cms\Security\LoginRedirection;
use Cms\Ui\SecurityScreens;

/**
 * SIGNING IN → AFTER SIGNING IN AND OUT: the switch and the fallback, then the
 * rules, then the rule being added or edited.
 *
 * @var array<string, mixed>       $redirection   LoginRedirection::settings() (or as typed, after a refused save)
 * @var array<string, mixed>|null  $editing       the rule being edited, or as typed after a refused save
 * @var list<array<string, mixed>> $redirectPages the published pages a rule may send an account to
 * @var list<array<string, mixed>> $redirectUsers the accounts a rule may be for
 * @var bool                       $typed
 */
?>
<?php
// LOGIN REDIRECTION: the switch and the fallback, then the rules,
// then the rule being added or edited.
// `Security\LoginRedirection` has which rule wins, and why a
// destination never leaves the site.
$pageTitles = [];
foreach ($redirectPages as $p) {
    $pageTitles[(int) $p['id']] = (string) $p['title'];
}
$userNames = [];
foreach ($redirectUsers as $u) {
    $userNames[(int) $u['id']] = User::displayName($u);
}
$whoSays = static fn (array $r): string => match ((string) ($r['who'] ?? '')) {
    'role'  => implode(', ', array_map(static fn (string $k): string => LoginRedirection::ROLES[$k] ?? $k, (array) ($r['roles'] ?? []))),
    'user'  => implode(', ', array_map(static fn ($id): string => $userNames[(int) $id] ?? 'An account removed', (array) ($r['users'] ?? []))),
    default => 'All users',
};
$whereSays = static fn (array $t, string $none): string => match ((string) ($t['type'] ?? '')) {
    'page'  => $pageTitles[(int) ($t['value'] ?? 0)] ?? 'A page no longer published',
    'url'   => (string) ($t['value'] ?? ''),
    default => $none,
};
$kinds = ['all' => ['user-group', 'All users'], 'role' => ['shield-halved', 'A role'], 'user' => ['user', 'Accounts']];
$rule  = $editing ?? ['id' => 0, 'who' => 'all', 'roles' => [], 'users' => [],
                      'login' => ['type' => 'page', 'value' => ''], 'logout' => ['type' => 'none', 'value' => ''], 'order' => '0'];
?>
<form method="post" action="<?= h(SecurityScreens::href('redirects')) ?>"<?= $typed ? ' data-typed' : '' ?>>
    <?= Csrf::field() ?>
    <input type="hidden" name="_part" value="settings">
        <div class="form-card__section">
            <div class="field">
                <label class="check-list__row" for="f-redirect-on">
                    <input type="checkbox" id="f-redirect-on" name="enabled" value="1" <?= $redirection['on'] ? 'checked' : '' ?>>
                    <span>Send accounts where the rules say, after they sign in and after they sign out</span>
                </label>
                <p class="form-help">Otherwise every account lands on the dashboard after signing in, and on the
                    sign-in page after signing out. A password an account owes, and two-step sign-in the site asks of
                    it, still come first.</p>
            </div>
            <div class="field">
                <span class="label">When a rule's page is gone</span>
                <div class="check-list">
                    <label class="check-list__row">
                        <input type="radio" name="fallback" value="dashboard" <?= $redirection['fallback'] !== 'url' ? 'checked' : '' ?>>
                        <span>The dashboard — or, after signing out, the sign-in page</span>
                    </label>
                    <label class="check-list__row">
                        <input type="radio" name="fallback" value="url" <?= $redirection['fallback'] === 'url' ? 'checked' : '' ?>>
                        <span>This address on the site</span>
                    </label>
                </div>
                <p class="form-help">For a rule whose page has been unpublished or deleted — not a lower rule.</p>
            </div>
            <?php // Its own field, as Blocked addresses' list and its addresses are. Flush under
                  // the radios, the box would take their last row's bottom pixel. ?>
            <div class="field">
                <label class="label" for="f-redirect-fallback">The fallback address</label>
                <input class="input" type="text" id="f-redirect-fallback" name="fallback_url" value="<?= h((string) $redirection['fallback_url']) ?>"
                       placeholder="/" spellcheck="false" autocapitalize="none">
                <p class="form-help">On this site, beginning with /. Kept only while the choice above is this address.</p>
            </div>
        </div>
        <div class="form-card__section form-actions">
            <div class="form-actions__spacer"></div>
            <button type="submit" class="btn btn--primary">Save changes</button>
        </div>
</form>

    <div class="form-card__section">
        <?= panel_title('Rules', 'redirect-rules') ?>
        <?php if ($redirection['rules'] === []): ?>
            <p class="form-help">None yet. A rule says who it is for, where they go after signing in, and where after
                signing out.</p>
        <?php else: ?>
            <div class="list list--bleed entry-list">
                <?php foreach (LoginRedirection::ordered($redirection['rules']) as $r): ?>
                    <?php
                    $rid  = (int) ($r['id'] ?? 0);
                    $kind = $kinds[(string) ($r['who'] ?? 'all')] ?? $kinds['all'];
                    $sub  = 'In: ' . $whereSays((array) ($r['login'] ?? []), 'the dashboard')
                          . ' · Out: ' . $whereSays((array) ($r['logout'] ?? []), 'the sign-in page');
                    ?>
                    <div class="list__row">
                        <div class="entry-list__main">
                            <a class="list__row-link list__row-title" href="<?= h(SecurityScreens::href('redirects', 'rule=' . $rid)) ?>"><?= h($whoSays($r)) ?></a>
                            <div class="list__row-sub" title="<?= h($sub) ?>"><?= h($sub) ?></div>
                        </div>
                        <div><span class="status status--phrase"><?= icon($kind[0], 'status__icon') ?><?= h($kind[1]) ?></span></div>
                        <div class="list__row-meta"><span><?= (int) ($r['order'] ?? 0) > 0 ? 'Order ' . (int) $r['order'] : 'No order' ?></span></div>
                        <div class="list__row-actions">
                            <a class="btn btn--sm" href="<?= h(SecurityScreens::href('redirects', 'rule=' . $rid)) ?>">Edit</a>
                            <button type="submit" class="btn btn--sm" form="redirect-delete-<?= $rid ?>">Delete</button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

<form method="post" action="<?= h(SecurityScreens::href('redirects')) ?>"<?= $typed ? ' data-typed' : '' ?>>
    <?= Csrf::field() ?>
    <input type="hidden" name="_part" value="rule">
    <input type="hidden" name="rule" value="<?= (int) $rule['id'] ?>">
        <div class="form-card__section">
            <?= panel_title((int) $rule['id'] > 0 ? 'Edit the rule' : 'Add a rule', 'names') ?>
            <div class="field">
                <label class="label" for="f-redirect-who">Who it is for</label>
                <select class="select" id="f-redirect-who" name="who" data-reveal="redirect-who">
                    <?php foreach (LoginRedirection::WHO as $key => $label): ?>
                        <option value="<?= h($key) ?>" <?= ($rule['who'] ?? '') === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="form-help">A rule for particular accounts comes before one for a role, which comes before
                    one for all users.</p>
            </div>
            <div class="form-grid form-grid--2">
                <div class="field" data-reveal-for="redirect-who" data-reveal-when="role">
                    <span class="label">Roles</span>
                    <div class="check-list">
                        <?php foreach (LoginRedirection::ROLES as $key => $label): ?>
                            <label class="check-list__row">
                                <input type="checkbox" name="roles[]" value="<?= h($key) ?>" <?= in_array($key, (array) ($rule['roles'] ?? []), true) ? 'checked' : '' ?>>
                                <span><?= h($label) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="form-help">For a role: an account with any of these.</p>
                </div>
                <div class="field" data-reveal-for="redirect-who" data-reveal-when="user">
                    <span class="label">Accounts</span>
                    <div class="check-list">
                        <?php foreach ($redirectUsers as $u): ?>
                            <label class="check-list__row">
                                <input type="checkbox" name="users[]" value="<?= (int) $u['id'] ?>" <?= in_array((int) $u['id'], array_map('intval', (array) ($rule['users'] ?? [])), true) ? 'checked' : '' ?>>
                                <span><?= h(User::displayName($u)) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="form-help">For particular accounts: any of these.</p>
                </div>
            </div>
            <div class="form-grid form-grid--2">
                <?php foreach (['login' => 'After signing in', 'logout' => 'After signing out'] as $event => $label): ?>
                    <?php $t = (array) ($rule[$event] ?? []); ?>
                    <div class="field">
                        <label class="label" for="f-redirect-<?= $event ?>"><?= $label ?></label>
                        <select class="select" id="f-redirect-<?= $event ?>" name="<?= $event ?>_type" data-reveal="redirect-<?= $event ?>">
                            <?php if ($event === 'logout'): ?>
                                <option value="none" <?= ($t['type'] ?? 'none') === 'none' ? 'selected' : '' ?>>The sign-in page</option>
                            <?php endif; ?>
                            <?php foreach (LoginRedirection::TARGETS as $key => $name): ?>
                                <option value="<?= $key ?>" <?= ($t['type'] ?? '') === $key ? 'selected' : '' ?>><?= h($name) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select class="select" name="<?= $event ?>_page" aria-label="<?= $label ?>: the page"
                                data-reveal-for="redirect-<?= $event ?>" data-reveal-when="page">
                            <?php if ($redirectPages === []): ?>
                                <option value="0">No published pages</option>
                            <?php endif; ?>
                            <?php foreach ($redirectPages as $p): ?>
                                <option value="<?= (int) $p['id'] ?>" <?= ($t['type'] ?? '') === 'page' && (int) ($t['value'] ?? 0) === (int) $p['id'] ? 'selected' : '' ?>><?= h((string) $p['title']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input class="input" type="text" name="<?= $event ?>_url" value="<?= ($t['type'] ?? '') === 'url' ? h((string) ($t['value'] ?? '')) : '' ?>"
                               placeholder="/members/{{username}}" aria-label="<?= $label ?>: the address" spellcheck="false" autocapitalize="none"
                               data-reveal-for="redirect-<?= $event ?>" data-reveal-when="url">
                        <p class="form-help" data-reveal-for="redirect-<?= $event ?>" data-reveal-when="url">An address on this site,
                            beginning with /. <code>{{username}}</code> and <code>{{user_id}}</code> are filled in.</p>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="field">
                <label class="label" for="f-redirect-order">Order</label>
                <input class="input input--count" type="number" id="f-redirect-order" name="order" min="0" max="999"
                       value="<?= h((string) ($rule['order'] ?? '0')) ?>" inputmode="numeric">
                <p class="form-help">Lower numbers first: 1, 2, 3… 0 is no order — and once any rule has one,
                    rules without one are not used.</p>
            </div>
        </div>
        <div class="form-card__section form-actions">
            <?php if ((int) $rule['id'] > 0): ?>
                <a class="link link--xs" href="<?= h(SecurityScreens::href('redirects')) ?>">Cancel</a>
            <?php endif; ?>
            <div class="form-actions__spacer"></div>
            <button type="submit" class="btn btn--primary"><?= (int) $rule['id'] > 0 ? 'Save the rule' : 'Add the rule' ?></button>
        </div>
</form>
<?php foreach ($redirection['rules'] as $r): ?>
    <?php $rid = (int) ($r['id'] ?? 0); ?>
    <form id="redirect-delete-<?= $rid ?>" method="post" hidden action="<?= h(SecurityScreens::href('redirects')) ?>"
          data-confirm="Delete the rule for <?= h($whoSays($r)) ?>?"
          data-confirm-detail="Those accounts go where the other rules say, or to the dashboard."
          data-confirm-verb="Delete"><?= Csrf::field() ?><input type="hidden" name="_part" value="delete"><input type="hidden" name="rule" value="<?= $rid ?>"></form>
<?php endforeach; ?>
