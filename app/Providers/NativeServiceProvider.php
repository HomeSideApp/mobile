<?php

namespace App\Providers;

use Homeside\ApkUpdater\ApkUpdaterServiceProvider;
use HomeSide\Network\NetworkServiceProvider;
use Illuminate\Support\ServiceProvider;
use Native\Mobile\Providers\CameraServiceProvider;
use Native\Mobile\Providers\ShareServiceProvider;
use Native\Mobile\UI\NativeUIServiceProvider;
use Vipertecpro\ImageCropper\ImageCropperServiceProvider;

class NativeServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        //
    }

    /**
     * The NativePHP plugins to enable.
     *
     * Only plugins listed here will be compiled into your native builds.
     * This is a security measure to prevent transitive dependencies from
     * automatically registering plugins without your explicit consent.
     *
     * @return array<int, class-string<ServiceProvider>>
     */
    public function plugins(): array
    {
        return [
            NativeUIServiceProvider::class,
            ApkUpdaterServiceProvider::class,
            CameraServiceProvider::class,
            ShareServiceProvider::class,
            NetworkServiceProvider::class,
            ImageCropperServiceProvider::class,
            \HomeSide\NativeUi\HomeSideUiServiceProvider::class,
        

        ];
    }
}
