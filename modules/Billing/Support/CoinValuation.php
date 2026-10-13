<?php

declare(strict_types=1);

namespace ModulesShoppingComplex\Billing\Support;

use ModulesShoppingComplex\Billing\Enums\CoinLedgerTypeEnum;

/**
 * Naira per coin, worked out from a ledger graph loaded up front. A coin is
 * worth what was paid for it: pack price over pack coins (the ₦50 unit of
 * account, or $paidCoinValue when no pack is linked), nothing for bonus or
 * promo coins, and a refunded coin keeps the value of the charge it reversed.
 */
final class CoinValuation
{
    /** @var array<int, float> */
    private array $lotRates = [];

    /** @var array<int, float> */
    private array $leadRates = [];

    /**
     * @param  array<int, array{type: string, reference_id: int|null, price: int|null, coins: int|null}>  $lots
     * @param  array<int, array<int, int>>  $leadDebits  lead id => [lot id => coins drawn]
     */
    public function __construct(
        private readonly array $lots,
        private readonly array $leadDebits,
        private readonly float $paidCoinValue,
    ) {}

    public function lotRate(int $lotId): float
    {
        if (array_key_exists($lotId, $this->lotRates)) {
            return $this->lotRates[$lotId];
        }

        $lot = $this->lots[$lotId] ?? null;

        return $this->lotRates[$lotId] = match ($lot['type'] ?? null) {
            CoinLedgerTypeEnum::PURCHASE->value => ($lot['coins'] ?? 0) > 0 ? (int) $lot['price'] / $lot['coins'] : $this->paidCoinValue,
            CoinLedgerTypeEnum::CREDIT->value => $this->leadRate((int) $lot['reference_id']),
            default => 0.0,
        };
    }

    /**
     * Average naira per coin a lead was charged at.
     */
    public function leadRate(int $leadId): float
    {
        if (array_key_exists($leadId, $this->leadRates)) {
            return $this->leadRates[$leadId];
        }

        // Seeded before recursing so a lead re-charged from its own refund cannot loop.
        $this->leadRates[$leadId] = 0.0;

        $coins = 0;
        $value = 0.0;

        foreach ($this->leadDebits[$leadId] ?? [] as $lotId => $drawn) {
            $coins += $drawn;
            $value += $drawn * $this->lotRate($lotId);
        }

        return $this->leadRates[$leadId] = $coins > 0 ? $value / $coins : 0.0;
    }
}
