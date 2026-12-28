<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

abstract class FunctionalWebTestCase extends WebTestCase
{
    protected static function createClient(array $options = [], array $server = []): KernelBrowser
    {
        // Keep Redis-backed IP limits active while isolating unrelated clients.
        $server['REMOTE_ADDR'] ??= '2001:db8::' . implode(':', str_split(bin2hex(random_bytes(8)), 4));

        return parent::createClient($options, $server);
    }
}
