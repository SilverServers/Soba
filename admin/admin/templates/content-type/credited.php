<?php

declare(strict_types=1);

use Cms\ContentType\Registry;
use Cms\Helpers\Url;
use Cms\Ui\Sidebar;
use Cms\Ui\Status;

/**
 * A COURSE AUTHOR'S COURSES (`ContentTypeController::creditedList()`): the
 * courses of this type they are credited on (`Content\Credits`), by title,
 * each with its state and their share of its sales, its editor at its title
 * and Edit, and View once it is on the site. Nothing else of the type: no
 * filters, counts or bulk actions over courses that are not theirs, and no
 * Add, Copy or Trash, which an administrator keeps. Their figures are on
 * Your sales.
 *
 * @var array<string, mixed>       $contentType
 * @var list<array<string, mixed>> $courses
 * @var array<int, int>            $shares     course id => their share, in basis points
 */

$label     = (string) $contentType['label'];
$adminSlug = (string) $contentType['admin_slug'];
$hasPages  = Registry::hasPages((string) $contentType['key']);

ob_start();
?>
<div class="page">

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title"><?= h($label) ?></h1>
            <p class="page__subtitle">The <?= h(strtolower($label)) ?> you are credited on. An administrator credits you on others.</p>
        </div>
    </div>

    <?php if ($courses === []): ?>
        <div class="empty" data-credited-none>
            <?= icon(Sidebar::iconFor((string) $contentType['menu_icon']), 'empty__glyph', '', 28) ?>
            <p class="empty__title">None of the <?= h(strtolower($label)) ?> credit you yet</p>
        </div>
    <?php else: ?>
        <div class="list entry-list" data-credited-list>
            <?php foreach ($courses as $course): ?>
                <?php
                $id      = (int) $course['id'];
                $editUrl = Url::admin($adminSlug . '/' . $id . '/edit');
                $viewUrl = $hasPages && in_array((string) $course['status'], ['published', \Cms\Models\Post::UNLISTED, 'password', 'members'], true) ? Url::entry($course) : null;
                ?>
                <div class="list__row" data-credited-row="<?= $id ?>">
                    <div class="entry-list__main">
                        <a class="list__row-link list__row-title" href="<?= h($editUrl) ?>"><?= h((string) $course['title']) ?></a>
                        <div class="list__row-sub">Your share: <?= h(\Cms\Content\Credits::label((int) ($shares[$id] ?? 0))) ?> of its sales</div>
                    </div>
                    <?= Status::render(Status::forEntry($course)) ?>
                    <div class="list__row-actions">
                        <?php if ($viewUrl !== null): ?>
                            <a class="icon-btn" href="<?= h($viewUrl) ?>" target="_blank" rel="noopener" data-tip="View on site" aria-label="View on site">
                                <?= icon('up-right-from-square', 'icon') ?>
                            </a>
                        <?php endif; ?>
                        <a class="btn btn--sm" href="<?= h($editUrl) ?>">Edit</a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
