<?php

declare(strict_types=1);

use Cms\Helpers\Template;

/**
 * ONE LESSON OF A COURSE (`Controllers\Public\LessonController`): its course
 * above it, its video, its text, its files, the lessons before and after it
 * that this visitor may open, and the course's outline beside it.
 *
 * Words here are the system labelling its own parts, marked at their lines.
 *
 * @var array<string, mixed>      $course
 * @var array<string, mixed>      $lesson
 * @var array<string, mixed>      $outline
 * @var array<string, mixed>|null $previous
 * @var array<string, mixed>|null $next
 * @var string                    $video
 * @var int                       $minutes
 * @var list<array<string, mixed>> $files
 * @var string                    $courseUrl
 * @var bool                      $staffPreview
 * @var bool                      $canMark  a member the course is open to, who marks lessons done
 * @var bool                      $done     this member has marked this lesson done
 */

$current = (int) $lesson['id'];
?>
<article class="lesson" data-lesson="<?= htmlspecialchars((string) $lesson['slug']) ?>">
    <header class="post-header">
        <a href="<?= htmlspecialchars($courseUrl) ?>" class="post-header__back" data-lesson-course>&larr; <?= htmlspecialchars((string) $course['title']) ?></a>
        <h1><?= htmlspecialchars((string) $lesson['title']) ?></h1>
        <?php if ($minutes > 0): ?>
            <p class="post-header__meta"><?= $minutes === 1 ? '1 minute' : (int) $minutes . ' minutes' ?></p><?php /* audit-ok: a count and its noun */ ?>
        <?php endif; ?>
        <?php if ($staffPreview): ?>
            <p class="post-header__meta" data-lesson-staff>You are reading this signed in to the admin: nothing you do here is counted.</p><?php /* audit-ok: the system describing its own state */ ?>
        <?php endif; ?>
    </header>

    <?php if (trim($video) !== ''): ?>
        <div class="lesson__video" data-lesson-video><?= \Cms\Html\Sanitizer::clean($video) ?></div>
    <?php endif; ?>

    <div class="post-content"><?= \Cms\Models\Post::renderedContent($lesson) ?></div>

    <?php if ($files !== []): ?>
        <section class="lesson__files" data-lesson-files>
            <h2>Files</h2><?php /* audit-ok: a section heading */ ?>
            <ul>
                <?php foreach ($files as $file): ?>
                    <li><a href="<?= htmlspecialchars((string) $file['url']) ?>"><?= htmlspecialchars((string) $file['title']) ?></a> <span class="course-outline__minutes"><?= htmlspecialchars((string) $file['size_words']) ?></span></li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <?php if (!empty($canMark)): ?>
        <?php // DONE, AND ON: the one click that marks it and goes to the next
              // lesson (`Members\Progress`); marked, it can be unmarked here. ?>
        <form class="shop-add" method="post" action="<?= htmlspecialchars(\Cms\Helpers\Url::page('account/lessons/progress')) ?>" data-lesson-progress><?php /* audit-ok: a route on this site */ ?>
            <?= \Cms\Security\Csrf::field() ?>
            <input type="hidden" name="lesson_id" value="<?= (int) $lesson['id'] ?>">
            <?php if (empty($done)): ?>
                <input type="hidden" name="done" value="1">
                <button type="submit" class="shop-btn" name="then" value="next" data-lesson-complete><?= $next !== null ? 'Complete and continue' : 'Mark complete' ?></button><?php /* audit-ok: the button naming what it does */ ?>
            <?php else: ?>
                <input type="hidden" name="done" value="0">
                <span class="u-text-muted" data-lesson-done>You have done this lesson.</span><?php /* audit-ok: the system describing the member's own progress */ ?>
                <button type="submit" class="shop-btn shop-btn--quiet" data-lesson-undo>Mark not done</button><?php /* audit-ok: the button naming what it does */ ?>
            <?php endif; ?>
        </form>
    <?php endif; ?>

    <nav class="lesson__steps" aria-label="Lessons" data-lesson-steps><?php /* audit-ok: the links' name for screen readers */ ?>
        <?php if ($previous !== null): ?>
            <a class="lesson__previous" href="<?= htmlspecialchars((string) $previous['url']) ?>" rel="prev" data-lesson-previous>&larr; <?= htmlspecialchars((string) $previous['title']) ?></a>
        <?php endif; ?>
        <?php if ($next !== null): ?>
            <a class="lesson__next" href="<?= htmlspecialchars((string) $next['url']) ?>" rel="next" data-lesson-next><?= htmlspecialchars((string) $next['title']) ?> &rarr;</a>
        <?php endif; ?>
    </nav>

    <aside class="lesson__outline">
        <?php require Template::locate('partials/course-outline.php'); ?>
    </aside>
</article>
