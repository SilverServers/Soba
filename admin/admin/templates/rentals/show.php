<?php

declare(strict_types=1);

use Cms\Commerce\Money;
use Cms\Helpers\Url;
use Cms\Rentals\Basket;
use Cms\Rentals\Counter;
use Cms\Rentals\Deposit;
use Cms\Security\Csrf;
use Cms\Ui\RentalStatus;

/**
 * A RENTAL'S OWN SCREEN (`Controllers\Admin\RentalController::show()`), the
 * counter on a phone: two columns as an order's screen has them, one on a
 * phone, the step that is due under what is rented. A request: Confirm or Decline. Confirmed: check it out, each
 * unit chosen from those free, photo ID examined with initials, condition
 * photos from the phone's camera, the documents signed (or Sign at the
 * counter), the deposit approved from the code the renter scans, or taken.
 * Out: check each unit in, good or damaged, with notes, photos and what to
 * keep. Then the deposit, money taken in person, a delivery's fee, the signed
 * copies, the photos, and the history with a note.
 *
 * @var array<string, mixed>                    $rental
 * @var list<array<string, mixed>>              $lines     `Rental::lines()`
 * @var list<array<string, mixed>>              $history
 * @var list<array<string, mixed>>              $payments
 * @var list<array<string, mixed>>              $photos
 * @var list<array<string, mixed>>              $signed    `Signing::forRental()`
 * @var list<array<string, mixed>>              $unsigned  `Documents::unsignedFor()`
 * @var array<int, array<int, string>>          $choices   line id => unit id => its name
 * @var array<string, bool>                     $may       counter step => whether this account may
 * @var array{text: string, refused: bool}|null $said
 */

$id      = (int) $rental['id'];
$status  = (string) $rental['status'];
$deposit = (int) $rental['deposit_total'];
$act     = static fn (string $path): string => h(Url::admin('rentals/' . $id . '/' . $path));
$depositOpen = $deposit > 0 && in_array((string) $rental['deposit_how'], ['hold', 'charge'], true) && in_array((string) $rental['deposit_status'], ['due', 'asked'], true);

ob_start();
?>
<div class="page" data-rental="<?= $id ?>">

    <a class="page__back" href="<?= h(Url::admin('rentals')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Rentals
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Rental #<?= $id ?></h1>
            <p class="page__subtitle"><?= RentalStatus::render($status) ?> <?= h(Basket::spanWords((string) $rental['pickup_on'], (string) $rental['return_on'])) ?></p>
        </div>
    </div>

    <?php if ($said !== null): ?>
        <?php if ($said['refused']): ?>
            <div class="alert alert--danger" data-rental-refused>
                <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
                <div class="alert__body"><p class="alert__title"><?= h($said['text']) ?></p></div>
            </div>
        <?php else: ?>
            <div class="flashes"><div class="flash flash--success" data-rental-said><?= h($said['text']) ?></div></div>
        <?php endif; ?>
    <?php endif; ?>

    <?php // TWO COLUMNS AS AN ORDER'S SCREEN HAS THEM (`.panel__grid`): what is
          // rented, the step that is due, the renter, the signed copies, the
          // photos and the history; beside them the deposit, what was taken in
          // person, a delivery's fee and cancelling. One column on a phone. ?>
    <div class="panel__grid">
        <div class="form-main">
        <div class="form-card">

        <div class="form-card__section" data-rental-items>
            <?= panel_title('Items', 'rental-items') ?>
            <div class="list list--bleed entry-list entry-list--read">
                <?php foreach ($lines as $line): ?>
                    <div class="list__row" data-rental-line="<?= (int) $line['id'] ?>">
                        <div class="entry-list__main">
                            <span class="list__row-title"><?= h((string) $line['title']) ?><?= (int) $line['quantity'] > 1 ? ' × ' . (int) $line['quantity'] : '' ?></span>
                            <div class="list__row-sub"><?= h(Basket::spanWords((string) $line['pickup_on'], (string) $line['return_on'])) ?> · <?= (int) $line['days'] ?> day<?= (int) $line['days'] === 1 ? '' : 's' ?> · <?= h(Money::format((int) $line['fee'])) ?></div>
                            <div class="list__row-sub" data-rental-units>
                                <?php foreach ($line['units'] as $u): ?>
                                    <span data-rental-unit="<?= (int) $u['unit_id'] ?>"><?= h((string) $u['number']) ?><?= (string) $u['serial'] !== '' ? ' (' . h((string) $u['serial']) . ')' : '' ?><?= $u['back_at'] !== null ? ', back ' . h((string) $u['back_as']) : ($u['out_at'] !== null ? ', out' : '') ?></span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if ($status === 'requested' && $may['confirm']): ?>
            <div class="form-card__section" data-rental-request>
                <?= panel_title('Reservation request', 'rental-request') ?>
                <form method="post" action="<?= $act('confirm') ?>" class="form-actions form-actions--bare">
                    <?= Csrf::field() ?>
                    <button class="btn btn--primary" type="submit" data-rental-confirm>Confirm it</button>
                </form>
                <form method="post" action="<?= $act('decline') ?>" data-rental-decline-form>
                    <?= Csrf::field() ?>
                    <div class="field">
                        <label class="label" for="f-decline-reason">Why, for the renter</label>
                        <textarea class="textarea" id="f-decline-reason" name="reason" rows="2"></textarea>
                    </div>
                    <button class="btn" type="submit" data-rental-decline>Decline it</button>
                </form>
            </div>
        <?php endif; ?>

        <?php if ($status === 'confirmed' && $may['checkout']): ?>
            <div class="form-card__section" data-rental-checkout>
                <?= panel_title('Check out', 'rental-checkout') ?>

                <?php if ($unsigned !== []): ?>
                    <p class="form-help form-help--lead" data-rental-unsigned>Still to sign: <?= h(implode(', ', array_column($unsigned, 'title'))) ?>.</p>
                    <p><a class="btn" href="<?= $act('sign') ?>" data-rental-sign><?= icon('pen', 'icon icon--sm') ?>Sign at the counter</a></p>
                <?php endif; ?>

                <?php if ($depositOpen): ?>
                    <div data-rental-deposit-code>
                        <p class="form-help form-help--lead">The renter approves the deposit of <?= h(Money::format($deposit)) ?> on their phone<?= (string) $rental['deposit_how'] === 'hold' ? ', held on their card' : ', charged and refunded at check-in' ?>: they scan this, or open the link in their pickup reminder.</p>
                        <div class="rental-code"><?= \Cms\Security\Qr::svg(Deposit::approvalUrl($rental), 'M', 5) ?></div>
                        <p class="form-help"><a class="link" href="<?= h(Url::admin('rentals/' . $id)) ?>" data-rental-deposit-refresh>See if it is approved</a></p>
                    </div>
                <?php endif; ?>

                <form method="post" action="<?= $act('checkout') ?>" enctype="multipart/form-data" data-rental-checkout-form>
                    <?= Csrf::field() ?>
                    <?php foreach ($lines as $line): ?>
                        <?php foreach (array_values($line['units']) as $n => $u): ?>
                            <div class="field">
                                <label class="label" for="f-unit-<?= (int) $line['id'] ?>-<?= $n ?>"><?= h((string) $line['title']) ?><?= (int) $line['quantity'] > 1 ? ', unit ' . ($n + 1) : '' ?></label>
                                <select class="select" id="f-unit-<?= (int) $line['id'] ?>-<?= $n ?>" name="unit[<?= (int) $line['id'] ?>][]" data-rental-unit-choice>
                                    <?php foreach ($choices[(int) $line['id']] ?? [] as $unitId => $name): ?>
                                        <option value="<?= (int) $unitId ?>"<?= (int) $unitId === (int) $u['unit_id'] ? ' selected' : '' ?>><?= h($name) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    <div class="field">
                        <div class="check-list">
                            <label class="check-list__row"><input type="checkbox" name="id_seen" value="1" data-rental-id-seen><span>Photo ID examined</span></label>
                        </div>
                    </div>
                    <div class="field">
                        <label class="label" for="f-initials">Your initials</label>
                        <input class="input" type="text" id="f-initials" name="initials" maxlength="40" autocomplete="off" data-rental-initials>
                    </div>
                    <div class="field">
                        <label class="label" for="f-photos-out">Condition photos</label>
                        <input class="input" type="file" id="f-photos-out" name="photos[]" accept="image/*" capture="environment" multiple data-rental-photos>
                        <p class="form-help">Taken with the phone's camera, kept privately with the rental.</p>
                    </div>
                    <div class="form-actions form-actions--bare">
                        <button class="btn btn--primary" type="submit" data-rental-checkout-go>Check out</button>
                    </div>
                </form>
            </div>
        <?php endif; ?>

        <?php if ($status === 'out' && $may['checkin']): ?>
            <div class="form-card__section" data-rental-checkin>
                <?= panel_title('Check in', 'rental-checkin') ?>
                <form method="post" action="<?= $act('checkin') ?>" enctype="multipart/form-data" data-rental-checkin-form>
                    <?= Csrf::field() ?>
                    <?php foreach ($lines as $line): ?>
                        <?php foreach ($line['units'] as $u): ?>
                            <?php if ($u['back_at'] !== null) { continue; } ?>
                            <?php $uid = (int) $u['unit_id']; ?>
                            <fieldset class="field" data-rental-back="<?= $uid ?>">
                                <legend class="label"><?= h((string) $line['title']) ?> <?= h((string) $u['number']) ?></legend>
                                <div class="check-list">
                                    <label class="check-list__row"><input type="radio" name="back[<?= $uid ?>][as]" value="good"><span>Back in good order</span></label>
                                    <label class="check-list__row"><input type="radio" name="back[<?= $uid ?>][as]" value="damaged"><span>Damaged</span></label>
                                </div>
                                <label class="label" for="f-back-notes-<?= $uid ?>">Notes</label>
                                <textarea class="textarea" id="f-back-notes-<?= $uid ?>" name="back[<?= $uid ?>][notes]" rows="2"></textarea>
                                <?php if ($deposit > 0 && $may['keep']): ?>
                                    <label class="label" for="f-back-keep-<?= $uid ?>">Keep of the deposit, for damage</label>
                                    <input class="input" type="text" inputmode="decimal" id="f-back-keep-<?= $uid ?>" name="back[<?= $uid ?>][keep]">
                                <?php endif; ?>
                            </fieldset>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    <div class="field">
                        <label class="label" for="f-photos-back">Condition photos</label>
                        <input class="input" type="file" id="f-photos-back" name="back_photos[]" accept="image/*" capture="environment" multiple>
                    </div>
                    <div class="form-actions form-actions--bare">
                        <button class="btn btn--primary" type="submit" data-rental-checkin-go>Check in</button>
                    </div>
                </form>
            </div>
        <?php endif; ?>

        <div class="form-card__section" data-rental-facts>
            <?= panel_title('Renter', 'rental-renter') ?>
            <div class="kv-list">
                <div class="kv-list__row"><span class="kv-list__key">Name</span><span class="kv-list__val"><?= h((string) $rental['name']) ?></span></div>
                <?php if ((string) $rental['phone'] !== ''): ?>
                    <div class="kv-list__row"><span class="kv-list__key">Phone</span><span class="kv-list__val"><a class="link" href="tel:<?= h((string) $rental['phone']) ?>"><?= h((string) $rental['phone']) ?></a></span></div>
                <?php endif; ?>
                <?php if ((string) $rental['email'] !== ''): ?>
                    <div class="kv-list__row"><span class="kv-list__key">Email</span><span class="kv-list__val"><?= h((string) $rental['email']) ?></span></div>
                <?php endif; ?>
                <div class="kv-list__row"><span class="kv-list__key">Paid</span><span class="kv-list__val"><?= (string) $rental['kind'] === 'online' ? 'Online, by card' : 'In person: a reservation' ?></span></div>
                <?php if ((int) ($rental['order_id'] ?? 0) > 0): ?>
                    <div class="kv-list__row"><span class="kv-list__key">Order</span><span class="kv-list__val"><a class="link" href="<?= h(Url::admin('orders/' . (int) $rental['order_id'])) ?>">#<?= (int) $rental['order_id'] ?></a></span></div>
                <?php endif; ?>
                <?php if (!empty($rental['delivery'])): ?>
                    <div class="kv-list__row"><span class="kv-list__key">Delivery to</span><span class="kv-list__val" data-rental-delivery><?= nl2br(h((string) $rental['delivery_address'])) ?><?= trim((string) $rental['delivery_notes']) !== '' ? '<br>' . h((string) $rental['delivery_notes']) : '' ?></span></div>
                <?php endif; ?>
                <?php if ((string) ($rental['id_checked_by'] ?? '') !== ''): ?>
                    <div class="kv-list__row"><span class="kv-list__key">Photo ID</span><span class="kv-list__val">Examined by <?= h((string) $rental['id_checked_by']) ?></span></div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($signed !== [] || $unsigned !== []): ?>
            <div class="form-card__section" data-rental-documents>
                <?= panel_title('Documents', 'rental-documents') ?>
                <div class="list list--bleed entry-list entry-list--read">
                    <?php foreach ($signed as $s): ?>
                        <div class="list__row" data-rental-signed="<?= (int) $s['id'] ?>">
                            <div class="entry-list__main">
                                <a class="list__row-link list__row-title" href="<?= h(Url::admin('rentals/' . $id . '/documents/' . (int) $s['id'])) ?>"><?= h((string) $s['title']) ?> (PDF)</a>
                                <div class="list__row-sub">Signed by <?= h((string) $s['name']) ?>, <?= (string) $s['signed_where'] === 'counter' ? 'at the counter' : 'at the checkout' ?>, version <?= h((string) $s['version']) ?></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <?php foreach ($unsigned as $d): ?>
                        <div class="list__row" data-rental-unsigned-doc="<?= (int) $d['id'] ?>">
                            <div class="entry-list__main">
                                <span class="list__row-title"><?= h((string) $d['title']) ?></span>
                                <div class="list__row-sub">Not signed yet</div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($photos !== []): ?>
            <div class="form-card__section" data-rental-photo-list>
                <?= panel_title('Photos', 'rental-photos') ?>
                <div class="rental-photos">
                    <?php foreach ($photos as $p): ?>
                        <a href="<?= h(Url::page('files/' . (int) $p['attachment_id'])) ?>" target="_blank" rel="noopener" data-rental-photo="<?= h((string) $p['stage']) ?>"><img src="<?= h(Url::page('files/' . (int) $p['attachment_id'])) ?>" alt="<?= (string) $p['stage'] === 'out' ? 'At check-out' : 'At check-in' ?>" loading="lazy"></a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="form-card__section" data-rental-history>
            <?= panel_title('History', 'rental-history') ?>
            <?php // THE NOTE FORM ABOVE THE NOTES, newest first, as an order's history is. ?>
            <form method="post" action="<?= $act('note') ?>" data-rental-note-form>
                <?= Csrf::field() ?>
                <div class="field"><label class="label" for="f-note">Add a note</label><textarea class="textarea" id="f-note" name="note" rows="2"></textarea></div>
                <button class="btn" type="submit" data-rental-note>Add the note</button>
            </form>
            <?php // AS AN ORDER'S NOTES ARE DRAWN, each sentence wrapping on a phone. ?>
            <ol class="order-notes">
                <?php foreach (array_reverse($history) as $row): ?>
                    <li class="order-notes__item" data-rental-log="<?= h((string) $row['kind']) ?>">
                        <p class="order-notes__body"><?= nl2br(h((string) $row['body'])) ?></p>
                        <p class="order-notes__meta u-text-muted u-text-sm"><?= h(\Cms\Helpers\Dates::stamp((string) $row['created_at'])) ?><?= (string) ($row['who'] ?? '') !== '' ? ' · ' . h((string) $row['who']) : '' ?></p>
                    </li>
                <?php endforeach; ?>
            </ol>
        </div>
        </div>
        </div>

        <div class="form-aside">
        <div class="form-card">

        <?php if ($deposit > 0): ?>
            <div class="form-card__section" data-rental-deposit="<?= h((string) $rental['deposit_status']) ?>">
                <?= panel_title('Deposit', 'rental-deposit') ?>
                <div class="kv-list">
                    <div class="kv-list__row"><span class="kv-list__key">Deposit</span><span class="kv-list__val"><?= h(Money::format($deposit)) ?>, <?= h(['in_person' => 'taken in person', 'hold' => 'held on the card', 'charge' => 'charged and refunded'][(string) $rental['deposit_how']] ?? '') ?></span></div>
                    <div class="kv-list__row"><span class="kv-list__key">Now</span><span class="kv-list__val" data-rental-deposit-now><?= h(Deposit::STATUSES[(string) $rental['deposit_status']] ?? '') ?><?= (int) $rental['deposit_kept'] > 0 ? ': ' . h(Money::format((int) $rental['deposit_kept'])) . ' kept' : '' ?></span></div>
                </div>
                <?php if (in_array((string) $rental['deposit_status'], ['held', 'charged', 'taken'], true) && $status === 'returned'): ?>
                    <?php if ($may['release']): ?>
                        <form method="post" action="<?= $act('deposit') ?>" class="form-actions form-actions--bare">
                            <?= Csrf::field() ?><input type="hidden" name="do" value="release">
                            <button class="btn" type="submit" data-rental-deposit-release>Release the deposit</button>
                        </form>
                    <?php endif; ?>
                    <?php if ($may['keep']): ?>
                        <form method="post" action="<?= $act('deposit') ?>" data-rental-deposit-keep-form>
                            <?= Csrf::field() ?><input type="hidden" name="do" value="keep">
                            <div class="form-grid form-grid--12">
                                <div class="field field--third"><label class="label" for="f-keep">Keep</label><input class="input" type="text" inputmode="decimal" id="f-keep" name="amount"></div>
                                <div class="field field--two-thirds"><label class="label" for="f-keep-why">Why, for the renter</label><input class="input" type="text" id="f-keep-why" name="reason"></div>
                            </div>
                            <button class="btn" type="submit" data-rental-deposit-keep>Keep it for damage</button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($may['payments']): ?>
            <div class="form-card__section" data-rental-payments>
                <?= panel_title('Taken in person', 'rental-payments') ?>
                <?php if ($payments !== []): ?>
                    <div class="kv-list">
                        <?php foreach ($payments as $p): ?>
                            <div class="kv-list__row"><span class="kv-list__key"><?= h(Counter::FOR[(string) $p['what']] ?? (string) $p['what']) ?></span>
                                <span class="kv-list__val"><?= h(Money::format((int) $p['amount'])) ?>, <?= h(strtolower(Counter::METHODS[(string) $p['method']] ?? '')) ?><?= (string) $p['reference'] !== '' ? ' (' . h((string) $p['reference']) . ')' : '' ?></span></div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <form method="post" action="<?= $act('payment') ?>" data-rental-payment-form>
                    <?= Csrf::field() ?>
                    <div class="form-grid form-grid--12">
                        <div class="field field--half">
                            <label class="label" for="f-pay-what">For</label>
                            <select class="select" id="f-pay-what" name="what">
                                <?php foreach (Counter::FOR as $key => $words): ?><option value="<?= h($key) ?>"><?= h($words) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field field--half">
                            <label class="label" for="f-pay-method">By</label>
                            <select class="select" id="f-pay-method" name="method">
                                <?php foreach (Counter::METHODS as $key => $words): ?><option value="<?= h($key) ?>"><?= h($words) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field field--half"><label class="label" for="f-pay-amount">Amount</label><input class="input" type="text" inputmode="decimal" id="f-pay-amount" name="amount"></div>
                        <div class="field field--half"><label class="label" for="f-pay-ref">Reference</label><input class="input" type="text" id="f-pay-ref" name="reference" maxlength="120"></div>
                    </div>
                    <button class="btn" type="submit" data-rental-payment>Record it</button>
                </form>
            </div>
        <?php endif; ?>

        <?php if (!empty($rental['delivery']) && $may['delivery']): ?>
            <div class="form-card__section" data-rental-delivery-fee>
                <?= panel_title('Delivery', 'rental-delivery-fee') ?>
                <form method="post" action="<?= $act('delivery') ?>">
                    <?= Csrf::field() ?>
                    <div class="field">
                        <label class="label" for="f-delivery-fee">Its fee</label>
                        <input class="input" type="text" inputmode="decimal" id="f-delivery-fee" name="fee" value="<?= $rental['delivery_fee'] !== null ? h(Money::edit((int) $rental['delivery_fee'])) : '' ?>">
                        <p class="form-help">Added to the rental, and taken in person.</p>
                    </div>
                    <button class="btn" type="submit" data-rental-delivery-quote>Quote it</button>
                </form>
            </div>
        <?php endif; ?>

        <?php if (in_array($status, ['pending', 'requested', 'confirmed'], true) && $may['confirm']): ?>
            <div class="form-card__section" data-rental-cancel>
                <?= panel_title('Cancel', 'rental-cancel') ?>
                <form method="post" action="<?= $act('cancel') ?>" data-confirm="Cancel this rental?" data-confirm-detail="Its units are free again. Money taken is refunded on its order." data-confirm-verb="Cancel it">
                    <?= Csrf::field() ?>
                    <div class="field"><label class="label" for="f-cancel-why">Why</label><input class="input" type="text" id="f-cancel-why" name="reason"></div>
                    <button class="btn" type="submit" data-rental-cancel-go>Cancel the rental</button>
                </form>
            </div>
        <?php endif; ?>
        </div>
        </div>
    </div>
</div>
<script src="<?= h(\Cms\Helpers\Asset::admin('js/confirm.js')) ?>"></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
