<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\Support\Visitor;
use App\Livewire\PublicLab\StrategyPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Education only (doc 111 §6): no page of the public lab may say a word that reads as advice, a promise or a judgement.
 * The list is config/public_lab.json (shared with Sentinel's guard) plus the project's descriptive-language words
 * (CLAUDE.md). Do not weaken it to pass; change the wording.
 */
class LabWordsTest extends TestCase
{
    use LabFixtures;
    use RefreshDatabase;

    private const PROJECT_WORDS = ['because', 'causes', 'tend', 'habit', 'aggressive', 'disciplined', 'bad'];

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

    private function visibleText(string $html): string
    {
        $html = preg_replace('~<(script|style)\b.*?</\1>~is', ' ', $html);
        $html = preg_replace('~<[^>]+>~', ' ', $html);

        return mb_strtolower(html_entity_decode($html));
    }

    private function assertClean(string $html, string $where): void
    {
        $text = $this->visibleText($html);
        foreach (array_merge(config('public_lab.forbidden_words'), self::PROJECT_WORDS) as $word) {
            $this->assertDoesNotMatchRegularExpression('/\b'.preg_quote(mb_strtolower($word), '/').'\b/u', $text, "“{$word}” on {$where}");
        }
    }

    public function test_every_public_page_uses_descriptive_words_only(): void
    {
        $this->assertClean($this->get('/lab')->getContent(), '/lab');
        $this->assertClean($this->get('/lab?open=queue')->getContent(), '/lab queue');
        $this->assertClean($this->get('/lab/nifty/orb')->getContent(), '/lab/nifty/orb');
        $this->assertClean($this->get('/lab/learn')->getContent(), '/lab/learn');
        $this->assertClean($this->get('/lab/face-off')->getContent(), '/lab/face-off');
        $this->assertClean($this->get('/lab/gold/asiafvg/session')->getContent(), '/lab/gold/asiafvg/session');
        $this->assertClean($this->get('/lab/learn/fvg')->getContent(), '/lab/learn/fvg');
        foreach (['privacy', 'terms', 'contact'] as $page) {
            $this->assertClean($this->get('/lab/about/'.$page)->getContent(), '/lab/about/'.$page);
        }

        $me = (string) Str::uuid();
        Livewire::withCookie(Visitor::COOKIE, $me)->test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])->call('guess', true);
        $this->assertClean(Livewire::withCookie(Visitor::COOKIE, $me)->test(StrategyPage::class, ['market' => 'gold', 'id' => 'asiafvg'])->html(), 'gold page after a guess');
    }

    public function test_every_page_carries_the_disclaimer_and_its_delay_tag(): void
    {
        foreach (['/lab', '/lab/gold/asiafvg', '/lab/nifty/orb'] as $url) {
            $this->get($url)->assertSee('Not investment advice')->assertSee('Education only');
        }
        $this->get('/lab/gold/asiafvg')->assertSee('shown 1 day late');
        $this->get('/lab/nifty/orb')->assertSee('shown 30+ days late')->assertSee(config('public_lab.rule_link'), false);
    }
}
