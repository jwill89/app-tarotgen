<?php

namespace Tarot\Service;

use Random\RandomException;
use Tarot\Database\Transaction;
use Tarot\Exception\ApiException;
use Tarot\Repository\UserRepository;
use Tarot\Repository\UserTokenRepository;
use Tarot\Structure\User;

/**
 * Which account a Google sign-in opens, once Google has vouched for it: the one
 * the Google account is linked to, the one with its email, or a new one. Each
 * is found and changed in one transaction, so two at once end in one account.
 *
 * The email only ever comes from GoogleAuthController, which refuses one Google
 * hasn't verified.
 */
final readonly class GoogleAccounts
{
    public function __construct(
        private UserRepository $users,
        private UserTokenRepository $tokens,
        private Transaction $transaction,
    ) {}

    /**
     * Sign in, making the account when there is none. One found by its email is
     * linked from now on, unless it is linked to another Google account already:
     * the email alone doesn't get to replace that.
     *
     * @throws ApiException When the email's account is linked to another Google account.
     * @throws RandomException
     */
    public function signIn(string $googleId, string $email, string $name): User
    {
        return $this->transaction->run(function () use ($googleId, $email, $name): User {
            $user = $this->users->findByGoogleId($googleId) ?? $this->linkByEmail($googleId, $email)
                ?? $this->users->createFromGoogle($email, $this->uniqueDisplayName($name), $googleId);

            $this->users->touchLogin($user->user_id);

            return $user;
        });
    }

    /**
     * Sign up. A Google account that is linked already just signs in.
     *
     * @throws ApiException When the email has an account it could sign in to instead.
     * @throws RandomException
     */
    public function signUp(string $googleId, string $email, string $name): User
    {
        return $this->transaction->run(function () use ($googleId, $email, $name): User {
            if (!$this->users->googleIdExists($googleId) && $this->users->emailExists($email)) {
                throw new ApiException('An account with that email already exists. Try logging in with Google instead.', 409);
            }

            return $this->signIn($googleId, $email, $name);
        });
    }

    /**
     * Link a Google account to the signed-in user.
     *
     * @throws ApiException When it is linked to someone else, or they have another one linked.
     */
    public function link(int $userId, string $googleId): void
    {
        $this->transaction->run(function () use ($userId, $googleId): void {
            $holder = $this->users->findByGoogleId($googleId);
            if ($holder !== null && $holder->user_id !== $userId) {
                throw new ApiException('That Google account is already linked to a different user.', 409);
            }
            if ($holder === null && $this->users->findById($userId)?->google_linked === true) {
                throw new ApiException('Another Google account is already linked. Unlink it first.', 409);
            }

            $this->users->setGoogleId($userId, $googleId);
        });
    }

    private function linkByEmail(string $googleId, string $email): ?User
    {
        $user = $this->users->findByEmail($email);
        if ($user === null) {
            return null;
        }
        if ($user->google_linked) {
            throw new ApiException(
                'The account with that email is linked to a different Google account. Log in with that one, or another way you have set up.',
                409
            );
        }

        if (!$user->is_active) {
            // Nobody has shown they own the address until now, so the password
            // belongs to whoever typed it in at sign-up: it and any link sent since
            // stop working, and the account is the Google account's alone.
            $this->users->updatePasswordHash($user->user_id, '');
            $this->tokens->deleteAllForUser($user->user_id);
            $this->users->activate($user->user_id);
        }
        $this->users->setGoogleId($user->user_id, $googleId);

        return $user;
    }

    /**
     * The Google account's name, with a number after it when someone has it.
     *
     * @throws RandomException
     */
    private function uniqueDisplayName(string $name): string
    {
        // Cut at 25 characters, leaving room for what is added.
        $base = mb_substr(trim($name), 0, 25);
        if ($base === '') {
            $base = 'User';
        }

        if (!$this->users->displayNameExists($base)) {
            return $base;
        }

        for ($i = 1; $i < 100; $i++) {
            if (!$this->users->displayNameExists($base . $i)) {
                return $base . $i;
            }
        }

        return $base . bin2hex(random_bytes(3));
    }
}
