<?php

declare(strict_types=1);

/**
 * This install's add-ons, from the command line, as Tools → Add-ons has them
 * (`Cms\Addons\Addons`).
 *
 *   php admin/bin/addons.php list                  every folder in admin/addons/: its
 *                                                  name, version, whether it is active,
 *                                                  and why one cannot be used
 *   php admin/bin/addons.php activate <name>       activate it: what it claims checked,
 *                                                  its tables made
 *   php admin/bin/addons.php deactivate <name>     deactivate it: its screens and pages
 *                                                  go, its files, data and tables stay
 *   php admin/bin/addons.php delete <name> --yes   delete an inactive one and all it
 *                                                  kept: its tables (its uninstall.sql),
 *                                                  its data, its public files, its folder
 *
 * An add-on is installed by putting its folder in admin/addons/, as an update
 * is unpacked: neither this script nor the admin takes one any other way.
 *
 * Exit status: 0 done · 1 refused or failed, with why · 2 not understood.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$admin = dirname(__DIR__);
require $admin . '/vendor/autoload.php';
require_once $admin . '/core/Helpers/Url.php';
$settings = \Cms\Site\ConfigFile::read($admin . '/config/config.php');
if (!is_array($settings)) {
    fwrite(STDERR, "No site is set up here: admin/config/config.php is missing.\n");
    exit(1);
}
defined('ROOT_PATH') || define('ROOT_PATH', $admin);
defined('PUBLIC_PATH') || define('PUBLIC_PATH', dirname($admin) . '/www');
defined('BASE_URL') || define('BASE_URL', rtrim((string) ($settings['base_url'] ?? ''), '/'));
defined('BASE_PATH') || define('BASE_PATH', (string) (parse_url(BASE_URL, PHP_URL_PATH) ?? ''));
defined('ADMIN_URL_SLUG') || define('ADMIN_URL_SLUG', 'admin');
defined('ADMIN_URL') || define('ADMIN_URL', BASE_URL . '/' . ADMIN_URL_SLUG);

\Cms\Database\Database::init($settings);
\Cms\Database\Database::runMigrations(ROOT_PATH . '/core/Database/migrations', ROOT_PATH . '/site/migrations');
\Cms\Helpers\Modules::configure(is_array($settings['modules'] ?? null) ? $settings['modules'] : []);
\Cms\ContentType\Registries::load();

use Cms\Addons\Addons;

const USAGE = "Usage:\n"
    . "  php admin/bin/addons.php list\n"
    . "  php admin/bin/addons.php activate <name>\n"
    . "  php admin/bin/addons.php deactivate <name>\n"
    . "  php admin/bin/addons.php delete <name> --yes\n";

$args    = array_values(array_filter(array_slice($argv, 1), static fn (string $a): bool => !str_starts_with($a, '--')));
$flags   = array_values(array_filter(array_slice($argv, 1), static fn (string $a): bool => str_starts_with($a, '--')));
$command = $args[0] ?? 'list';
$name    = (string) ($args[1] ?? '');

if (in_array('--help', $flags, true) || in_array('-h', $args, true)) {
    echo USAGE;
    exit(0);
}

switch ($command) {
    case 'list':
        $found = Addons::found();
        if ($found === []) {
            echo "No add-ons are installed. An add-on is a folder in admin/addons/ with its addon.php.\n";
            exit(0);
        }
        foreach ($found as $record) {
            $m      = $record['manifest'];
            $status = $record['active'] ? ($record['problem'] === null ? 'active' : 'active, left out') : 'inactive';
            printf("%-24s %-10s %-18s %s\n", $record['name'], (string) ($m['version'] ?? '?'), $status, (string) ($m['name'] ?? ''));
            if ($record['problem'] !== null) {
                echo '    ', $record['problem'], "\n";
            }
            foreach ($record['notes'] as $note) {
                echo '    note: ', $note, "\n";
            }
        }
        exit(0);

    case 'activate':
    case 'deactivate':
    case 'delete':
        if ($name === '') {
            fwrite(STDERR, USAGE);
            exit(2);
        }
        if ($command === 'delete' && !in_array('--yes', $flags, true)) {
            fwrite(STDERR, "Delete removes admin/addons/{$name}/, its data, its public files and its tables, and cannot be undone. Add --yes to go ahead.\n");
            exit(1);
        }
        $why = match ($command) {
            'activate'   => Addons::activate($name),
            'deactivate' => Addons::deactivate($name),
            'delete'     => Addons::delete($name),
        };
        if ($why !== null) {
            fwrite(STDERR, $name . ': ' . $why . "\n");
            exit(1);
        }
        echo $name, ': ', ['activate' => 'activated', 'deactivate' => 'deactivated', 'delete' => 'deleted'][$command], ".\n";
        exit(0);

    default:
        fwrite(STDERR, USAGE);
        exit(2);
}
