<?php

declare(strict_types=1);

use Cms\Auth\Auth;
use Cms\Helpers\Url;
use Cms\Security\Csrf;
use Cms\Security\Throttle;
use Cms\Ui\SecurityScreens;

/**
 * PROTECTION → REFUSED AND HIDDEN USERNAMES: the names nobody may have, which
 * only a script tries (`Security\Usernames`), and the places a site can give
 * away the ones in use, with whoever comes looking written down
 * (`Security\Enumeration`).
 *
 * @var array<string, mixed> $usernames Usernames::settings()
 * @var bool                 $logging   Enumeration::logging()
 * @var bool                 $typed
 */
?>
<?php
// WHERE A SITE CAN GIVE A LOGIN AWAY — one row for each place —
// and what this site has there, as a chip: shown, not a
// paragraph. No author or feed routes, no users route in the
// API, `Sitemap` names no account, bylines are
// `User::bylineSql()`, the sign-in error is one sentence
// (`login.php`). Nothing here to switch off, so no switches.
$places = [
    ['Author pages', '?author=1 and /author/<name>', 'None here'],
    ['The users API', '/wp-json/wp/v2/users', 'None here'],
    ['Feeds and oEmbed', 'an article\'s author, by name', 'None here'],
    ['Sitemaps', 'the users sitemap', 'Page addresses only'],
    ['Bylines', 'the name under an article', 'Display name or site name'],
    ['The sign-in error', 'a wrong username against a wrong password', 'The same answer'],
];
?>
<form method="post" action="<?= h(SecurityScreens::href('usernames')) ?>"<?= $typed ? ' data-typed' : '' ?>>
    <?= Csrf::field() ?>
        <div class="form-card__section">
            <div class="field">
                <label class="check-list__row" for="f-usernames-on">
                    <input type="checkbox" id="f-usernames-on" name="enabled" value="1"
                           <?= $usernames['enabled'] ? 'checked' : '' ?>>
                    <span>Refuse these usernames</span>
                </label>
            </div>

            <div class="field">
                <label class="label" for="f-usernames">Usernames</label>
                <textarea class="textarea input--mono" id="f-usernames" name="list" rows="8"
                          spellcheck="false" autocapitalize="none"><?= h(implode("\n", $usernames['list'])) ?></textarea>
                <?php // Exactly where Usernames::blocked() is asked:
                      // UserController::handleCreate(), the
                      // first-sign-in screen of an account that owes
                      // a new password, and — through trapped() —
                      // the sign-in form. Nothing else. ?>
                <p class="form-help">
                    One per line. Refused when an account is added, and replaced
                    the next time an account that has one must choose a new password.
                </p>
            </div>

            <div class="field">
                <label class="check-list__row" for="f-usernames-trap">
                    <input type="checkbox" id="f-usernames-trap" name="trap" value="1"
                           <?= $usernames['trap'] ? 'checked' : '' ?>>
                    <span>Lock out an address that signs in as one of them</span>
                </label>
                <?php // Usernames::trapped(): the list switched on, a
                      // name no account has, and Throttle::lockNow(),
                      // which is the attempt limit's own lockout. ?>
                <p class="form-help">
                    No account can have these names, so only a script tries one. A name an
                    account still has — the starting one, before its first sign-in — is never
                    trapped, and neither is an address someone has signed in from before: there
                    it is the owner typing an old name. It uses the attempt limit's
                    lockout<?= Throttle::enabled() ? '' : ', which is off, so this does nothing until the limit is on' ?>.<?= Auth::enforcesPasswordChanges() ? '' : ' This is a development install, which never traps a name: its test tools sign in by script.' ?>
                </p>
            </div>
        </div>

        <div class="form-card__section">
            <?= panel_title('Where usernames are given away', 'enumeration') ?>
            <span class="label">In each of the places other sites show them</span>
            <?php // `--bleed`: the list is the rest of its section. Inset, it
                  // would sit on the card's `--surface` in the same
                  // `--surface`, with a band of card all round it — a tone
                  // collision, and import-export.php's reason too. ?>
            <div class="list list--bleed entry-list">
                <?php foreach ($places as [$place, $where, $here]): ?>
                    <div class="list__row">
                        <div class="entry-list__main">
                            <span class="list__row-title"><?= h($place) ?></span>
                            <div class="list__row-sub"><?= h($where) ?></div>
                        </div>
                        <div><span class="status status--phrase status--active"><?= icon('check', 'status__icon') ?><?= h($here) ?></span></div>
                        <div class="list__row-meta"></div>
                        <div class="list__row-actions"></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="form-card__section">
            <div class="field">
                <div class="check-list">
                    <label class="check-list__row">
                        <input type="checkbox" name="log" value="1"<?= $logging ? ' checked' : '' ?>>
                        <span class="check-list__name">
                            <?= icon('microscope', 'check-list__glyph icon') ?>Log attempts to list usernames
                        </span>
                        <span class="check-list__note">one line per address an hour</span>
                    </label>
                </div>
                <p class="form-help">Who came looking, and where:
                    <a class="link link--xs" href="<?= h(Url::admin('security/activity') . '?tab=enumeration') ?>">Activity and alerts → Username lookups</a>.</p>
            </div>
        </div>

        <div class="form-card__section form-actions">
            <div class="form-actions__spacer"></div>
            <button type="submit" class="btn btn--primary">Save changes</button>
        </div>
</form>
