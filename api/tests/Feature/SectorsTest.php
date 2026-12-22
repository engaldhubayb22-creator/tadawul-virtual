<?php

namespace Tests\Feature;

use App\Services\Sectors;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SectorsTest extends TestCase
{
    use RefreshDatabase;

    public function test_companies_without_a_sector_get_one_and_the_rest_are_left_alone(): void
    {
        $mine = DB::table('sectors')->insertGetId(['name' => 'قطاع الإدارة']);
        $company = fn ($symbol, $sector = null) => DB::table('companies')->insertGetId(['symbol' => $symbol, 'name' => $symbol,
            'shares_outstanding' => 50000000, 'founder_shares' => 39000000, 'ref_price' => 1000, 'sector_id' => $sector]);
        $company('1120');
        $company('2222');
        $company('9510');
        $company('4330');
        $company('2010', $mine);   // set by the admin: stays
        $company('0001');          // not in the list: stays empty

        $this->assertSame(4, Sectors::fill());
        $this->assertSame(0, Sectors::fill());

        $sector = fn ($symbol) => DB::table('companies')->leftJoin('sectors', 'sectors.id', '=', 'companies.sector_id')
            ->where('symbol', $symbol)->value('sectors.name');
        $this->assertSame('المصارف والخدمات المالية', $sector('1120'));
        $this->assertSame('الطاقة والمرافق الخدمية', $sector('2222'));
        $this->assertSame('السوق الموازية (نمو)', $sector('9510'));
        $this->assertSame('الصناديق العقارية المتداولة', $sector('4330'));
        $this->assertSame('قطاع الإدارة', $sector('2010'));
        $this->assertNull($sector('0001'));

        // Adopting the list for everyone moves the hand-set one too.
        $this->assertSame(1, Sectors::fill(null, true));
        $this->assertSame('الصناعات البتروكيماوية', $sector('2010'));
    }

    public function test_the_market_list_carries_the_days_value_and_trade_count(): void
    {
        $id = DB::table('companies')->insertGetId(['symbol' => '1120', 'name' => 'الراجحي',
            'shares_outstanding' => 50000000, 'founder_shares' => 39000000, 'ref_price' => 9500]);
        DB::table('daily_stats')->insert(['company_id' => $id, 'trade_date' => now()->toDateString(), 'prev_close' => 9500,
            'low_limit' => 8550, 'high_limit' => 10450, 'volume' => 300, 'value' => 2850000, 'trades' => 4]);
        DB::table('users')->insert(['name' => 'a', 'alias' => 'a', 'mobile' => 'a', 'password' => 'x', 'role' => 'trader']);

        $data = $this->getJson('/api/v1/market')->assertOk()->json();

        $this->assertSame(2850000, $data['companies'][0]['value']);
        $this->assertSame(4, $data['companies'][0]['trades']);
        $this->assertSame(1, $data['members']);
    }
}
