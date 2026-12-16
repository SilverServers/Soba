<?php

declare(strict_types=1);

namespace Cms\Security;

/**
 * A passkey's answer that does not check (`WebAuthn`). Its message is the
 * reason in a few words, for the security log; the person at the browser is
 * told less (`Passkeys`).
 */
final class PasskeyRefused extends \Exception
{
}
