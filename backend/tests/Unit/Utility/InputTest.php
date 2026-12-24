<?php

declare(strict_types=1);

namespace Tarot\Tests\Unit\Utility;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tarot\Exception\ApiException;
use Tarot\Utility\Input;

/**
 * Locks in the coercion rules for untrusted request input: the stringy-boolean
 * handling and the trimmed text fields whose length limit refuses, never cuts.
 */
#[CoversClass(Input::class)]
final class InputTest extends TestCase
{
    /**
     * @return array<string,array{mixed,bool}>
     */
    public static function boolCases(): array
    {
        return [
            'true bool'      => [true, true],
            'false bool'     => [false, false],
            'string true'    => ['true', true],
            'string false'   => ['false', false],
        ];
    }

    #[DataProvider('boolCases')]
    public function testAFlagIsABooleanOrItsNameAsAFormSendsIt(mixed $value, bool $expected): void
    {
        self::assertSame($expected, Input::bool($value, 'body.usable'));
    }

    public function testAMissingFlagUsesTheDefault(): void
    {
        self::assertFalse(Input::bool(null, 'body.usable'));
        self::assertTrue(Input::bool(null, 'body.usable', true));
    }

    /**
     * @return iterable<string,array{mixed}>
     */
    public static function notAFlag(): iterable
    {
        yield 'a number' => [1];
        yield 'a digit' => ['0'];
        yield 'another word' => ['on'];
        yield 'blank' => [''];
        yield 'a list' => [[true]];
    }

    #[DataProvider('notAFlag')]
    public function testAnyOtherFlagIsRefusedNotReadAsOnOrOff(mixed $value): void
    {
        $this->expectExceptionObject(new ApiException('usable must be true or false.', location: 'body.usable'));
        Input::bool($value, 'body.usable');
    }

    public function testTextIsTrimmedAndNoneIsBlank(): void
    {
        self::assertSame('hello', Input::text('  hello  ', 100, 'body.name'));
        self::assertSame('', Input::text(null, 100, 'body.name'));
        self::assertSame(' as it is ', Input::string(' as it is ', 'body.name'));
        self::assertSame('', Input::string(null, 'body.name'));
    }

    /**
     * @return iterable<string,array{mixed}>
     */
    public static function notText(): iterable
    {
        yield 'a number' => [42];
        yield 'a boolean' => [true];
        yield 'a list' => [['not', 'text']];
    }

    #[DataProvider('notText')]
    public function testAnythingButTextIsRefusedNotSavedAsText(mixed $value): void
    {
        $this->expectExceptionObject(new ApiException('name must be text.', location: 'body.name'));
        Input::text($value, 100, 'body.name');
    }

    public function testAnIdIsANumberOrItsDigitsAndZeroForAnythingElse(): void
    {
        self::assertSame(7, Input::id(7));
        self::assertSame(7, Input::id('7'));
        foreach ([null, '', '7 cards', 7.5, true, [7]] as $value) {
            self::assertSame(0, Input::id($value));
        }
    }

    public function testAWholeNumberInRangeComesAsANumberOrItsDigits(): void
    {
        self::assertSame(1, Input::int(1, 1, 200, 'body.total_cards', 'Total cards'));
        self::assertSame(200, Input::int('200', 1, 200, 'body.total_cards', 'Total cards'));
        self::assertSame(7, Input::int(7.0, 1, 200, 'body.total_cards', 'Total cards'));
    }

    /**
     * @return iterable<string,array{mixed}>
     */
    public static function notInRange(): iterable
    {
        yield 'below' => [0];
        yield 'above' => [201];
        yield 'a fraction' => [1.5];
        yield 'a word' => ['ten'];
        yield 'a number and a word' => ['10 cards'];
        yield 'nothing' => [null];
        yield 'blank' => [''];
        yield 'a boolean' => [true];
        yield 'a list' => [[1]];
    }

    #[DataProvider('notInRange')]
    public function testAnythingElseIsRefusedNotMovedIntoRange(mixed $value): void
    {
        try {
            Input::int($value, 1, 200, 'body.total_cards', 'Total cards');
            self::fail('Not refused: ' . var_export($value, true));
        } catch (ApiException $e) {
            self::assertSame('Total cards must be a whole number from 1 to 200.', $e->getMessage());
            self::assertSame([422, 'body.total_cards'], [$e->getStatusCode(), $e->getLocation()]);
        }
    }

    public function testANumberWithNoUpperLimitSaysOnlyTheLowerOne(): void
    {
        self::assertSame(-90, Input::int(-90, PHP_INT_MIN, PHP_INT_MAX, 'body.rotation', 'rotation'));

        $this->expectExceptionObject(new ApiException('Deck system must be a whole number of 1 or more.'));

        Input::int(0, 1, PHP_INT_MAX, 'body.deck_system_id', 'Deck system');
    }

    public function testTextUpToTheLimitIsKept(): void
    {
        // Counted in characters, not bytes.
        self::assertSame('héllo', Input::text('héllo', 5, 'body.name'));
        self::assertSame('abcde', Input::text('  abcde  ', 5, 'body.name'), 'trimmed before it is measured');
    }

    public function testTextOverTheLimitIsRefusedNotCut(): void
    {
        try {
            Input::text('héllo wörld', 5, 'body.reading_name');
            self::fail('A value over the limit was accepted.');
        } catch (ApiException $e) {
            self::assertSame(422, $e->getStatusCode());
            self::assertSame('body.reading_name', $e->getLocation());
            self::assertSame('reading_name can be at most 5 characters.', $e->getMessage());
        }
    }

    public function testTextCanSkipTrim(): void
    {
        self::assertSame('  hi  ', Input::text('  hi  ', 100, 'body.notes', trim: false));
    }

    public function testNullableTextReturnsNullWhenEmptyAfterTrim(): void
    {
        self::assertNull(Input::nullableText('   ', 100, 'body.name'));
        self::assertNull(Input::nullableText(null, 100, 'body.name'));
        self::assertNull(Input::nullableText('', 100, 'body.name'));
    }

    public function testNullableTextPreservesUntrimmedValueWhenTrimDisabled(): void
    {
        // Whitespace-only is still null, but a real value keeps its inner spacing.
        self::assertNull(Input::nullableText('   ', 100, 'body.notes', trim: false));
        self::assertSame(' keep me ', Input::nullableText(' keep me ', 100, 'body.notes', trim: false));
    }
}
