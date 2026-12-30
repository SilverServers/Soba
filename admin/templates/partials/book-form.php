<?php

declare(strict_types=1);

use Cms\Bookings\Book;
use Cms\Bookings\BookForm;
use Cms\Bookings\Questions;
use Cms\Bookings\Schedule;
use Cms\Bookings\Terms;
use Cms\Site\Words;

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
 * AN OFFERING BOOKED BY REQUEST (`Bookings\Request`) asks instead for a day,
 * no sooner than its notice, and a morning or an afternoon; staff confirm it.
 *
 * A theme draws its own by copying this file to its `partials/`.
 *
 * @var array<string, mixed> $product the offering, as `Commerce\Product::find()` has it
 */

$offeringId = (int) $product['id'];
$offering   = \Cms\Bookings\Offering::find($offeringId);
$byRequest  = $offering !== null && $offering['requests'];
$days       = $byRequest ? [] : Book::days($offeringId);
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
$most       = $byRequest ? max(1, (int) $offering['most']) : max([1, ...array_column($times, 'left')]);
$part       = (string) ($kept['part'] ?? '');
$e          = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
?>
<section class="book" id="book" data-book>
    <?php if (!$byRequest && $days === []): ?>
        <p class="shop-add__unavailable u-text-muted" data-book-none><?= Words::say('book_none') ?></p>
    <?php else: ?>
        <?php if (($kept['error'] ?? '') !== ''): ?>
            <p class="shop-field__error" role="alert" data-book-error><?= $e((string) $kept['error']) ?></p>
        <?php endif; ?>
        <?php if (!$byRequest): ?>
        <nav class="book__days" aria-label="<?= Words::say('book_days') ?>" data-book-days>
            <?php foreach ($days as $d): ?>
                <?php $at = new DateTimeImmutable($d); ?>
                <a class="book__day<?= $d === $day ? ' is-current' : '' ?>" href="?day=<?= $e($d) ?>#book" data-book-day="<?= $e($d) ?>"<?= $d === $day ? ' aria-current="date"' : '' ?>>
                    <span class="book__weekday"><?= $e($at->format(Words::dateFormat('D', $at))) ?></span>
                    <span class="book__date"><?= $e($at->format(Words::dateFormat('j M', $at))) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
        <?php endif; ?>

        <form class="book__form" method="post" action="<?= $e(\Cms\Helpers\Url::page('cart/book')) ?>" data-book-form data-logic-prefix="answers[">
            <?= \Cms\Security\Csrf::field() ?>
            <input type="hidden" name="product_id" value="<?= $offeringId ?>">
            <?php if (!$byRequest): ?>
            <input type="hidden" name="day" value="<?= $e((string) $day) ?>">
            <?php endif; ?>
            <input type="hidden" name="terms_version" value="<?= $e($terms['version']) ?>">
            <input type="hidden" name="waiver_version" value="<?= $e((string) ($waiver['version'] ?? '')) ?>">

            <?php if ($byRequest): ?>
                <?php // A DAY AND A PART OF IT, asked for; staff confirm it. ?>
                <div class="shop-field" data-book-request>
                    <label class="shop-field__label" for="book-request-day"><?= Words::say('book_day') ?></label>
                    <input class="shop-field__input" type="date" id="book-request-day" name="day" required data-book-request-day
                           min="<?= $e(\Cms\Bookings\Request::firstDay($offering)) ?>" max="<?= $e(\Cms\Bookings\Request::lastDay()) ?>"
                           value="<?= $e((string) ($kept['day'] ?? '')) ?>">
                </div>
                <?php // CHOSEN AS A TIME IS, one of two tiles. ?>
                <fieldset class="book__times" data-book-request-part>
                    <legend class="shop-field__label"><?= Words::say('book_part') ?></legend>
                    <?php foreach (array_keys(\Cms\Bookings\Request::PARTS) as $partKey): ?>
                        <label class="book__time">
                            <input type="radio" name="request_part" value="<?= $e($partKey) ?>" required<?= $part === $partKey ? ' checked' : '' ?>>
                            <span class="book__time-at"><?= $e(ucfirst(\Cms\Bookings\Request::partName($partKey))) ?></span>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <p class="book__help" data-book-request-help><?= Words::say('book_request_how') ?></p>
            <?php else: ?>
            <fieldset class="book__times" data-book-times>
                <legend class="shop-field__label"><?= $e(Schedule::dayName((string) $day)) ?></legend>
                <?php foreach ($times as $t): ?>
                    <label class="book__time<?= $t['left'] === 0 ? ' is-full' : '' ?>" data-book-time="<?= $t['id'] ?>" data-book-left="<?= $t['left'] ?>">
                        <input type="radio" name="time_id" value="<?= $t['id'] ?>" required<?= $t['left'] === 0 ? ' disabled' : '' ?><?= $t['id'] === $chosen ? ' checked' : '' ?>>
                        <span class="book__time-at"><?= $e(Schedule::timeName($t['starts_at'])) ?></span>
                        <span class="book__time-left"><?= $e($t['left'] > 0 ? Words::many('book_places', (int) $t['left']) : Words::of('book_full')) ?></span>
                    </label>
                <?php endforeach; ?>
            </fieldset>
            <?php endif; ?>

            <div class="shop-field<?= isset($errors['party']) ? ' shop-field--error' : '' ?>">
                <label class="shop-field__label" for="book-party"><?= Words::say('book_people') ?></label>
                <input class="shop-field__input book__party" type="number" id="book-party" name="party" min="1" max="<?= $most ?>" required
                       value="<?= $e((string) ($typed['party'] ?? '1')) ?>" data-book-party>
                <?php if (isset($errors['party'])): ?><p class="shop-field__error"><?= $e((string) $errors['party']) ?></p><?php endif; ?>
            </div>

            <?php foreach ($questions as $q): ?>
                <?= BookForm::question($q, $answers[(string) $q['key']] ?? '', (string) ($errors['answers'][(string) $q['key']] ?? ''), $shown[(string) $q['key']] ?? true) ?>
            <?php endforeach; ?>

            <?php if ($terms['wording'] !== ''): ?>
                <details class="book__terms" data-book-terms>
                    <summary><?= Words::say('book_terms') ?></summary>
                    <div class="book__terms-text"><?= nl2br($e($terms['wording'])) ?></div>
                </details>
                <label class="shop-check<?= isset($errors['terms']) ? ' shop-field--error' : '' ?>">
                    <input type="checkbox" name="agree_terms" value="1" required data-book-agree-terms>
                    <span><?= Words::say('book_terms_agree') ?></span>
                </label>
            <?php endif; ?>
            <?php if ($waiver !== null): ?>
                <p class="book__waiver"><a href="<?= $e($waiver['url']) ?>" target="_blank" rel="noopener" data-book-waiver><?= Words::say('book_waiver') ?></a> (PDF)</p>
                <label class="shop-check<?= isset($errors['waiver']) ? ' shop-field--error' : '' ?>">
                    <input type="checkbox" name="agree_waiver" value="1" required data-book-agree-waiver>
                    <span><?= Words::say('book_waiver_agree') ?></span>
                </label>
            <?php endif; ?>

            <button type="submit" class="shop-btn" data-book-add><?= $e(\Cms\Commerce\Words::of('add')) ?></button>
        </form>
        <?php if (array_filter($questions, static fn (array $q): bool => \Cms\Forms\Logic::parse($q['logic'] ?? null) !== null) !== []): ?>
            <script src="<?= $e(\Cms\Helpers\Asset::site('assets/js/logic.js')) ?>" defer></script>
        <?php endif; ?>
    <?php endif; ?>
</section>
