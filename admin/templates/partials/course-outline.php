<?php

declare(strict_types=1);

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
$minutesWords = static fn (int $m): string => $m === 1 ? '1 minute' : $m . ' minutes';
?>
<nav class="course-outline" aria-label="<?= htmlspecialchars(($outline['label'] ?? 'Course') . ' contents') ?>" data-course-outline><?php /* audit-ok: the outline's name for screen readers */ ?>
    <p class="course-outline__totals" data-course-totals>
        <?= (int) $outline['lessons'] ?> <?= (int) $outline['lessons'] === 1 ? 'lesson' : 'lessons' ?><?php /* audit-ok: a count and its noun */ ?>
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
                            <span class="course-outline__tag" data-course-done>Done</span><?php /* audit-ok: the system saying the member marked it done */ ?>
                        <?php endif; ?>
                        <?php if ($item['free_preview']): ?>
                            <span class="course-outline__tag" data-course-free>Free preview</span><?php /* audit-ok: the tick's own name, which the system draws */ ?>
                        <?php elseif (!$item['open']): ?>
                            <span class="u-visually-hidden">(for the <?= htmlspecialchars($outline['noun'] ?? 'course') ?>'s members)</span><?php /* audit-ok: the system saying why this is not a link */ ?>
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
            <h3 class="course-outline__module-title">Files</h3><?php /* audit-ok: a section heading */ ?>
            <ul>
                <?php foreach ($outline['files'] as $file): ?>
                    <li><a href="<?= htmlspecialchars((string) $file['url']) ?>"><?= htmlspecialchars((string) $file['title']) ?></a> <span class="course-outline__minutes"><?= htmlspecialchars((string) $file['size_words']) ?></span></li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
</nav>
