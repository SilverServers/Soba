<?php

declare(strict_types=1);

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
$courseNoun ??= 'course';
?>
<article class="gate" data-members-gate>
    <h1 class="gate__title"><?= htmlspecialchars($title) ?></h1>
    <?php if ($course !== null): ?>
        <p class="gate__intro" data-members-gate-for="course">This is for the members of <?= htmlspecialchars((string) $course['title']) ?>.</p><?php /* audit-ok: the system saying who this is for, around the course's own title */ ?>
    <?php else: ?>
        <p class="gate__intro" data-members-gate-for="members">This is for members.</p><?php /* audit-ok: the system saying who this is for */ ?>
    <?php endif; ?>

    <?php if ($member === null): ?>
        <p class="shop-add">
            <a class="shop-btn" href="<?= htmlspecialchars($signIn) ?>" data-members-gate-sign-in>Sign in</a><?php /* audit-ok: a link naming the page it opens */ ?>
            <?php if ($join !== null): ?>
                <a class="shop__link" href="<?= htmlspecialchars($join) ?>" data-members-gate-join>Make an account</a><?php /* audit-ok: a link naming the page it opens */ ?>
            <?php endif; ?>
            <?php if ($courseUrl !== null): ?>
                <a class="shop__link" href="<?= htmlspecialchars($courseUrl) ?>" data-members-gate-course><?= ($courseFree ? 'Start the ' : 'Buy the ') . htmlspecialchars($courseNoun) ?></a><?php /* audit-ok: a link naming what its page does */ ?>
            <?php endif; ?>
        </p>
    <?php elseif ($courseUrl !== null): ?>
        <p class="shop-add">
            <a class="shop-btn" href="<?= htmlspecialchars($courseUrl) ?>" data-members-gate-course><?= ($courseFree ? 'Start the ' : 'Buy the ') . htmlspecialchars($courseNoun) ?></a><?php /* audit-ok: a button naming what its page does */ ?>
        </p>
    <?php endif; ?>
</article>
