<?php

declare(strict_types=1);

use Cms\Site\Words;
use Cms\Tickets\Files;
use Cms\Tickets\Text;

/**
 * THE ATTACH CONTROL, on the admin's reply box and New ticket and on the
 * customer's reply box: a picker, the files picked and a hidden input naming
 * each one sent. With JavaScript each file goes up as it is picked, dropped
 * or pasted (tickets.js, one POST to $uploadUrl each); without, the files go
 * with the form (`upload[]`).
 *
 * @var string $attachId  the picker's id
 * @var string $uploadUrl where a picked file is sent
 * @var string $fileError why files were refused, or ''
 */

$fileError = $fileError ?? '';
?>
<div class="ticket-attach" data-ticket-attach data-say-most="<?= h(Words::label('ticket_most', ['n' => Files::MOST])) ?>"
     data-say-drop="<?= h(Words::label('ticket_drop')) ?>" data-say-kind="<?= h(Words::label('ticket_file_kind_short')) ?>"
     data-say-over="<?= h(Words::label('ticket_file_over_short', ['size' => Text::size(Files::limit())])) ?>" data-say-lost="<?= h(Words::label('ticket_file_lost')) ?>"
     data-size-mb="<?= h(Words::label('size_mb')) ?>" data-size-kb="<?= h(Words::label('size_kb')) ?>" data-size-bytes="<?= h(Words::label('size_bytes')) ?>">
    <label class="btn btn--sm ticket-attach__pick" for="<?= h($attachId) ?>"><?= icon('paperclip', 'icon icon--sm') ?><?= h(Words::label('ticket_attach')) ?></label>
    <input class="ticket-attach__input" type="file" id="<?= h($attachId) ?>" name="upload[]" multiple
           accept="<?= h(Files::accept()) ?>" data-upload="<?= h($uploadUrl) ?>"
           data-max="<?= (int) Files::limit() ?>" data-count="<?= (int) Files::MOST ?>">
    <span class="form-help"><?= h(Words::label('ticket_attach_how', ['n' => Files::MOST, 'size' => Text::size(Files::limit())])) ?></span>
    <ul class="ticket-attach__list" data-ticket-files aria-live="polite"></ul>
    <template data-ticket-chip>
        <li class="ticket-up">
            <?= icon('file', 'icon icon--sm ticket-up__glyph') ?>
            <?= icon('circle-exclamation', 'icon icon--sm ticket-up__glyph ticket-up__glyph--failed') ?>
            <span class="ticket-up__name"></span>
            <span class="ticket-up__size"></span>
            <button type="button" class="icon-btn ticket-up__drop" aria-label="<?= h(Words::label('remove')) ?>"><?= icon('x', 'icon icon--sm') ?></button>
            <span class="ticket-up__bar" aria-hidden="true"></span>
        </li>
    </template>
    <p class="portal-error ticket-attach__error" data-ticket-error="files"<?= $fileError === '' ? ' hidden' : '' ?>><?= icon('circle-exclamation', 'icon icon--sm') ?><span><?= h($fileError) ?></span></p>
</div>
