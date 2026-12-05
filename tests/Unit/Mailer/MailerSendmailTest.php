<?php

/**
 * @package   awf
 * @copyright Copyright (c)2014-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   GNU GPL version 3 or later
 */

declare(strict_types=1);

namespace Awf\Tests\Unit\Mailer;

use Awf\Mailer\Mailer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Mailer::class)]
final class MailerSendmailTest extends TestCase
{
    /**
     * A "-f" address in php.ini's sendmail_path must not replace the envelope sender already set on the mailer.
     * PHPMailer 7 moves that address into the Sender property.
     */
    public function testIsSendmailKeepsTheConfiguredEnvelopeSender(): void
    {
        $this->assertSame('app@example.com', $this->senderAfterIsSendmail("\$m->setFrom('app@example.com');"));
    }

    /**
     * sendmail_path is PHP_INI_SYSTEM, so it can only be set for a new PHP process.
     */
    private function senderAfterIsSendmail(string $setup): string
    {
        $code = 'require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . '$m = (new \ReflectionClass(\Awf\Mailer\Mailer::class))->newInstanceWithoutConstructor();'
            . $setup
            . '$m->isSendmail(); echo $m->Sender;';

        $command = [PHP_BINARY, '-d', 'sendmail_path=/usr/sbin/sendmail -t -i -fini@example.com', '-r', $code];
        $process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
        $output  = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        $this->assertSame(0, proc_close($process), $output);

        return $output;
    }
}
