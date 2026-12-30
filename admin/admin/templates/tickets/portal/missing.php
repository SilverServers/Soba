<?php

declare(strict_types=1);

use Cms\Site\Words;
use Cms\Tickets\Portal;

/** NOTHING AT THIS ADDRESS. */

$title = Words::of('ticket_not_found');
?>
<section class="portal__page portal__page--narrow">
    <p class="portal__kicker"><?= Words::say('ticket_not_found') ?></p>
    <h1 class="portal__title"><?= Words::say('ticket_nothing') ?></h1>
    <p><a class="link" href="<?= h(Portal::url('/')) ?>"><?= Words::say('ticket_home') ?></a></p>
</section>
