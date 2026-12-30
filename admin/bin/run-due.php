<?php

declare(strict_types=1);

/**
 * THE SITE'S DUE WORK, FROM A REAL CRON: the shop's unpaid orders, the
 * bookings not paid for in time, the backups (Tools → Backups), the
 * site's own scheduled tasks
 * (`admin/config/tasks.php`, `Site\Tasks`), and the posts each type that
 * names a feed brings in from it (`Content\FeedImport`).
 *
 *   php admin/bin/run-due.php
 *   php admin/bin/run-due.php --task=<key>   that task alone, now, whatever its time
 *
 * A page request runs it at most every ten minutes (`Commerce\Lapse`,
 * `Site\Backups`), which is all shared hosting allows. Where the host has cron, this runs it on a
 * timetable instead, so an unpaid order lapses on time on a quiet site. It
 * prints what it did.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$admin = dirname(__DIR__);
require $admin . '/vendor/autoload.php';
require_once $admin . '/core/Helpers/Url.php';
$settings = \Cms\Site\ConfigFile::read($admin . '/config/config.php');

defined('ROOT_PATH') || define('ROOT_PATH', $admin);
defined('PUBLIC_PATH') || define('PUBLIC_PATH', dirname($admin) . '/www');
defined('BASE_URL') || define('BASE_URL', rtrim((string) ($settings['base_url'] ?? ''), '/'));
defined('ADMIN_URL_SLUG') || define('ADMIN_URL_SLUG', 'admin');
defined('ADMIN_URL') || define('ADMIN_URL', BASE_URL . '/' . ADMIN_URL_SLUG);

// THE SCHEMA A PAGE REQUEST WOULD FIND: a cron can come before the first visit
// after an update.
\Cms\Database\Database::init($settings);
\Cms\Database\Database::runMigrations(ROOT_PATH . '/core/Database/migrations', ROOT_PATH . '/site/migrations');

// ONE TASK, NOW: a site's developer trying a task, or a person running one
// by hand. Nothing else is done.
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--task=')) {
        $key = substr($arg, 7);
        if (!isset(\Cms\Site\Tasks::all()[$key])) {
            fwrite(STDERR, 'There is no task "' . $key . "\" in admin/config/tasks.php.\n");
            exit(1);
        }
        $run = \Cms\Site\Tasks::runNow($key);
        echo $run === null ? "Another run holds the tasks' lock, so nothing was run.\n" : 'Ran ' . $key . ': ' . \Cms\Site\Tasks::sentence($run) . "\n";
        exit($run !== null && $run['outcome'] === 'done' ? 0 : 1);
    }
    fwrite(STDERR, "Usage: php admin/bin/run-due.php [--task=<key>]\n");
    exit(2);
}

$days = \Cms\Commerce\Lapse::days();
if ($days <= 0) {
    echo "Unpaid orders are kept until somebody cancels them (Settings → Shop).\n";
} else {
    $done = \Cms\Commerce\Lapse::run($days);
    echo 'Reminded ' . $done['reminded'] . ' customer' . ($done['reminded'] === 1 ? '' : 's') . " to pay.\n";
    echo 'Cancelled ' . $done['cancelled'] . ' unpaid order' . ($done['cancelled'] === 1 ? '' : 's')
        . ' older than ' . $days . ' day' . ($days === 1 ? '' : 's') . ".\n";
}

// BOOKINGS NOT PAID FOR WHILE THEIR PLACES WERE HELD, let go (`Bookings\Lifecycle`).
$let = \Cms\Bookings\Lifecycle::sweep();
echo 'Let go ' . $let . ' booking' . ($let === 1 ? '' : 's') . " not paid for while its place was held.\n";
// AND THE EMAILS BOOKINGS SEND ON THEIR OWN: reminders before, thank-yous after (`Bookings\Reminders`).
$reminded = \Cms\Bookings\Reminders::remind();
$thanked  = \Cms\Bookings\Reminders::thank();
echo 'Sent ' . $reminded . ' booking reminder' . ($reminded === 1 ? '' : 's') . ' and ' . $thanked . ' thank-you' . ($thanked === 1 ? '' : 's') . ".\n";

// RENTALS (`Rentals\Lifecycle`): a basket never paid let go, the pickup and
// return reminders that are due, and a deposit's hold that runs out tomorrow
// on a rental still out told to staff.
$letRentals   = \Cms\Rentals\Rental::sweep();
$rentalNotes  = \Cms\Rentals\Lifecycle::remind();
$flaggedHolds = \Cms\Rentals\Lifecycle::flagHolds();
echo 'Let go ' . $letRentals . ' rental' . ($letRentals === 1 ? '' : 's') . ' not paid for while its units were held; sent '
    . $rentalNotes . ' rental reminder' . ($rentalNotes === 1 ? '' : 's') . '; warned of ' . $flaggedHolds . ' deposit hold'
    . ($flaggedHolds === 1 ? '' : 's') . " running out.\n";

// SHOP WEBHOOKS THAT FAILED, sent again when their next try is due, and the
// settled ones kept their days (`Commerce\Webhooks`).
$retried = 0;
while (($sent = \Cms\Commerce\Webhooks::retryDue()) > 0) {
    $retried += $sent;
}
$forgot = \Cms\Commerce\Webhooks::prune();
echo 'Sent ' . $retried . ' webhook' . ($retried === 1 ? '' : 's') . ' again, and cleared ' . $forgot . ' delivery record' . ($forgot === 1 ? '' : 's')
    . ' older than ' . \Cms\Commerce\Webhooks::KEEP_DAYS . " days.\n";

// SUPPORT TICKETS (`Tickets\Mailbox`): the customers' email replies, filed
// under their tickets, when Tickets → Settings names a mailbox.
if (\Cms\Tickets\Settings::mailboxReady()) {
    $read = \Cms\Tickets\Mailbox::run();
    echo 'Ticket mailbox: ' . $read['summary'] . "\n";
}
\Cms\Tickets\Files::sweep();

// THE EMAIL LOG, kept its days (`Mail\Sent`).
$pruned = \Cms\Mail\Sent::prune();
echo 'Cleared ' . $pruned . ' email log row' . ($pruned === 1 ? '' : 's') . ' older than ' . \Cms\Mail\Sent::KEEP_DAYS . " days.\n";

// THE SMTP SERVER'S PASSWORD, encrypted where it is still kept as typed, or
// taken out where config.php names the server (`Mail\Smtp`).
$settled = \Cms\Mail\Mailer::settle();
echo $settled !== '' ? $settled . "\n" : '';

// BACKUPS ON THEIR TIMETABLE (Tools → Backups): one due is made whole here,
// and one a visit left half made is finished.
if (\Cms\Site\Backups::every() === 'never') {
    echo "Backups are off (Tools → Backups).\n";
} else {
    while (!\Cms\Site\Backups::turn(60.0)) {
        // a turn at a time, until nothing is left to do
    }
    $newest = \Cms\Site\Backups::all()[0] ?? null;
    echo $newest === null ? "No backup yet.\n" : 'The newest backup is ' . $newest['id'] . ".\n";
}

// THE SITE'S OWN TASKS, each due one run in turn (`Site\Tasks`).
if (\Cms\Site\Tasks::all() === []) {
    echo "The site declares no scheduled tasks (admin/config/tasks.php).\n";
} else {
    $runs = \Cms\Site\Tasks::runDue('cron');
    if ($runs === null) {
        echo "Another run holds the tasks' lock, so no task was run.\n";
    } elseif ($runs === []) {
        echo "No scheduled task was due.\n";
    }
    foreach ($runs ?? [] as $run) {
        echo 'Ran ' . $run['task'] . ': ' . \Cms\Site\Tasks::sentence($run) . "\n";
    }
}

// POSTS BROUGHT IN FROM A FEED, each type's that is due (`Content\FeedImport`),
// its types registered first, as a page request's are.
\Cms\ContentType\Registries::load();
if (\Cms\Content\FeedImport::types() === []) {
    echo "No type brings in posts from a feed.\n";
} else {
    $reads = \Cms\Content\FeedImport::readDue();
    if ($reads === []) {
        echo "No feed was due.\n";
    }
    foreach ($reads as $key => $read) {
        $label = (string) (\Cms\ContentType\Registry::get((string) $key)['label'] ?? $key);
        $came  = count((array) $read['came']);
        echo $read['error'] !== '' ? $label . "'s feed failed: " . $read['error'] . "\n"
            : $label . "'s feed: " . ($came === 0 ? 'nothing new' : $came . ' new post' . ($came === 1 ? '' : 's')) . ".\n";
    }
}

// THAT A CRON RAN THIS, for System health (`Site\GoingLive`), and the
// address the site runs at (`Site\OldAddresses`).
\Cms\Models\Option::set(\Cms\Site\GoingLive::CRON_KEY, (string) time());
\Cms\Site\OldAddresses::note();
