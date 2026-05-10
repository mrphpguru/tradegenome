<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AIServiceProvider extends ServiceProvider
{
    /**
     * AI transport bindings: FastAPI client, LLM providers, prompt registry, etc.
     *
     * Example future bindings:
     *   \App\Domain\AI\Clients\Contracts\FastApiClient::class
     *       => \App\Domain\AI\Clients\Http\HttpFastApiClient::class,
     *   \App\Domain\AI\Providers\Contracts\LlmProvider::class
     *       => \App\Domain\AI\Providers\Anthropic\AnthropicProvider::class,
     */
    public array $bindings = [
        //
    ];

    public array $singletons = [
        //
    ];

    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        //
    }
}
