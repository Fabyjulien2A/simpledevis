<?php

namespace Tests\Support;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

abstract class StandaloneDiagnosticTestCase extends TestCase
{
    private ?Closure $restoreStandaloneState = null;

    protected function setUp(): void
    {
        parent::setUp();

        $application = Facade::getFacadeApplication();
        // Snapshot the cache without resolving services in a possibly flushed Laravel application.
        $resolvedInstances = new ReflectionProperty(Facade::class, 'resolvedInstance');
        $instances = $resolvedInstances->getValue();
        $resolver = Model::getConnectionResolver();

        $this->restoreStandaloneState = static function () use ($application, $resolvedInstances, $instances, $resolver): void {
            Facade::setFacadeApplication($application);
            $resolvedInstances->setValue(null, $instances);

            if ($resolver === null) {
                Model::unsetConnectionResolver();
            } else {
                Model::setConnectionResolver($resolver);
            }
        };

        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
    }

    protected function tearDown(): void
    {
        // Pest calls this parent teardown in a finally block after its afterEach hooks.
        try {
            parent::tearDown();
        } finally {
            $restore = $this->restoreStandaloneState;
            $this->restoreStandaloneState = null;
            $restore?->__invoke();
        }
    }
}
