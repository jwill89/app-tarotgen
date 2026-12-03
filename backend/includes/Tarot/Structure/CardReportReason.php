<?php

namespace Tarot\Structure;

use OpenApi\Spec as OAS;

/**
 * What a reporter says is wrong with a card. The values are the API contract:
 * the site and the plugin each render their own labels for them, and stored
 * submissions keep the raw value — so add a case (and its label in both
 * clients) rather than renaming one, and when one is renamed, a migration
 * rewrites the stored submissions.
 */
#[OAS\Schema(type: 'string', description: 'What is wrong with a reported card.')]
enum CardReportReason: string
{
    /** Dust, scratches, glare, or smudges picked up by the scan. */
    case Artifact = 'artifact';

    /** Edges cut off, a tilted scan, or uneven borders. */
    case Cropping = 'cropping';

    /** Blurry, low resolution, too dark, or off-color. */
    case Quality = 'quality';

    /** The image shows a different card than the one named. */
    case WrongCard = 'wrong_card';

    /** Anything else — the reporter has to describe it. */
    case Other = 'other';
}
