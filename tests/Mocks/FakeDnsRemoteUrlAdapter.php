<?php

namespace Plank\Mediable\Tests\Mocks;

use Plank\Mediable\SourceAdapters\RemoteUrlAdapter;

class FakeDnsRemoteUrlAdapter extends RemoteUrlAdapter
{
    /** @var list<array<string, string>> */
    public static array $records = [];

    protected function resolveDnsRecords(string $host): array
    {
        return self::$records;
    }
}
