<?php

declare(strict_types=1);

use Cms\Helpers\Asset;
use Cms\Helpers\Url;
use Cms\Security\Csrf;
use Cms\Security\Passkeys;

/**
 * THE FORMS `passkeys.php`'s buttons send (`PasskeyController`), each back to
 * the screen it was sent from. With that partial's variables, and:
 *
 * @var int $targetId the account
 */

$passkeysBack = $passkeysOn === 'security' ? '<input type="hidden" name="back" value="security">' : '';
?>
<?php if ($canAdd): ?>
    <?php // What the passkey prompt made, posted by passkeys.js after it
          // asks /admin/passkeys/options (`PasskeyController`). ?>
    <form id="passkey-add" method="post" hidden action="<?= h(Url::admin('passkeys')) ?>"
          data-passkey-options="<?= h(Url::admin('passkeys/options') . ($passkeysOn === 'security' ? '?back=security' : '')) ?>"
          data-passkey-words="<?= h((string) json_encode(Passkeys::SAID)) ?>">
        <?= Csrf::field() ?>
        <?= $passkeysBack ?>
        <input type="hidden" name="id">
        <input type="hidden" name="client_data">
        <input type="hidden" name="attestation">
    </form>
    <script src="<?= h(Asset::site('assets/js/passkeys.js')) ?>" defer></script>
<?php endif; ?>
<?php foreach ($passkeys as $pk): ?>
    <?php if ($isSelf || $isAdmin): ?>
        <form id="passkey-remove-<?= (int) $pk['id'] ?>" method="post" hidden
              action="<?= h(Url::admin('users/' . $targetId . '/passkeys/' . (int) $pk['id'] . '/remove')) ?>"
              data-confirm="Remove the passkey “<?= h($pk['name']) ?>”?"
              data-confirm-detail="<?= $isSelf
                  ? 'It signs you in no more, and your other browsers are signed out. Your password and every other way in stay.'
                  : 'It signs them in no more, and they are signed out everywhere. Their password and every other way in stay.' ?>"
              data-confirm-verb="Remove"><?= Csrf::field() ?><?= $passkeysBack ?></form>
    <?php endif; ?>
<?php endforeach; ?>
