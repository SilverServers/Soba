<?php

declare(strict_types=1);

use Cms\Commerce\Money;
use Cms\Helpers\Asset;
use Cms\Helpers\Dates;
use Cms\Helpers\Url;
use Cms\Rentals\Agreement;
use Cms\Rentals\Charges;
use Cms\Rentals\Counter;
use Cms\Rentals\Deposit;
use Cms\Rentals\Times;
use Cms\Security\Csrf;
use Cms\Ui\RentalStatus;

/**
 * A RENTAL'S OWN SCREEN (`Controllers\Admin\RentalController::show()`), the
 * counter on a phone: two columns as an order's screen has them, one on a
 * phone, the step that is due under what is rented. A request: Confirm or Decline. Confirmed: check it out, each
 * unit chosen from those free and read as its item asks (its hours, its fuel)
 * with its condition in words, photo ID examined with initials, condition
 * photos from the phone's camera, the documents signed (or Sign at the
 * counter), the deposit approved from the code the renter scans, or taken,
 * and staff's name and signature for the business. Out: check each unit in,
 * good or damaged, read again, with notes, photos and what to keep. Then the
 * deposit, money taken in person, a delivery's fee, the signed copies and the
 * rental's agreements, the photos, and the history with a note.
 *
 * @var array<string, mixed>                    $rental
 * @var list<array<string, mixed>>              $lines     `Rental::lines()`
 * @var list<array<string, mixed>>              $history
 * @var list<array<string, mixed>>              $payments
 * @var list<array<string, mixed>>              $photos
 * @var list<array<string, mixed>>              $signed    `Signing::forRental()`
 * @var list<array<string, mixed>>              $unsigned  `Documents::unsignedFor()`
 * @var array<int, array<int, string>>          $choices   line id => unit id => its name
 * @var array<int, array{hours: bool, fuel: bool}> $reads  line id => what its item reads
 * @var list<array<string, mixed>>              $agreements `Agreement::forRental()`
 * @var array<string, mixed>|null               $typedOut  a refused check-out's fields, as typed
 * @var string                                  $staffName who signs for the business, as typed or this account's name
 * @var array<string, bool>                     $may       counter step => whether this account may
 * @var list<array<string, mixed>>              $offered   the charges at return offered while due (`Charges::proposed()`)
 * @var array<string, mixed>|null               $typedCharges what was typed into them before a refusal
 * @var list<array{label: string, value: string}> $statement the charges at return as settled (`Charges::statement()`)
 * @var int                                     $owed      what is still owed of them (`Charges::owed()`)
 * @var array{text: string, refused: bool}|null $said
 */

$id      = (int) $rental['id'];
$status  = (string) $rental['status'];
$deposit = (int) $rental['deposit_total'];
$act     = static fn (string $path): string => h(Url::admin('rentals/' . $id . '/' . $path));
$depositOpen = $deposit > 0 && in_array((string) $rental['deposit_how'], ['hold', 'charge'], true) && in_array((string) $rental['deposit_status'], ['due', 'asked'], true);
// A DEPOSIT STILL TO TAKE IN PERSON, which check-out refuses without (`Counter::checkOut()`).
$depositToTake = $deposit > 0 && (string) $rental['deposit_how'] === 'in_person' && in_array((string) $rental['deposit_status'], ['due', 'asked'], true);

ob_start();
?>
<div class="page" data-rental="<?= $id ?>">

    <a class="page__back" href="<?= h(Url::admin('rentals')) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?>Rentals
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Rental #<?= $id ?></h1>
            <p class="page__subtitle"><?= RentalStatus::render($status) ?> <span data-rental-span><?= h(Times::ofRental($rental)['words']) ?></span></p>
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
          // person, a delivery's fee and cancelling. IN ONE COLUMN, ONE CARD IN
          // THE ORDER THE COUNTER WORKS (`.rental-work`, admin.css): what is
          // rented, what is still to do (the step due, the deposit, money taken
          // in person, a delivery's fee), the renter, the signed copies and the
          // photos, cancelling, and the history last. ?>
    <div class="panel__grid rental-work">
        <div class="form-main">
        <?php // THREE CARDS, drawn as one on a desktop (admin.css), so that in one
              // column the side's panels go between them. ?>
        <div class="form-card" data-rental-part="work">

        <div class="form-card__section" data-rental-items>
            <?= panel_title('Items', 'rental-items') ?>
            <div class="list list--bleed entry-list entry-list--read">
                <?php foreach ($lines as $line): ?>
                    <div class="list__row" data-rental-line="<?= (int) $line['id'] ?>">
                        <div class="entry-list__main">
                            <span class="list__row-title"><?= h((string) $line['title']) ?><?= (int) $line['quantity'] > 1 ? ' × ' . (int) $line['quantity'] : '' ?></span>
                            <div class="list__row-sub"><?= h(Times::ofRental($rental, $line)['words']) ?> · <?= (int) $line['days'] ?> day<?= (int) $line['days'] === 1 ? '' : 's' ?> · <?= h(Money::format((int) $line['fee'])) ?></div>
                            <div class="list__row-sub" data-rental-units>
                                <?php foreach ($line['units'] as $u): ?>
                                    <span data-rental-unit="<?= (int) $u['unit_id'] ?>"><?= h((string) $u['number']) ?><?= (string) $u['serial'] !== '' ? ' (' . h((string) $u['serial']) . ')' : '' ?><?= $u['back_at'] !== null ? ', back ' . h((string) $u['back_as']) : ($u['out_at'] !== null ? ', out' : '') ?></span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
                <?php // ITS FEES, each its own line as its order has them (`Rentals\Fees`). ?>
                <?php foreach (\Cms\Rentals\Fees::ofRental($rental) as $fee): ?>
                    <div class="list__row" data-rental-fee>
                        <div class="entry-list__main">
                            <span class="list__row-title"><?= h($fee['label']) ?></span>
                            <div class="list__row-sub"><?= h(Money::format($fee['amount'])) ?><?= $fee['taxed'] ? '' : ', not taxed' ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if (in_array($status, \Cms\Rentals\Move::FROM, true) && $may['confirm']): ?>
                <div class="form-actions form-actions--bare"><a class="btn" href="<?= $act('move') ?>" data-rental-move><?= icon('calendar', 'icon icon--sm') ?>Change days or unit</a></div>
            <?php endif; ?>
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

                <?php // EVERYTHING STILL TO DO BEFORE IT GOES OUT, each where it is done, above the form. ?>
                <?php if ($unsigned !== [] || $depositToTake || $depositOpen): ?>
                <div class="rental-todo" data-rental-todo>
                <?php if ($unsigned !== []): ?>
                    <div>
                        <p class="form-help form-help--lead" data-rental-unsigned>Still to sign: <?= h(implode(', ', array_column($unsigned, 'title'))) ?>.</p>
                        <p><a class="btn" href="<?= $act('sign') ?>" data-rental-sign><?= icon('pen', 'icon icon--sm') ?>Sign at the counter</a></p>
                    </div>
                <?php endif; ?>

                <?php // THE DEPOSIT STILL TO TAKE IN PERSON, recorded here before the form below is filled in. ?>
                <?php if ($depositToTake): ?>
                    <div data-rental-deposit-due>
                        <p class="form-help form-help--lead">Still to take: the deposit of <?= h(Money::format($deposit)) ?>, in person.</p>
                        <?php if ($may['payments']): ?>
                            <form method="post" action="<?= $act('payment') ?>" data-rental-deposit-take-form>
                                <?= Csrf::field() ?>
                                <input type="hidden" name="what" value="deposit">
                                <input type="hidden" name="amount" value="<?= h(Money::edit($deposit)) ?>">
                                <div class="form-grid form-grid--12">
                                    <div class="field field--half">
                                        <label class="label" for="f-deposit-method">By</label>
                                        <select class="select" id="f-deposit-method" name="method" data-rental-deposit-method>
                                            <?php foreach (Counter::METHODS as $key => $words): ?><option value="<?= h($key) ?>"><?= h($words) ?></option><?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="field field--half"><label class="label" for="f-deposit-ref">Reference</label><input class="input" type="text" id="f-deposit-ref" name="reference" maxlength="120"></div>
                                </div>
                                <button class="btn" type="submit" data-rental-deposit-take>Record the deposit</button>
                            </form>
                        <?php else: ?>
                            <p class="form-help" data-rental-deposit-not-mine><?= h(\Cms\Rentals\Settings::MANAGER['payments']) ?> is an administrator's step here (Settings → Rentals).</p>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if ($depositOpen): ?>
                    <div data-rental-deposit-code>
                        <p class="form-help form-help--lead">The renter approves the deposit of <?= h(Money::format($deposit)) ?> on their phone<?= (string) $rental['deposit_how'] === 'hold' ? ', held on their card' : ', charged and refunded at check-in' ?>: they scan this, or open the link in their pickup reminder.</p>
                        <div class="rental-code"><?= \Cms\Security\Qr::svg(Deposit::approvalUrl($rental), 'M', 5) ?></div>
                        <p class="form-help"><a class="link" href="<?= h(Url::admin('rentals/' . $id)) ?>" data-rental-deposit-refresh>See if it is approved</a></p>
                    </div>
                <?php endif; ?>
                </div>
                <?php endif; ?>

                <form method="post" action="<?= $act('checkout') ?>" enctype="multipart/form-data" data-rental-checkout-form>
                    <?= Csrf::field() ?>
                    <?php // EACH UNIT GOING OUT: which one, and as its item asks its hour meter and fuel, then its
                          // condition in words. `read[line][n]` goes with the line's nth unit chosen. ?>
                    <?php foreach ($lines as $line): ?>
                        <?php $lid = (int) $line['id']; $read = $reads[$lid] ?? ['hours' => false, 'fuel' => false]; ?>
                        <?php foreach (array_values($line['units']) as $n => $u): ?>
                            <?php $was = is_array($typedOut['read'][$lid][$n] ?? null) ? $typedOut['read'][$lid][$n] : []; $fid = $lid . '-' . $n; ?>
                            <fieldset class="field" data-rental-out="<?= $fid ?>">
                                <legend class="label" id="f-unit-<?= $fid ?>-name"><?= h((string) $line['title']) ?><?= (int) $line['quantity'] > 1 ? ', unit ' . ($n + 1) : '' ?></legend>
                                <div class="field">
                                    <select class="select" id="f-unit-<?= $fid ?>" name="unit[<?= $lid ?>][]" aria-labelledby="f-unit-<?= $fid ?>-name" data-rental-unit-choice>
                                        <?php foreach ($choices[$lid] ?? [] as $unitId => $name): ?>
                                            <option value="<?= (int) $unitId ?>"<?= (int) $unitId === (int) $u['unit_id'] ? ' selected' : '' ?>><?= h($name) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <?php if ($read['hours'] || $read['fuel']): ?>
                                    <div class="form-grid form-grid--2">
                                        <?php if ($read['hours']): ?>
                                            <div class="field">
                                                <label class="label" for="f-out-hours-<?= $fid ?>">Hours on the meter</label>
                                                <input class="input" type="text" inputmode="decimal" id="f-out-hours-<?= $fid ?>" name="read[<?= $lid ?>][<?= $n ?>][hours]" value="<?= h((string) ($was['hours'] ?? '')) ?>" autocomplete="off" required data-rental-out-hours>
                                            </div>
                                        <?php endif; ?>
                                        <?php if ($read['fuel']): ?>
                                            <div class="field">
                                                <label class="label" for="f-out-fuel-<?= $fid ?>">Fuel</label>
                                                <select class="select" id="f-out-fuel-<?= $fid ?>" name="read[<?= $lid ?>][<?= $n ?>][fuel]" required data-rental-out-fuel>
                                                    <option value="">Choose…</option>
                                                    <?php foreach (Agreement::FUEL as $level => $words): ?>
                                                        <option value="<?= h($level) ?>"<?= (string) ($was['fuel'] ?? '') === $level ? ' selected' : '' ?>><?= h($words) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <div class="field">
                                    <label class="label" for="f-out-condition-<?= $fid ?>">Condition, in words</label>
                                    <textarea class="textarea" id="f-out-condition-<?= $fid ?>" name="read[<?= $lid ?>][<?= $n ?>][condition]" rows="2" data-rental-out-condition><?= h((string) ($was['condition'] ?? '')) ?></textarea>
                                </div>
                            </fieldset>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    <div class="field">
                        <div class="check-list">
                            <label class="check-list__row"><input type="checkbox" name="id_seen" value="1"<?= !empty($typedOut['id_seen']) ? ' checked' : '' ?> data-rental-id-seen><span>Photo ID examined</span></label>
                        </div>
                    </div>
                    <div class="field">
                        <label class="label" for="f-initials">Your initials</label>
                        <input class="input" type="text" id="f-initials" name="initials" maxlength="40" autocomplete="off" value="<?= h((string) ($typedOut['initials'] ?? '')) ?>" data-rental-initials>
                    </div>
                    <div class="field">
                        <label class="label" for="f-photos-out">Condition photos</label>
                        <input class="input" type="file" id="f-photos-out" name="photos[]" accept="image/*" capture="environment" multiple data-rental-photos>
                        <p class="form-help">Taken with the phone's camera, kept privately with the rental.</p>
                    </div>
                    <?php // STAFF SIGN FOR THE BUSINESS, beside the renter's signatures on the agreement. ?>
                    <div class="field">
                        <label class="label" for="f-staff-name">Your name, signing for the owner</label>
                        <input class="input" type="text" id="f-staff-name" name="staff_name" maxlength="190" autocomplete="name" value="<?= h($staffName) ?>" data-rental-staff-name>
                    </div>
                    <div class="field">
                        <span class="label">Your signature</span>
                        <div class="sign__pad" data-signature>
                            <canvas class="sign__canvas" data-signature-pad width="600" height="200" aria-label="Your signature, for the owner"></canvas>
                            <input type="hidden" name="staff_signature" data-signature-value data-rental-staff-signature>
                            <button type="button" class="btn btn--sm" data-signature-clear>Clear</button>
                        </div>
                        <p class="form-help">The rental agreement is written when it is checked out, and emailed to the renter.</p>
                    </div>
                    <div class="form-actions form-actions--bare">
                        <button class="btn btn--primary" type="submit" data-rental-checkout-go>Check out</button>
                    </div>
                </form>
                <script src="<?= h(Asset::site('assets/js/signature.js')) ?>"></script>
            </div>
        <?php endif; ?>

        <?php if ($status === 'out' && $may['checkin']): ?>
            <div class="form-card__section" data-rental-checkin>
                <?= panel_title('Check in', 'rental-checkin') ?>
                <form method="post" action="<?= $act('checkin') ?>" enctype="multipart/form-data" data-rental-checkin-form>
                    <?= Csrf::field() ?>
                    <?php foreach ($lines as $line): ?>
                        <?php $read = $reads[(int) $line['id']] ?? ['hours' => false, 'fuel' => false]; ?>
                        <?php foreach ($line['units'] as $u): ?>
                            <?php if ($u['back_at'] !== null) { continue; } ?>
                            <?php $uid = (int) $u['unit_id']; ?>
                            <fieldset class="field" data-rental-back="<?= $uid ?>">
                                <legend class="label"><?= h((string) $line['title']) ?> <?= h((string) $u['number']) ?></legend>
                                <div class="field">
                                    <div class="check-list">
                                        <label class="check-list__row"><input type="radio" name="back[<?= $uid ?>][as]" value="good"><span>Back in good order</span></label>
                                        <label class="check-list__row"><input type="radio" name="back[<?= $uid ?>][as]" value="damaged"><span>Damaged</span></label>
                                    </div>
                                </div>
                                <?php if ($read['hours'] || $read['fuel']): ?>
                                    <div class="form-grid form-grid--2">
                                        <?php if ($read['hours']): ?>
                                            <div class="field">
                                                <label class="label" for="f-back-hours-<?= $uid ?>">Hours on the meter</label>
                                                <input class="input" type="text" inputmode="decimal" id="f-back-hours-<?= $uid ?>" name="back[<?= $uid ?>][hours]" autocomplete="off" required aria-describedby="f-back-hours-<?= $uid ?>-out" data-rental-back-hours>
                                                <p class="form-help" id="f-back-hours-<?= $uid ?>-out"><?= $u['out_hours'] !== null ? 'Out at ' . h(Agreement::hoursWords($u['out_hours'])) . '.' : 'Not read when it went out.' ?></p>
                                            </div>
                                        <?php endif; ?>
                                        <?php if ($read['fuel']): ?>
                                            <div class="field">
                                                <label class="label" for="f-back-fuel-<?= $uid ?>">Fuel</label>
                                                <select class="select" id="f-back-fuel-<?= $uid ?>" name="back[<?= $uid ?>][fuel]" required aria-describedby="f-back-fuel-<?= $uid ?>-out" data-rental-back-fuel>
                                                    <option value="">Choose…</option>
                                                    <?php foreach (Agreement::FUEL as $level => $words): ?>
                                                        <option value="<?= h($level) ?>"><?= h($words) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <p class="form-help" id="f-back-fuel-<?= $uid ?>-out"><?= $u['out_fuel'] !== null ? 'Out at ' . h(Agreement::FUEL[(string) $u['out_fuel']] ?? (string) $u['out_fuel']) . '.' : 'Not read when it went out.' ?></p>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <div class="field">
                                    <label class="label" for="f-back-notes-<?= $uid ?>">Notes</label>
                                    <textarea class="textarea" id="f-back-notes-<?= $uid ?>" name="back[<?= $uid ?>][notes]" rows="2"></textarea>
                                </div>
                                <?php if ($deposit > 0 && $may['keep']): ?>
                                    <div class="field">
                                        <label class="label" for="f-back-keep-<?= $uid ?>">Keep of the deposit, for damage</label>
                                        <input class="input" type="text" inputmode="decimal" id="f-back-keep-<?= $uid ?>" name="back[<?= $uid ?>][keep]">
                                    </div>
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

        <?php // THE CHARGES AT RETURN (`Rentals\Charges`): while due, each worked
              // out from how the units came back, for staff to change or waive,
              // with any damage kept at check-in; once settled, the statement the
              // renter was emailed, and what is still owed. ?>
        <?php if ((string) ($rental['charges_status'] ?? '') === 'due' && $status === 'returned'): ?>
            <div class="form-card__section" data-rental-charges="due">
                <?= panel_title('Charges at return', 'rental-charges') ?>
                <?php if ($may['keep']): ?>
                    <form method="post" action="<?= $act('charges') ?>" data-rental-charges-form>
                        <?= Csrf::field() ?>
                        <p class="form-help form-help--lead">Each is worked out from how everything came back. Change what it says or costs, or untick it to waive it. What is charged, with any damage, is kept from the deposit, and the rest is owed.</p>
                        <?php foreach ($offered as $n => $c): ?>
                            <?php
                            $typedReason = is_scalar($typedCharges['reason'][$n] ?? null) ? (string) $typedCharges['reason'][$n] : $c['reason'];
                            $typedAmount = is_scalar($typedCharges['amount'][$n] ?? null) ? (string) $typedCharges['amount'][$n] : ($c['amount'] !== null ? Money::edit((int) $c['amount']) : '');
                            $ticked      = $typedCharges !== null ? !empty($typedCharges['charge'][$n]) : $c['charge'];
                            ?>
                            <fieldset class="field" data-rental-charge="<?= (int) $n ?>" data-rental-charge-kind="<?= h($c['kind']) ?>">
                                <legend class="label"><?= h(Charges::KINDS[$c['kind']] ?? '') ?></legend>
                                <div class="field">
                                    <div class="check-list">
                                        <label class="check-list__row"><input type="checkbox" name="charge[<?= (int) $n ?>]" value="1"<?= $ticked ? ' checked' : '' ?> data-rental-charge-tick><span>Charge it</span></label>
                                    </div>
                                </div>
                                <div class="form-grid form-grid--12">
                                    <div class="field field--two-thirds">
                                        <label class="label" for="f-charge-reason-<?= (int) $n ?>">What it is for, as the renter reads it</label>
                                        <textarea class="textarea" id="f-charge-reason-<?= (int) $n ?>" name="reason[<?= (int) $n ?>]" maxlength="255" rows="2" data-rental-charge-reason><?= h($typedReason) ?></textarea>
                                    </div>
                                    <div class="field field--third">
                                        <label class="label" for="f-charge-amount-<?= (int) $n ?>">Amount</label>
                                        <input class="input" type="text" inputmode="decimal" id="f-charge-amount-<?= (int) $n ?>" name="amount[<?= (int) $n ?>]" value="<?= h($typedAmount) ?>" data-rental-charge-amount>
                                    </div>
                                </div>
                            </fieldset>
                        <?php endforeach; ?>
                        <div class="field kv-list" data-rental-charges-deposit>
                            <?php foreach ($lines as $line): ?>
                                <?php foreach ($line['units'] as $u): ?>
                                    <?php if ((int) $u['keep'] > 0): ?>
                                        <div class="kv-list__row"><span class="kv-list__key"><?= h((string) $line['title']) ?> <?= h((string) $u['number']) ?>, damage</span><span class="kv-list__val"><?= h(Money::format((int) $u['keep'])) ?>: <?= h(trim((string) $u['notes'])) ?></span></div>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                            <div class="kv-list__row"><span class="kv-list__key">Deposit</span><span class="kv-list__val"><?= $deposit > 0 && in_array((string) $rental['deposit_status'], ['held', 'charged', 'taken'], true)
                                ? h(Money::format($deposit) . ', ' . strtolower(Deposit::STATUSES[(string) $rental['deposit_status']] ?? ''))
                                : 'None to keep from: what is charged is owed' ?></span></div>
                        </div>
                        <div class="form-actions form-actions--bare">
                            <button class="btn btn--primary" type="submit" data-rental-charges-go>Settle the return</button>
                        </div>
                    </form>
                <?php else: ?>
                    <p class="form-help" data-rental-charges-not-mine><?= h(\Cms\Rentals\Settings::MANAGER['keep']) ?> is an administrator's step here (Settings → Rentals).</p>
                <?php endif; ?>
            </div>
        <?php elseif ($statement !== []): ?>
            <div class="form-card__section" data-rental-charges="settled">
                <?= panel_title('Charges at return', 'rental-charges') ?>
                <div class="kv-list" data-rental-statement>
                    <?php // WHAT IS OWED, as it stands now, is the row after: never the statement's own. ?>
                    <?php foreach ($statement as $row): ?>
                        <?php if (($row['kind'] ?? '') === 'owed') { continue; } ?>
                        <div class="kv-list__row"><span class="kv-list__key"><?= h($row['label']) ?></span><span class="kv-list__val"><?= h($row['value']) ?></span></div>
                    <?php endforeach; ?>
                    <?php if ((int) ($rental['charges_owed'] ?? 0) > 0): ?>
                        <div class="kv-list__row" data-rental-owed="<?= (int) $owed ?>"><span class="kv-list__key">Still owed</span><span class="kv-list__val"><?= $owed > 0 ? h(Money::format($owed)) : 'Nothing: paid' ?></span></div>
                    <?php endif; ?>
                </div>
                <?php if ($owed > 0 && $may['payments']): ?>
                    <?php if ((string) ($rental['stripe_customer'] ?? '') !== ''): ?>
                        <form method="post" action="<?= $act('card') ?>" class="form-actions form-actions--bare" data-confirm="Charge <?= h(Money::format($owed)) ?> to the card kept?" data-confirm-detail="The renter's card is charged without them there, as their agreement says.">
                            <?= Csrf::field() ?>
                            <button class="btn" type="submit" data-rental-charge-card>Charge it to the card kept</button>
                        </form>
                    <?php endif; ?>
                    <p class="form-help">Taken in person, it is recorded under Taken in person, for Charges at return.</p>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        </div>
        <div class="form-card" data-rental-part="facts">

        <div class="form-card__section" data-rental-facts>
            <?= panel_title('Renter', 'rental-renter') ?>
            <div class="kv-list">
                <div class="kv-list__row"><span class="kv-list__key">Name</span><span class="kv-list__val"><?= h((string) $rental['name']) ?></span></div>
                <?php if ((string) $rental['phone'] !== ''): ?>
                    <div class="kv-list__row"><span class="kv-list__key">Phone</span><span class="kv-list__val"><a class="link" href="tel:<?= h((string) $rental['phone']) ?>"><?= h((string) $rental['phone']) ?></a></span></div>
                <?php endif; ?>
                <?php if ((string) $rental['email'] !== ''): ?>
                    <div class="kv-list__row"><span class="kv-list__key">Email</span><span class="kv-list__val"><?= h((string) $rental['email']) ?></span></div>
                    <?php // EVERYTHING OF THEIRS, one click from this rental, as an
                          // order's All their orders is: where what is kept about
                          // them is downloaded or erased. ?>
                    <div class="kv-list__row" data-rental-customer><span class="kv-list__key">All of theirs</span><span class="kv-list__val"><a class="link" href="<?= h(Url::admin('customers/' . \Cms\Commerce\Customers::key((string) $rental['email']))) ?>">Orders, rentals and bookings</a></span></div>
                <?php endif; ?>
                <div class="kv-list__row"><span class="kv-list__key">Paid</span><span class="kv-list__val"><?= (string) $rental['kind'] === 'online' ? 'Online, by card' : 'In person: a reservation' ?></span></div>
                <?php if ((int) ($rental['order_id'] ?? 0) > 0): ?>
                    <div class="kv-list__row"><span class="kv-list__key">Order</span><span class="kv-list__val"><a class="link" href="<?= h(Url::admin('orders/' . (int) $rental['order_id'])) ?>">#<?= (int) $rental['order_id'] ?></a></span></div>
                <?php endif; ?>
                <?php if (!empty($rental['delivery'])): ?>
                    <div class="kv-list__row"><span class="kv-list__key">Delivery to</span><span class="kv-list__val" data-rental-delivery><?= nl2br(h((string) $rental['delivery_address'])) ?><?= trim((string) $rental['delivery_notes']) !== '' ? '<br>' . h((string) $rental['delivery_notes']) : '' ?></span></div>
                <?php endif; ?>
                <?php // WHAT ITS AGREEMENT NEEDS, as asked (`Rentals\Questions::details()`). ?>
                <?php foreach (\Cms\Rentals\Questions::details($rental) as $detail): ?>
                    <div class="kv-list__row" data-rental-detail="<?= h($detail['key']) ?>"><span class="kv-list__key"><?= h($detail['label']) ?></span><span class="kv-list__val"><?= nl2br(h($detail['value'])) ?></span></div>
                <?php endforeach; ?>
                <?php if ((string) ($rental['id_checked_by'] ?? '') !== ''): ?>
                    <div class="kv-list__row"><span class="kv-list__key">Photo ID</span><span class="kv-list__val">Examined by <?= h((string) $rental['id_checked_by']) ?></span></div>
                <?php endif; ?>
                <?php if ((string) ($rental['staff_name'] ?? '') !== ''): ?>
                    <div class="kv-list__row" data-rental-staff><span class="kv-list__key">For the owner</span><span class="kv-list__val">Signed by <?= h((string) $rental['staff_name']) ?>, <?= h(Dates::stamp((string) $rental['staff_signed_at'])) ?></span></div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($signed !== [] || $unsigned !== [] || $agreements !== []): ?>
            <div class="form-card__section" data-rental-documents>
                <?= panel_title('Documents', 'rental-documents') ?>
                <div class="list list--bleed entry-list entry-list--read">
                    <?php foreach ($signed as $s): ?>
                        <div class="list__row" data-rental-signed="<?= (int) $s['id'] ?>">
                            <div class="entry-list__main">
                                <a class="list__row-link list__row-title" href="<?= h(Url::admin('rentals/' . $id . '/documents/' . (int) $s['id'])) ?>"><?= h((string) $s['title']) ?> (PDF)</a>
                                <div class="list__row-sub">Signed by <?= h((string) $s['name']) ?>, <?= h(\Cms\Documents\Signing::where((string) $s['signed_where'])) ?>, version <?= h((string) $s['version']) ?><?= $s['superseded_at'] !== null ? ', for the days it had before' : '' ?></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <?php // THE RENTAL'S AGREEMENTS: the renter's copy, and the business's with each unit's serial. ?>
                    <?php foreach ($agreements as $a): ?>
                        <div class="list__row" data-rental-agreement="<?= (int) $a['id'] ?>">
                            <div class="entry-list__main">
                                <a class="list__row-link list__row-title" href="<?= h(Url::admin('rentals/' . $id . '/agreements/' . (int) $a['id'])) ?>"><?= h(Agreement::title($a)) ?> (PDF)</a>
                                <div class="list__row-sub">Written <?= h(Dates::stamp((string) $a['made_at'])) ?></div>
                                <div class="list__row-sub"><a class="link" href="<?= h(Url::admin('rentals/' . $id . '/agreements/' . (int) $a['id'] . '/business')) ?>" data-rental-agreement-business>The business's copy, with serial numbers (PDF)</a></div>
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

        </div>
        <div class="form-card" data-rental-part="history">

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
                    <div class="kv-list__row"><span class="kv-list__key">Now</span><span class="kv-list__val" data-rental-deposit-now><?= h(Deposit::STATUSES[(string) $rental['deposit_status']] ?? '') ?><?= Deposit::heldUntil($rental) !== '' ? ', until ' . h(Deposit::heldUntil($rental)) : '' ?><?= (int) $rental['deposit_kept'] > 0 ? ': ' . h(Money::format((int) $rental['deposit_kept'])) . ' kept' : '' ?></span></div>
                </div>
                <?php // LET GO from any rental not out: one returned, its charges at
                      // return settled, or one cancelled whose deposit Stripe would
                      // not let go then. Part of it is kept only once it is back. ?>
                <?php if (in_array((string) $rental['deposit_status'], ['held', 'charged', 'taken'], true) && $status !== 'out' && (string) ($rental['charges_status'] ?? '') !== 'due'): ?>
                    <?php if ($may['release']): ?>
                        <form method="post" action="<?= $act('deposit') ?>" class="form-actions form-actions--bare">
                            <?= Csrf::field() ?><input type="hidden" name="do" value="release">
                            <button class="btn" type="submit" data-rental-deposit-release>Release the deposit</button>
                        </form>
                    <?php endif; ?>
                    <?php if ($may['keep'] && $status === 'returned'): ?>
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
                                <span class="kv-list__val"><?= h(Money::format((int) $p['amount'])) ?>, <?= h(strtolower(Counter::TAKEN_BY[(string) $p['method']] ?? '')) ?><?= (string) $p['reference'] !== '' ? ' (' . h((string) $p['reference']) . ')' : '' ?></span></div>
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
                        <p class="form-help">Added to the rental, and taken in person. The renter is emailed the fee when you quote it or change it.</p>
                    </div>
                    <button class="btn" type="submit" data-rental-delivery-quote>Quote it</button>
                </form>
            </div>
        <?php endif; ?>

        <?php if (in_array($status, ['pending', 'requested', 'confirmed'], true) && $may['confirm']): ?>
            <div class="form-card__section" data-rental-cancel>
                <?= panel_title('Cancel', 'rental-cancel') ?>
                <form method="post" action="<?= $act('cancel') ?>" data-confirm="Cancel this rental?" data-confirm-detail="<?= h(implode(' ', array_filter(['Its units are free again.', Deposit::onCancel($rental), 'Money taken is refunded on its order.']))) ?>" data-confirm-verb="Cancel it">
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
