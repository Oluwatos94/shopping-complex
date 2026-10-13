<?php

declare(strict_types=1);

namespace ModulesShoppingComplex\Shared\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

final class ReportPeriods
{
    public static function timezone(): string
    {
        return (string) config('app.report_timezone');
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone())->startOfDay();
    }

    public static function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d', $date, self::timezone())->startOfDay();
    }

    /**
     * Query bindings are not timezone-converted, so bounds must be written in
     * the timezone the columns were stored in.
     */
    public static function forStorage(CarbonInterface $moment): string
    {
        return CarbonImmutable::instance($moment)
            ->setTimezone((string) config('app.timezone'))
            ->format('Y-m-d H:i:s');
    }

    /**
     * Labels each row with the key of the period $column falls in, or NULL.
     * Portable across drivers, unlike SQL timezone functions.
     *
     * @param  array<string, array{0: CarbonInterface, 1: CarbonInterface}>  $periods
     * @return array{0: string, 1: list<string>}
     */
    public static function bucketCase(string $column, array $periods): array
    {
        if ($periods === []) {
            throw new InvalidArgumentException('At least one period is required.');
        }

        $sql = 'CASE';
        $bindings = [];

        foreach ($periods as $key => [$from, $to]) {
            $sql .= " WHEN {$column} >= ? AND {$column} < ? THEN ?";
            array_push($bindings, self::forStorage($from), self::forStorage($to), (string) $key);
        }

        return [$sql.' END', $bindings];
    }

    /**
     * Storage-timezone bounds covering every period, for an indexable WHERE.
     *
     * @param  array<string, array{0: CarbonInterface, 1: CarbonInterface}>  $periods
     * @return array{0: string, 1: string}
     */
    public static function span(array $periods): array
    {
        $starts = array_map(fn (array $period): string => self::forStorage($period[0]), $periods);
        $ends = array_map(fn (array $period): string => self::forStorage($period[1]), $periods);

        return [min($starts), max($ends)];
    }
}
