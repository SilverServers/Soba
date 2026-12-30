<?php

declare(strict_types=1);

use Cms\Helpers\Asset;
use Cms\Helpers\Template;
use Cms\Rentals\Times;
use Cms\Security\Csrf;
use Cms\Site\Words;

/**
 * SIGNING AGAIN, for a rental moved to other days (`Controllers\Public\
 * RentalController::sign()`): what it is and its new days, then each document
 * its renter signed for the days it had, as the checkout draws them
 * (`shop/document.php`). A theme draws its own by copying this file.
 *
 * @var array<string, mixed>       $rental    `Rental::find()`
 * @var list<array<string, mixed>> $lines     `Rental::lines()`
 * @var list<array<string, mixed>> $documents `Rentals\Checkout::drawn()`, each
 * @var array<string, string>      $errors    field => message, after a refusal
 * @var string                     $notice    why nothing was read, or ''
 */

$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
?>
<article class="post rental" data-rental-sign-page>
    <h1 class="post-title"><?= Words::say('rental_sign') ?></h1>

    <?php if ($notice !== ''): ?><p class="shop-field__error" role="alert"><?= $e($notice) ?></p><?php endif; ?>

    <section class="shop-panel" data-rental-lines>
        <h2 class="shop-panel__title"><a class="shop__link" href="<?= $e(\Cms\Helpers\Url::page('rental/' . $rental['token'])) ?>"><?= Words::say('rental_title', ['n' => (int) $rental['id']]) ?></a></h2>
        <dl class="booking__facts">
            <?php foreach ($lines as $line): ?>
                <dt><?= $e((string) $line['title']) ?><?= (int) $line['quantity'] > 1 ? ' × ' . (int) $line['quantity'] : '' ?></dt>
                <dd data-rental-line-span><?= $e(Times::ofRental($rental, $line)['words']) ?></dd>
            <?php endforeach; ?>
        </dl>
    </section>

    <form method="post" action="<?= $e(\Cms\Helpers\Url::page('rental/' . $rental['token'] . '/sign')) ?>" data-rental-sign-form>
        <?= Csrf::field() ?>
        <?php foreach ($documents as $doc) { $docFor = ''; require Template::locate('shop/document.php'); } ?>
        <button type="submit" class="shop-btn" data-rental-sign-go><?= Words::say('rental_sign_go') ?></button>
    </form>
    <script src="<?= $e(Asset::site('assets/js/signature.js')) ?>" defer></script>
</article>
