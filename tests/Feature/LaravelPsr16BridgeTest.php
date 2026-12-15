<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use X402\Laravel\Cache\LaravelPsr16Bridge;

it('stores a binary page as plain text', function (): void {
    // MySQL refuses bytes that are not UTF-8, so a PDF could not be stored there.
    $bridge = new LaravelPsr16Bridge(Cache::store());
    $page = ['status' => 200, 'body' => "%PDF\xff\xfe\x00"];

    $bridge->set('page', $page, 60);

    expect(mb_check_encoding(serialize(Cache::get('page')), 'UTF-8'))->toBeTrue()
        ->and($bridge->get('page'))->toBe($page)
        ->and($bridge->get('unknown', 'default'))->toBe('default');
});

it('reads a page that an older version stored', function (): void {
    Cache::put('page', ['status' => 200, 'body' => 'paid'], 60);

    expect(new LaravelPsr16Bridge(Cache::store())->get('page'))->toBe(['status' => 200, 'body' => 'paid']);
});
