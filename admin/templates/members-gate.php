<?php

declare(strict_types=1);

use Cms\Site\Words;

/**
 * THE MEMBERS GATE, for a page or an entry for members that this visitor may
 * not read (`Members\Gate`): who it is for, and how to get in. Inside
 * `base.php`, as the password gate is, in its `.gate` layout.
 *
 * Words here are the system describing its own rule, marked at their lines.
 *
 * @var string                    $title
 * @var array<string, mixed>|null $member      the member signed in, or null
 * @var string                    $signIn      the sign-in page, back here after
 * @var string|null               $join        the page to make an account, when anyone may
 * @var array<string, mixed>|null $course      the course it is for, when on the site
 * @var string|null               $courseUrl
 * @var bool                      $courseFree
 * @var string|null               $courseNoun  what its type calls a course, within a sentence ("online workshop")
 */
$courseNoun ??= \Cms\Content\Courses::noun();
?>
<article class="gate" data-members-gate>
    <h1 class="gate__title"><?= htmlspecialchars($title) ?></h1>
    <?php if ($course !== null): ?>
        <p class="gate__intro" data-members-gate-for="course"><?= Words::say('gate_course', ['title' => (string) $course['title']]) ?></p>
    <?php else: ?>
        <p class="gate__intro" data-members-gate-for="members"><?= Words::say('gate_members') ?></p>
    <?php endif; ?>

    <?php if ($member === null): ?>
        <p class="shop-add">
            <a class="shop-btn" href="<?= htmlspecialchars($signIn) ?>" data-members-gate-sign-in><?= Words::say('sign_in') ?></a>
            <?php if ($join !== null): ?>
                <a class="shop__link" href="<?= htmlspecialchars($join) ?>" data-members-gate-join><?= Words::say('make_account') ?></a>
            <?php endif; ?>
            <?php if ($courseUrl !== null): ?>
                <a class="shop__link" href="<?= htmlspecialchars($courseUrl) ?>" data-members-gate-course><?= Words::say($courseFree ? 'course_start' : 'course_buy', ['course' => $courseNoun]) ?></a>
            <?php endif; ?>
        </p>
    <?php elseif ($courseUrl !== null): ?>
        <p class="shop-add">
            <a class="shop-btn" href="<?= htmlspecialchars($courseUrl) ?>" data-members-gate-course><?= Words::say($courseFree ? 'course_start' : 'course_buy', ['course' => $courseNoun]) ?></a>
        </p>
    <?php endif; ?>
</article>
