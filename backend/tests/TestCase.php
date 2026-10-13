<?php
namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        // Let Tests\Support\UsesEunifySchema verify the test schema is present.
        if (method_exists($this, 'setUpUsesEunifySchema')) {
            $this->setUpUsesEunifySchema();
        }
    }
}
