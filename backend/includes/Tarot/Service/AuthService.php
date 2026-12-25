<?php

namespace Tarot\Service;

use Tarot\Config\Env;
use Tarot\Database\Transaction;
use Tarot\Repository\UserRepository;
use Tarot\Repository\UserTokenRepository;
use Tarot\Structure\User;
use Tarot\Structure\UserToken;
use Tarot\Utility\AfterResponse;
use Tarot\Utility\Clock;
use Tarot\Utility\DbSessionHandler;

/**
 * Account lifecycle: registration (+ activation token/email), activation,
 * password login, password change and reset, and deletion. Keeps all the rules
 * in one place so the controller stays a thin HTTP adapter.
 */
class AuthService
{
    public const string TOKEN_ACTIVATION = 'activation';
    public const string TOKEN_PASSWORD_RESET = 'password_reset';

    /** Activation links are valid for 24 hours. */
    private const int ACTIVATION_TTL = 86400;

    /** Password-reset links are valid for 1 hour (shorter, higher-stakes). */
    private const int RESET_TTL = 3600;

    private const int DISPLAY_NAME_MIN = 3;
    private const int DISPLAY_NAME_MAX = 30;

    private const string NAME_TAKEN = 'That display name is already taken.';

    /**
     * What sign-up says of a taken name, whoever has it. Someone signing up again
     * with the same details has their own name refused: the hint says to look for
     * the email they were sent, without telling anyone else whose name it is.
     */
    private const string NAME_TAKEN_AT_SIGN_UP = self::NAME_TAKEN
        . ' If you chose it in an earlier sign-up with this email, check your inbox for a link.';

    /**
     * What a sign-in with no password to check is checked against instead (an
     * unknown email, or an account made through Google), by hashing algorithm:
     * hashes of random text, made with that algorithm's current default cost so
     * the check takes as long as a real one. (Keyed by the algorithms' names,
     * not PASSWORD_ARGON2ID, which a PHP built without Argon2 doesn't define.)
     */
    private const array STAND_IN_HASHES = [
        'argon2id' => '$argon2id$v=19$m=65536,t=4,p=1$bWJ1b3BsUEMzZElHZnFRNA$X9aLMZUcpqn+yu2PUwPZxBtVCxQlUam7vwtGBSBVhnc',
        '2y'       => '$2y$12$rCTmNfTMGa3duqqLowPcCej7Fwg5UCEI8TA4gmnyQ1h5ugtk0W19e',
    ];

    public function __construct(
        private readonly UserRepository $users,
        private readonly UserTokenRepository $tokens,
        private readonly PluginTokenService $pluginTokens,
        private readonly Mailer $mailer,
        private readonly DbSessionHandler $sessions,
        private readonly AccountProtection $protection,
        private readonly AfterResponse $afterResponse,
        private readonly Transaction $transaction,
        private readonly SignInMethods $signInMethods,
    ) {}

    /**
     * The password hashing algorithm: Argon2id when the PHP build supports it
     * (preferred), otherwise the platform default (bcrypt).
     */
    public static function passwordAlgo(): string
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    }

    /**
     * The hash a sign-in with no password behind it is checked against, for the
     * algorithm passwordAlgo() picks: made at that algorithm's current default
     * cost, so checking it takes as long as checking a fresh password's hash.
     */
    public static function standInHash(): string
    {
        return self::STAND_IN_HASHES[self::passwordAlgo()] ?? self::STAND_IN_HASHES['2y'];
    }

    /**
     * Register a new account. On success a user is created (inactive) and an
     * activation email is sent. It has no password until that email's link is
     * opened: one typed here could be anybody's, waiting for the address's real
     * owner to activate the account around it.
     *
     * An email that already has an account succeeds too, as far as the caller
     * can tell, so sign-up can't be used to find out who has one: nothing is
     * created or changed, and the address's owner is emailed. An account never
     * activated is sent a new activation link, so a lost or expired one is no dead
     * end; its name stays the first sign-up's, since whoever is asking hasn't
     * shown that the address is theirs. An active one is told that someone
     * tried. Only a new account comes back with `user`.
     *
     * A taken display name is still an error (`reason` taken): names are public
     * anyway. It is one for the account's own name as well, and the email goes out
     * all the same: accepting it would tell anyone whose name it is.
     *
     * `errors` holds each refused field's message, keyed by the field's name.
     *
     * @return array{
     *   ok: bool,
     *   reason?: 'invalid'|'taken',
     *   errors?: array<string,string>,
     *   user?: User,
     *   emailed?: bool,
     *   activation_link?: string
     * }
     */
    public function register(string $email, string $displayName): array
    {
        $email       = strtolower(trim($email));
        $displayName = trim($displayName);

        $errors = $this->validateRegistration($email, $displayName);
        if ($errors !== []) {
            return ['ok' => false, 'reason' => 'invalid', 'errors' => $errors];
        }

        // The checks and the account are one change, so of two sign-ups at once
        // with the same email or name the second finds the first's account.
        [$account, $isNew, $nameTaken, $link] = $this->transaction->run(function () use ($email, $displayName): array {
            $account   = $this->users->findByEmail($email);
            $nameTaken = $this->users->displayNameExists($displayName);
            if ($nameTaken && strcasecmp($account->display_name ?? '', $displayName) !== 0) {
                return [null, false, true, null];
            }

            $isNew = $account === null;
            $account ??= $this->users->create($email, $displayName);

            return [$account, $isNew, $nameTaken, $account->is_active ? null : $this->issueActivationLink($account->user_id)];
        });

        $emailed = $account !== null && $this->sendAfterResponse($link !== null
            ? fn(): bool => $this->mailer->sendActivation($account->email, $account->display_name, $link)
            : fn(): bool => $this->mailer->sendRegistrationAttempt(
                $account->email,
                $account->display_name,
                self::siteUrl('/login'),
                self::siteUrl('/forgot-password')
            ));

        if ($account === null || $nameTaken) {
            return ['ok' => false, 'reason' => 'taken', 'errors' => ['display_name' => self::NAME_TAKEN_AT_SIGN_UP]];
        }

        return ['ok' => true, 'emailed' => $emailed]
            + ($isNew ? ['user' => $account] : [])
            + ($link !== null ? ['activation_link' => $link] : []);
    }

    /**
     * Activate an account from a raw token, with the password its owner chooses
     * now: whoever holds the link has the inbox. `activated` when a matching,
     * unused, unexpired activation token was found and consumed; `weak` when the
     * password is refused, with the token kept for another go; `already_active`
     * when the account is set up (the link opened twice, or the password set
     * through a reset link instead), and its password stays what it was.
     *
     * @return array{status:'activated'|'already_active'|'invalid'|'weak', error?:string}
     */
    public function activate(
        #[\SensitiveParameter]
        string $rawToken,
        #[\SensitiveParameter]
        string $password,
    ): array {
        $tokenHash = self::hashToken(trim($rawToken));

        $token = $this->activationToken($tokenHash);
        if (is_string($token)) {
            return ['status' => $token];
        }

        $pwError = PasswordPolicy::validate($password);
        if ($pwError !== null) {
            return ['status' => 'weak', 'error' => $pwError];
        }

        // Before the write lock is taken, which a hash would hold for a tenth of a second.
        $hash = password_hash($password, self::passwordAlgo());

        return $this->transaction->run(function () use ($tokenHash, $hash): array {
            $token = $this->activationToken($tokenHash);
            if (is_string($token)) {
                return ['status' => $token];
            }

            $this->tokens->markUsed($token->token_id);
            $this->users->updatePasswordHash($token->user_id, $hash);
            $this->users->activate($token->user_id);

            return ['status' => 'activated'];
        });
    }

    /**
     * The token an activation link stands for, while it can still set its account
     * up; otherwise why it can't. An active account without a password is one an
     * admin activated by hand: its link still sets the password.
     *
     * @return UserToken|'already_active'|'invalid'
     */
    private function activationToken(string $tokenHash): UserToken|string
    {
        $token = $this->tokens->findValid($tokenHash, self::TOKEN_ACTIVATION);
        $owner = $token ?? $this->tokens->findUsed($tokenHash, self::TOKEN_ACTIVATION);
        $user  = $owner === null ? null : $this->users->findById($owner->user_id);

        if ($user !== null && $user->is_active && ($token === null || $user->has_password)) {
            return 'already_active';
        }

        return $token ?? 'invalid';
    }

    /**
     * Re-issue and (re)send an activation email for an existing, not-yet-active
     * account. Used by the admin user-management screen.
     *
     * @return array{ok:bool, reason?:'missing'|'active', error?:string, emailed?:bool, activation_link?:string}
     */
    public function resendActivation(int $userId): array
    {
        $user = $this->users->findById($userId);
        if ($user === null) {
            return ['ok' => false, 'reason' => 'missing', 'error' => 'User not found.'];
        }
        if ($user->is_active) {
            return ['ok' => false, 'reason' => 'active', 'error' => 'That account is already active.'];
        }

        $link    = $this->issueActivationLink($userId);
        $emailed = $this->mailer->sendActivation($user->email, $user->display_name, $link);

        return ['ok' => true, 'emailed' => $emailed, 'activation_link' => $link];
    }

    /**
     * Verify credentials. On success updates last_login and transparently
     * rehashes the password if the algorithm/params have changed.
     *
     * @return array{status:'ok'|'invalid'|'inactive'|'password_disabled', user?:User}
     */
    public function authenticate(string $email, #[\SensitiveParameter] string $password): array
    {
        $email = strtolower(trim($email));
        $auth  = $this->users->findAuthByEmail($email);

        if ($auth === null || !$auth->hasPassword()) {
            // No account, or one made through Google with no password yet. Spend
            // the time a password check takes anyway, so the answer's timing
            // doesn't say which emails have accounts.
            password_verify($password, self::standInHash());
            return ['status' => 'invalid'];
        }

        if (!$auth->verify($password)) {
            return ['status' => 'invalid'];
        }

        if (!$auth->is_active) {
            return ['status' => 'inactive'];
        }

        $userId = $auth->user_id;

        // Check if password login has been disabled for this account.
        if ($this->users->isPasswordLoginDisabled($userId)) {
            return ['status' => 'password_disabled'];
        }

        if (
            $auth->needsRehash(self::passwordAlgo())
            && !$this->replacePassword($userId, $auth->isHash(...), password_hash($password, self::passwordAlgo()))
        ) {
            // Changed or reset since it was checked: no longer the password.
            return ['status' => 'invalid'];
        }

        $this->users->touchLogin($userId);

        $user = $this->users->findById($userId);
        if ($user === null) {
            // The row was verified moments ago; a null here means it vanished
            // mid-request (e.g. concurrent deletion). Treat as a failed login.
            return ['status' => 'invalid'];
        }

        return ['status' => 'ok', 'user' => $user];
    }

    /**
     * Begin a password reset: if the email belongs to an account, issue a reset
     * token and email the link. The caller responds identically whether or not
     * the account exists (no account enumeration); `exists` is for internal/dev
     * use only.
     *
     * @return array{ok:bool, exists:bool, emailed?:bool, reset_link?:string}
     */
    public function requestPasswordReset(string $email): array
    {
        $email = strtolower(trim($email));
        $user  = $this->users->findByEmail($email);

        if ($user === null) {
            return ['ok' => true, 'exists' => false];
        }

        $link    = $this->issueResetLink($user->user_id);
        $emailed = $this->sendAfterResponse(fn(): bool => $this->mailer->sendPasswordReset($user->email, $user->display_name, $link));

        return ['ok' => true, 'exists' => true, 'emailed' => $emailed, 'reset_link' => $link];
    }

    /**
     * Complete a password reset from a raw token. The new password must satisfy
     * the policy; a weak password is reported without consuming the token so the
     * user can retry with the same link. On success the password is updated, the
     * token consumed, every session of the account ended and every linked
     * plugin's token revoked (whoever knew the old password is signed out, and
     * a plugin is linked again from the new sign-in). Password login is turned
     * back on, or the new password would open nothing for someone who turned it
     * off and then lost their passkey. And since opening the emailed link proves
     * control of the inbox, the account is also marked active.
     *
     * With $removeOtherSignIns its passkeys and linked Google account go too, for
     * an owner who thinks someone else got in: whoever did may have added one of
     * their own, which a new password alone would leave working.
     *
     * @return array{status:'ok'|'invalid'|'weak', error?:string}
     */
    public function resetPassword(
        #[\SensitiveParameter]
        string $rawToken,
        #[\SensitiveParameter]
        string $newPassword,
        bool $removeOtherSignIns = false,
    ): array {
        $rawToken = trim($rawToken);
        if ($rawToken === '') {
            return ['status' => 'invalid'];
        }

        $token = $this->tokens->findValid(self::hashToken($rawToken), self::TOKEN_PASSWORD_RESET);
        if ($token === null) {
            return ['status' => 'invalid'];
        }

        $pwError = PasswordPolicy::validate($newPassword);
        if ($pwError !== null) {
            return ['status' => 'weak', 'error' => $pwError];
        }

        $userId = $token->user_id;
        $hash   = password_hash($newPassword, self::passwordAlgo());

        $done = $this->transaction->run(function () use ($token, $userId, $hash, $removeOtherSignIns): bool {
            if (!$this->tokens->markUsed($token->token_id)) {
                return false;
            }
            $this->users->updatePasswordHash($userId, $hash);
            $this->users->setPasswordLoginDisabled($userId, false);
            if ($removeOtherSignIns) {
                $this->signInMethods->removeAllButPassword($userId);
            }
            $this->users->activate($userId);
            $this->pluginTokens->revokeAllForUser($userId);
            $this->sessions->destroyForUser($userId);

            return true;
        });

        return ['status' => $done ? 'ok' : 'invalid'];
    }

    /**
     * Change a user's display name (enforcing the same rules and case-insensitive
     * uniqueness as registration). `reason` says why one is refused: a name the
     * rules refuse, one someone else has, or an account that isn't there.
     *
     * @return array{ok:bool, reason?:'invalid'|'taken'|'missing', error?:string}
     */
    public function changeDisplayName(int $userId, string $displayName): array
    {
        $displayName = trim($displayName);

        $error = $this->validateDisplayName($displayName);
        if ($error !== null) {
            return ['ok' => false, 'reason' => 'invalid', 'error' => $error];
        }

        return $this->transaction->run(function () use ($userId, $displayName): array {
            if ($this->users->findById($userId) === null) {
                return ['ok' => false, 'reason' => 'missing', 'error' => 'Account not found.'];
            }

            // Their own name is free to them, whatever its capitals.
            if ($this->users->displayNameExists($displayName, exceptUserId: $userId)) {
                return ['ok' => false, 'reason' => 'taken', 'error' => self::NAME_TAKEN];
            }

            $this->users->updateDisplayName($userId, $displayName);
            return ['ok' => true];
        });
    }

    /**
     * Change a user's password after verifying their current one. Every other
     * session of the account ends; the one whose id is $keepSessionId (the
     * browser making the change) stays. Every linked plugin's token is revoked,
     * so a plugin is linked again after the change.
     * `reason` says why one is refused: the current password is wrong, or the
     * new one is too weak.
     *
     * @return array{ok:bool, reason?:'wrong_password'|'weak', error?:string}
     */
    public function changePassword(
        int $userId,
        #[\SensitiveParameter]
        string $currentPassword,
        #[\SensitiveParameter]
        string $newPassword,
        ?string $keepSessionId = null,
    ): array {
        $wrongPassword = ['ok' => false, 'reason' => 'wrong_password', 'error' => 'Your current password is incorrect.'];

        $hash = $this->users->getPasswordHash($userId);
        if ($hash === null || !password_verify($currentPassword, $hash)) {
            return $wrongPassword;
        }

        $pwError = PasswordPolicy::validate($newPassword);
        if ($pwError !== null) {
            return ['ok' => false, 'reason' => 'weak', 'error' => $pwError];
        }

        $newHash = password_hash($newPassword, self::passwordAlgo());
        $changed = $this->transaction->run(function () use ($userId, $hash, $newHash, $keepSessionId): bool {
            if (!$this->replacePassword($userId, static fn(string $stored): bool => $stored === $hash, $newHash)) {
                return false;
            }
            $this->pluginTokens->revokeAllForUser($userId);
            $this->sessions->destroyForUser($userId, $keepSessionId);

            return true;
        });

        return $changed ? ['ok' => true] : $wrongPassword;
    }

    /** Whether $password is the account's: for a signed-in visitor proving who they are. */
    public function isPassword(int $userId, #[\SensitiveParameter] string $password): bool
    {
        $hash = $this->users->getPasswordHash($userId);

        return $hash !== null && password_verify($password, $hash);
    }

    /**
     * Sign the account out everywhere but the browser asking (the session whose id
     * is $keepSessionId). Returns how many sessions that ended. Linked plugins keep
     * their tokens: they're revoked one by one under Connected Apps.
     */
    public function endOtherSessions(int $userId, ?string $keepSessionId): int
    {
        return $this->sessions->destroyForUser($userId, $keepSessionId);
    }

    /**
     * Delete a user's own account after verifying their password — unless it's
     * a protected account (AccountProtection), which can't be deleted.
     *
     * @return array{ok:bool, error?:string}
     */
    public function deleteAccount(int $userId, #[\SensitiveParameter] string $password): array
    {
        $user = $this->users->findById($userId);
        $refusal = $user === null ? null : $this->protection->refuseSelfDeletion($user);
        if ($refusal !== null) {
            return ['ok' => false, 'error' => $refusal];
        }

        if (!$this->isPassword($userId, $password)) {
            return ['ok' => false, 'error' => 'Password is incorrect.'];
        }

        $this->removeAccount($userId);
        return ['ok' => true];
    }

    /**
     * Delete an account and end its sessions. Its readings, spreads, passkeys,
     * plugin tokens and contact messages go with it by the ON DELETE CASCADE
     * foreign keys; the sessions table has none (a request still in flight must
     * be able to save its session), so they're ended here.
     */
    public function removeAccount(int $userId): void
    {
        $this->transaction->run(function () use ($userId): void {
            $this->users->delete($userId);
            $this->sessions->destroyForUser($userId);
        });
    }

    /**
     * Store a new hash, as long as the one the caller checked a password against
     * is still there: a reset that landed since must not be undone by whoever
     * knew the old password.
     *
     * @param callable(string): bool $isChecked Whether a stored hash is the one checked.
     */
    private function replacePassword(int $userId, callable $isChecked, string $newHash): bool
    {
        return $this->transaction->run(function () use ($userId, $isChecked, $newHash): bool {
            $stored = $this->users->getPasswordHash($userId);

            return $stored !== null && $isChecked($stored) && $this->users->updatePasswordHash($userId, $newHash);
        });
    }

    /** A fresh activation link for a user; any sent before stops working. */
    private function issueActivationLink(int $userId): string
    {
        return self::siteUrl('/activate?token=' . $this->issueToken($userId, self::TOKEN_ACTIVATION, self::ACTIVATION_TTL));
    }

    /** A fresh password-reset link for a user; any sent before stops working. */
    private function issueResetLink(int $userId): string
    {
        return self::siteUrl('/reset-password?token=' . $this->issueToken($userId, self::TOKEN_PASSWORD_RESET, self::RESET_TTL));
    }

    /** Create a token in place of the user's outstanding ones of that type; returns the raw token. */
    private function issueToken(int $userId, string $type, int $ttl): string
    {
        $raw = bin2hex(random_bytes(32));
        $this->transaction->run(function () use ($userId, $type, $ttl, $raw): void {
            $this->tokens->deleteForUserType($userId, $type);
            $this->tokens->store($userId, $type, self::hashToken($raw), Clock::in($ttl));
        });

        return $raw;
    }

    private static function siteUrl(string $path): string
    {
        return rtrim(Env::get('APP_URL', 'https://tarotgen.io'), '/') . $path;
    }

    /**
     * Send a public account email (sign-up, password reset) after the response,
     * where the server can (PHP-FPM, {@see AfterResponse}). Waiting on SMTP only
     * when an address has an account would make those answers slower for it,
     * which would tell anyone timing them who has one. Returns whether the email
     * was sent; one handed on counts as sent, and its failure is logged as any
     * is. Unset SMTP is answered at once: false, so outside production the link
     * is shown.
     *
     * @param callable(): bool $send
     */
    private function sendAfterResponse(callable $send): bool
    {
        if (!$this->afterResponse->isAvailable() || !$this->mailer->isConfigured()) {
            return $send();
        }

        $this->afterResponse->defer($send);

        return true;
    }

    private static function hashToken(string $rawToken): string
    {
        return hash('sha256', $rawToken);
    }

    /** @return array<string,string> Each refused field's message, keyed by the field's name. */
    private function validateRegistration(string $email, string $displayName): array
    {
        $errors = [];

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Please enter a valid email address.';
        }

        $nameError = $this->validateDisplayName($displayName);
        if ($nameError !== null) {
            $errors['display_name'] = $nameError;
        }

        return $errors;
    }

    /** @return string|null  Null when valid, otherwise the reason it was rejected. */
    private function validateDisplayName(string $displayName): ?string
    {
        $len = mb_strlen($displayName);
        if ($len < self::DISPLAY_NAME_MIN || $len > self::DISPLAY_NAME_MAX) {
            return 'Display name must be between ' . self::DISPLAY_NAME_MIN
                . ' and ' . self::DISPLAY_NAME_MAX . ' characters.';
        }
        if (preg_match('/^[\p{L}\p{N} ._\-]+$/u', $displayName) !== 1) {
            return 'Display name may only contain letters, numbers, spaces, and . _ -';
        }
        return null;
    }
}
