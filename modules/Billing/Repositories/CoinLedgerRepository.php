<?php

declare(strict_types=1);

namespace ModulesShoppingComplex\Billing\Repositories;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use ModulesShoppingComplex\Billing\Enums\CoinLedgerTypeEnum;
use ModulesShoppingComplex\Billing\Models\BillableLead;
use ModulesShoppingComplex\Billing\Models\CoinLedgerEntry;
use ModulesShoppingComplex\Billing\Models\CoinPurchase;
use ModulesShoppingComplex\Billing\Support\CoinValuation;
use ModulesShoppingComplex\Shared\Support\ReportPeriods;

class CoinLedgerRepository
{
    private const IN_CHUNK = 1000;

    public function replayBalance(int $vendorId): int
    {
        return (int) CoinLedgerEntry::where('vendor_id', $vendorId)->sum('amount');
    }

    /**
     * Lots that still hold coins, oldest first, paired with what is left in each.
     *
     * @return list<array{0: CoinLedgerEntry, 1: int}>
     */
    public function openLots(int $vendorId): array
    {
        $drawnDown = $this->drawdownPerLot()
            ->where('vendor_id', $vendorId)
            ->pluck('total', 'lot_id');

        return CoinLedgerEntry::query()
            ->where('vendor_id', $vendorId)
            ->whereNull('lot_id')
            ->where('amount', '>', 0)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (CoinLedgerEntry $lot): array => [$lot, $lot->amount - (int) ($drawnDown[$lot->id] ?? 0)])
            ->filter(fn (array $lot): bool => $lot[1] > 0)
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, CoinLedgerEntry>
     */
    public function debitsFor(int $vendorId, Model $reference): Collection
    {
        return $this->forReference($vendorId, $reference, CoinLedgerTypeEnum::DEBIT)
            ->with('lot')
            ->get();
    }

    public function hasCreditFor(int $vendorId, Model $reference): bool
    {
        return $this->forReference($vendorId, $reference, CoinLedgerTypeEnum::CREDIT)->exists();
    }

    /**
     * Streamed rather than materialised: the sweep must not hold every
     * affected vendor in memory.
     *
     * @return LazyCollection<int, int>
     */
    public function vendorsWithExpiredLots(CarbonInterface $asOf): LazyCollection
    {
        return DB::table(CoinLedgerEntry::getTableName().' as lot')
            ->select('lot.vendor_id')
            ->leftJoinSub($this->drawdownPerLot(), 'drawn', 'drawn.lot_id', '=', 'lot.id')
            ->where('lot.expires_at', '<=', $asOf)
            ->where('lot.amount', '>', 0)
            ->whereRaw('lot.amount > COALESCE(drawn.total, 0)')
            ->distinct()
            ->orderBy('lot.vendor_id')
            ->cursor()
            ->map(fn (object $row): int => (int) $row->vendor_id);
    }

    /**
     * Sold coins are revenue only once redeemed; until then they are a liability.
     *
     * Redeemed is gross, with refunds reported alongside rather than netted off,
     * so a refund never reads as a fresh grant and never hides a redemption.
     *
     * @return array{coins_sold: int, coins_granted: int, coins_refunded: int, coins_redeemed: int, coins_expired: int, outstanding_liability: int}
     */
    public function report(CarbonInterface $from, CarbonInterface $to): array
    {
        $sumOf = fn (array $types): int => (int) CoinLedgerEntry::whereIn('type', array_map(fn (CoinLedgerTypeEnum $type) => $type->value, $types))
            ->whereBetween('created_at', [$from, $to])
            ->sum('amount');

        return [
            'coins_sold' => $sumOf([CoinLedgerTypeEnum::PURCHASE]),
            'coins_granted' => $sumOf([CoinLedgerTypeEnum::BONUS, CoinLedgerTypeEnum::PROMO]),
            'coins_refunded' => $sumOf([CoinLedgerTypeEnum::CREDIT]),
            'coins_redeemed' => -$sumOf([CoinLedgerTypeEnum::DEBIT]),
            'coins_expired' => -$sumOf([CoinLedgerTypeEnum::EXPIRY]),
            'outstanding_liability' => (int) CoinLedgerEntry::where('created_at', '<=', $to)->sum('amount'),
        ];
    }

    /**
     * Naira earned by charging vendors for leads, net of refunds, valued by
     * CoinValuation. Refunds count in the period they were made.
     *
     * @return array{revenue: float, leads: int}
     */
    public function leadRevenue(CarbonInterface $from, CarbonInterface $to): array
    {
        return $this->leadRevenueByPeriod(['range' => [$from, $to]])['range'];
    }

    /**
     * One pass over the ledger for any number of periods; rows are summed in
     * the database, so cost tracks lots and refunded leads, not charges.
     *
     * @param  array<string, array{0: CarbonInterface, 1: CarbonInterface}>  $periods
     * @return array<string, array{revenue: float, leads: int}>
     */
    public function leadRevenueByPeriod(array $periods): array
    {
        $debits = $this->leadEntriesByPeriod(CoinLedgerTypeEnum::DEBIT, $periods)
            ->selectRaw('lot_id, -SUM(amount) as coins')
            ->groupBy('period', 'lot_id')
            ->get();

        $credits = $this->leadEntriesByPeriod(CoinLedgerTypeEnum::CREDIT, $periods)
            ->selectRaw('reference_id, SUM(amount) as coins')
            ->groupBy('period', 'reference_id')
            ->get();

        $leads = $this->leadEntriesByPeriod(CoinLedgerTypeEnum::DEBIT, $periods)
            ->selectRaw('COUNT(DISTINCT reference_id) as total')
            ->groupBy('period')
            ->pluck('total', 'period');

        $valuation = $this->valuation(
            $debits->pluck('lot_id')->filter()->map(fn ($id): int => (int) $id)->all(),
            $credits->pluck('reference_id')->map(fn ($id): int => (int) $id)->all(),
        );

        $revenue = array_fill_keys(array_keys($periods), 0.0);

        foreach ($debits as $row) {
            if (isset($revenue[$row->period])) {
                $revenue[$row->period] += (int) $row->coins * $valuation->lotRate((int) $row->lot_id);
            }
        }

        foreach ($credits as $row) {
            if (isset($revenue[$row->period])) {
                $revenue[$row->period] -= (int) $row->coins * $valuation->leadRate((int) $row->reference_id);
            }
        }

        $report = [];

        foreach ($revenue as $key => $total) {
            $report[$key] = ['revenue' => round($total, 2), 'leads' => (int) ($leads[$key] ?? 0)];
        }

        return $report;
    }

    /**
     * @param  array<string, array{0: CarbonInterface, 1: CarbonInterface}>  $periods
     */
    private function leadEntriesByPeriod(CoinLedgerTypeEnum $type, array $periods): QueryBuilder
    {
        [$bucket, $bindings] = ReportPeriods::bucketCase('created_at', $periods);
        [$from, $to] = ReportPeriods::span($periods);

        return DB::table(CoinLedgerEntry::getTableName())
            ->selectRaw("{$bucket} as period", $bindings)
            ->where('type', $type->value)
            ->where('reference_type', (new BillableLead)->getMorphClass())
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to);
    }

    /**
     * Loads every lot and refunded lead the given ones depend on, one level per
     * round trip, so valuing needs no further queries.
     *
     * @param  list<int>  $lotIds
     * @param  list<int>  $leadIds
     */
    private function valuation(array $lotIds, array $leadIds): CoinValuation
    {
        $lots = [];
        $leadDebits = [];

        while (true) {
            $lotIds = array_values(array_diff(array_unique($lotIds), array_keys($lots)));
            $leadIds = array_values(array_diff(array_unique($leadIds), array_keys($leadDebits)));

            if ($lotIds === [] && $leadIds === []) {
                return new CoinValuation($lots, $leadDebits, (float) config('billing.coins.naira_value'));
            }

            $nextLots = [];
            $nextLeads = [];

            foreach (array_chunk($lotIds, self::IN_CHUNK) as $chunk) {
                foreach ($this->lotsWithPrice($chunk) as $lot) {
                    $lots[(int) $lot->id] = [
                        'type' => (string) $lot->type,
                        'reference_id' => $lot->reference_id !== null ? (int) $lot->reference_id : null,
                        'price' => $lot->price !== null ? (int) $lot->price : null,
                        'coins' => $lot->coins !== null ? (int) $lot->coins : null,
                    ];

                    if ($lot->type === CoinLedgerTypeEnum::CREDIT->value && $lot->reference_id !== null) {
                        $nextLeads[] = (int) $lot->reference_id;
                    }
                }
            }

            // Unknown lots stay unvalued (worth nothing) rather than re-queried forever.
            foreach ($lotIds as $id) {
                $lots[$id] ??= ['type' => '', 'reference_id' => null, 'price' => null, 'coins' => null];
            }

            foreach (array_chunk($leadIds, self::IN_CHUNK) as $chunk) {
                foreach ($chunk as $id) {
                    $leadDebits[$id] = [];
                }

                $rows = DB::table(CoinLedgerEntry::getTableName())
                    ->selectRaw('reference_id, lot_id, -SUM(amount) as coins')
                    ->where('type', CoinLedgerTypeEnum::DEBIT->value)
                    ->where('reference_type', (new BillableLead)->getMorphClass())
                    ->whereIn('reference_id', $chunk)
                    ->whereNotNull('lot_id')
                    ->groupBy('reference_id', 'lot_id')
                    ->get();

                foreach ($rows as $row) {
                    $leadDebits[(int) $row->reference_id][(int) $row->lot_id] = (int) $row->coins;
                    $nextLots[] = (int) $row->lot_id;
                }
            }

            $lotIds = $nextLots;
            $leadIds = $nextLeads;
        }
    }

    /**
     * @param  list<int>  $lotIds
     * @return BaseCollection<int, \stdClass>
     */
    private function lotsWithPrice(array $lotIds): BaseCollection
    {
        return DB::table(CoinLedgerEntry::getTableName().' as lot')
            ->leftJoin(CoinPurchase::getTableName().' as purchase', function (JoinClause $join): void {
                $join->on('purchase.id', '=', 'lot.reference_id')
                    ->where('lot.reference_type', (new CoinPurchase)->getMorphClass());
            })
            ->whereIn('lot.id', $lotIds)
            ->get(['lot.id', 'lot.type', 'lot.reference_id', 'purchase.price', 'purchase.coins']);
    }

    /**
     * Coins taken out of each lot, by debits and by expiry alike.
     */
    private function drawdownPerLot(): QueryBuilder
    {
        return DB::table(CoinLedgerEntry::getTableName())
            ->selectRaw('lot_id, -SUM(amount) as total')
            ->whereNotNull('lot_id')
            ->groupBy('lot_id');
    }

    /**
     * @return Builder<CoinLedgerEntry>
     */
    private function forReference(int $vendorId, Model $reference, CoinLedgerTypeEnum $type)
    {
        return CoinLedgerEntry::query()
            ->where('vendor_id', $vendorId)
            ->where('type', $type->value)
            ->where('reference_type', $reference->getMorphClass())
            ->where('reference_id', $reference->getKey());
    }
}
