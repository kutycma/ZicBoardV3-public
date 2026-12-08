<?php

namespace App\Providers;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * This namespace is applied to your controller routes.
     *
     * In addition, it is set as the URL generator's root namespace.
     *
     * @var string
     */
    protected $namespace = 'App\Http\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        //
        if (config('zicboard.force_https')) {
            resolve(\Illuminate\Routing\UrlGenerator::class)->forceScheme('https');
        }

        parent::boot();
    }

    /**
     * Define the routes for the application.
     *
     * @return void
     */
    public function map()
    {
        $this->mapApiRoutes();
        $this->mapWebRoutes();

        //
    }

    /**
     * Define the "web" routes for the application.
     *
     * These routes all receive session state, CSRF protection, etc.
     *
     * @return void
     */
    protected function mapWebRoutes()
    {
        Route::middleware('web')
            ->namespace($this->namespace)
            ->group(base_path('routes/web.php'));
    }

    /**
     * Define the "api" routes for the application.
     *
     * These routes are typically stateless.
     *
     * @return void
     */
    protected function mapApiRoutes()
    {
        // /api/v3 là API mặc định (link thuê bao, callback, webhook).
        // /api/v1 và /api/v2 giữ tương thích với app, theme và node kiểu v2board.
        $this->mapVersionRoutes('/api/v3', ['V1', 'V2']);
        $this->mapVersionRoutes('/api/v1', ['V1']);
        $this->mapVersionRoutes('/api/v2', ['V2']);
    }

    private function mapVersionRoutes(string $prefix, array $versions)
    {
        Route::group([
            'prefix' => $prefix,
            'middleware' => 'api',
            'namespace' => $this->namespace
        ], function ($router) use ($versions) {
            foreach ($versions as $version) {
                foreach (glob(app_path('Http//Routes//' . $version) . '/*.php') as $file) {
                    $this->app->make('App\\Http\\Routes\\' . $version . '\\' . basename($file, '.php'))->map($router);
                }
            }
        });
    }
}
