<?php

namespace Thoughtco\StatamicCacheTracker\Tracker;

use Statamic\Contracts\Assets\Asset;
use Statamic\Contracts\Entries\Entry;
use Statamic\Contracts\Globals\Variables;
use Statamic\Facades\Collection;
use Statamic\Forms;
use Statamic\Structures\Nav;
use Statamic\Structures\Page;
use Statamic\Support\Str;
use Statamic\Tags;
use Statamic\Taxonomies\LocalizedTerm;
use Thoughtco\StatamicCacheTracker\Facades\Tracker;

/**
 * Registers the Statamic hooks that report rendered content to the tracker.
 *
 * Hooks live in a registry that is shared by every request a worker serves
 * (Laravel Octane), so each one is registered once per class and reports to
 * the Manager, which only records tags while a request is being tracked.
 */
class ContentHooks
{
    private array $registered = [];

    public function register(): void
    {
        $this->registerTagHooks();
        $this->registerAugmentationHooks();
    }

    private function hook(string $class, string $name, \Closure $hook): void
    {
        if (isset($this->registered[$class][$name])) {
            return;
        }

        $class::hook($name, $hook);

        $this->registered[$class][$name] = true;
    }

    private function registerAugmentationHooks(): void
    {
        $this->hook(get_class(app(Asset::class)), 'augmented', function ($augmented, $next) {
            Tracker::addContentTag('asset:'.$this->id());

            return $next($augmented);
        });

        $trackEntry = function ($augmented, $next) {
            Tracker::addContentTag([
                $this->collection()->handle().':'.$this->id(),
                'collection:'.$this->collection()->handle(),
            ]);

            return $next($augmented);
        };

        // Collections can use their own entry class, and new collections can
        // appear at any time, so check for unhooked classes on every request.
        Collection::all()
            ->map->entryClass()
            ->push(get_class(app(Entry::class)))
            ->filter()
            ->unique()
            ->each(fn ($class) => $this->hook($class, 'augmented', $trackEntry));

        $this->hook(Page::class, 'augmented', function ($augmented, $next) {
            if ($entry = $this->entry()) {
                Tracker::addContentTag([
                    $entry->collection()->handle().':'.$entry->id(),
                    'collection:'.$entry->collection()->handle(),
                ]);
            }

            return $next($augmented);
        });

        $this->hook(LocalizedTerm::class, 'augmented', function ($augmented, $next) {
            Tracker::addContentTag([
                'term:'.$this->id(),
                'taxonomy:'.$this->taxonomy()->handle(),
            ]);

            return $next($augmented);
        });

        $this->hook(get_class(app(Variables::class)), 'augmented', function ($augmented, $next) {
            Tracker::addContentTag('global:'.$this->globalSet()->handle());

            return $next($augmented);
        });
    }

    private function registerTagHooks(): void
    {
        $this->hook(Forms\Tags::class, 'init', function ($value, $next) {
            if (in_array($this->method, ['errors', 'success', 'submission'])) {
                return $next($value);
            }

            if ($form = $this->params->get('in')) {
                $form = is_string($form) ? $form : $form->handle();
                Tracker::addContentTag('form:'.$form);

                return $next($value);
            }

            Tracker::addContentTag($this->tag);

            return $next($value);
        });

        $this->hook(Tags\Nav::class, 'init', function ($value, $next) {
            $handle = $this->params->get('handle', $this->tag != 'nav:index' ? Str::after($this->tag, 'nav:') : 'collection::pages');

            if ($handle instanceof Nav) {
                $handle = $handle->handle();
            }

            Tracker::addContentTag('nav:'.$handle);

            return $next($value);
        });

        $this->hook(Tags\Partial::class, 'init', function ($value, $next) {
            $handle = $this->params->get('src') ?? str_replace('partial:', '', $this->tag);
            Tracker::addContentTag('partial:'.$handle);

            return $next($value);
        });
    }
}
