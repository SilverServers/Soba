<?php

declare(strict_types=1);

use Cms\Helpers\Url;
use Cms\Security\Csrf;
use Cms\Site\Language;
use Cms\Site\Words;
use Cms\Ui\SettingsSections;

/**
 * SETTINGS → SITE TEXT: every phrase a public page says that no page's content
 * holds (`Site\Words`), by where it comes from: the CMS's, the site's own and
 * each add-on's, each part closed until it is opened or the search finds
 * something in it.
 *
 * A phrase has a box for the site's own language and one for its second when
 * there is one. A box holds only the site's own wording: empty, the phrase that
 * ships, its placeholder, is used. The boxes have no name, as there are more of
 * them than PHP takes from one form: site-text.js sends the changed ones alone,
 * in one field.
 *
 * @var array<string, string> $ownWords    the site's wording in its own language
 * @var array<string, string> $secondWords the same in its second
 * @var bool                  $saved
 * @var string                $error       why nothing was saved, or ''
 * @var string                $find        what the search starts with
 * @var list<string>          $openParts   the parts open when it was saved
 */

$ownName    = Language::ALL[Language::own()] ?? Language::own();
$secondTag  = Language::second();
$secondName = $secondTag !== '' ? (Language::ALL[$secondTag] ?? $secondTag) : '';
// Over a box, a language by its name alone when the two differ: "French", not "French (Canada)".
$short = static fn (string $name): string => (string) preg_replace('/ \\(.*\\)$/', '', $name);
[$ownLabel, $secondLabel] = $short($ownName) !== $short($secondName) ? [$short($ownName), $short($secondName)] : [$ownName, $secondName];
$sources    = Words::sources();
$names      = Words::names();
if ($names !== []) {
    $sources[0]['parts'][] = ['name' => 'Names in ' . $secondName, 'title' => 'Names in ' . $secondName, 'groups' => ['' => $names]];
}

/** One box: whose language, the key it changes, what is over it, what ships and what is typed. */
$box = static function (string $which, string $key, string $label, string $ships, string $value, string $help = '') use ($secondTag): string {
    $id = 'st-' . $which . '-' . trim((string) preg_replace('/[^a-z0-9]+/', '-', $key), '-');

    return '<div class="field"><label class="label" for="' . h($id) . '">' . h($label) . '</label>'
        . '<input class="input" type="text" id="' . h($id) . '" data-phrase="' . h($which . ' ' . $key) . '" value="' . h($value) . '" placeholder="' . h($ships) . '"'
        . ' maxlength="' . Words::LONGEST . '" autocomplete="off"' . ($which === 'second' ? ' lang="' . h($secondTag) . '"' : '')
        . ($help !== '' ? ' aria-describedby="' . h($id) . '-help"' : '') . '>'
        . ($help !== '' ? '<p class="form-help" id="' . h($id) . '-help">' . h($help) . '</p>' : '') . '</div>';
};
?>
<div class="page">
    <?php // BACK TO WHERE THE ACCOUNT CAN GO: Settings is administrators',
          // and a role granted this screen (`Auth::can()`) goes back to the dashboard. ?>
    <?php $backToSettings = \Cms\Auth\Auth::hasRole('admin'); ?>
    <a class="page__back" href="<?= h($backToSettings ? Url::admin('settings') : Url::admin()) ?>">
        <?= icon('angle-left', 'icon icon--sm') ?><?= $backToSettings ? 'Settings' : 'Dashboard' ?>
    </a>

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Site text</h1>
            <p class="page__subtitle">What the site's pages say that no page holds: their links, buttons, notices, months and days<?= $secondTag !== '' ? ', in ' . h($ownName) . ' and in ' . h($secondName) : '' ?>.</p>
        </div>
    </div>

    <?php if ($saved || $error !== ''): ?>
        <div class="flashes">
            <div class="flash <?= $error !== '' ? 'flash--error' : 'flash--success' ?>"<?= $error !== '' ? ' role="alert"' : '' ?>><?= h($error !== '' ? $error : 'Settings saved.') ?></div>
        </div>
    <?php endif; ?>

    <div data-site-text>
        <div class="filterbar">
            <div class="filterbar__group">
                <label class="filterbar__field">
                    <span class="filterbar__label">Find a phrase</span>
                    <input class="input input--search" type="search" placeholder="Any word on the site" value="<?= h($find) ?>" autocomplete="off" data-site-text-find>
                </label>
                <label class="filterbar__field">
                    <span class="filterbar__label">Show</span>
                    <select class="select" data-site-text-show>
                        <option value="">Every phrase</option>
                        <option value="changed">Only changed</option>
                    </select>
                </label>
            </div>
        </div>

        <?php foreach ($sources as $source): ?>
            <section class="site-text__source" data-site-text-source>
                <h2 class="site-text__name"><?= h($source['name']) ?></h2>
                <?php foreach ($source['parts'] as $part): ?>
                    <?php
                    $id      = SettingsSections::id($part['title']);
                    $count   = 0;
                    $changed = 0;
                    ob_start();
                    foreach ($part['groups'] as $group => $keys) {
                        echo '<div class="site-text__group" data-site-text-group>', $group !== '' ? '<h3 class="site-text__heading">' . h($group) . '</h3>' : '',
                            '<div class="site-text__rows', $secondTag === '' ? ' site-text__rows--one' : '', '">';
                        $before = '';
                        foreach ($keys as $key) {
                            $count++;
                            // A TYPE'S OR A TAXONOMY'S TWO NAMES in the second language.
                            if (is_array($key)) {
                                $changed += (int) (array_intersect_key($secondWords, $key) !== []);
                                echo '<div class="site-text__row" data-site-text-row>';
                                foreach ($key as $nameKey => $own) {
                                    echo $box('second', $nameKey, $own, $own, $secondWords[$nameKey] ?? '', str_contains($nameKey, '1:') ? 'One of them' : 'A list\'s heading, and the trail above a page');
                                }
                                echo '</div>';
                                continue;
                            }
                            [$english, $where] = Words::about($key);
                            // "The same" is the place the phrase before it is seen, which a search may leave out.
                            $before   = $where === 'The same' ? $before : $where;
                            $fills    = preg_match_all('/\{[a-z0-9_]+\}/', $english, $m) > 0 ? array_values(array_unique($m[0])) : [];
                            $help     = $before . ($fills !== [] ? ($before !== '' ? '. ' : '') . 'Keep ' . implode(' and ', array_filter([implode(', ', array_slice($fills, 0, -1)), end($fills)])) . '.' : '');
                            $changed += (int) (isset($ownWords[$key]) || ($secondTag !== '' && isset($secondWords[$key])));
                            echo '<div class="site-text__row" data-site-text-row>',
                                $box('own', $key, $english . ($secondTag !== '' ? ' (' . $ownLabel . ')' : ''), Words::shippedShown($key, false), $ownWords[$key] ?? '', $help),
                                $secondTag !== '' ? $box('second', $key, $english . ' (' . $secondLabel . ')', Words::shippedShown($key, true), $secondWords[$key] ?? '') : '',
                                '</div>';
                        }
                        echo '</div></div>';
                    }
                    $rows = (string) ob_get_clean();
                    ?>
                    <details class="fold site-text__part" id="<?= h($id) ?>"<?= in_array($id, $openParts, true) ? ' open' : '' ?> data-site-text-part>
                        <summary class="fold__head"><?= h($part['name']) ?><span class="tag"><?= $count ?> <?= $count === 1 ? 'phrase' : 'phrases' ?><?= $changed > 0 ? ', ' . $changed . ' changed' : '' ?></span><?= icon('angle-down', 'icon icon--sm fold__caret') ?></summary>
                        <div class="fold__body"><?= $rows ?></div>
                    </details>
                <?php endforeach; ?>
            </section>
        <?php endforeach; ?>
        <p class="site-text__none" role="status" data-site-text-none hidden>No phrase on the site matches that.</p>

        <form method="post" action="<?= h(Url::admin('settings/words')) ?>" data-site-text-form>
            <?= Csrf::field() ?>
            <input type="hidden" name="changes" value="">
            <input type="hidden" name="open" value="">
            <div class="form-actions site-text__save">
                <a class="link link--xs" href="<?= h($backToSettings ? Url::admin('settings') : Url::admin()) ?>">Cancel</a>
                <div class="form-actions__spacer"></div>
                <button type="submit" class="btn btn--primary">Save changes</button>
            </div>
        </form>
    </div>
</div>
<script src="<?= h(\Cms\Helpers\Asset::admin('js/site-text.js')) ?>" defer></script>
