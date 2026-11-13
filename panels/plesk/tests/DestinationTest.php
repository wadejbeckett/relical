<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\Destination;
use PHPUnit\Framework\TestCase;

final class DestinationTest extends TestCase
{
    private const INPUT = [
        'sftp_host' => 'u000000-sub1.your-storagebox.example',
        'sftp_port' => 23,
        'sftp_user' => 'u000000-sub1',
        'sftp_path' => 'relical/',
    ];

    public function testFromSettings(): void
    {
        $d = Destination::fromInput(self::INPUT);

        self::assertSame('u000000-sub1.your-storagebox.example', $d->host);
        self::assertSame(23, $d->port);
        self::assertSame('u000000-sub1', $d->user);
        self::assertSame('relical', $d->path);
        self::assertSame('[u000000-sub1.your-storagebox.example]:23', $d->knownHostsName());
        self::assertSame('u000000-sub1@u000000-sub1.your-storagebox.example:relical (port 23)', $d->display());
    }

    public function testPort22UsesTheBareHostInKnownHosts(): void
    {
        self::assertSame('box.example.test', Destination::fromInput(['sftp_host' => 'box.example.test', 'sftp_port' => 22] + self::INPUT)->knownHostsName());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function bad(): iterable
    {
        yield 'no host' => [['sftp_host' => ''] + self::INPUT, 'not set'];
        yield 'option-like host' => [['sftp_host' => '-oProxyCommand=id'] + self::INPUT, 'host'];
        yield 'upper-case host' => [['sftp_host' => 'Box.example.test'] + self::INPUT, 'host'];
        yield 'port 0' => [['sftp_port' => 0] + self::INPUT, 'port'];
        yield 'port as text' => [['sftp_port' => '23'] + self::INPUT, 'port'];
        yield 'user with @' => [['sftp_user' => 'a@b'] + self::INPUT, 'user'];
        yield 'path with ..' => [['sftp_path' => 'relical/../x'] + self::INPUT, '..'];
    }

    /**
     * @dataProvider bad
     * @param array<string, mixed> $input
     */
    public function testRefusesWhatConfigWriterRefuses(array $input, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Destination::fromInput($input);
    }

    public function testKeyscanAsksForTheEd25519KeyOnTheConfiguredPort(): void
    {
        self::assertSame(
            ['/usr/bin/ssh-keyscan', '-p', '23', '-t', 'ed25519', '-T', '10', 'u000000-sub1.your-storagebox.example'],
            Destination::fromInput(self::INPUT)->keyscanArgv('/usr/bin/ssh-keyscan')
        );
    }

    public function testProbeUsesTheExtensionKeyAndOnlyThePinnedHostKey(): void
    {
        $argv = Destination::fromInput(self::INPUT)->sftpProbeArgv('/usr/bin/sftp');

        self::assertSame([
            '/usr/bin/sftp', '-F', '/dev/null', '-b', '-', '-P', '23',
            '-i', '/etc/relical/ssh/id_ed25519',
            '-o', 'IdentitiesOnly=yes',
            '-o', 'UserKnownHostsFile=/etc/relical/ssh/known_hosts',
            '-o', 'StrictHostKeyChecking=yes',
            '-o', 'BatchMode=yes',
            '-o', 'ConnectTimeout=10',
            'u000000-sub1@u000000-sub1.your-storagebox.example',
        ], $argv);
    }

    public function testTheProbeListsThePathAndWritesNothing(): void
    {
        $destination = Destination::fromInput(['sftp_host' => 'u000000-sub1.your-storagebox.example', 'sftp_port' => 23, 'sftp_user' => 'u000000-sub1', 'sftp_path' => 'relical/']);
        $commands = $destination->probeCommands();

        self::assertSame("pwd\n-ls \"relical\"\n", $commands);
        foreach (explode("\n", trim($commands)) as $line) {
            self::assertContains(strtok(ltrim($line, '-'), ' '), ['pwd', 'ls'], 'only commands that read');
        }
        self::assertTrue($destination->pathMissing("Can't ls: \"/relical\" not found\n"));
        self::assertFalse($destination->pathMissing(''));
    }

    public function testTheWriteTestNamesOnlyTheFolderItsPartsAndTheOneTestFile(): void
    {
        $relative = Destination::fromRecord(['host' => 'backup.example.test', 'port' => 22, 'user' => 'relical', 'path' => 'relical/host1'], '/etc/relical/ssh/known_hosts.d1');
        $full = Destination::fromRecord(['host' => 'backup.example.test', 'port' => 22, 'user' => 'relical', 'path' => '/srv/relical'], '/etc/relical/ssh/known_hosts.d1');
        $name = '.relical-test-0123456789abcdef';

        self::assertSame(['relical', 'relical/host1'], $relative->folderParts());
        self::assertSame(['/srv', '/srv/relical'], $full->folderParts());
        self::assertSame("-ls \"relical/host1/{$name}\"\ncd \"relical\"\ncd \"host1\"\n", $relative->writeTestLookCommands($name));
        self::assertSame("-ls \"/srv/relical/{$name}\"\ncd \"/\"\ncd \"srv\"\ncd \"relical\"\n", $full->writeTestLookCommands($name));
        self::assertSame(
            "mkdir \"relical/host1\"\n-put \"/etc/relical/ssh/a.sent\" \"relical/host1/{$name}\"\n-get \"relical/host1/{$name}\" \"/etc/relical/ssh/a.received\"\nrm \"relical/host1/{$name}\"\n",
            $relative->writeTestCommands(['relical/host1'], '/etc/relical/ssh/a.sent', '/etc/relical/ssh/a.received', $name)
        );
        self::assertSame("pwd\n-ls \"relical/host1\"\n", $relative->probeCommands(), 'the 0.3.0 probe is as it was');
    }

    /** @return iterable<string, array{callable(Destination): string}> */
    public static function badWriteTests(): iterable
    {
        yield 'a name that is not a test file' => [static fn (Destination $d): string => $d->writeTestLookCommands('config')];
        yield 'a glob as the name' => [static fn (Destination $d): string => $d->writeTestCommands([], '/tmp/a', '/tmp/b', '.relical-test-*')];
        yield 'a folder that is not a part of the path' => [static fn (Destination $d): string => $d->writeTestCommands(['other'], '/tmp/a', '/tmp/b', '.relical-test-0123456789abcdef')];
        yield 'a local file with a quote' => [static fn (Destination $d): string => $d->writeTestCommands([], '/tmp/a" "x', '/tmp/b', '.relical-test-0123456789abcdef')];
        yield 'a relative local file' => [static fn (Destination $d): string => $d->writeTestCommands([], 'a', '/tmp/b', '.relical-test-0123456789abcdef')];
    }

    /** @dataProvider badWriteTests */
    public function testTheWriteTestRefusesAnythingElse(callable $build): void
    {
        $this->expectException(InvalidArgumentException::class);
        $build(Destination::fromRecord(['host' => 'backup.example.test', 'port' => 22, 'user' => 'relical', 'path' => 'relical'], '/etc/relical/ssh/known_hosts.d1'));
    }
}
