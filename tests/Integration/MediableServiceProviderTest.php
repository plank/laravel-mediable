<?php

namespace Plank\Mediable\Tests\Integration;

use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\DriverInterface;
use Plank\Mediable\ImageManipulator;
use Plank\Mediable\Tests\TestCase;

class MediableServiceProviderTest extends TestCase
{
    public function test_it_uses_the_image_driver_bound_by_the_application(): void
    {
        $driver = new GdDriver();
        $this->app->offsetUnset(ImageManager::class);
        $this->app->instance(DriverInterface::class, $driver);

        // protected in intervention/image 3
        $this->assertSame(
            $driver,
            $this->getPrivateProperty(ImageManager::class, 'driver')->getValue($this->resolveManager())
        );
    }

    public function test_it_prefers_a_bound_image_manager_over_a_bound_driver(): void
    {
        $manager = new ImageManager(new GdDriver());
        $this->app->instance(ImageManager::class, $manager);
        $this->app->instance(DriverInterface::class, new GdDriver());

        $this->assertSame($manager, $this->resolveManager());
    }

    private function resolveManager(): ImageManager
    {
        $this->app->forgetInstance(ImageManipulator::class);

        return $this->getPrivateProperty(ImageManipulator::class, 'imageManager')
            ->getValue($this->app->make(ImageManipulator::class));
    }
}
