<?php

namespace Tests\Support;

use ReflectionProperty;
use Saloon\Config;

trait IsolatesSaloonConfig
{
    protected function setUpIsolatesSaloonConfig(): void
    {
        // Saloon exposes setters for test overrides but no way to retrieve these values.
        $resolver = new ReflectionProperty(Config::class, 'senderResolver');
        $middleware = new ReflectionProperty(Config::class, 'globalMiddlewarePipeline');
        $strayRequests = new ReflectionProperty(Config::class, 'preventStrayRequests');
        $previousResolver = $resolver->getValue();
        $previousMiddleware = $middleware->getValue();
        $previousStrayRequests = $strayRequests->getValue();

        // Pest calls Laravel's teardown in a finally block, even if a test hook fails.
        $this->beforeApplicationDestroyed(static function () use ($previousResolver, $middleware, $previousMiddleware, $strayRequests, $previousStrayRequests) {
            Config::setSenderResolver($previousResolver);
            $middleware->setValue(null, $previousMiddleware);
            $strayRequests->setValue(null, $previousStrayRequests);
        });

        Config::clearGlobalMiddleware();
        Config::preventStrayRequests();
    }
}
