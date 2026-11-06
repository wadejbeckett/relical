<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\PanelSettingsMirror;
use Noiz\Relical\Settings;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PanelSettingsMirrorTest extends TestCase
{
    public function testRoundTripKeepsEveryKnownSettingInTheFormsOrder(): void
    {
        $values = ['backup_time' => '03:15', 'sftp_host' => 'u000000-sub1.your-storagebox.example', 'scope' => 'all'];
        $json = PanelSettingsMirror::encode($values);

        self::assertSame(
            ['scope' => 'all', 'sftp_host' => 'u000000-sub1.your-storagebox.example', 'backup_time' => '03:15'],
            PanelSettingsMirror::decode($json)
        );
        self::assertStringEndsWith("\n", $json);
        $doc = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        self::assertSame(PanelSettingsMirror::VERSION, $doc['version']);
        self::assertSame($json, PanelSettingsMirror::encode(PanelSettingsMirror::decode($json)), 'the same values give the same bytes');
    }

    public function testEncodeLeavesOutWhatIsNotASetting(): void
    {
        $json = PanelSettingsMirror::encode(['sftp_port' => '23', 'not_a_setting' => 'x']);

        self::assertSame(['sftp_port' => '23'], PanelSettingsMirror::decode($json));
    }

    public function testDecodeIgnoresKeysThisVersionDoesNotKnow(): void
    {
        // A mirror written by a later version can carry settings this one does not have.
        self::assertSame(['sftp_port' => '23'], PanelSettingsMirror::decode('{"version": 1, "settings": {"sftp_port": "23", "some_later_key": "6"}}'));
    }

    public function testStoredReadsOnlyTheSettingsThatAreThere(): void
    {
        $plesk = ['sftp_host' => 'u000000-sub1.your-storagebox.example', 'sftp_port' => '23', 'unrelated' => 'x'];

        self::assertSame(
            ['sftp_host' => 'u000000-sub1.your-storagebox.example', 'sftp_port' => '23'],
            PanelSettingsMirror::stored(static fn (string $key): ?string => $plesk[$key] ?? null)
        );
        self::assertSame([], PanelSettingsMirror::stored(static fn (string $key): ?string => null));
    }

    public function testTheMirrorCoversEverySetting(): void
    {
        $all = array_fill_keys(Settings::ALL_KEYS, 'x');

        self::assertSame($all, PanelSettingsMirror::decode(PanelSettingsMirror::encode($all)));
        self::assertContains('escrow_recipients', array_keys($all), 'the email archiving settings too');
    }

    /** @return iterable<string, array{string}> */
    public static function badMirrors(): iterable
    {
        yield 'not JSON' => ['not json'];
        yield 'a list' => ['[]'];
        yield 'no version' => ['{"settings": {}}'];
        yield 'another version' => ['{"version": 2, "settings": {}}'];
        yield 'version as a string' => ['{"version": "1", "settings": {}}'];
        yield 'no settings' => ['{"version": 1}'];
        yield 'settings a list' => ['{"version": 1, "settings": ["x"]}'];
        yield 'a number value' => ['{"version": 1, "settings": {"sftp_port": 23}}'];
        yield 'a null value' => ['{"version": 1, "settings": {"sftp_port": null}}'];
        yield 'a control character' => ['{"version": 1, "settings": {"sftp_path": "a\u0000b"}}'];
        yield 'too long' => ['{"version": 1, "settings": {"sftp_path": "' . str_repeat('a', 5001) . '"}}'];
        yield 'an unknown top-level key' => ['{"version": 1, "settings": {}, "extra": 1}'];
        yield 'a bad key' => ['{"version": 1, "settings": {"Bad Key": "x"}}'];
    }

    /** @dataProvider badMirrors */
    public function testDecodeRefusesAMirrorItCannotTrust(string $json): void
    {
        $this->expectException(RuntimeException::class);
        PanelSettingsMirror::decode($json);
    }
}
