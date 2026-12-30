<?php

declare(strict_types=1);

use Cms\Site\Words;

/**
 * A COURSE'S OUTLINE — its modules, each with its lessons, as
 * `Content\Courses::outline()` gives them: on the course's page and beside a
 * lesson. A lesson this visitor may open is a link; one they may not is its
 * title, marked; a free preview says so, and so does a lesson this member
 * has marked done. `$current` is the lesson being read, marked as the page
 * you are on.
 *
 * Words here are the system labelling its own parts, marked at their lines.
 *
 * @var array<string, mixed> $outline
 * @var int|null             $current  the lesson being read, or null
 */

$current ??= null;
$minutesWords = static fn (int $m): string => Words::many('minutes', $m);
?>
<nav class="course-outline" aria-label="<?= Words::say('course_contents', ['course' => (string) ($outline['label'] ?? \Cms\Content\Courses::label())]) ?>" data-course-outline>
    <p class="course-outline__totals" data-course-totals>
        <?= htmlspecialchars(Words::many('lessons', (int) $outline['lessons'])) ?>
        <?php if ((int) $outline['minutes'] > 0): ?> · <?= htmlspecialchars($minutesWords((int) $outline['minutes'])) ?><?php endif; ?>
    </p>
    <?php foreach ($outline['modules'] as $module): ?>
        <section class="course-outline__module" data-course-module="<?= (int) $module['id'] ?>">
            <h3 class="course-outline__module-title"><?= htmlspecialchars((string) $module['title']) ?></h3>
            <?php if ((string) $module['summary'] !== ''): ?>
                <p class="course-outline__summary"><?= htmlspecialchars((string) $module['summary']) ?></p>
            <?php endif; ?>
            <ol class="course-outline__lessons">
                <?php foreach ($module['lessons'] as $item): ?>
                    <li class="course-outline__lesson<?= $current === $item['id'] ? ' is-current' : '' ?><?= $item['open'] ? '' : ' is-locked' ?>" data-course-lesson="<?= htmlspecialchars((string) $item['slug']) ?>">
                        <?php if ($item['open'] && $current !== $item['id']): ?>
                            <a href="<?= htmlspecialchars((string) $item['url']) ?>"><?= htmlspecialchars((string) $item['title']) ?></a>
                        <?php else: ?>
                            <span<?= $current === $item['id'] ? ' aria-current="page"' : '' ?>><?= htmlspecialchars((string) $item['title']) ?></span>
                        <?php endif; ?>
                        <?php if (!empty($item['done'])): ?>
                            <span class="course-outline__tag" data-course-done><?= Words::say('lesson_done_tag') ?></span>
                        <?php endif; ?>
                        <?php if ($item['free_preview']): ?>
                            <span class="course-outline__tag" data-course-free><?= Words::say('lesson_free') ?></span>
                        <?php elseif (!$item['open']): ?>
                            <span class="u-visually-hidden"><?= Words::say('lesson_locked', ['course' => (string) ($outline['noun'] ?? \Cms\Content\Courses::noun())]) ?></span>
                        <?php endif; ?>
                        <?php if ((int) $item['minutes'] > 0): ?>
                            <span class="course-outline__minutes"><?= htmlspecialchars($minutesWords((int) $item['minutes'])) ?></span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
        </section>
    <?php endforeach; ?>
    <?php if (($outline['files'] ?? []) !== []): ?>
        <section class="course-outline__files" data-course-files>
            <h3 class="course-outline__module-title"><?= Words::say('course_files') ?></h3>
            <ul>
                <?php foreach ($outline['files'] as $file): ?>
                    <li><a href="<?= htmlspecialchars((string) $file['url']) ?>"><?= htmlspecialchars((string) $file['title']) ?></a> <span class="course-outline__minutes"><?= htmlspecialchars((string) $file['size_words']) ?></span></li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
</nav>
