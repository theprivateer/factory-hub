<?php

test('docs/api.md names every route', function () {
    $page = (string) file_get_contents(base_path('docs/api.md'));

    expect(apiRoutes())->not->toBeEmpty();

    foreach (apiRoutes() as $route) {
        expect($page)->toContain("`{$route->methods()[0]} /{$route->uri()}`");
    }
});
