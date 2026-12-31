<?php

use Illuminate\Support\Facades\Route;

test('docs/api.md names every route', function () {
    $page = (string) file_get_contents(base_path('docs/api.md'));
    $routes = array_filter(Route::getRoutes()->getRoutes(), fn ($route): bool => str_starts_with($route->uri(), 'api'));

    expect($routes)->not->toBeEmpty();

    foreach ($routes as $route) {
        expect($page)->toContain("`{$route->methods()[0]} /{$route->uri()}`");
    }
});
