<?php

declare(strict_types=1);

use Cms\Helpers\Url;
use Cms\Rentals\Basket;
use Cms\Security\Csrf;

/**
 * A RESERVATION REQUEST, FROM THE EMAIL STAFF WERE SENT (`Controllers\Public\
 * RentalActController`): a page of its own, as the admin's signed-out pages
 * are, asking Confirm or Decline it; then what was done. The rental is shown
 * only to a link that works: one that no longer does says so, with its screen
 * in the admin, which asks for a sign-in.
 *
 * @var string                              $token
 * @var array{id: int, action: string}|null $may
 * @var array<string, mixed>|null           $result
 * @var array<string, mixed>|null           $rental
 * @var list<array<string, mixed>>          $lines
 * @var int                                 $id
 */

$site      = \Cms\SEO\Head::globalTokens()['site_name'];
$confirm   = ($may['action'] ?? '') === 'confirm';
$state     = $may !== null ? (string) $may['action'] : ($result !== null ? (!empty($result['done']) ? 'done' : 'refused') : 'dead');
$pageTitle = ($may !== null ? ($confirm ? 'Confirm' : 'Decline') . ' a reservation request' : 'A reservation request') . ' · ' . $site;
$hasRail   = false;
$user      = null;
$shown     = $rental !== null && ($may !== null || !empty($result['done']));

require ROOT_PATH . '/admin/templates/partials/head.php';
?>
<body>
<main class="auth">
    <div class="auth__inner">
        <div class="auth__brand"><?= h($site) ?></div>

        <div class="form-card" data-rental-act="<?= h($state) ?>">
          <div class="form-card__section">
            <?php if ($may !== null): ?>
                <?= panel_title($confirm ? 'Confirm this request?' : 'Decline this request?', 'rental-status') ?>
                <?php if ($result !== null): ?>
                    <p class="form-help"><?= h((string) $result['text']) ?></p>
                <?php endif; ?>
            <?php elseif ($result !== null): ?>
                <?= panel_title((string) $result['text'], 'rental-status') ?>
            <?php else: ?>
                <?= panel_title('This link no longer works', 'rental-status') ?>
                <p class="form-help">The request has been confirmed or declined since the email was sent, or 72 hours have passed. Its screen in the admin says where it stands.</p>
            <?php endif; ?>

            <?php if ($shown): ?>
                <div class="kv-list" data-rental-act-details>
                    <?php foreach ($lines as $line): ?>
                        <div class="kv-list__row"><span class="kv-list__key"><?= h((string) $line['title']) ?><?= (int) $line['quantity'] > 1 ? ' × ' . (int) $line['quantity'] : '' ?></span>
                            <span class="kv-list__val"><?= h(Basket::spanWords((string) $line['pickup_on'], (string) $line['return_on'])) ?></span></div>
                    <?php endforeach; ?>
                    <div class="kv-list__row"><span class="kv-list__key">Name</span><span class="kv-list__val"><?= h((string) $rental['name']) ?></span></div>
                    <?php if ((string) $rental['phone'] !== ''): ?>
                        <div class="kv-list__row"><span class="kv-list__key">Phone</span><span class="kv-list__val"><a class="link" href="tel:<?= h((string) $rental['phone']) ?>"><?= h((string) $rental['phone']) ?></a></span></div>
                    <?php endif; ?>
                    <?php if ((string) $rental['email'] !== ''): ?>
                        <div class="kv-list__row"><span class="kv-list__key">Email</span><span class="kv-list__val"><?= h((string) $rental['email']) ?></span></div>
                    <?php endif; ?>
                    <?php if (!empty($rental['delivery'])): ?>
                        <div class="kv-list__row"><span class="kv-list__key">Delivery to</span><span class="kv-list__val"><?= h((string) $rental['delivery_address']) ?></span></div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($may !== null): ?>
                <form method="post" action="<?= h(Url::page('rental/act/' . $token)) ?>" data-rental-act-form>
                    <?= Csrf::field() ?>
                    <?php if (!$confirm): ?>
                        <div class="field">
                            <label class="label" for="act-reason">Why, for the renter</label>
                            <textarea class="textarea" id="act-reason" name="reason" rows="3"></textarea>
                        </div>
                    <?php endif; ?>
                    <div class="form-actions form-actions--bare">
                        <button class="btn btn--primary" type="submit" data-rental-act-go><?= $confirm ? 'Confirm it' : 'Decline it' ?></button>
                    </div>
                </form>
            <?php endif; ?>

            <?php if ($id > 0): ?>
                <p><a class="link" href="<?= h(Url::admin('rentals/' . $id)) ?>" data-rental-act-admin>Open it in the admin</a></p>
            <?php endif; ?>
          </div>
        </div>
    </div>
</main>
</body>
</html>
