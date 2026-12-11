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
        $page = $this->strategy($id, $market);
        $name = "replay/{$id}__{$market}__{$entryMs}.json";
        // only a replay the strategy file itself lists is served: the publisher decided it was public
        foreach ($page?->paperTrades ?? [] as $t) {
            if ($t->replay === $name) {
                return $this->file($name, 'replay');
            }
        }

        return null;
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
