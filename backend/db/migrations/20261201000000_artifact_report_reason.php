<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Renames the card report reason `artefact` to `artifact` in the stored
 * submissions, to match the value the API now sends and accepts.
 */
final class ArtifactReportReason extends AbstractMigration
{
    public function up(): void
    {
        $this->execute("UPDATE card_report_submissions SET reason = 'artifact' WHERE reason = 'artefact'");
    }

    public function down(): void
    {
        $this->execute("UPDATE card_report_submissions SET reason = 'artefact' WHERE reason = 'artifact'");
    }
}
