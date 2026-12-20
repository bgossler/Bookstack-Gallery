<?php
declare(strict_types=1);

use BookStack\Facades\Theme;
use BookStack\Theming\ThemeEvents;
use Illuminate\Routing\Router;
use BookStackGallery\Media\Gallery;

require_once __DIR__ . '/Gallery.php';

// BookStack wraps this hook in its web and auth middleware, including CSRF
// and the site's own public access setting. The embedded engine checks each item.
Theme::listen(ThemeEvents::ROUTES_REGISTER_WEB_AUTH, static function (Router $router): void {
    // BookStack already routes /settings/{category} to its core settings editor.
    $router->get('settings/gallery/manage', [Gallery::class, 'settingsPage'])->name('media-gallery.settings');
    $router->prefix('media')->group(static function (Router $router): void {
        $router->get('/', [Gallery::class, 'index']);
        $router->get('assets/{kind}', [Gallery::class, 'asset'])->where('kind', 'js|css');
        $router->match(['get', 'post'], 'system', [Gallery::class, 'system']);
        $router->get('settings', [Gallery::class, 'settings']);
        $router->post('settings', [Gallery::class, 'settings']);
        $router->get('permissions', [Gallery::class, 'permissions']);
        $router->get('activity', [Gallery::class, 'activity']);
        $router->get('usage', [Gallery::class, 'usage']);
        $router->get('directory', [Gallery::class, 'directory']);
        $router->get('recovery', [Gallery::class, 'recovery']);
        $router->post('{section}/{id}/lifecycle', [Gallery::class, 'lifecycle'])
            ->where(['section' => 'albums|items', 'id' => '[a-f0-9]{32}']);
        $router->get('{section}', [Gallery::class, 'discover'])->where('section', 'albums|tags|search');
        $router->post('{section}', [Gallery::class, 'editCollection'])->where('section', 'albums|tags');
        $router->post('{section}/{id}', [Gallery::class, 'editCollection'])
            ->where(['section' => 'albums', 'id' => '[a-f0-9]{32}']);
        $router->get('items', [Gallery::class, 'items']);
        $router->post('items', [Gallery::class, 'upload']);
        $router->get('items/{id}/{kind}', [Gallery::class, 'file'])
            ->where(['id' => '[a-f0-9]{32}', 'kind' => 'thumb|image|video|preview']);
        $router->post('items/{id}/{action}', [Gallery::class, 'change'])
            ->where(['id' => '[a-f0-9]{32}', 'action' => 'decision|visibility|place|tags']);
    });
});
