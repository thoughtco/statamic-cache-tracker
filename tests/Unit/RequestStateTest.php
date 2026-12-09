<?php

namespace Thoughtco\StatamicCacheTracker\Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades;
use Thoughtco\StatamicCacheTracker\Events\TrackContentTags;
use Thoughtco\StatamicCacheTracker\Facades\Tracker;
use Thoughtco\StatamicCacheTracker\Http\Middleware\CacheTracker;
use Thoughtco\StatamicCacheTracker\Tests\TestCase;

/**
 * Long-running workers (Laravel Octane) boot the app once and serve many
 * requests from it, so nothing a request registers or collects may outlive it.
 */
class RequestStateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['one', 'two', 'three', 'four', 'five'] as $slug) {
            Facades\Entry::make()
                ->id($slug)
                ->slug($slug)
                ->collection('pages')
                ->data(['title' => ucfirst($slug)])
                ->save();
        }
    }

    #[Test]
    public function handling_many_requests_does_not_grow_the_registered_hooks_or_listeners()
    {
        Tracker::addAdditionalTracker(function ($tracker, $next) {
            $tracker->addContentTag('additional::tag');

            return $next($tracker);
        });

        $this->get('/one')->assertOk();

        $hooks = $this->registeredHookCount();
        $listeners = $this->trackContentTagsListenerCount();

        foreach (['two', 'three', 'four', 'five'] as $slug) {
            $this->get('/'.$slug)->assertOk();
        }

        $this->assertCount(5, Tracker::all());
        $this->assertSame($hooks, $this->registeredHookCount());
        $this->assertSame($listeners, $this->trackContentTagsListenerCount());
    }

    #[Test]
    public function tags_from_one_request_are_not_recorded_against_the_next()
    {
        Tracker::addAdditionalTracker(function ($tracker, $next) {
            if (request()->is('one')) {
                $tracker->addContentTag('only:one');
                TrackContentTags::dispatch(['event:one']);
            }

            return $next($tracker);
        });

        $this->get('/one')->assertOk();
        $this->get('/two')->assertOk();

        $this->assertSame(
            ['only:one', 'event:one', 'pages:one', 'collection:pages'],
            Tracker::get('http://localhost/one')['tags']
        );

        $this->assertSame(['pages:two', 'collection:pages'], Tracker::get('http://localhost/two')['tags']);
    }

    #[Test]
    public function tags_collected_by_a_request_that_throws_do_not_leak_into_the_next()
    {
        try {
            (new CacheTracker)->handle(Request::create('/'), function () {
                TrackContentTags::dispatch(['from:failed-request']);

                throw new \RuntimeException('render failed');
            });
        } catch (\RuntimeException $e) {
            //
        }

        $this->assertFalse(Tracker::isTracking());

        $this->get('/two')->assertOk();

        $this->assertSame(['pages:two', 'collection:pages'], Tracker::get('http://localhost/two')['tags']);
    }

    #[Test]
    public function tags_are_ignored_outside_a_tracked_request()
    {
        TrackContentTags::dispatch(['stray:tag']);
        Facades\Entry::find('one')->toAugmentedArray();

        $this->get('/two')->assertOk();

        $this->assertSame(['pages:two', 'collection:pages'], Tracker::get('http://localhost/two')['tags']);
    }

    #[Test]
    public function octane_request_received_resets_the_request_state()
    {
        Tracker::startTracking();
        Tracker::addContentTag('stale:tag');

        Event::dispatch('Laravel\Octane\Events\RequestReceived', [null, null, null]);

        $this->assertFalse(Tracker::isTracking());

        $this->get('/two')->assertOk();

        $this->assertSame(['pages:two', 'collection:pages'], Tracker::get('http://localhost/two')['tags']);
    }

    private function registeredHookCount(): int
    {
        return app('statamic.hooks')->sum(fn ($names) => $names->sum(fn ($hooks) => $hooks->count()));
    }

    private function trackContentTagsListenerCount(): int
    {
        return count(Event::getListeners(TrackContentTags::class));
    }
}
