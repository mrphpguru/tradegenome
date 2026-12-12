<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\Enums\LabCommentStatus;
use App\Domain\PublicLab\Models\LabComment;
use App\Domain\PublicLab\Support\Visitor;
use App\Livewire\Admin\LabComments;
use App\Livewire\PublicLab\Comments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class LabCommentsTest extends TestCase
{
    use LabFixtures, RefreshDatabase;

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

    private function as(?string $visitor = null)
    {
        return Livewire::withCookie(Visitor::COOKIE, $visitor ?? (string) Str::uuid());
    }

    public function test_a_comment_on_a_trade_shows_there_and_under_the_strategy_list_of_trade_comments(): void
    {
        $this->as()->test(Comments::class, ['market' => 'gold', 'strategyId' => 'asiafvg', 'entryMs' => 1760000000000])
            ->set('body', 'The stop was hit by one wick before the move.')->set('name', 'Ravi')->call('post')
            ->assertHasNoErrors()->assertSee('The stop was hit by one wick before the move.')->assertSee('Ravi');
        $this->as()->test(Comments::class, ['market' => 'gold', 'strategyId' => 'asiafvg'])
            ->assertSee('No comments yet')->assertSee('On single trades')->assertSee('/lab/gold/asiafvg/trade/1760000000000');
        $this->get('/lab/gold/asiafvg/trade/1760000000000')->assertOk()->assertSee('Comments on this trade (1)');
        $this->get('/lab/gold/asiafvg')->assertOk()->assertSee('0 on the rules · 1 on single trades');
    }

    public function test_tips_links_invites_and_contact_details_are_refused(): void
    {
        foreach (['Buy now before it runs', 'join my group for entries', 'see t.me/profits', 'call +91 98765 43210', 'take this trade tomorrow'] as $bad) {
            $this->as()->test(Comments::class, ['market' => 'gold', 'strategyId' => 'asiafvg'])->set('body', $bad)->call('post')->assertHasErrors('body');
        }
        $this->as()->test(Comments::class, ['market' => 'gold', 'strategyId' => 'asiafvg'])
            ->set('body', 'I think the stop should sit beyond the wick.')->call('post')->assertHasNoErrors();
        $this->assertSame(1, LabComment::query()->count());
    }

    public function test_helpful_counts_once_and_three_reports_hide_a_comment(): void
    {
        $c = LabComment::query()->create(['strategy_key' => 'asiafvg__gold', 'visitor' => str_repeat('a', 64), 'body' => 'An honest note.', 'status' => LabCommentStatus::Shown]);
        $me = (string) Str::uuid();
        $this->as($me)->test(Comments::class, ['market' => 'gold', 'strategyId' => 'asiafvg'])->call('mark', $c->id, 'helpful')->call('mark', $c->id, 'helpful');
        $this->assertSame(1, $c->refresh()->helpful);
        foreach (range(1, 3) as $_) {
            $this->as()->test(Comments::class, ['market' => 'gold', 'strategyId' => 'asiafvg'])->call('mark', $c->id, 'report');
        }
        $this->assertSame(LabCommentStatus::Hidden, $c->refresh()->status);
        $this->as()->test(Comments::class, ['market' => 'gold', 'strategyId' => 'asiafvg'])->assertDontSee('An honest note.');
    }

    public function test_comments_only_on_a_published_trade(): void
    {
        Livewire::test(Comments::class, ['market' => 'gold', 'strategyId' => 'asiafvg', 'entryMs' => 1760100000000])->assertStatus(404);
    }

    public function test_owner_review_lists_hidden_comments_and_can_show_or_remove_them(): void
    {
        $c = LabComment::query()->create(['strategy_key' => 'asiafvg__gold', 'visitor' => str_repeat('a', 64), 'body' => 'Reported note.', 'status' => LabCommentStatus::Hidden, 'reports' => 3]);
        Livewire::test(LabComments::class)->assertSee('Reported note.')->call('setStatus', $c->id, 'removed');
        $this->assertSame(LabCommentStatus::Removed, $c->refresh()->status);
        $this->get('/admin/system/lab-comments')->assertRedirect();
    }
}
