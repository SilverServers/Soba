<?php

declare(strict_types=1);

use Cms\Commerce\Money;
use Cms\Rentals\Deposit;
use Cms\Rentals\Rental;
use Cms\Rentals\RentalMail;
use Cms\Rentals\Times;
use Cms\Site\Words;

/**
 * A RENTAL'S OWN PAGE, for its renter (`Controllers\Public\RentalController`):
 * where it stands, in words; what is to be signed again once it is moved to
 * other days; what happens next with its dates (the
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
 * @var string                     $signUrl    where its documents are signed again, or '' with nothing to sign
 */

$e      = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
$status = (string) $rental['status'];
$id     = (int) $rental['id'];
// THE SYSTEM DESCRIBING THE RENTAL'S OWN STATE, as an order's page does its own.
$said = isset(Rental::STATUSES[$status]) ? Words::of('rental_said_' . $status) : '';
$approve = (int) $rental['deposit_total'] > 0 && in_array((string) $rental['deposit_how'], ['hold', 'charge'], true)
    && in_array((string) $rental['deposit_status'], ['due', 'asked'], true) && in_array($status, ['confirmed', 'out'], true);
?>
<article class="post rental" data-rental="<?= $e($status) ?>">
    <h1 class="post-title"><?= Words::say('rental_title', ['n' => $id]) ?></h1>

    <section class="shop-panel shop-panel--instructions" data-rental-state="<?= $e($status) ?>">
        <h2 class="shop-panel__title"><?= $e(Rental::statusLabel($status)) ?></h2>
        <p class="shop-instructions"><?= $e($said) ?></p>
        <?php if (in_array($status, ['confirmed', 'requested', 'pending'], true)): ?>
            <p class="shop-instructions rental__next" data-rental-next><?= nl2br($e(RentalMail::nextSteps($rental))) ?></p>
        <?php endif; ?>
        <?php if (($signUrl ?? '') !== ''): ?>
            <p class="shop-instructions" data-rental-sign-again><?= Words::say('rental_sign_again' . (!empty($rental['delivery']) ? '_delivery' : '')) ?></p>
            <p><a class="shop-btn" href="<?= $e($signUrl) ?>" data-rental-sign-link><?= Words::say('rental_sign') ?></a></p>
        <?php endif; ?>
        <?php if ($approve): ?>
            <p><a class="shop-btn" href="<?= $e($depositUrl) ?>" data-rental-deposit-approve><?= Words::say('rental_approve', ['amount' => Money::format((int) $rental['deposit_total'])]) ?></a></p>
        <?php elseif ((int) $rental['deposit_total'] > 0): ?>
            <p class="u-text-muted" data-rental-deposit="<?= $e((string) $rental['deposit_status']) ?>"><?= Words::say('rental_deposit_line', ['status' => Deposit::statusLabel((string) $rental['deposit_status']), 'amount' => Money::format((int) $rental['deposit_total'])]) ?></p>
        <?php endif; ?>
    </section>

    <section class="shop-panel" data-rental-lines>
        <dl class="booking__facts">
            <?php foreach ($lines as $line): ?>
                <dt><?= $e((string) $line['title']) ?><?= (int) $line['quantity'] > 1 ? ' × ' . (int) $line['quantity'] : '' ?></dt>
                <dd data-rental-line-span><?= $e(Times::ofRental($rental, $line)['words']) ?></dd>
            <?php endforeach; ?>
            <?php if (!empty($rental['delivery'])): ?>
                <dt><?= Words::say('rental_delivery_to') ?></dt>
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
            <h2 class="shop-panel__title"><?= Words::say('rental_documents') ?></h2>
            <ul>
                <?php foreach ($signed as $s): ?>
                    <li><a class="shop__link" href="<?= $e(\Cms\Helpers\Url::page('rental/' . $rental['token'] . '/documents/' . (int) $s['id'])) ?>" data-rental-document="<?= (int) $s['id'] ?>"><?= $s['superseded_at'] === null ? $e((string) $s['title']) : Words::say('rental_signed_before', ['title' => (string) $s['title']]) ?></a> (PDF)</li>
                <?php endforeach; ?>
                <?php foreach ($agreements ?? [] as $a): ?>
                    <li><a class="shop__link" href="<?= $e(\Cms\Helpers\Url::page('rental/' . $rental['token'] . '/agreements/' . (int) $a['id'])) ?>" data-rental-agreement="<?= (int) $a['id'] ?>"><?= Words::say((string) $a['stage'] === 'back' ? 'rental_agreement_back' : 'rental_agreement_out') ?></a> (PDF)</li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
</article>
