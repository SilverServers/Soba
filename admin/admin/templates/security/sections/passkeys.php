<?php

declare(strict_types=1);

use Cms\Security\Passkeys;
use Cms\Security\WebAuthn;

/**
 * SIGNING IN → PASSKEYS: the reader's own, added and removed here as on their
 * account's screen, by the same partial.
 *
 * @var int $targetId the reader's account
 */

$passkeysOn   = 'security';
$passkeys     = Passkeys::of($targetId);
$passkeysHere = WebAuthn::available();
$isSelf       = true;
$isAdmin      = true;
$canAdd       = $passkeysHere;

if (($_GET['done'] ?? '') === 'passkey-refused'): ?>
    <?php // A passkey the device made and this site did not keep: what the
          // check found is in the security log; the person is told to try again. ?>
    <div class="form-card__section">
        <div class="alert alert--danger" role="alert">
            <?= icon('circle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body"><p class="alert__text">The passkey was not added. Try again.</p></div>
        </div>
    </div>
<?php endif;

require ROOT_PATH . '/admin/templates/partials/passkeys.php';
require ROOT_PATH . '/admin/templates/partials/passkeys-forms.php';
?>
<div class="form-card__section">
    <p class="form-help">Everyone adds their own: each person's username, at the top right, opens their account, and Passkeys is on it.</p>
</div>
