<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\Support\Visitor;
use App\Livewire\PublicLab\FaceOff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class LabFaceOffTest extends TestCase
{
    use LabFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->publishLab();
    }

    protected function tearDown(): void
    {
        $this->tearDownLab();
        parent::tearDown();
    }

    public function test_the_page_lists_open_and_finished_rounds(): void
    {
        $this->get('/lab/face-off')->assertOk()->assertSee('Face-off: pick the winner')->assertSee('January 2099')->assertSee('Picks open')
            ->assertSee('November 2026')->assertSee('Won this round')->assertSee('+3.2R')->assertSee('Pick this one')
            ->assertSee('Not investment advice');
        $this->get('/lab')->assertSee(route('publiclab.faceoff'), false);
    }

    public function test_a_visitor_picks_once_per_pair_and_only_while_picks_are_open(): void
    {
        $me = (string) Str::uuid();
        Livewire::withCookie(Visitor::COOKIE, $me)->test(FaceOff::class)
            ->call('pick', '2099-01-01', 'gold-1', 'b')
            ->call('pick', '2099-01-01', 'gold-1', 'a')
            ->call('pick', '2026-11-01', 'gold-1', 'a')
            ->call('pick', '2099-01-01', 'nope', 'a')
            ->call('pick', '2099-01-01', 'gold-1', 'x')
            ->assertSee('Your pick')->assertSee('picked Asia sweep FVG 5M');

        $this->assertSame(1, DB::table('lab_faceoff_picks')->count());
        $this->assertSame('b', DB::table('lab_faceoff_picks')->value('pick'));
    }

    public function test_points_count_right_picks_in_finished_rounds(): void
    {
        $me = (string) Str::uuid();
        DB::table('lab_faceoff_picks')->insert(['round' => '2026-11-01', 'pair' => 'gold-1', 'visitor' => hash_hmac('sha256', $me, (string) config('app.key')), 'pick' => 'a', 'created_at' => now()]);
        Livewire::withCookie(Visitor::COOKIE, $me)->test(FaceOff::class)->assertSee('Your points: 1 of 1');
    }

    public function test_search_engines_get_a_sitemap_of_lab_pages_and_robots_points_to_it(): void
    {
        $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml')
            ->assertSee(route('publiclab.faceoff'), false)->assertSee(route('publiclab.strategy', ['market' => 'gold', 'id' => 'asiafvg']), false)
            ->assertSee(route('publiclab.learn', ['slug' => 'fvg']), false)->assertDontSee('/admin', false);
        $this->get('/robots.txt')->assertOk()->assertSee('Sitemap: '.url('/sitemap.xml'))->assertSee('Disallow: /admin/');
        config(['public_lab.site_only' => true]);
        $this->get('/sitemap.xml')->assertOk();
        $this->get('/robots.txt')->assertOk();
    }
}
