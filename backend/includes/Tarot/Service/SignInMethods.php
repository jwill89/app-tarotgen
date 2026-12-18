<?php

namespace Tarot\Service;

use Closure;
use Tarot\Database\Transaction;
use Tarot\Repository\PasskeyRepository;
use Tarot\Repository\UserRepository;

/**
 * An account always keeps at least one way to sign in: a password (one is set
 * and password login is on), a passkey, or a linked Google account. Turning
 * password login off, deleting a passkey and unlinking Google each go through
 * here; the answer is null when the change was made, or what to do before it can
 * be. The check and the change are one transaction, so two ways given up at the
 * same moment can't both count on the other.
 */
final readonly class SignInMethods
{
    private const string PASSWORD = 'password';
    private const string PASSKEY = 'passkey';
    private const string GOOGLE = 'google';

    public function __construct(
        private UserRepository $users,
        private PasskeyRepository $passkeys,
        private Transaction $transaction,
    ) {}

    public function disablePasswordLogin(int $userId): ?string
    {
        return $this->giveUp($userId, self::PASSWORD, fn(): bool => $this->users->setPasswordLoginDisabled($userId, true));
    }

    /** $passkeyId is one of the account's own: the caller has checked. */
    public function deletePasskey(int $userId, int $passkeyId): ?string
    {
        return $this->giveUp($userId, self::PASSKEY, fn(): bool => $this->passkeys->delete($passkeyId, $userId));
    }

    public function unlinkGoogle(int $userId): ?string
    {
        return $this->giveUp($userId, self::GOOGLE, fn(): bool => $this->users->setGoogleId($userId, null));
    }

    /**
     * Leave the password as the only way in: for an owner taking the account back
     * from someone who may have added a passkey or linked a Google account of
     * their own. The caller has just set that password and turned its login on.
     */
    public function removeAllButPassword(int $userId): void
    {
        $this->transaction->run(function () use ($userId): void {
            $this->passkeys->deleteAllForUser($userId);
            $this->users->setGoogleId($userId, null);
        });
    }

    /** @param Closure(): bool $change */
    private function giveUp(int $userId, string $method, Closure $change): ?string
    {
        return $this->transaction->run(function () use ($userId, $method, $change): ?string {
            $refusal = $this->refusal($userId, $method);
            if ($refusal === null) {
                $change();
            }

            return $refusal;
        });
    }

    /** The one rule, for losing one $method (one passkey of possibly several). */
    private function refusal(int $userId, string $method): ?string
    {
        $user = $this->users->findById($userId);
        if ($user === null) {
            // Deleted since the request was let in: nothing left to protect.
            return null;
        }

        $passwordWorks = $user->has_password && !$user->password_login_disabled;
        $passkeysLeft = $this->passkeys->countByUser($userId) - ($method === self::PASSKEY ? 1 : 0);

        $left = ($method !== self::PASSWORD && $passwordWorks)
            || $passkeysLeft > 0
            || ($method !== self::GOOGLE && $user->google_linked);
        if ($left) {
            return null;
        }

        // Everything that would give the account another way in, in the words
        // of the settings page.
        $fixes = [];
        if ($method !== self::PASSWORD) {
            $fixes[] = $user->has_password ? 'turn password login back on' : 'set a password';
        }
        if ($method !== self::PASSKEY) {
            $fixes[] = 'add a passkey';
        }
        if ($method !== self::GOOGLE) {
            $fixes[] = 'link your Google account';
        }

        return "That would leave you no way to sign in. First " . implode(' or ', $fixes) . '.';
    }
}
