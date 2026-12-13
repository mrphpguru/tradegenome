<?php

namespace App\Http\Controllers\PublicLab;

use App\Domain\PublicLab\Support\LabCounter;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** A share or similar click reported by a lab page (navigator.sendBeacon), counted for the owner's stats only. */
final class LabCountController
{
    public function __invoke(Request $request): Response
    {
        $metric = (string) $request->input('m');
        $subject = (string) $request->input('s', '');
        if (in_array($metric, LabCounter::CLICKS, true) && preg_match('~^[a-z0-9][a-z0-9._-]{0,128}$~', $subject)) {
            LabCounter::hit($metric, $subject);
        }

        return response()->noContent();
    }
}
