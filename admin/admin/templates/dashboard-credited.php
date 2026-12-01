<?php

declare(strict_types=1);

use Cms\Commerce\Money;
use Cms\ContentType\Registry;
use Cms\Helpers\Url;
use Cms\Ui\Sidebar;
use Cms\Ui\Status;
use Cms\Helpers\Dates;

/**
 * A COURSE AUTHOR'S DASHBOARD (`DashboardController::index()`): how many
 * courses credit them and their share of this month's sales, each a link to
 * its screen; then the courses, most recently changed first, each opening its
 * editor. Nothing of the rest of the site (`Auth\CourseAuthorDoor`).
 *
 * @var list<array<string, mixed>> $courses    credited, most recently changed first
 * @var int                        $monthShare their share of this month's sales, in cents
 */

$types = Registry::all();
$first = $courses !== [] ? (string) $courses[0]['post_type'] : (string) (\Cms\Content\Courses::courseTypes()[0] ?? '');

ob_start();
?>
<div class="page">

    <div class="page__header">
        <div class="page__header-main">
            <h1 class="page__title">Dashboard</h1>
            <p class="page__subtitle">The courses you are credited on, and your share of their sales.</p>
        </div>
    </div>

    <div class="card-grid card-grid--stats report-figures" data-credited-figures>
        <?php if ($first !== '' && isset($types[$first])): ?>
            <a class="card stat" href="<?= h(Url::admin(trim((string) $types[$first]['admin_slug'], '/'))) ?>">
                <div class="card__head"><?= icon(Sidebar::iconFor((string) $types[$first]['menu_icon']), 'card__glyph icon icon--lg') ?><strong>Your courses</strong></div>
                <p class="stat__n" data-credited-count><?= count($courses) ?></p>
            </a>
        <?php endif; ?>
        <a class="card stat" href="<?= h(Url::admin('sales')) ?>">
            <div class="card__head"><?= icon(Sidebar::iconFor('sales'), 'card__glyph icon icon--lg') ?><strong>Your share this month</strong></div>
            <p class="stat__n" data-credited-share><?= h(Money::format($monthShare)) ?></p>
        </a>
    </div>

    <?php if ($courses !== []): ?>
        <div class="form-main">
            <div class="form-card">
                <div class="form-card__section">
                    <?= panel_title('Recently changed', 'history') ?>
                    <div class="list list--bleed entry-list">
                        <?php foreach ($courses as $course): ?>
                            <?php $slug = trim((string) ($types[(string) $course['post_type']]['admin_slug'] ?? ''), '/'); ?>
                            <div class="list__row" data-credited-course="<?= (int) $course['id'] ?>">
                                <div class="entry-list__main">
                                    <a class="list__row-link list__row-title" href="<?= h(Url::admin($slug . '/' . (int) $course['id'] . '/edit')) ?>"><?= h((string) $course['title']) ?></a>
                                    <div class="list__row-sub">Changed <?= h(Dates::stamp((string) $course['updated_at'])) ?></div>
                                </div>
                                <?= Status::render(Status::forEntry($course)) ?>
                                <div class="list__row-actions"></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
