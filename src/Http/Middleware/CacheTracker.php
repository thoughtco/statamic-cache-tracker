<?php

namespace Thoughtco\StatamicCacheTracker\Http\Middleware;

use Closure;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Arr;
use Livewire\Livewire;
use Statamic\Facades\StaticCache;
use Statamic\Facades\URL;
use Statamic\StaticCaching\RecacheToken;
use Statamic\Support\Str;
use Thoughtco\StatamicCacheTracker\Facades\Tracker;
use Thoughtco\StatamicCacheTracker\Tracker\ContentHooks;

class CacheTracker
{
    /**
     * Kept for additional trackers, which receive the middleware.
     */
    public function addContentTag($tag)
    {
        Tracker::addContentTag(Arr::wrap($tag));

        return $this;
    }

    public function handle($request, Closure $next)
    {
        if (! $this->isEnabled($request)) {
            return $next($request);
        }

        $url = $this->url();

        if (Str::endsWith($url, '/')) {
            $url = substr($url, 0, -1);
        }

        // A background-recache request re-renders a page that is still cached, so
        // let it through even when the URL is already tracked - this is how the
        // stored tags get refreshed when a page's content dependencies change.
        if (! $this->isRecacheRequest($request) && Tracker::has($url)) {
            return $next($request);
        }

        // The hooks are registered once per worker and report to the Manager,
        // which only collects tags between startTracking() and stopTracking().
        app(ContentHooks::class)->register();

        Tracker::startTracking();

        try {
            $this->setupAdditionalTracking();

            $response = $next($request);

            if (method_exists($response, 'status') && $response->status() !== 200) {
                return $response;
            }

            try {
                if ($response->wasStaticallyCached()) {
                    return $response;
                }
            } catch (\Throwable $e) {

            }

            if ($content = Tracker::trackedTags()) {
                Tracker::add($url, array_unique($content));
            }

            return $response;
        } finally {
            Tracker::stopTracking();
        }
    }

    private function isEnabled($request)
    {
        if (! config('statamic.static_caching.strategy')) {
            return false;
        }

        if (! config('statamic-cache-tracker.enabled', true)) {
            return false;
        }

        // Only GET requests. This disables the cache during live preview.
        return $request->method() === 'GET' && ! Str::startsWith($request->path(), [config('statamic.routes.action', '!').'/', config('statamic.assets.image_manipulation.route')]);
    }

    private function isRecacheRequest($request): bool
    {
        if (! $token = $request->input(StaticCache::recacheTokenParameter())) {
            return false;
        }

        return StaticCache::checkRecacheToken($token);
    }

    private function setupAdditionalTracking()
    {
        $pipelines = Tracker::getAdditionalTrackers();

        if (empty($pipelines)) {
            return $this;
        }

        (new Pipeline)
            ->send($this)
            ->through($pipelines)
            ->thenReturn();

        return $this;
    }

    private function url()
    {
        $url = URL::makeAbsolute(class_exists(Livewire::class) ? Livewire::originalUrl() : URL::getCurrent());

        // Strip the background-recache token so a recache request keys the same
        // entry as the original page rather than creating an orphaned one.
        return RecacheToken::removeFromUrl($url);
    }
}
