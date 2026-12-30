<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\Helpers\Url;
use Cms\Http\Cache;
use Cms\Models\User;
use Cms\Security\Passkeys;
use Cms\Security\SecurityLog;
use Cms\Security\TemporaryAccess;
use Cms\Security\TwoStep;
use Cms\Security\WebAuthn;
use Cms\Ui\SecurityScreens;

/**
 * AN ACCOUNT'S PASSKEYS, from its own account screen (`Security\Passkeys`;
 * signing in with one is `AuthController`):
 *
 *   POST /admin/passkeys/options                  what the browser's passkey
 *                                                 prompt is given, as JSON
 *   POST /admin/passkeys                          keep the passkey it made, by
 *                                                 the name its owner typed
 *   POST /admin/users/{id}/passkeys/{pid}/remove  remove one: an account its
 *                                                 own, an administrator anyone's
 *
 * Adding one asks for the password first when it was not given in the last
 * ten minutes, as setting up two-step sign-in does: a browser left signed in
 * must not be a way to give someone a lasting way in. Only an account adds
 * its own; a temporary account adds none, since it signs in only by its link.
 *
 * Removing one signs the account's other browsers out, or, when an
 * administrator removes it for a lost device, every browser of that account,
 * as two-step sign-in's changes do. The password and every other way in stay.
 */
class PasskeyController
{
    /** POST /admin/passkeys/options */
    public function options(array $vars = []): void
    {
        Auth::requireAuth();
        $me = (array) User::find((int) Auth::user()['id']);
        Cache::noStore();
        header('Content-Type: application/json; charset=utf-8');

        if (!WebAuthn::available() || TemporaryAccess::is((int) $me['id'])) {
            http_response_code(403);
            echo json_encode(['error' => 'Passkeys cannot be added on this site.']);
            return;
        }
        if (!TwoStep::confirmed()) {
            echo json_encode(['confirm' => Url::admin('confirm') . '?return=' . rawurlencode(self::screen((int) $me['id'], $_GET['back'] ?? ''))]);
            return;
        }

        echo json_encode(['publicKey' => Passkeys::creationOptions($me)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** POST /admin/passkeys */
    public function add(array $vars = []): void
    {
        Auth::requireAuth();
        $id = (int) Auth::user()['id'];
        TwoStep::requireConfirmed(self::screen($id, $_POST['back'] ?? ''));
        if (!WebAuthn::available() || TemporaryAccess::is($id)) {
            $this->back($id, '');
        }

        $me = (array) User::find($id);
        [$passkeyId, $detail] = Passkeys::add($me, $_POST, (string) ($_POST['name'] ?? ''));
        if ($passkeyId === null) {
            $this->back($id, 'passkey-refused');
        }
        SecurityLog::record(SecurityLog::PASSKEY_CHANGED, (string) $me['username'], $id, $detail);

        $this->back($id, 'passkey-on');
    }

    /** POST /admin/users/{id}/passkeys/{pid}/remove */
    public function remove(array $vars = []): void
    {
        Auth::requireAuth();
        $me       = (array) Auth::user();
        $targetId = (int) $vars['id'];
        $self     = $targetId === (int) $me['id'];
        if (!$self && ($me['role'] ?? '') !== 'admin') {
            $this->back((int) $me['id'], '');
        }
        TwoStep::requireConfirmed(self::screen($targetId, $_POST['back'] ?? ''));

        $target = User::find($targetId);
        $name   = $target !== null ? Passkeys::remove($targetId, (int) $vars['pid']) : null;
        if ($name === null) {
            $this->back($targetId, '');
        }
        SecurityLog::record(SecurityLog::PASSKEY_CHANGED, (string) $target['username'], $targetId,
            'removed “' . $name . '”' . ($self ? '' : ' by ' . $me['username']));
        Auth::endSessions($targetId);

        $this->back($targetId, $self ? 'passkey-off' : 'passkey-removed');
    }

    /**
     * The screen a passkey was added or removed on, as an admin path: the
     * account's own, or Security → Signing in, which shows an administrator
     * their own.
     */
    private static function screen(int $userId, mixed $back): string
    {
        return $back === 'security' && Auth::hasRole('admin') && $userId === (int) (Auth::user()['id'] ?? 0)
            ? '/admin/' . SecurityScreens::path('passkeys')
            : '/admin/users/' . $userId . '/edit';
    }

    /** Back to that screen, at its passkeys. */
    private function back(int $userId, string $done): never
    {
        header('Location: ' . Url::admin(substr(self::screen($userId, $_POST['back'] ?? ''), strlen('/admin/')))
            . ($done !== '' ? '?done=' . rawurlencode($done) : '') . '#passkeys', true, 303);
        exit;
    }
}
