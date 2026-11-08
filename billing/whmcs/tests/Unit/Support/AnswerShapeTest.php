<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Support\AnswerShape;

/**
 * The comparison the Docker Plesk test (task W23) makes between a real
 * answer of Relical for Plesk and its contract fixture: field names and
 * JSON types, so that a drift in the real extension is caught before the
 * fake Relical for Plesk is trusted.
 */
final class AnswerShapeTest extends TestCase
{
    /** @return array<array-key, mixed> */
    private static function response(string $name): array
    {
        $decoded = json_decode((string) file_get_contents(AnswerShape::FIXTURES . '/' . $name . '.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['response']);

        return $decoded['response'];
    }

    /** @return array<array-key, mixed> the usage fixture's first held archive */
    private static function heldArchive(): array
    {
        $usage = self::response('usage');
        self::assertIsArray($usage['held_archives']);
        self::assertIsArray($usage['held_archives'][0]);

        return $usage['held_archives'][0];
    }

    /**
     * @param array<array-key, mixed> $heldArchive
     * @return array<array-key, mixed> a server-wide usage answer holding that one held archive
     */
    private static function usageHolding(array $heldArchive): array
    {
        $usage = self::response('usage');
        $usage['held_archives'] = [$heldArchive];

        return $usage;
    }

    public function testEveryFixtureMatchesItself(): void
    {
        $shape = AnswerShape::withContractTypes();
        foreach (glob(AnswerShape::FIXTURES . '/*.json') ?: [] as $file) {
            $name = basename($file, '.json');
            self::assertSame(['extra' => [], 'missing' => [], 'types' => []], $shape->compare(self::response($name), self::response($name)), $name);
        }
    }

    public function testAFieldAddedToAHeldArchiveIsExtra(): void
    {
        $held = self::heldArchive();
        $held['held_by'] = 'api';

        $result = AnswerShape::withContractTypes()->compare(self::usageHolding($held), self::response('usage'));

        self::assertSame(['held_archives[].held_by'], $result['extra']);
    }

    public function testAFieldDroppedFromAHeldArchiveIsMissing(): void
    {
        $held = self::heldArchive();
        unset($held['last_subscription'], $held['held_reason']);

        $result = AnswerShape::withContractTypes()->compare(self::usageHolding($held), self::response('usage'));

        self::assertSame(['held_archives[].last_subscription', 'held_archives[].held_reason'], $result['missing']);
    }

    public function testAHeldArchiveIsNotComparedWithAFixtureThatHoldsNone(): void
    {
        $held = self::heldArchive();
        $held['held_by'] = 'api';

        $result = AnswerShape::withContractTypes()->compare(self::usageHolding($held), self::response('usage-subscription'));

        self::assertNotContains('held_archives[].held_by', $result['extra'], 'usage-subscription has no held archive to compare one with');
    }

    public function testAFieldOfAnotherTypeIsReported(): void
    {
        $held = self::heldArchive();
        $held['purge_due'] = 123;

        $result = AnswerShape::withContractTypes()->compare(self::usageHolding($held), self::response('usage'));

        self::assertSame([], $result['extra']);
        self::assertSame([], $result['missing']);
        self::assertSame(['held_archives[].purge_due: int, the contract has string'], $result['types']);
    }

    public function testAMeasuredAtFieldArrivingAsANumberIsReported(): void
    {
        $usage = self::response('usage');
        self::assertIsArray($usage['domains']);
        self::assertIsArray($usage['domains'][0]);
        self::assertIsArray($usage['domains'][0]['archive']);
        $usage['domains'][0]['archive']['stored_bytes_measured_at'] = 1762400472;

        $result = AnswerShape::withContractTypes()->compare($usage, self::response('usage'));

        self::assertSame(['domains[].archive.stored_bytes_measured_at: int, the contract has null|string'], $result['types']);
    }

    public function testANullOnlyFixtureFieldAcceptsOnlyNull(): void
    {
        $shape = new AnswerShape([]);

        self::assertSame(['a.b: string, the contract has null'], $shape->compare(['a' => ['b' => 'x']], ['a' => ['b' => null]])['types']);
        self::assertSame([], $shape->compare(['a' => ['b' => null]], ['a' => ['b' => null]])['types']);
    }

    public function testAFixtureNullAcceptsTheTypeTheContractHasAtThatPathElsewhere(): void
    {
        $shape = new AnswerShape([['a' => ['b' => 'x']]]);

        self::assertSame([], $shape->compare(['a' => ['b' => 'y']], ['a' => ['b' => null]])['types']);
        self::assertSame(['a.b: int, the contract has null|string'], $shape->compare(['a' => ['b' => 5]], ['a' => ['b' => null]])['types']);
    }

    public function testANullWhereTheContractNeverHasOneIsReported(): void
    {
        $shape = new AnswerShape([]);

        self::assertSame(['a: null, the contract has string'], $shape->compare(['a' => null], ['a' => 'x'])['types']);
    }

    public function testAWholeNumberIsAFloatButAFractionIsNotAnInt(): void
    {
        $shape = new AnswerShape([]);

        self::assertSame([], $shape->compare(['a' => 2], ['a' => 2.5])['types'], 'JSON writes 2.0 as 2');
        self::assertSame(['a: float, the contract has int'], $shape->compare(['a' => 2.5], ['a' => 2])['types']);
    }

    public function testAnEmptyArrayIsAnEmptyListOrObject(): void
    {
        $shape = new AnswerShape([]);

        self::assertSame([], $shape->compare(['a' => []], ['a' => ['x']])['types']);
        self::assertSame([], $shape->compare(['a' => ['x']], ['a' => []])['types']);
        self::assertSame([], $shape->compare(['a' => []], ['a' => ['k' => 1]])['types']);
        self::assertSame(['a: list, the contract has object'], $shape->compare(['a' => ['x']], ['a' => ['k' => 1]])['types']);
        self::assertSame(['a: string, the contract has empty'], $shape->compare(['a' => 'x'], ['a' => []])['types']);
    }

    public function testListItemsOfMixedTypesAreEachChecked(): void
    {
        $shape = new AnswerShape([]);

        self::assertSame(['a[]: int, the contract has string'], $shape->compare(['a' => ['x', 1]], ['a' => ['y']])['types']);
    }
}
