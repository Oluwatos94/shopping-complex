<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use ModulesShoppingComplex\Analytics\Enums\ViewSourceEnum;
use ModulesShoppingComplex\Analytics\Services\GrowthAnalyticsService;
use ModulesShoppingComplex\Billing\Enums\BillableLeadStateEnum;
use ModulesShoppingComplex\Billing\Enums\CoinLedgerTypeEnum;
use ModulesShoppingComplex\Billing\Enums\CoinPurchaseStatusEnum;
use ModulesShoppingComplex\Billing\Models\BillableLead;
use ModulesShoppingComplex\Billing\Models\CoinPurchase;
use ModulesShoppingComplex\Billing\Repositories\CoinLedgerRepository;
use ModulesShoppingComplex\Billing\Services\CoinWalletService;
use ModulesShoppingComplex\Identity\Models\User;
use Tests\TestCase;

class LeadRevenueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.coins.expiry_months' => 12]);
    }

    private function wallet(): CoinWalletService
    {
        return app(CoinWalletService::class);
    }

    private function vendor(): User
    {
        return User::factory()->create(['role' => 'vendor']);
    }

    private function buyPack(User $vendor, int $price, int $coins, int $bonus = 0): void
    {
        $purchase = CoinPurchase::create([
            'vendor_id' => $vendor->id,
            'pack' => 'test',
            'price' => $price,
            'coins' => $coins,
            'bonus_coins' => $bonus,
            'reference' => 'ref_'.uniqid(),
            'status' => CoinPurchaseStatusEnum::COMPLETED,
            'paid_at' => now(),
        ]);

        $this->wallet()->credit($vendor, CoinLedgerTypeEnum::PURCHASE, $coins, $purchase);

        if ($bonus > 0) {
            $this->wallet()->credit($vendor, CoinLedgerTypeEnum::BONUS, $bonus, $purchase);
        }
    }

    private function chargeLead(User $vendor, int $coins): BillableLead
    {
        $lead = BillableLead::create([
            'vendor_id' => $vendor->id,
            'buyer_identity' => 'buyer_'.uniqid(),
            'channel' => ViewSourceEnum::WHATSAPP,
            'coins_charged' => $coins,
            'state' => BillableLeadStateEnum::CHARGED,
            'window_start' => now(),
            'repeat_count' => 0,
            'last_click_at' => now(),
        ]);

        $this->wallet()->debit($vendor, $coins, $lead);

        return $lead;
    }

    /**
     * @return array{revenue: float, leads: int}
     */
    private function report(): array
    {
        return app(CoinLedgerRepository::class)->leadRevenue(now()->startOfMonth(), now()->addDay()->startOfDay());
    }

    public function test_paid_coins_are_valued_at_pack_price_per_coin(): void
    {
        $vendor = $this->vendor();
        $this->buyPack($vendor, price: 5000, coins: 100, bonus: 20);

        $this->chargeLead($vendor, 10);
        $this->chargeLead($vendor, 5);

        $this->assertSame(['revenue' => 750.0, 'leads' => 2], $this->report());
    }

    public function test_bonus_and_promo_coins_earn_nothing(): void
    {
        $vendor = $this->vendor();
        $this->buyPack($vendor, price: 500, coins: 10, bonus: 10);
        $this->wallet()->credit($this->vendor(), CoinLedgerTypeEnum::PROMO, 50);

        // 10 paid coins then 5 bonus coins.
        $this->chargeLead($vendor, 15);

        $this->assertSame(['revenue' => 500.0, 'leads' => 1], $this->report());
    }

    public function test_refunds_are_netted_off_and_respent_coins_keep_their_value(): void
    {
        $vendor = $this->vendor();
        $this->buyPack($vendor, price: 500, coins: 10);

        $lead = $this->chargeLead($vendor, 10);
        $this->wallet()->refund($vendor, $lead);

        $this->assertSame(0.0, $this->report()['revenue']);

        $this->chargeLead($vendor, 10);

        $this->assertSame(['revenue' => 500.0, 'leads' => 2], $this->report());
    }

    public function test_charges_outside_the_period_are_ignored(): void
    {
        $vendor = $this->vendor();
        $this->buyPack($vendor, price: 5000, coins: 100);

        $this->travelTo(now()->startOfMonth()->subDay());
        $this->chargeLead($vendor, 10);
        $this->travelBack();

        $this->assertSame(['revenue' => 0.0, 'leads' => 0], $this->report());
    }

    public function test_dashboard_defaults_to_the_month_so_far(): void
    {
        $this->travelTo('2026-10-15 12:00:00');
        $vendor = $this->vendor();

        $this->travelTo('2026-09-20 12:00:00');
        $this->buyPack($vendor, price: 5000, coins: 100);
        $this->chargeLead($vendor, 10);

        $this->travelTo('2026-10-15 12:00:00');
        $this->buyPack($vendor, price: 500, coins: 10);
        $this->chargeLead($vendor, 20);

        $this->actingAs($this->admin())
            ->getJson('/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('period', ['from' => '2026-10-01', 'to' => '2026-10-15'])
            ->assertJsonPath('botStats.pack_revenue', 500)
            ->assertJsonPath('botStats.lead_revenue', 1000)
            ->assertJsonPath('botStats.leads_charged', 1);
    }

    public function test_dashboard_revenue_can_be_filtered_to_a_previous_month(): void
    {
        $this->travelTo('2026-09-15 12:00:00');
        $vendor = $this->vendor();
        $this->buyPack($vendor, price: 5000, coins: 100);

        // 23:30 on 30 Sep in Lagos.
        $this->travelTo('2026-09-30 22:30:00');
        $this->chargeLead($vendor, 10);

        // 00:30 on 1 Oct in Lagos, still 30 Sep in UTC.
        $this->travelTo('2026-09-30 23:30:00');
        $this->chargeLead($vendor, 5);

        $this->travelTo('2026-10-15 12:00:00');

        $this->actingAs($this->admin())
            ->getJson('/admin/dashboard?from=2026-09-01&to=2026-09-30')
            ->assertOk()
            ->assertJsonPath('period', ['from' => '2026-09-01', 'to' => '2026-09-30'])
            ->assertJsonPath('botStats.pack_revenue', 5000)
            ->assertJsonPath('botStats.lead_revenue', 500)
            ->assertJsonPath('botStats.leads_charged', 1);

        $this->actingAs($this->admin())
            ->getJson('/admin/dashboard?from=2026-10-01&to=2026-10-01')
            ->assertOk()
            ->assertJsonPath('botStats.lead_revenue', 250)
            ->assertJsonPath('botStats.leads_charged', 1);
    }

    public function test_pack_revenue_follows_the_lagos_calendar_day(): void
    {
        $vendor = $this->vendor();

        // 00:30 on 1 Oct in Lagos, still 30 Sep in UTC.
        $this->travelTo('2026-09-30 23:30:00');
        $this->buyPack($vendor, price: 3500, coins: 70);

        $this->travelTo('2026-10-15 12:00:00');

        $this->actingAs($this->admin())
            ->getJson('/admin/dashboard?from=2026-09-01&to=2026-09-30')
            ->assertJsonPath('botStats.pack_revenue', 0);

        $this->actingAs($this->admin())
            ->getJson('/admin/dashboard')
            ->assertJsonPath('botStats.pack_revenue', 3500);
    }

    public function test_dashboard_rejects_an_end_date_before_the_start(): void
    {
        $this->actingAs($this->admin())
            ->getJson('/admin/dashboard?from=2026-09-30&to=2026-09-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');
    }

    public function test_dashboard_requires_both_ends_of_the_range(): void
    {
        $this->actingAs($this->admin())
            ->getJson('/admin/dashboard?to=2020-01-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('from');

        $this->actingAs($this->admin())
            ->getJson('/admin/dashboard?from=2026-09-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');
    }

    public function test_dashboard_range_is_bounded(): void
    {
        $this->travelTo('2026-10-15 12:00:00');

        $this->actingAs($this->admin())
            ->getJson('/admin/dashboard?from=0001-01-01&to=9999-12-31')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['from', 'to']);

        // Already 16 Oct in Lagos.
        $this->travelTo('2026-10-15 23:30:00');

        $this->actingAs($this->admin())
            ->getJson('/admin/dashboard?from=2026-10-01&to=2026-10-16')
            ->assertOk()
            ->assertJsonPath('today', '2026-10-16');
    }

    public function test_query_count_does_not_grow_with_refunded_leads(): void
    {
        $vendor = $this->vendor();
        $this->buyPack($vendor, price: 50000, coins: 1000);

        $queriesFor = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->report();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $lead = $this->chargeLead($vendor, 10);
        $this->wallet()->refund($vendor, $lead);
        $this->chargeLead($vendor, 10);
        $baseline = $queriesFor();

        foreach (range(1, 30) as $i) {
            $lead = $this->chargeLead($vendor, 10);
            $this->wallet()->refund($vendor, $lead);
            $this->chargeLead($vendor, 10);
        }

        $this->assertSame($baseline, $queriesFor());
        $this->assertSame(['revenue' => 15500.0, 'leads' => 62], $this->report());
    }

    public function test_coins_refunded_twice_keep_their_original_value(): void
    {
        $vendor = $this->vendor();
        $this->buyPack($vendor, price: 500, coins: 10);

        $first = $this->chargeLead($vendor, 10);
        $this->wallet()->refund($vendor, $first);
        $second = $this->chargeLead($vendor, 10);
        $this->wallet()->refund($vendor, $second);
        $this->chargeLead($vendor, 10);

        $this->assertSame(['revenue' => 500.0, 'leads' => 3], $this->report());
    }

    public function test_paid_coins_without_a_linked_pack_use_the_coin_value(): void
    {
        $vendor = $this->vendor();
        $this->wallet()->credit($vendor, CoinLedgerTypeEnum::PURCHASE, 100);

        $this->chargeLead($vendor, 10);

        $this->assertSame(['revenue' => 500.0, 'leads' => 1], $this->report());
    }

    public function test_growth_series_tracks_pack_and_lead_revenue_per_period(): void
    {
        $this->travelTo('2026-09-10 12:00:00');
        $vendor = $this->vendor();
        $this->buyPack($vendor, price: 5000, coins: 100);
        $this->chargeLead($vendor, 10);

        $this->travelTo('2026-10-15 12:00:00');
        $this->chargeLead($vendor, 30);

        Cache::forget('admin:growth:month');
        $series = collect(app(GrowthAnalyticsService::class)->getGrowthMetrics('month')['series'])->keyBy('key');

        $this->assertSame(5000, $series['2026-09-01']['pack_revenue']);
        $this->assertSame(500.0, $series['2026-09-01']['lead_revenue']);
        $this->assertSame(0, $series['2026-10-01']['pack_revenue']);
        $this->assertSame(1500.0, $series['2026-10-01']['lead_revenue']);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }
}
