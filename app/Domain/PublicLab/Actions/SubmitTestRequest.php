<?php

namespace App\Domain\PublicLab\Actions;

use App\Domain\PublicLab\Models\LabTestRequest;
use App\Domain\PublicLab\Repositories\Contracts\LabEngagementRepository;
use App\Domain\PublicLab\Support\VisitorText;

/** A visitor asks for a public video or post to be tested; asking counts as their vote. */
final class SubmitTestRequest
{
    public function __construct(private readonly LabEngagementRepository $lab) {}

    public function __invoke(string $url, string $visitor, ?string $creditName): LabTestRequest
    {
        $credit = VisitorText::clean($creditName, 40);
        if ($credit !== null && ! VisitorText::allowed($credit)) {
            $credit = null;
        }

        return $this->lab->submitRequest(self::normalise($url), $visitor, $credit);
    }

    public static function normalise(string $url): string
    {
        $p = parse_url(trim($url));
        $host = strtolower(preg_replace('/^(www|m)\./', '', $p['host'] ?? ''));
        $path = rtrim($p['path'] ?? '', '/');
        parse_str($p['query'] ?? '', $q);
        $keep = isset($q['v']) ? '?v='.$q['v'] : '';  // a YouTube watch link's video id; tracking parameters dropped

        return 'https://'.$host.$path.$keep;
    }
}
