<?php

namespace Tests\Smoke;

use App\Support\PointsDemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

abstract class LocalMysqlTestCase extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private openFixtureTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        $this->assertTrue(app()->environment('testing'));
        PointsDemo::verifyDatabase();
        $this->assertSame('array', config('mail.default'));
        $this->assertSame('array', config('session.driver'));
        $this->assertSame('array', config('cache.default'));
        $this->openFixtureTransaction();
    }
}
