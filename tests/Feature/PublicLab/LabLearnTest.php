<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\Support\Visitor;
use App\Livewire\PublicLab\LearnPage;
use App\Livewire\PublicLab\StrategyPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class LabLearnTest extends TestCase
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

    public function test_lessons_list_open_and_serve_only_their_own_pictures(): void
    {
        $this->get('/lab/learn')->assertOk()->assertSee('Fair value gap (FVG)')->assertSee('Liquidity sweep');
        $this->get('/lab/learn/fvg')->assertOk()->assertSee('How a rule uses it')->assertSee('The gap after the sweep')
            ->assertSee('/lab/gold/asiafvg/trade/1764900000000', false)->assertSee('Asia sweep FVG 5M');
        $this->get('/lab/learn/fvg/1-light.webp')->assertOk();
        $this->get('/lab/learn/fvg/secret.webp')->assertNotFound();
        $this->get('/lab/learn/liquidity-sweep')->assertNotFound();
        $this->get('/lab/learn/nope')->assertNotFound();
    }

    public function test_the_quiz_keeps_the_first_answer_and_shows_the_crowd(): void
    {
        $c = Livewire::withCookie(Visitor::COOKIE, (string) Str::uuid())->test(LearnPage::class, ['slug' => 'fvg']);
        $c->call('pick', 0, 1)->assertSee('Right.')->assertSee('The first and third candle frame the gap.')->assertSee('100 % of 1 got this right.');
        $c->call('pick', 0, 0)->assertSee('Right.');
        $c->call('pick', 1, 0)->assertSee('Not quite.')->assertSee('Your score: 1 of 2.');
        $c->call('pick', 9, 0);
        $this->assertSame(2, DB::table('lab_quiz_answers')->count());
        $this->assertSame(1, DB::table('lab_quiz_answers')->where('correct', true)->count());
    }

    public function test_a_strategy_links_the_lessons_it_uses(): void
    {
        Livewire::test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])->assertSee('📚 Learn:')->assertSee('/lab/learn/fvg', false);
    }
}
