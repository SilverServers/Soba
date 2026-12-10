<?php

declare(strict_types=1);

use Cms\Bookings\Book;
use Cms\Bookings\BookForm;
use Cms\Bookings\Questions;
use Cms\Bookings\Schedule;
use Cms\Bookings\Terms;

/**
 * THE BOOK FORM, where a bookable offering's page has its basket's form
 * (`Bookings\Book`): the days it has a time open, each a link; that day's
 * times with the places each has left, a full one shown and not offered and
 * one whose booking online has closed (Settings → Bookings) not shown; the
 * party's size; the offering's own questions (`Bookings\Questions`), one
 * shown only for an answer to another as its rule says (`logic.js`); and the
 * cancellation terms and the waiver to agree to, each sent with the version
 * shown, so a booking is refused if either changed while the page was open.
 * Without JavaScript a day is a link and the rest is one form.
 *
 * A theme draws its own by copying this file to its `partials/`.
 *
 * @var array<string, mixed> $product the offering, as `Commerce\Product::find()` has it
 */

$offeringId = (int) $product['id'];
$days       = Book::days($offeringId);
$kept       = BookForm::kept($offeringId);
$want       = is_string($_GET['day'] ?? null) ? (string) $_GET['day'] : (string) ($kept['day'] ?? '');
$day        = in_array($want, $days, true) ? $want : ($days[0] ?? null);
$times      = $day !== null ? array_values(array_filter(Book::times($offeringId, $day), static fn (array $t): bool => $t['status'] === 'open' && !$t['closed_online'])) : [];
$questions  = Questions::fields((string) $product['post_type']);
$terms      = Terms::terms();
$waiver     = Terms::waiver();
$errors     = (array) ($kept['errors'] ?? []);
$typed      = (array) ($kept['typed'] ?? []);
$answers    = array_map('strval', array_filter((array) ($typed['answers'] ?? []), 'is_scalar'));
$shown      = BookForm::shown($questions, $answers);
$chosen     = (int) ($kept['time_id'] ?? 0);
$most       = max([1, ...array_column($times, 'left')]);
$e          = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
?>
<section class="book" id="book" data-book>
    <?php if ($days === []): ?>
        <p class="shop-add__unavailable u-text-muted" data-book-none>Nothing can be booked online at the moment.</p><?php /* audit-ok: the SYSTEM describing its own state: the schedule decided this */ ?>
    <?php else: ?>
        <?php if (($kept['error'] ?? '') !== ''): ?>
            <p class="shop-field__error" role="alert" data-book-error><?= $e((string) $kept['error']) ?></p>
        <?php endif; ?>
        <nav class="book__days" aria-label="Days with times to book" data-book-days><?php /* audit-ok: a landmark's name for a screen reader */ ?>
            <?php foreach ($days as $d): ?>
                <?php $at = new DateTimeImmutable($d); ?>
                <a class="book__day<?= $d === $day ? ' is-current' : '' ?>" href="?day=<?= $e($d) ?>#book" data-book-day="<?= $e($d) ?>"<?= $d === $day ? ' aria-current="date"' : '' ?>>
                    <span class="book__weekday"><?= $e($at->format('D')) ?></span>
                    <span class="book__date"><?= $e($at->format('j M')) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>

        <form class="book__form" method="post" action="<?= $e(\Cms\Helpers\Url::page('cart/book')) ?>" data-book-form data-logic-prefix="answers["><?php /* audit-ok: a route on this site */ ?>
            <?= \Cms\Security\Csrf::field() ?>
            <input type="hidden" name="product_id" value="<?= $offeringId ?>">
            <input type="hidden" name="day" value="<?= $e((string) $day) ?>">
            <input type="hidden" name="terms_version" value="<?= $e($terms['version']) ?>">
            <input type="hidden" name="waiver_version" value="<?= $e((string) ($waiver['version'] ?? '')) ?>">

            <fieldset class="book__times" data-book-times>
                <legend class="shop-field__label"><?= $e(Schedule::dayName((string) $day)) ?></legend>
                <?php foreach ($times as $t): ?>
                    <label class="book__time<?= $t['left'] === 0 ? ' is-full' : '' ?>" data-book-time="<?= $t['id'] ?>" data-book-left="<?= $t['left'] ?>">
                        <input type="radio" name="time_id" value="<?= $t['id'] ?>" required<?= $t['left'] === 0 ? ' disabled' : '' ?><?= $t['id'] === $chosen ? ' checked' : '' ?>>
                        <span class="book__time-at"><?= $e(Schedule::timeName($t['starts_at'])) ?></span>
                        <span class="book__time-left"><?= $t['left'] > 0 ? $t['left'] . ($t['left'] === 1 ? ' place left' : ' places left') : 'Full' ?></span><?php /* audit-ok: a COMPOSED COUNT, the places the engine says are left */ ?>
                    </label>
                <?php endforeach; ?>
            </fieldset>

            <div class="shop-field<?= isset($errors['party']) ? ' shop-field--error' : '' ?>">
                <label class="shop-field__label" for="book-party">People</label><?php /* audit-ok: the number field's label */ ?>
                <input class="shop-field__input book__party" type="number" id="book-party" name="party" min="1" max="<?= $most ?>" required
                       value="<?= $e((string) ($typed['party'] ?? '1')) ?>" data-book-party>
                <?php if (isset($errors['party'])): ?><p class="shop-field__error"><?= $e((string) $errors['party']) ?></p><?php endif; ?>
            </div>

            <?php foreach ($questions as $q): ?>
                <?= BookForm::question($q, $answers[(string) $q['key']] ?? '', (string) ($errors['answers'][(string) $q['key']] ?? ''), $shown[(string) $q['key']] ?? true) ?>
            <?php endforeach; ?>

            <?php if ($terms['wording'] !== ''): ?>
                <details class="book__terms" data-book-terms>
                    <summary>Cancellation terms</summary><?php /* audit-ok: the name of the site's own terms, shown below as the owner wrote them */ ?>
                    <div class="book__terms-text"><?= nl2br($e($terms['wording'])) ?></div>
                </details>
                <label class="shop-check<?= isset($errors['terms']) ? ' shop-field--error' : '' ?>">
                    <input type="checkbox" name="agree_terms" value="1" required data-book-agree-terms>
                    <span>I agree to the cancellation terms</span><?php /* audit-ok: the agreement a booking keeps by version: its words are the record */ ?>
                </label>
            <?php endif; ?>
            <?php if ($waiver !== null): ?>
                <p class="book__waiver"><a href="<?= $e($waiver['url']) ?>" target="_blank" rel="noopener" data-book-waiver>The waiver</a> (PDF)</p><?php /* audit-ok: a link naming the file it opens */ ?>
                <label class="shop-check<?= isset($errors['waiver']) ? ' shop-field--error' : '' ?>">
                    <input type="checkbox" name="agree_waiver" value="1" required data-book-agree-waiver>
                    <span>I have read the waiver and agree to it</span><?php /* audit-ok: the agreement a booking keeps by version: its words are the record */ ?>
                </label>
            <?php endif; ?>

            <button type="submit" class="shop-btn" data-book-add><?= $e(\Cms\Commerce\Words::of('add')) ?></button>
        </form>
        <?php if (array_filter($questions, static fn (array $q): bool => \Cms\Forms\Logic::parse($q['logic'] ?? null) !== null) !== []): ?>
            <script src="<?= $e(\Cms\Helpers\Asset::site('assets/js/logic.js')) ?>" defer></script><?php /* audit-ok: an asset path */ ?>
        <?php endif; ?>
    <?php endif; ?>
</section>
