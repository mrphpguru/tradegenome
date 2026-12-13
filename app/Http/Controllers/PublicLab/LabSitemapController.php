<?php

namespace App\Http\Controllers\PublicLab;

use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use Illuminate\Http\Response;

/** The public lab's sitemap for search engines (doc 111 §10.21): the lab's own pages only, absolute on APP_URL. */
final class LabSitemapController
{
    public function __invoke(LabSnapshotRepository $snapshots): Response
    {
        $urls = [route('publiclab.home'), route('publiclab.faceoff'), route('publiclab.learn.index')];
        foreach ($snapshots->strategies() as $s) {
            $urls[] = route('publiclab.strategy', ['market' => $s->market, 'id' => $s->id]);
        }
        foreach ($snapshots->concepts() as $c) {
            $urls[] = route('publiclab.learn', ['slug' => $c['slug']]);
        }
        foreach (['privacy', 'terms', 'contact'] as $page) {
            $urls[] = route('publiclab.info', ['page' => $page]);
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .implode('', array_map(fn ($u) => '<url><loc>'.e($u).'</loc></url>', array_unique($urls))).'</urlset>';

        return response($xml, 200, ['Content-Type' => 'application/xml', 'Cache-Control' => 'public, max-age=3600']);
    }
}
