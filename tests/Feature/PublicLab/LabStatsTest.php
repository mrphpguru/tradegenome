<?php

namespace Tests\Feature\PublicLab;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LabStatsTest extends TestCase
{
    use LabFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->publishLab();
    }

    protected function tearDown(): void
    {
        $this->tearDownLab();
        parent::tearDown();
    }

    public function test_views_visitors_previews_and_shares_are_counted_without_robots(): void
    {
        $browser = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) Mobile Safari'];
        $this->withHeaders($browser)->get('/lab')->assertOk();
        $this->withHeaders($browser)->get('/lab/gold/asiafvg')->assertOk();
        $this->withHeaders($browser)->get('/lab/gold/asiafvg')->assertOk();
        $this->withHeaders(['User-Agent' => 'WhatsApp/2.23'])->get('/lab/gold/asiafvg')->assertOk();
        $this->withHeaders(['User-Agent' => 'Googlebot/2.1'])->get('/lab/gold/asiafvg')->assertOk();
        $this->post('/lab/count', ['m' => 'share_whatsapp', 's' => 'asiafvg__gold'])->assertNoContent();
        $this->post('/lab/count', ['m' => 'drop_table', 's' => 'x'])->assertNoContent();

        $n = fn ($m, $s) => (int) DB::table('lab_daily_stats')->where(['metric' => $m, 'subject' => $s])->sum('count');
        $this->assertSame(2, $n('view', 'asiafvg__gold'));
        $this->assertSame(1, $n('view', 'home'));
        $this->assertSame(1, $n('preview', 'asiafvg__gold'));
        $this->assertSame(1, $n('share_whatsapp', 'asiafvg__gold'));
        $this->assertSame(0, DB::table('lab_daily_stats')->where('metric', 'drop_table')->count());
        $this->assertGreaterThanOrEqual(1, DB::table('lab_daily_visitors')->count());
    }

    public function test_the_owner_sees_the_stats_and_visitors_do_not(): void
    {
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0'])->get('/lab/gold/asiafvg');
        $owner = User::factory()->create(['is_super_admin' => true]);
        $this->actingAs($owner)->get('/admin/system/lab-stats')->assertOk()->assertSee('Lab stats')->assertSee('Asia sweep FVG 5M')->assertSee('Page views');
        auth()->logout();
        $this->get('/admin/system/lab-stats')->assertRedirect('/login');
    }
}
