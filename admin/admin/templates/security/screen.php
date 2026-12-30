<?php

declare(strict_types=1);

use Cms\Helpers\Asset;

/**
 * ONE OF SECURITY'S SCREENS OF SETTINGS: Signing in, Protection, or People and
 * access. A FRAGMENT: `SecurityController` owns the layout.
 *
 * Every section is in view, each with how it stands, and opens where it is:
 * no tabs, so nothing is behind a word someone has to guess. The heading's
 * line and chip are the Overview's own (`SecurityScreens::state()`).
 *
 * A SECTION'S FORMS ARE ITS OWN, in `sections/`, each drawn with its own
 * variables alone, since two of them may both have a `$form`. Several can be
 * open at once and each saves by itself, so what is typed in another and not
 * saved is asked about before the page is left (`section-forms.js`).
 *
 * What a save said, and what it refused, is said inside its section, where
 * the page is when it comes back.
 *
 * @var string $screen
 * @var array<string, array{title: string, mark: string, open: bool, state: array{says: string, chip: array{0: string, 1: string, 2: string}},
 *                          notice: string|null, at: string|null, errors: list<string>, typed: bool, data: array<string, mixed>}> $parts
 */

$draw = static function (string $section, array $data, bool $typed): void {
    extract($data, EXTR_SKIP);
    require __DIR__ . '/sections/' . $section . '.php';
};
?>
<div class="page">

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title"><?= h($pageTitle) ?></h1>
        </div>
    </div>

    <div class="form-main" data-section-forms>
        <?php foreach ($parts as $section => $part): ?>
            <?php [$glyph, $word, $mod] = $part['state']['chip']; ?>
            <details class="fold fold--section" id="<?= h($section) ?>"<?= $part['open'] ? ' open' : '' ?>>
                <summary class="fold__head">
                    <?= panel_title($part['title'], $part['mark']) ?>
                    <span class="fold__says"><?= h($part['state']['says']) ?></span>
                    <span class="status status--phrase <?= h($mod) ?>"><?= icon($glyph, 'status__icon') ?><?= h($word) ?></span>
                    <?= icon('angle-down', 'fold__caret icon icon--sm') ?>
                </summary>
                <?php if ($part['notice'] !== null || $part['errors'] !== []): ?>
                    <div class="form-card__section">
                        <?php if ($part['notice'] !== null): ?>
                            <div class="flash flash--success" role="status"><?= h($part['notice']) ?><?php
                                if ($part['at'] !== null): ?> <a href="<?= h($part['at']) ?>"><?= h($part['at']) ?></a>. Bookmark it.<?php endif; ?></div>
                        <?php endif; ?>
                        <?php if ($part['errors'] !== []): ?>
                            <div class="alert alert--danger" role="alert">
                                <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
                                <div class="alert__body">
                                    <p class="alert__title"><?= count($part['errors']) === 1 ? 'One thing needs fixing' : count($part['errors']) . ' things need fixing' ?></p>
                                    <ul class="alert__text">
                                        <?php foreach ($part['errors'] as $error): ?>
                                            <li><?= h($error) ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                <?php $draw($section, $part['data'], $part['typed']); ?>
            </details>
        <?php endforeach; ?>
    </div>

    <script src="<?= h(Asset::admin('js/confirm.js')) ?>"></script>
    <script src="<?= h(Asset::admin('js/section-forms.js')) ?>"></script>
</div>
