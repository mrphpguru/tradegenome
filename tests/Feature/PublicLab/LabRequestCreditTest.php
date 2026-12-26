<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\Models\LabTestRequest;
use App\Domain\PublicLab\Support\Visitor;
use App\Livewire\Admin\LabRequests;
use App\Livewire\PublicLab\LabHome;
use App\Livewire\PublicLab\StrategyPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class LabRequestCreditTest extends TestCase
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

    public function test_a_request_shows_its_place_in_the_line_and_is_marked_as_yours(): void
    {
        LabTestRequest::query()->create(['url' => 'https://youtube.com/watch?v=aaa', 'visitor' => str_repeat('a', 64), 'votes' => 5]);
        $me = (string) Str::uuid();
        Livewire::withCookie(Visitor::COOKIE, $me)->test(LabHome::class)
            ->set('requestUrl', 'https://youtube.com/watch?v=bbb')->call('requestTest')
            ->assertSee('Added to the queue with your vote. It is #2 in the line.')
            ->assertSee('yours, #2 in the line');
    }

    public function test_the_owner_marks_a_request_tested_and_the_page_credits_the_askers(): void
    {
        $r = LabTestRequest::query()->create(['url' => 'https://youtube.com/watch?v=ccc', 'visitor' => str_repeat('b', 64), 'votes' => 214, 'credit_name' => 'Ravi']);
        $owner = User::factory()->create(['is_super_admin' => true]);
        $this->actingAs($owner)->get('/admin/system/lab-requests?view=requests')->assertOk()->assertSee('youtube.com/watch?v=ccc');

        Livewire::actingAs($owner)->test(LabRequests::class)->call('setStatus', $r->id, 'tested')->assertHasErrors('link.'.$r->id);
        Livewire::actingAs($owner)->test(LabRequests::class)->set('link.'.$r->id, 'asiafvg__gold')->call('setStatus', $r->id, 'tested')->assertHasNoErrors();
        $this->assertSame('asiafvg__gold', $r->fresh()->strategy_key);

        Livewire::test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])->assertSee('Tested because 214 of you asked')->assertSee('first asked by Ravi');
        Livewire::test(LabHome::class)->assertSee('Tested because you asked')->assertSee('tested because 214 of you asked');
        auth()->logout();
        $this->get('/admin/system/lab-requests')->assertRedirect('/login');
    }
}
