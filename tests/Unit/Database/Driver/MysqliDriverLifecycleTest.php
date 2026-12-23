<?php

declare(strict_types=1);

namespace Awf\Tests\Unit\Database\Driver;

use Awf\Database\Driver\Mysqli;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class MysqliDriverLifecycleTest extends TestCase
{
    public function testFailedConnectionDoesNotKeepInvalidMysqliObject(): void
    {
        if (!Mysqli::isSupported()) {
            self::markTestSkipped('The mysqli extension is not available');
        }

        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });

        $db = new Mysqli([
            'driver'   => 'mysqli',
            'host'     => '127.0.0.1:1',
            'user'     => 'root',
            'password' => 'wrong',
            'database' => '',
            'prefix'   => '',
        ]);

        try {
            try {
                $db->connect();
                self::fail('Connecting to a closed port must fail');
            } catch (RuntimeException $e) {
                self::assertSame('Could not connect to MySQL.', $e->getMessage());
            }

            self::assertNull($db->getConnection(), 'A failed connection must not leave an invalid mysqli object');

            $db->disconnect();
            unset($db);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);
    }

    /**
     * The connection may be shared with e.g. a CMS, which may have closed it already. PHP 8 throws an Error in this case, PHP
     * 7.4 raises a warning.
     */
    public function testClosingAnAlreadyClosedConnectionIsSilent(): void
    {
        if (!Mysqli::isSupported()) {
            self::markTestSkipped('The mysqli extension is not available');
        }

        $makeDriver = static fn(): Mysqli => new Mysqli([
            'driver'     => 'mysqli',
            'connection' => new class extends \mysqli {
                public function __construct()
                {
                }

                #[\ReturnTypeWillChange]
                public function close()
                {
                    trigger_error("mysqli::close(): Couldn't fetch mysqli", E_USER_WARNING);

                    return false;
                }
            },
        ]);

        $warnings = [];
        // PHPUnit lowers it while a test runs. It tells the handler if the warning was silenced.
        $errorReporting = error_reporting(E_ALL);
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            if (error_reporting() & $severity) {
                $warnings[] = $message;
            }

            return true;
        });

        try {
            $db = $makeDriver();
            self::assertInstanceOf(\mysqli::class, $db->getConnection());
            $db->disconnect();
            self::assertNull($db->getConnection());

            // The destructor
            $db = $makeDriver();
            unset($db);
        } finally {
            restore_error_handler();
            error_reporting($errorReporting);
        }

        self::assertSame([], $warnings);
    }
}
