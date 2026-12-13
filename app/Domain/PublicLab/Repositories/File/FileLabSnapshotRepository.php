<?php

namespace App\Domain\PublicLab\Repositories\File;

use App\Domain\PublicLab\DTOs\LabStrategyCard;
use App\Domain\PublicLab\DTOs\LabStrategyPage;
use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

final class FileLabSnapshotRepository implements LabSnapshotRepository
{
    private const KEY = '/^[a-z0-9][a-z0-9._-]{0,63}$/';

    /** @var array<string, ?array> */
    private array $read = [];

    /** @param  list<int>  $versions  contract versions this site can read (v2 only adds fields) */
    public function __construct(private readonly string $root, private readonly array $versions) {}

    public function strategies(): array
    {
        $index = $this->file('index.json', 'index');

        return array_values(array_map(LabStrategyCard::fromArray(...), $index['strategies'] ?? []));
    }

    public function concepts(): array
    {
        $doc = $this->plain('concepts/index.json');

        return array_values(array_filter($doc['concepts'] ?? [], fn ($c) => isset($c['slug'], $c['title']) && $this->safe((string) $c['slug'])));
    }

    public function concept(string $slug): ?array
    {
        if (! $this->safe($slug) || ! in_array($slug, array_column($this->concepts(), 'slug'), true)) {
            return null;
        }
        $doc = $this->plain("concepts/{$slug}.json");

        return isset($doc['slug'], $doc['title']) && $doc['slug'] === $slug ? $doc : null;
    }

    public function sessionDates(string $id, string $market): array
    {
        if (! $this->safe($id) || ! $this->safe($market)) {
            return [];
        }
        $today = now('Asia/Kolkata')->toDateString();
        $dates = [];
        foreach (glob(rtrim($this->root, '/')."/sessions/{$id}__{$market}__*.json") ?: [] as $f) {
            $date = substr(basename($f, '.json'), strlen("{$id}__{$market}__"));
            if (preg_match('~^\d{4}-\d{2}-\d{2}$~', $date) && $date < $today) {
                $dates[] = $date;
            }
        }
        rsort($dates);

        return array_slice($dates, 0, 7);
    }

    public function session(string $id, string $market, string $date): ?array
    {
        if (! in_array($date, $this->sessionDates($id, $market), true)) {
            return null;
        }
        $doc = $this->plain("sessions/{$id}__{$market}__{$date}.json");

        // never an Indian market here (doc 111 §6: no session watch under the 30-day rule), and only a finished session
        return $doc && ($doc['id'] ?? null) === $id && ($doc['market'] ?? null) === $market && ($doc['date'] ?? null) === $date
            && ! empty($doc['bars']) && (int) ($doc['tag']['lag_days'] ?? 99) <= 1
            && (int) ($doc['end_ms'] ?? PHP_INT_MAX) < now()->getTimestampMs() ? $doc : null;
    }

    public function faceoffs(int $limit = 12): array
    {
        $files = glob(rtrim($this->root, '/').'/faceoff/*.json') ?: [];
        rsort($files);
        $out = [];
        foreach ($files as $f) {
            $id = basename($f, '.json');
            $doc = preg_match('~^\d{4}-\d{2}-\d{2}$~', $id) ? $this->plain("faceoff/{$id}.json") : null;
            if (isset($doc['id'], $doc['from_ms'], $doc['to_ms'], $doc['picks_close_ms'], $doc['pairs']) && $doc['id'] === $id && is_array($doc['pairs'])) {
                $doc['pairs'] = array_values(array_filter($doc['pairs'], fn ($p) => isset($p['id'], $p['a']['key'], $p['b']['key'])));
                $out[] = $doc;
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    public function publishedAt(): ?CarbonImmutable
    {
        $index = $this->file('index.json', 'index');

        return isset($index['published_ms']) ? CarbonImmutable::createFromTimestampMs((int) $index['published_ms'], 'UTC') : null;
    }

    public function strategy(string $id, string $market): ?LabStrategyPage
    {
        if (! $this->safe($id) || ! $this->safe($market)) {
            return null;
        }
        $doc = $this->file("strategy/{$id}__{$market}.json", 'strategy');

        return $doc ? LabStrategyPage::fromArray($doc) : null;
    }

    public function replay(string $id, string $market, int $entryMs): ?array
    {
        $name = "replay/{$id}__{$market}__{$entryMs}.json";

        // only a replay the strategy file itself lists is served: the publisher decided it was public
        return $this->strategy($id, $market)?->replayable($entryMs)?->replay === $name ? $this->file($name, 'replay') : null;
    }

    public function picture(string $id, string $market, string $path): ?string
    {
        if ($id === '_concept') {
            $lesson = $this->concept($market);
            $listed = $lesson && in_array($path, array_merge(array_column($lesson['pictures'] ?? [], 'light'), array_column($lesson['pictures'] ?? [], 'dark')), true);
            $full = rtrim($this->root, '/').'/'.$path;

            return $listed && ! str_contains($path, '..') && preg_match('~^concepts/[a-z0-9-]{1,40}/[a-z0-9._-]{1,60}\.webp$~', $path) && is_file($full) ? $full : null;
        }
        if (! $this->safe($id) || ! $this->safe($market) || ! preg_match('~^(gallery/[a-z0-9][a-z0-9_-]{0,80}|cover)/[a-z0-9][a-z0-9._-]{0,130}\.(webp|jpg)$~', $path) || str_contains($path, '..')) {
            return null;
        }
        if (! $this->strategy($id, $market)?->listsPicture($path)) {
            return null;
        }
        $full = rtrim($this->root, '/').'/'.$path;

        return is_file($full) ? $full : null;
    }

    public function weeklyPosts(int $limit = 8): array
    {
        $files = glob(rtrim($this->root, '/').'/weekly/*.json') ?: [];
        rsort($files);
        $out = [];
        foreach (array_slice($files, 0, $limit) as $f) {
            $name = basename($f, '.json');
            $doc = preg_match('~^\d{4}-W\d{2}$~', $name) ? json_decode((string) file_get_contents($f), true) : null;
            if (is_array($doc)) {
                $out[] = ['week' => $name, 'image' => is_file(dirname($f)."/{$name}.jpg") ? $name : null] + $doc;
            }
        }

        return $out;
    }

    public function weeklyImage(string $week): ?string
    {
        $full = rtrim($this->root, '/')."/weekly/{$week}.jpg";

        return preg_match('~^\d{4}-W\d{2}$~', $week) && is_file($full) && is_file(rtrim($this->root, '/')."/weekly/{$week}.json") ? $full : null;
    }

    /** A publisher file without the kind/v envelope (the concept lessons). */
    private function plain(string $name): ?array
    {
        if (array_key_exists($name, $this->read)) {
            return $this->read[$name];
        }
        $path = rtrim($this->root, '/').'/'.$name;
        $doc = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return $this->read[$name] = is_array($doc) ? $doc : null;
    }

    private function safe(string $part): bool
    {
        return (bool) preg_match(self::KEY, $part);
    }

    private function file(string $name, string $kind): ?array
    {
        if (array_key_exists($name, $this->read)) {
            return $this->read[$name];
        }
        $path = rtrim($this->root, '/').'/'.$name;
        $doc = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (is_array($doc) && (($doc['kind'] ?? null) !== $kind || ! in_array((int) ($doc['v'] ?? 0), $this->versions, true))) {
            Log::warning('public lab: snapshot does not match contract', ['file' => $name, 'kind' => $doc['kind'] ?? null, 'v' => $doc['v'] ?? null]);
            $doc = null;
        }

        return $this->read[$name] = is_array($doc) ? $doc : null;
    }
}
