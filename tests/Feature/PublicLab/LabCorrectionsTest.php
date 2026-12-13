<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\Models\LabCreatorClaim;
use App\Domain\PublicLab\Models\LabRuleFlag;
use App\Domain\PublicLab\Support\Visitor;
use App\Livewire\Admin\LabCorrections;
use App\Livewire\PublicLab\StrategyPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class LabCorrectionsTest extends TestCase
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

    public function test_new_rules_show_the_48_hour_open_review(): void
    {
        Livewire::test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])->assertSee('Open review:')->assertSee('For 38 more hours');
    }

    public function test_an_accepted_flag_is_credited_on_the_version_and_a_kept_one_shows_the_reply(): void
    {
        $a = LabRuleFlag::query()->create(['strategy_key' => 'asiafvg__gold', 'version' => '0.1', 'step' => '1', 'source_says' => 'He says 15 minutes, not 5.', 'credit_name' => 'Arun', 'visitor' => str_repeat('a', 64)]);
        $k = LabRuleFlag::query()->create(['strategy_key' => 'asiafvg__gold', 'version' => '0.1', 'step' => '1', 'source_says' => 'Stop should be wider.', 'visitor' => str_repeat('b', 64)]);
        $owner = User::factory()->create(['is_super_admin' => true]);
        $this->actingAs($owner)->get('/admin/system/lab-corrections')->assertOk()->assertSee('He says 15 minutes, not 5.');

        Livewire::actingAs($owner)->test(LabCorrections::class)->call('answer', $a->id, 'accepted')->assertHasErrors('version.'.$a->id);
        Livewire::actingAs($owner)->test(LabCorrections::class)->set('version.'.$a->id, '0.1')->call('answer', $a->id, 'accepted')->assertHasNoErrors();
        Livewire::actingAs($owner)->test(LabCorrections::class)->set('note.'.$k->id, 'The video shows 1 point past the wick.')->call('answer', $k->id, 'kept');

        Livewire::test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])
            ->assertSee('corrected after a flag by Arun')->assertSee('Correction credited to Meena')
            ->assertSee('Our reply: The video shows 1 point past the wick.');
    }

    public function test_a_creator_claims_a_page_and_only_the_owner_sees_the_email(): void
    {
        Livewire::withCookie(Visitor::COOKIE, (string) Str::uuid())->test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])
            ->set('claimName', 'Gold Trader TV')->set('claimUrl', 'https://youtube.com/@goldtradertv')->set('claimEmail', 'creator@example.test')
            ->call('claim')->assertHasNoErrors()->assertSee('We will check the link and reply by email');
        $this->assertSame(1, LabCreatorClaim::query()->count());
        $this->assertArrayNotHasKey('email', LabCreatorClaim::query()->first()->toArray());

        $owner = User::factory()->create(['is_super_admin' => true]);
        $this->actingAs($owner)->get('/admin/system/lab-corrections')->assertOk()->assertSee('creator@example.test');
        auth()->logout();
        $this->get('/admin/system/lab-corrections')->assertRedirect('/login');
    }
}
