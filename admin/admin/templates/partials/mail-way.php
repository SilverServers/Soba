<?php

declare(strict_types=1);

use Cms\Helpers\Url;
use Cms\Mail\Mailer;

/**
 * HOW THIS SITE'S MAIL GOES, inside a setting's own sentence (a sign-in code,
 * a security alert): the way `Mailer` sends, with Settings → Email, where it
 * is set or said. The server's own mail program is what is left when nothing
 * names another.
 */
$mailWay = Mailer::transport();
$toEmail = '<a class="link link--xs" href="' . h(Url::admin('settings/email')) . '">Settings → Email</a>';
?>
<?php if ($mailWay === 'server'): ?><?= $toEmail ?> has no sending server, so mail goes through this host's own mail program, which may not deliver it.<?php elseif ($mailWay === 'log'): ?>Kept in <?= h(Mailer::transportName()) ?> and not sent (<?= $toEmail ?>).<?php else: ?>Sent through <?= h(Mailer::transportName()) ?> (<?= $toEmail ?>).<?php endif; ?>
