<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Clears the password of every account nobody has activated. It was typed at
 * sign-up, before anyone had shown the email address is theirs; opening the
 * activation link sets one now. There is no way back: the old hashes are gone.
 */
final class NoPasswordBeforeActivation extends AbstractMigration
{
    public function up(): void
    {
        $this->execute("UPDATE users SET password_hash = '' WHERE is_active = 0");
    }
}
