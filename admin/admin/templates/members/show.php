<?php

declare(strict_types=1);

use Cms\Commerce\Money;
use Cms\Helpers\Asset;
use Cms\Helpers\Dates;
use Cms\Helpers\Url;
use Cms\Models\Order;
use Cms\Security\Csrf;
use Cms\Security\Passkeys;
use Cms\Ui\OrderStatus;

/**
 * ONE MEMBER: their name and address to change, their orders, the courses
 * open to them (`Members\Access`), with a course to give, and their account:
 * whether the address is proved, where they are signed in, their passkeys, a
 * lock on it and the way past it. The order page's layout, document and aside
 * (`.panel__grid`), as a customer's.
 *
 * Every change that cannot be undone in a click asks first in words
 * (`confirm.js`): signing them out, suspending them, deleting the account.
 *
 * @var array<string, mixed>       $member
 * @var list<array<string, mixed>> $orders
 * @var int                        $browsers
 * @var array<string, mixed>|null  $lock
 * @var array<string, string>      $old
 * @var array<string, string>      $errors
 * @var string|null                $said
 * @var list<array<string, mixed>> $access  their course records, open and revoked
 * @var list<array<string, mixed>> $courses every course staff can give
 */

$m     = $member;
$id    = (int) $m['id'];
$who   = (string) ($m['name'] !== '' ? $m['name'] : $m['email']);
$base  = 'members/' . $id;
$passkeys = Passkeys::of($id, Passkeys::MEMBERS);
$field = static function (string $key, string $label, string $type, array $old, array $errors): void {
    $message = (string) ($errors[$key] ?? '');
    ?>
    <div class="field">
        <label class="label" for="f-member-<?= h($key) ?>"><?= h($label) ?></label>
        <input class="input" type="<?= h($type) ?>" id="f-member-<?= h($key) ?>" name="<?= h($key) ?>" maxlength="190"
               value="<?= h($old[$key] ?? '') ?>" autocomplete="off"<?= $message !== '' ? ' aria-invalid="true"' : '' ?>>
    </div>
    <?php
};

ob_start();
?>
<div class="page">
    <a class="page__back" href="<?= h(Url::admin('members')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Members
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title"><?= h($who) ?></h1>
            <p class="page__subtitle">
                Member since <?= h(Dates::short((string) $m['created_at'])) ?> ·
                <?= count($orders) ?> <?= count($orders) === 1 ? 'order' : 'orders' ?>
                <?php if ((string) $m['status'] === 'suspended'): ?> · <strong data-member-suspended>Suspended</strong><?php endif; ?>
            </p>
        </div>
    </div>

    <?php if ($said !== null): ?>
        <div class="flash flash--success" data-members-said><?= h($said) ?></div>
    <?php endif; ?>

    <?php // WHAT NEEDS FIXING, as one list above the form, as Users' add form says it. ?>
    <?php if ($errors !== []): ?>
        <div class="alert alert--danger" data-members-errors>
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title"><?= count($errors) === 1 ? 'One thing needs fixing' : count($errors) . ' things need fixing' ?></p>
                <ul class="alert__text">
                    <?php foreach ($errors as $error): ?>
                        <li><?= h($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <div class="panel__grid">
        <div class="form-main">
            <form class="form-card" method="post" action="<?= h(Url::admin($base)) ?>" data-member-details>
                <?= Csrf::field() ?>
                <div class="form-card__section">
                    <?= panel_title('Details', 'account') ?>
                    <?php $field('name', 'Name', 'text', $old, $errors); ?>
                    <?php $field('email', 'Email', 'email', $old, $errors); ?>
                    <p class="form-help">A new address is emailed a link to confirm it, and the old one is told.</p>
                </div>
                <div class="form-card__section form-actions">
                    <div class="form-actions__spacer"></div>
                    <button type="submit" class="btn btn--primary">Save</button>
                </div>
            </form>

            <div class="form-card">
                <div class="form-card__section">
                    <?= panel_title('Orders', 'orders') ?>
                    <?php if ($orders === []): ?>
                        <p class="form-help" data-member-no-orders>No orders yet.</p>
                    <?php else: ?>
                        <div class="list list--bleed entry-list" data-member-orders>
                            <?php foreach ($orders as $o): ?>
                                <?php $href = Url::admin('orders/' . (int) $o['id']); ?>
                                <div class="list__row" data-row-href="<?= h($href) ?>">
                                    <div class="entry-list__main">
                                        <a class="list__row-link list__row-title" href="<?= h($href) ?>"><?= h(Order::number($o)) ?></a>
                                        <div class="list__row-sub">
                                            <?= h(Dates::stamp((string) $o['created_at'])) ?> ·
                                            <?= (int) $o['item_count'] ?> <?= (int) $o['item_count'] === 1 ? 'item' : 'items' ?>
                                        </div>
                                    </div>
                                    <div><?= OrderStatus::render((string) $o['status']) ?></div>
                                    <div class="list__row-meta">
                                        <strong><?= h(Money::format((int) $o['total'], (string) $o['currency'])) ?></strong>
                                        <?php if ((int) $o['refunded'] > 0): ?>
                                            <span><?= h(Money::format((int) $o['refunded'], (string) $o['currency'])) ?> refunded</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="list__row-actions"><a class="btn btn--sm" href="<?= h($href) ?>">Open</a></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php
            // ── THEIR COURSES: how each came and when, taken back and restored
            // here; and a course to give them, emailed to say so when ticked.
            $openIds  = [];
            foreach ($access as $a) {
                if ($a['revoked_at'] === null) {
                    $openIds[(int) $a['course_id']] = true;
                }
            }
            $giveable = array_values(array_filter($courses, static fn (array $c): bool => !isset($openIds[$c['id']])));
            ?>
            <div class="form-card" data-member-courses>
                <div class="form-card__section">
                    <?= panel_title('Courses', 'courses') ?>
                    <?php if ($access === []): ?>
                        <p class="form-help" data-member-no-courses>No course is open to them yet.</p>
                    <?php else: ?>
                        <div class="list list--bleed entry-list">
                            <?php foreach ($access as $a): ?>
                                <?php
                                $cid   = (int) $a['course_id'];
                                $ctype = \Cms\ContentType\Registry::get((string) $a['post_type']);
                                $edit  = $ctype !== null ? Url::admin((string) $ctype['admin_slug'] . '/' . $cid . '/edit') : '';
                                $isOn  = $a['revoked_at'] === null;
                                $from  = $a['order_id'] !== null ? Order::find((int) $a['order_id']) : null;
                                // HOW FAR THEY ARE (`Members\Progress`), counted as they see it.
                                $sum   = \Cms\Members\Progress::summary($id, (array) \Cms\Models\Post::find($cid));
                                ?>
                                <div class="list__row" data-member-course="<?= $cid ?>" data-member-course-state="<?= $isOn ? 'open' : 'revoked' ?>"<?= $edit !== '' ? ' data-row-href="' . h($edit) . '"' : '' ?>>
                                    <div class="entry-list__main">
                                        <a class="list__row-link list__row-title" href="<?= h($edit) ?>"><?= h((string) $a['title']) ?></a>
                                        <div class="list__row-sub">
                                            <?php if ((string) $a['source'] === 'granted'): ?>
                                                Given by <?= h((string) $a['given_by'] !== '' ? (string) $a['given_by'] : 'the admin') ?>
                                            <?php else: ?>
                                                <?= h(\Cms\Members\Access::SOURCES[(string) $a['source']] ?? '') ?><?php if ($from !== null): ?>, <a href="<?= h(Url::admin('orders/' . (int) $from['id'])) ?>"><?= h(Order::number($from)) ?></a><?php endif; ?>
                                            <?php endif; ?>
                                            · <span data-member-course-progress><?= (int) $sum['done'] ?> of <?= (int) $sum['total'] ?> lessons done</span>
                                            <?php if (!$isOn): ?>
                                                · revoked <?= h(Dates::short((string) $a['revoked_at'])) ?>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <div>
                                        <?php if ($isOn): ?>
                                            <span class="status status--active"><?= icon('check', 'status__icon icon', '', 12) ?>Open</span>
                                        <?php else: ?>
                                            <span class="status status--archived"><?= icon('x', 'status__icon icon', '', 12) ?>Revoked</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="list__row-meta"><span><?= h(Dates::short((string) $a['given_at'])) ?></span></div>
                                    <div class="list__row-actions">
                                        <?php if ($isOn): ?>
                                            <form method="post" action="<?= h(Url::admin($base . '/courses/' . $cid . '/revoke')) ?>"
                                                  data-confirm="Revoke <?= h($who) ?>'s access to <?= h((string) $a['title']) ?>?"
                                                  data-confirm-detail="They can no longer open its lessons. The record stays here, and Restore opens it to them again."
                                                  data-confirm-verb="Revoke access">
                                                <?= Csrf::field() ?>
                                                <button type="submit" class="btn btn--sm" data-member-revoke>Revoke</button>
                                            </form>
                                        <?php else: ?>
                                            <form method="post" action="<?= h(Url::admin($base . '/courses/' . $cid . '/restore')) ?>">
                                                <?= Csrf::field() ?>
                                                <button type="submit" class="btn btn--sm" data-member-restore-course>Restore</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
                <?php if ($giveable !== []): ?>
                    <form class="form-card__section" method="post" action="<?= h(Url::admin($base . '/courses')) ?>" data-member-give
                          data-confirm="Give <?= h($who) ?> access to {choice}?"
                          data-confirm-detail="They can open it at once, and keep it until it is revoked here. With Email them ticked, they are told."
                          data-confirm-verb="Give access">
                        <?= Csrf::field() ?>
                        <div class="field">
                            <label class="label" for="f-member-give">Give them a course</label>
                            <select class="select" id="f-member-give" name="course_id" required data-confirm-choice>
                                <option value="">Choose a course…</option>
                                <?php foreach ($giveable as $c): ?>
                                    <option value="<?= (int) $c['id'] ?>"><?= h($c['title']) ?><?= $c['status'] !== 'published' ? ' (' . h(\Cms\Ui\Status::labels()[$c['status']] ?? $c['status']) . ')' : '' ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <label class="check-list__row">
                            <input type="checkbox" name="tell" value="1" data-member-give-tell>
                            Email them to say so
                        </label>
                        <div class="form-actions form-actions--bare"><button type="submit" class="btn btn--sm" data-member-give-button>Give access</button></div>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <div class="form-aside">
            <div class="form-card">
                <div class="form-card__section">
                    <?= panel_title('Account', 'customer') ?>
                    <div class="kv-list" data-member-account>
                        <div class="kv-list__row">
                            <span class="kv-list__key">Status</span>
                            <span class="kv-list__val"><?= (string) $m['status'] === 'suspended' ? 'Suspended' : 'Active' ?></span>
                        </div>
                        <div class="kv-list__row">
                            <span class="kv-list__key">Email</span>
                            <span class="kv-list__val<?= $m['email_confirmed_at'] === null ? ' kv-list__val--muted' : '' ?>" data-member-confirmed>
                                <?= $m['email_confirmed_at'] !== null ? 'Confirmed ' . h(Dates::short((string) $m['email_confirmed_at'])) : 'Not confirmed yet' ?>
                            </span>
                        </div>
                        <div class="kv-list__row">
                            <span class="kv-list__key">Password</span>
                            <span class="kv-list__val<?= !$m['has_password'] ? ' kv-list__val--muted' : '' ?>"><?= $m['has_password'] ? 'Chosen' : 'Not chosen yet' ?></span>
                        </div>
                        <div class="kv-list__row">
                            <span class="kv-list__key">Last signed in</span>
                            <span class="kv-list__val<?= $m['last_sign_in_at'] === null ? ' kv-list__val--muted' : '' ?>">
                                <?= $m['last_sign_in_at'] !== null ? h(Dates::stamp((string) $m['last_sign_in_at'])) : 'Never' ?>
                            </span>
                        </div>
                        <div class="kv-list__row">
                            <span class="kv-list__key">Signed in on</span>
                            <span class="kv-list__val" data-member-browsers><?= $browsers === 1 ? '1 browser' : $browsers . ' browsers' ?></span>
                        </div>
                    </div>
                </div>

                <?php if ($lock !== null): ?>
                    <div class="form-card__section" data-member-lock>
                        <?= panel_title('Locked', 'password') ?>
                        <p class="form-help">
                            Too many wrong passwords: signing in with one is paused until
                            <?= h(Dates::stamp((string) $lock['until_at'])) ?>, except from places they have signed in from before.
                        </p>
                        <form method="post" action="<?= h(Url::admin($base . '/lift')) ?>">
                            <?= Csrf::field() ?>
                            <div class="form-actions form-actions--bare"><button type="submit" class="btn btn--sm" data-member-lift>Lift the lock</button></div>
                        </form>
                    </div>
                <?php endif; ?>

                <?php // A PASSKEY ON A DEVICE THEY HAVE LOST is removed here, as an
                      // admin user's is on their account; they add their own. ?>
                <?php if ($passkeys !== []): ?>
                    <div class="form-card__section" data-member-passkeys>
                        <?= panel_title('Passkeys', 'passkeys') ?>
                        <div class="list list--bleed entry-list">
                            <?php foreach ($passkeys as $pk): ?>
                                <div class="list__row" data-member-passkey="<?= (int) $pk['id'] ?>">
                                    <div class="entry-list__main">
                                        <span class="list__row-title"><?= h($pk['name']) ?></span>
                                        <div class="list__row-sub">
                                            Added <?= h(Dates::short($pk['created_at'])) ?><?php
                                            if ($pk['last_used_at'] !== null): ?> · last used <?= h(Dates::short($pk['last_used_at'])) ?><?php endif; ?>
                                        </div>
                                    </div>
                                    <div></div>
                                    <div class="list__row-meta"></div>
                                    <div class="list__row-actions">
                                        <form method="post" action="<?= h(Url::admin($base . '/passkeys/' . (int) $pk['id'] . '/remove')) ?>"
                                              data-confirm="Remove the passkey “<?= h($pk['name']) ?>”?"
                                              data-confirm-detail="It signs them in no more, and they are signed out everywhere. Their password stays as it is."
                                              data-confirm-verb="Remove">
                                            <?= Csrf::field() ?>
                                            <button type="submit" class="btn btn--sm">Remove</button>
                                        </form>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="form-card__section" data-member-actions>
                    <?= panel_title('Signing in', 'password') ?>
                    <form method="post" action="<?= h(Url::admin($base . '/link')) ?>">
                        <?= Csrf::field() ?>
                        <div class="form-actions form-actions--bare"><button type="submit" class="btn btn--sm" data-member-send-link>Email a link to choose a password</button></div>
                    </form>
                    <?php if ($browsers > 0): ?>
                        <form method="post" action="<?= h(Url::admin($base . '/sign-out')) ?>"
                              data-confirm="Sign <?= h($who) ?> out everywhere?"
                              data-confirm-detail="Every browser they are signed in on is signed out at its next click. They can sign in again with their password."
                              data-confirm-verb="Sign them out">
                            <?= Csrf::field() ?>
                            <div class="form-actions form-actions--bare"><button type="submit" class="btn btn--sm" data-member-sign-out>Sign out everywhere</button></div>
                        </form>
                    <?php endif; ?>
                    <?php if ((string) $m['status'] === 'suspended'): ?>
                        <form method="post" action="<?= h(Url::admin($base . '/restore')) ?>">
                            <?= Csrf::field() ?>
                            <div class="form-actions form-actions--bare"><button type="submit" class="btn btn--sm" data-member-restore>Restore</button></div>
                        </form>
                    <?php else: ?>
                        <form method="post" action="<?= h(Url::admin($base . '/suspend')) ?>"
                              data-confirm="Suspend <?= h($who) ?>?"
                              data-confirm-detail="They are signed out everywhere and cannot sign in until you restore them. Their orders and their account stay as they are."
                              data-confirm-verb="Suspend them">
                            <?= Csrf::field() ?>
                            <div class="form-actions form-actions--bare"><button type="submit" class="btn btn--sm" data-member-suspend>Suspend</button></div>
                        </form>
                    <?php endif; ?>
                </div>

                <?php // THE DELETE IS A QUIET LINK in the card's last section, as
                      // a customer's erase is: the dialog it opens is the alert
                      // surface, and says what goes and what stays. ?>
                <div class="form-card__section form-aside__danger">
                    <button type="submit" class="link link--xs" form="delete-member" data-member-delete>Delete this account</button>
                </div>
            </div>
            <form method="post" id="delete-member" action="<?= h(Url::admin($base . '/delete')) ?>"
                  data-confirm="Delete <?= h($who) ?>'s account?"
                  data-confirm-detail="The account goes, and they are signed out everywhere. <?= h(\Cms\Commerce\CustomerPrivacy::warning(['orders' => count($orders)] + \Cms\Members\Member::theirs((int) $member['id']))) ?>"
                  data-confirm-verb="Delete the account">
                <?= Csrf::field() ?>
            </form>
        </div>
    </div>
</div>
<script src="<?= h(Asset::admin('js/confirm.js')) ?>"></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
