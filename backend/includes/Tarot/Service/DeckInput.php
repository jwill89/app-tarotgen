<?php

namespace Tarot\Service;

use Tarot\Exception\ApiException;
use Tarot\Structure\Deck;
use Tarot\Structure\DeckSystem;
use Tarot\Utility\Input;

/**
 * A deck, a deck system and their cards as a client sends them, checked before
 * any of it is stored. A field left out stays out of the result, so the same
 * checks serve a create and an edit; what must be there is the caller's to say.
 * A value out of range is refused, never moved into it.
 */
final class DeckInput
{
    /** The range a card's width or height, in its aspect ratio, may take. */
    public const float ASPECT_MIN = 0.1;
    public const float ASPECT_MAX = 100000.0;

    private const array DECK_SYSTEM_CARD_TEXT = ['keywords', 'meaning', 'advice', 'reversed_keywords', 'reversed_meaning', 'reversed_advice'];
    private const array SPECIAL_CARD_TEXT = ['keywords', 'meaning', 'advice', 'keywords_reversed', 'meaning_reversed', 'advice_reversed'];

    /**
     * The deck fields in $body. Whether its deck_system_id exists is checked as
     * the deck is written (DeckData).
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     * @throws ApiException 422 at the field at fault.
     */
    public static function deck(array $body): array
    {
        $deck = self::names($body, ['name' => 'Name']) + self::texts($body, ['artist', 'purchase_url']);

        if (array_key_exists('deck_system_id', $body)) {
            $deck['deck_system_id'] = Input::int($body['deck_system_id'], 1, PHP_INT_MAX, 'body.deck_system_id', 'Deck system');
        }
        if (array_key_exists('additional_cards', $body)) {
            $deck['additional_cards'] = Input::int($body['additional_cards'], 0, Deck::MAX_ADDITIONAL_CARDS, 'body.additional_cards', 'Additional cards');
        }
        foreach (['card_aspect_w', 'card_aspect_h'] as $field) {
            if (array_key_exists($field, $body)) {
                $deck[$field] = self::aspect($body[$field], "body.{$field}");
            }
        }
        foreach (['approved', 'usable'] as $field) {
            if (isset($body[$field])) {
                $deck[$field] = Input::bool($body[$field], "body.{$field}");
            }
        }

        return $deck;
    }

    /**
     * The deck system fields in $body, without its cards.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     * @throws ApiException 422 at the field at fault.
     */
    public static function deckSystem(array $body): array
    {
        $system = self::names($body, ['name' => 'Name', 'short_name' => 'Short name']);

        if (array_key_exists('total_cards', $body)) {
            $system['total_cards'] = Input::int($body['total_cards'], 1, DeckSystem::MAX_CARDS, 'body.total_cards', 'Total cards');
        }
        if (isset($body['approved'])) {
            $system['approved'] = Input::bool($body['approved'], 'body.approved');
        }

        return $system;
    }

    /**
     * A deck system's cards, in the order sent. Each needs a name; one without a
     * card_id gets its place in the list.
     *
     * @return list<array<string,mixed>>
     * @throws ApiException 422 at the card at fault.
     */
    public static function deckSystemCards(mixed $cards): array
    {
        if (!is_array($cards) || !array_is_list($cards)) {
            throw new ApiException('The cards must be a list, one entry for each.', 422, location: 'body.cards');
        }
        if (count($cards) > DeckSystem::MAX_CARDS) {
            throw new ApiException('A deck system can have at most ' . DeckSystem::MAX_CARDS . ' cards.', 422, location: 'body.cards');
        }

        $checked = [];
        foreach ($cards as $i => $card) {
            $at     = "body.cards[{$i}]";
            $number = $i + 1;
            $name   = is_array($card) ? trim(Input::string($card['name'] ?? null, "{$at}.name")) : '';
            if (!is_array($card) || $name === '') {
                throw new ApiException("Card #{$number} requires a name.", 422, location: "{$at}.name");
            }

            $cardId = Input::int($card['card_id'] ?? $number, 1, DeckSystem::MAX_CARDS, "{$at}.card_id", "Card #{$number}'s ID");
            if (isset($checked[$cardId])) {
                throw new ApiException("Two cards have the ID {$cardId}.", 422, location: "{$at}.card_id");
            }
            $checked[$cardId] = ['card_id' => $cardId, 'name' => $name] + self::texts($card, self::DECK_SYSTEM_CARD_TEXT, $at);
        }

        return array_values($checked);
    }

    /**
     * The fields of a deck's special card, name included: every one has a name.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     * @throws ApiException 422 at the field at fault.
     */
    public static function specialCard(array $body): array
    {
        return self::names($body + ['name' => ''], ['name' => 'Name']) + self::texts($body, self::SPECIAL_CARD_TEXT);
    }

    /**
     * A new special card's ID: its number in the deck, the deck system's cards
     * and the deck's own counted together.
     *
     * @param array<string,mixed> $body
     * @throws ApiException 422.
     */
    public static function specialCardId(array $body): int
    {
        return Input::int($body['card_id'] ?? null, 1, Deck::MAX_CARD_ID, 'body.card_id', 'Card ID');
    }

    /**
     * The names among $labels that are in $body, trimmed. One sent blank is
     * refused: an edit may not take a name away.
     *
     * @param array<string,mixed> $body
     * @param array<string,string> $labels Field => what its refusal calls it.
     * @return array<string,string>
     */
    private static function names(array $body, array $labels): array
    {
        $names = [];
        foreach ($labels as $field => $label) {
            if (!array_key_exists($field, $body)) {
                continue;
            }
            $names[$field] = trim(Input::string($body[$field], "body.{$field}"));
            if ($names[$field] === '') {
                throw new ApiException("{$label} is required", 422, location: "body.{$field}");
            }
        }

        return $names;
    }

    /**
     * The optional texts among $fields that are in $values; null clears one.
     *
     * @param array<array-key,mixed> $values
     * @param list<string> $fields
     * @param string $at Where $values was sent, for a refusal.
     * @return array<string,?string>
     * @throws ApiException 422 at the field that isn't text.
     */
    private static function texts(array $values, array $fields, string $at = 'body'): array
    {
        $texts = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $values)) {
                $texts[$field] = $values[$field] === null ? null : Input::string($values[$field], "{$at}.{$field}");
            }
        }

        return $texts;
    }

    private static function aspect(mixed $value, string $location): float
    {
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            throw new ApiException('The card aspect must be a number.', 422, location: $location);
        }
        $number = (float) $value;
        if ($number < self::ASPECT_MIN || $number > self::ASPECT_MAX) {
            throw new ApiException('The card aspect must be between 0.1 and 100000.', 422, location: $location);
        }

        return $number;
    }
}
