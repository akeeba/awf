<?php

/**
 * @package   awf
 * @copyright Copyright (c)2014-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   GNU GPL version 3 or later
 */

declare(strict_types=1);

namespace Awf\Tests\Unit\Mailer;

use Awf\Mailer\Mailer;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The PHP mail() transport, run against a fake sendmail binary which records what it receives.
 *
 * sendmail_path is PHP_INI_SYSTEM, so every send happens in a new PHP process.
 */
#[CoversClass(Mailer::class)]
final class MailerMailTransportTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('PHP does not use sendmail_path on Windows.');
        }

        $this->dir = sys_get_temp_dir() . '/awf_sendmail_' . bin2hex(random_bytes(6));

        mkdir($this->dir);
        file_put_contents(
            $this->dir . '/sendmail',
            "#!/bin/sh\necho \"\$@\" >> '{$this->dir}/args'\ncat >> '{$this->dir}/message'\n"
        );
        chmod($this->dir . '/sendmail', 0755);
    }

    protected function tearDown(): void
    {
        if (!isset($this->dir)) {
            return;
        }

        array_map('unlink', glob($this->dir . '/*'));
        rmdir($this->dir);
    }

    /**
     * A "-f" address in sendmail_path must not take over the envelope sender. The configured one goes last, so that
     * sendmail uses it.
     */
    public function testEnvelopeSenderIsPassedAfterTheOneInSendmailPath(): void
    {
        [$args] = $this->send('-t -i -fini@example.com');

        $this->assertSame("-t -i -fini@example.com -fapp@example.com\n", $args);
    }

    public function testEnvelopeSenderWithoutOneInSendmailPath(): void
    {
        [$args] = $this->send('-t -i');

        $this->assertSame("-t -i -fapp@example.com\n", $args);
    }

    public function testMessageDoesNotDependOnSendmailPath(): void
    {
        [, $expected] = $this->send('-t -i');
        [, $actual]   = $this->send('-t -i -fini@example.com');

        $this->assertStringContainsString('Subject: =?', $expected);
        $this->assertSame($expected, $actual);
    }

    public function testSingleToSendsOneMessagePerRecipient(): void
    {
        if (version_compare(PHPMailer::VERSION, '7.0.0', '<')) {
            $this->markTestSkipped('PHPMailer 6 raises warnings in its own SingleTo code, which AWF does not replace.');
        }

        [$args, $message] = $this->send('-t -i -fini@example.com', '$m->SingleTo = true;');

        $this->assertSame(str_repeat("-t -i -fini@example.com -fapp@example.com\n", 2), $args);
        $this->assertSame(1, substr_count($message, 'To: one@example.com'));
        $this->assertSame(1, substr_count($message, 'To: Two <two@example.com>'));
    }

    /**
     * @return  array{string, string}  The arguments and the standard input of the fake sendmail
     */
    private function send(string $options, string $setup = ''): array
    {
        @unlink($this->dir . '/args');
        @unlink($this->dir . '/message');

        $code = 'require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . '$m = (new \ReflectionClass(\Awf\Mailer\Mailer::class))->newInstanceWithoutConstructor();'
            . '$m->CharSet = "utf-8";'
            . '$m->setFrom("app@example.com");'
            . '$m->addAddress("one@example.com");'
            . '$m->addAddress("two@example.com", "Two");'
            . '$m->Subject = "\u{00DC}nicode subject";'
            . '$m->Body = "Body";'
            . '$m->MessageID = "<fixed@example.com>";'
            . '$m->MessageDate = "Thu, 1 Jan 2026 10:00:00 +0000";'
            . '$m->isMail();'
            . $setup
            . 'echo ($m->preSend() && $m->postSend()) ? "sent" : $m->ErrorInfo;';

        $command = [PHP_BINARY, '-d', "sendmail_path={$this->dir}/sendmail {$options}", '-r', $code];
        $process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
        $output  = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        $this->assertSame(0, proc_close($process), $output);
        $this->assertSame('sent', $output);

        return [file_get_contents($this->dir . '/args'), file_get_contents($this->dir . '/message')];
    }
}
