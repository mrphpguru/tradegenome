<?php

namespace App\Domain\PublicLab\Repositories\Contracts;

use App\Domain\PublicLab\DTOs\LabStrategyCard;
use App\Domain\PublicLab\DTOs\LabStrategyPage;
use Carbon\CarbonImmutable;

/** What Sentinel's publisher wrote (contracts/public_lab.schema.json). Read-only: the public site never computes. */
interface LabSnapshotRepository
{
    /** @return list<LabStrategyCard> */
    public function strategies(): array;

    /** The concept lessons (contract v8, concepts/index.json): [{slug, title, summary}]. @return list<array{slug: string, title: string, summary: string}> */
    public function concepts(): array;

    /** One lesson (concepts/<slug>.json), or null. */
    public function concept(string $slug): ?array;

    /** A strategy's replayed sessions (contract v9, sessions/<id>__<market>__<date>.json), newest first, before today IST. @return list<string> dates */
    public function sessionDates(string $id, string $market): array;

    /** One replayed session, or null when it is not published or not yet a day old. */
    public function session(string $id, string $market, string $date): ?array;

    /** The face-off rounds (contract v9, faceoff/<YYYY-MM-DD>.json), newest first. @return list<array<string, mixed>> */
    public function faceoffs(int $limit = 12): array;

    public function publishedAt(): ?CarbonImmutable;

    public function strategy(string $id, string $market): ?LabStrategyPage;

    /** The replay of one published paper trade, or null when that trade has none. */
    public function replay(string $id, string $market, int $entryMs): ?array;

    /** The absolute path of a picture the strategy lists (gallery/… or cover/…, contract v6-v7), or null. */
    public function picture(string $id, string $market, string $path): ?string;

    /** @return list<array> the newest weekly summaries (weekly/<yyyy>-W<ww>.json), newest first */
    public function weeklyPosts(int $limit = 8): array;

    /** The absolute path of a weekly summary image, or null. */
    public function weeklyImage(string $week): ?string;
}
