<?php

declare(strict_types=1);

use Cms\Helpers\Asset;
use Cms\Site\Words;
use Cms\Tickets\Portal;
use Cms\Ui\Theme;

/**
 * THE CUSTOMERS' PAGES' SHELL (`Tickets\Portal`): a slim bar with the site's
 * logo or title and its phone number, the page, a plain foot. No menu, no
 * footer links, no breadcrumbs and no analytics. In the admin's Tuxedo, its
 * light grey, whatever the site's theme; its sheets and fonts come from the
 * host the page was read on, so a host name of its own loads nothing from
 * another.
 *
 * @var string $main  the page
 * @var string $title the page's own title
 */

$theme  = 'tuxedo';
$paint  = Theme::paint($theme);
$site   = (string) \Cms\SEO\Head::globalTokens()['site_name'];
$logo   = \Cms\Ui\Branding::logoFor(false);   // the bar is the page's light surface
$phone  = (static function (): ?array {
    $b = \Cms\Site\Business::get();
    return ($b['phone'] ?? '') !== '' ? ($b['phones'][$b['phone']] ?? null) : null;
})();
$sheet  = static fn (string $file): string => Asset::sitePath('admin/assets/css/' . $file);
$title  = $title ?? Words::of('ticket_support');
?>
<!doctype html>
<html lang="<?= h(\Cms\Site\Language::current()) ?>" data-theme="<?= h($theme) ?>" data-radius="<?= h(Theme::resolveRadius(null)) ?>"
      style="color-scheme:<?= h(Theme::scheme($theme)) ?>;--paint-page:<?= h($paint['page']) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="<?= h($paint['nav']) ?>">
    <title><?= h($title) ?> · <?= h($site) ?></title>
    <link rel="stylesheet" href="<?= h($sheet('fonts.css')) ?>">
    <link rel="stylesheet" href="<?= h($sheet('reset.css')) ?>">
    <link rel="stylesheet" href="<?= h($sheet('tokens-base.css')) ?>">
    <link rel="stylesheet" href="<?= h($sheet('tokens/signature-styles.css')) ?>">
    <link rel="stylesheet" href="<?= h($sheet('core.css')) ?>">
    <link rel="stylesheet" href="<?= h($sheet('admin.css')) ?>">
</head>
<body class="portal">
    <header class="portal__bar">
        <a class="portal__brand" href="<?= h(Portal::url('/')) ?>">
            <?php if ($logo !== ''): ?>
                <img class="portal__logo" src="<?= h($logo) ?>" alt="<?= h($site) ?>">
            <?php else: ?>
                <span class="portal__name"><?= h($site) ?></span>
            <?php endif; ?>
            <span class="portal__tag"><?= Words::say('ticket_support') ?></span>
        </a>
        <?php if ($phone !== null && $phone['number'] !== ''): ?>
            <a class="portal__call" href="tel:<?= h($phone['tel']) ?>"><?= icon('phone', 'icon icon--sm') ?><span><?= h($phone['number']) ?></span></a>
        <?php endif; ?>
    </header>
    <main class="portal__main" id="main">
<?= $main ?>
    </main>
    <footer class="portal__foot">&copy; <?= date('Y') ?> <?= h($site) ?></footer>
    <script src="<?= h(Asset::sitePath('admin/assets/js/tickets.js')) ?>" defer></script>
</body>
</html>
