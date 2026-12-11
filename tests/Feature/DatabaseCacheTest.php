<?php

namespace Tests\Feature;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

final class DatabaseCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_app_stores_cache_entries_and_locks_in_the_database(): void
    {
        $store = Cache::getStore();
        $this->assertInstanceOf(DatabaseStore::class, $store);

        Cache::put('cache-test:signal', 'ready', 60);
        $this->assertDatabaseHas('cache', ['key' => $store->getPrefix().'cache-test:signal']);

        $lock = Cache::lock('cache-test:publication', 60);
        $this->assertTrue($lock->get());
        $this->assertDatabaseHas('cache_locks', ['key' => $store->getPrefix().'cache-test:publication', 'owner' => $lock->owner()]);
        $this->assertTrue($lock->release());
    }
}
