<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public server runs the lab only (doc 111 §10, owner 12 Dec 2026): with public_lab.site_only on, the lab pages,
 * Livewire, the health check, the owner's sign-in and the owner's two lab pages answer; every other route is 404, so
 * the journal, Sentinel ingest and admin modules cannot be reached there. Off (the T40) changes nothing.
 */
final class PublicSiteOnly
{
    private const OPEN = ['lab', 'lab/*', 'sitemap.xml', 'robots.txt', 'livewire/*', 'up', 'login', 'logout', 'admin/system/lab-comments', 'admin/system/lab-weekly', 'admin/system/lab-requests', 'admin/system/lab-stats', 'admin/system/lab-corrections'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('public_lab.site_only')) {
            return $next($request);
        }
        if ($request->is('/')) {
            return redirect('/lab');
        }
        if ($request->is('admin/dashboard')) {
            return redirect('/admin/system/lab-comments');
        }
        abort_unless($request->is(...self::OPEN), 404);

        return $next($request);
    }
}
