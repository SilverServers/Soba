<?php

declare(strict_types=1);

use Cms\Commerce\Money;
use Cms\Rentals\Basket;
use Cms\Rentals\Deposit;
use Cms\Rentals\Rental;
use Cms\Rentals\RentalMail;

/**
 * A RENTAL'S OWN PAGE, for its renter (`Controllers\Public\RentalController`):
 * where it stands, in words; what happens next with its dates (the
 * confirmation, the pickup or delivery, the deposit, the return); the deposit's
 * approval while it is due, which is where the code at the counter leads; each
 * line with its days; and the signed copies and the rental agreement, as
 * PDFs. A theme draws its own by copying this file.
 *
 * @var array<string, mixed>       $rental     `Rental::find()`
 * @var list<array<string, mixed>> $lines      `Rental::lines()`
 * @var list<array<string, mixed>> $signed     `Documents\Signing::forRental()`
 * @var list<array<string, mixed>> $agreements `Rentals\Agreement::forRental()`, the renter's copies
 * @var string                     $depositUrl `Deposit::approvalUrl()`
 */

$e      = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
$status = (string) $rental['status'];
$id     = (int) $rental['id'];
// THE SYSTEM DESCRIBING THE RENTAL'S OWN STATE, as an order's page does its own.
$said = [
    'pending'   => 'Your rental is held while you pay.', // audit-ok: the rental's own state
    'requested' => 'We have your reservation request and will confirm it, or say why we cannot.', // audit-ok: the rental's own state
    'confirmed' => 'Your rental is confirmed.', // audit-ok: the rental's own state
    'out'       => 'Your rental is out with you.', // audit-ok: the rental's own state
    'returned'  => 'Everything is back. Thank you.', // audit-ok: the rental's own state
    'declined'  => 'We could not take this reservation.', // audit-ok: the rental's own state
    'cancelled' => 'This rental was cancelled.', // audit-ok: the rental's own state
][$status] ?? '';
$approve = (int) $rental['deposit_total'] > 0 && in_array((string) $rental['deposit_how'], ['hold', 'charge'], true)
    && in_array((string) $rental['deposit_status'], ['due', 'asked'], true) && in_array($status, ['confirmed', 'out'], true);
?>
<article class="post rental" data-rental="<?= $e($status) ?>">
    <h1 class="post-title">Rental #<?= $id ?></h1><?php /* audit-ok: the rental's own number */ ?>

    <section class="shop-panel shop-panel--instructions" data-rental-state="<?= $e($status) ?>">
        <h2 class="shop-panel__title"><?= $e(Rental::STATUSES[$status] ?? $status) ?></h2>
        <p class="shop-instructions"><?= $e($said) ?></p><?php /* audit-ok: the system describing the rental's own state */ ?>
        <?php if (in_array($status, ['confirmed', 'requested', 'pending'], true)): ?>
            <p class="shop-instructions rental__next" data-rental-next><?= nl2br($e(RentalMail::nextSteps($rental))) ?></p><?php /* audit-ok: what happens next, from the rental's own dates and deposit */ ?>
        <?php endif; ?>
        <?php if ($approve): ?>
            <p><a class="shop-btn" href="<?= $e($depositUrl) ?>" data-rental-deposit-approve>Approve the deposit of <?= $e(Money::format((int) $rental['deposit_total'])) ?></a></p><?php /* audit-ok: the action the counter's code leads to */ ?>
        <?php elseif ((int) $rental['deposit_total'] > 0): ?>
            <p class="u-text-muted" data-rental-deposit="<?= $e((string) $rental['deposit_status']) ?>">Deposit: <?= $e(Deposit::STATUSES[(string) $rental['deposit_status']] ?? '') ?>, <?= $e(Money::format((int) $rental['deposit_total'])) ?>.</p><?php /* audit-ok: the deposit's own state */ ?>
        <?php endif; ?>
    </section>

    <section class="shop-panel" data-rental-lines>
        <dl class="booking__facts">
            <?php foreach ($lines as $line): ?>
                <dt><?= $e((string) $line['title']) ?><?= (int) $line['quantity'] > 1 ? ' × ' . (int) $line['quantity'] : '' ?></dt>
                <dd><?= $e(Basket::spanWords((string) $line['pickup_on'], (string) $line['return_on'])) ?></dd>
            <?php endforeach; ?>
            <?php if (!empty($rental['delivery'])): ?>
                <dt>Delivery to</dt><?php /* audit-ok: a label over the rental's own value */ ?>
                <dd><?= nl2br($e((string) $rental['delivery_address'])) ?><?= $rental['delivery_fee'] !== null ? ', ' . $e(Money::format((int) $rental['delivery_fee'])) : '' ?></dd>
            <?php endif; ?>
            <?php // WHAT THE RENTER TOLD US (`Rentals\Questions::details()`). ?>
            <?php foreach (\Cms\Rentals\Questions::details($rental) as $detail): ?>
                <dt data-rental-detail="<?= $e($detail['key']) ?>"><?= $e($detail['label']) ?></dt>
                <dd><?= nl2br($e($detail['value'])) ?></dd>
            <?php endforeach; ?>
        </dl>
    </section>

    <?php if ($signed !== [] || ($agreements ?? []) !== []): ?>
        <section class="shop-panel" data-rental-documents>
            <h2 class="shop-panel__title">Signed documents</h2><?php /* audit-ok: the heading over the rental's own signed copies */ ?>
            <ul>
                <?php foreach ($signed as $s): ?>
                    <li><a class="shop__link" href="<?= $e(\Cms\Helpers\Url::page('rental/' . $rental['token'] . '/documents/' . (int) $s['id'])) ?>" data-rental-document="<?= (int) $s['id'] ?>"><?= $e((string) $s['title']) ?></a> (PDF)</li><?php /* audit-ok: a link naming the file it opens */ ?>
                <?php endforeach; ?>
                <?php foreach ($agreements ?? [] as $a): ?>
                    <li><a class="shop__link" href="<?= $e(\Cms\Helpers\Url::page('rental/' . $rental['token'] . '/agreements/' . (int) $a['id'])) ?>" data-rental-agreement="<?= (int) $a['id'] ?>"><?= $e(\Cms\Rentals\Agreement::title($a)) ?></a> (PDF)</li><?php /* audit-ok: a link naming the file it opens */ ?>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
</article>
