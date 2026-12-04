<?php

declare(strict_types=1);

use Cms\Helpers\Url;
use Cms\Members\Member;
use Cms\Security\Csrf;

/**
 * A COURSE'S DOOR, under its price (`Content\Courses`, `Members\Access`): for
 * a member it is open to, the way in at its first lesson; for a free course,
 * one click to start it, or for a visitor the sign-in that comes back here;
 * and by arrangement, with no price box above to say so, the words that do.
 * A course to buy is the basket's form above, and nothing here.
 *
 * The same row as the basket's form (`.shop-add`), where a buyer looks for it.
 * Words here are the system labelling its own parts, marked at their lines.
 *
 * @var array<string, mixed>      $post
 * @var string                    $courseState   open, free, arranged or buy
 * @var array<string, mixed>|null $courseOutline
 * @var bool                      $hasProductBox
 */

$first = $courseOutline['first'] ?? null;
$here  = (string) (parse_url(Url::entry($post), PHP_URL_PATH) ?: '/');
// WHAT ITS TYPE CALLS A COURSE, within a sentence: "the online workshop".
$noun  = htmlspecialchars(\Cms\Content\Courses::noun((string) $post['post_type']));
?>
<?php if ($courseState === 'open'): ?>
    <?php // WHERE THEY ARE (`Members\Progress`): the first lesson not done, in the
          // course's order; every one done, the course again from its start. ?>
    <?php $progress = \Cms\Members\Progress::summary((int) Member::currentId(), $post); ?>
    <p class="shop-add" data-course-door="open">
        <?php if ($progress['next'] !== null): ?>
            <a class="shop-btn" href="<?= htmlspecialchars($progress['next']['url']) ?>" data-course-start><?= $progress['done'] > 0 ? 'Continue: ' . htmlspecialchars($progress['next']['title']) : 'Start the ' . $noun ?></a><?php /* audit-ok: the button naming where it goes */ ?>
        <?php elseif ($first !== null): ?>
            <a class="shop-btn shop-btn--quiet" href="<?= htmlspecialchars((string) $first['url']) ?>" data-course-start>Start it again</a><?php /* audit-ok: the button naming where it goes */ ?>
        <?php endif; ?>
        <span class="u-text-muted" data-course-progress><?php if ($progress['total'] > 0 && $progress['done'] === $progress['total']): ?>You have done every lesson.<?php elseif ($progress['done'] > 0): ?><?= (int) $progress['done'] ?> of <?= (int) $progress['total'] ?> lessons done.<?php else: ?>This <?= $noun ?> is open to you.<?php endif; ?></span><?php /* audit-ok: the system describing the member's own progress */ ?>
    </p>
<?php elseif ($courseState === 'free' && Member::current() !== null): ?>
    <form class="shop-add" method="post" action="<?= htmlspecialchars(Url::page('account/courses/start')) ?>" data-course-door="free"><?php /* audit-ok: a route on this site */ ?>
        <?= Csrf::field() ?>
        <input type="hidden" name="course_id" value="<?= (int) $post['id'] ?>">
        <button type="submit" class="shop-btn" data-course-take>Start the <?= $noun ?></button><?php /* audit-ok: the button naming what it does */ ?>
    </form>
<?php elseif ($courseState === 'free'): ?>
    <p class="shop-add" data-course-door="sign-in">
        <a class="shop-btn" href="<?= htmlspecialchars(Url::page('account/sign-in') . '?next=' . rawurlencode($here)) ?>" data-course-sign-in>Sign in to start</a><?php /* audit-ok: the button naming where it goes */ ?>
        <?php if (Member::open()): ?>
            <a class="shop__link" href="<?= htmlspecialchars(Url::page('account/join') . '?next=' . rawurlencode($here)) ?>" data-course-join>Make an account</a><?php /* audit-ok: a link naming the page it opens */ ?>
        <?php endif; ?>
        <span class="u-text-muted">This <?= $noun ?> is free with an account.</span><?php /* audit-ok: the system explaining its own rule */ ?>
    </p>
<?php elseif ($courseState === 'arranged' && !$hasProductBox): ?>
    <p class="shop-add__unavailable u-text-muted" data-course-arranged>
        Access to this <?= $noun ?> is arranged with us, not sold here: please get in touch.<?php /* audit-ok: the system describing its own state: the course's own tick decided this */ ?>
    </p>
<?php endif; ?>
