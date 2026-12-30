<?php

declare(strict_types=1);

use Cms\Helpers\Url;
use Cms\Members\Member;
use Cms\Security\Csrf;
use Cms\Site\Words;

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
$noun  = \Cms\Content\Courses::noun((string) $post['post_type']);
?>
<?php if ($courseState === 'open'): ?>
    <?php // WHERE THEY ARE (`Members\Progress`): the first lesson not done, in the
          // course's order; every one done, the course again from its start. ?>
    <?php $progress = \Cms\Members\Progress::summary((int) Member::currentId(), $post); ?>
    <p class="shop-add" data-course-door="open">
        <?php if ($progress['next'] !== null): ?>
            <a class="shop-btn" href="<?= htmlspecialchars($progress['next']['url']) ?>" data-course-start><?= $progress['done'] > 0 ? Words::say('course_continue', ['title' => (string) $progress['next']['title']]) : Words::say('course_start', ['course' => $noun]) ?></a>
        <?php elseif ($first !== null): ?>
            <a class="shop-btn shop-btn--quiet" href="<?= htmlspecialchars((string) $first['url']) ?>" data-course-start><?= Words::say('course_again') ?></a>
        <?php endif; ?>
        <span class="u-text-muted" data-course-progress><?php if ($progress['total'] > 0 && $progress['done'] === $progress['total']): ?><?= Words::say('course_all_done') ?><?php elseif ($progress['done'] > 0): ?><?= Words::say('course_some_done', ['n' => (int) $progress['done'], 'total' => (int) $progress['total']]) ?><?php else: ?><?= Words::say('course_open', ['course' => $noun]) ?><?php endif; ?></span>
    </p>
<?php elseif ($courseState === 'free' && Member::current() !== null): ?>
    <form class="shop-add" method="post" action="<?= htmlspecialchars(Url::page('account/courses/start')) ?>" data-course-door="free">
        <?= Csrf::field() ?>
        <input type="hidden" name="course_id" value="<?= (int) $post['id'] ?>">
        <button type="submit" class="shop-btn" data-course-take><?= Words::say('course_start', ['course' => $noun]) ?></button>
    </form>
<?php elseif ($courseState === 'free'): ?>
    <p class="shop-add" data-course-door="sign-in">
        <a class="shop-btn" href="<?= htmlspecialchars(Url::page('account/sign-in') . '?next=' . rawurlencode($here)) ?>" data-course-sign-in><?= Words::say('course_sign_in') ?></a>
        <?php if (Member::open()): ?>
            <a class="shop__link" href="<?= htmlspecialchars(Url::page('account/join') . '?next=' . rawurlencode($here)) ?>" data-course-join><?= Words::say('make_account') ?></a>
        <?php endif; ?>
        <span class="u-text-muted"><?= Words::say('course_free_how', ['course' => $noun]) ?></span>
    </p>
<?php elseif ($courseState === 'arranged' && !$hasProductBox): ?>
    <p class="shop-add__unavailable u-text-muted" data-course-arranged>
        <?= Words::say('course_arranged', ['course' => $noun]) ?>
    </p>
<?php endif; ?>
