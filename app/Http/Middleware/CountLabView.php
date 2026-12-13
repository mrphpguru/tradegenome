<?php

namespace App\Http\Middleware;

use App\Domain\PublicLab\Support\LabCounter;
use App\Domain\PublicLab\Support\Visitor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Counts a lab page view for the owner's stats (doc 111 §10.15). Link-preview fetches (WhatsApp, X…) count as previews,
 * other robots not at all. A counting error never breaks the page.
 */
class CountLabView
{
    private const PREVIEW = '~WhatsApp|Twitterbot|facebookexternalhit|TelegramBot|Slackbot|LinkedInBot|Discordbot|redditbot~i';

    private const ROBOT = '~bot|crawl|spider|slurp|preview|headless|curl|wget|python|java/|go-http|httpclient|monitor|uptime~i';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($request->isMethod('GET') && $response->getStatusCode() === 200 && ! $request->header('X-Livewire')) {
            try {
                $this->count($request);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $response;
    }

    private function count(Request $request): void
    {
        $agent = (string) $request->userAgent();
        $route = $request->route();
        $subject = match ($route?->getName()) {
            'publiclab.home' => 'home',
            'publiclab.strategy', 'publiclab.pictures', 'publiclab.trade' => $route->parameter('id').'__'.$route->parameter('market'),
            'publiclab.learn' => 'learn:'.$route->parameter('slug'),
            'publiclab.faceoff' => 'faceoff',
            'publiclab.session' => 'session:'.$route->parameter('id').'__'.$route->parameter('market'),
            'publiclab.info' => 'about:'.$route->parameter('page'),
            default => null,
        };
        if ($subject === null) {
            return;
        }
        if (preg_match(self::PREVIEW, $agent)) {
            LabCounter::hit('preview', $subject);

            return;
        }
        if ($agent === '' || preg_match(self::ROBOT, $agent)) {
            return;
        }
        LabCounter::hit('view', $subject);
        $source = strtolower((string) $request->query('utm_source'));
        if (isset(LabCounter::SOURCES[$source])) {
            LabCounter::hit('from_'.$source, $subject);
        }
        if ($route->getName() === 'publiclab.trade' && $request->boolean('challenge')) {
            LabCounter::hit('challenge_view', $subject);
        }
        LabCounter::visitor(Visitor::id($request));
    }
}
