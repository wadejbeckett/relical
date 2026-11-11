<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\PanelSettingsMirror;
use Noiz\Relical\Settings;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase
{
    public function testDefaults(): void
    {
        $settings = new Settings(static fn (string $name, ?string $default): ?string => $default);

        self::assertSame('all', $settings->scope());
        self::assertSame(23, $settings->sftpPort());
        self::assertSame('relical', $settings->sftpPath());
        self::assertSame(['daily' => 14, 'weekly' => 8, 'monthly' => 12], $settings->retention());
        self::assertSame('01:00', $settings->backupTime());
        self::assertSame(20480, $settings->limitUploadKib());
    }

    public function testANonNumericNumberReadsAsInvalidRatherThanZero(): void
    {
        $settings = new Settings(static fn (string $name, ?string $default): ?string => $name === 'sftp_port' ? '23abc' : $default);

        self::assertSame(-1, $settings->sftpPort());
    }

    /** @return array<string, string> a complete, valid settings form */
    private static function form(): array
    {
        return [
            'scope' => 'plan-items',
            'sftp_host' => ' U000000-sub1.your-storagebox.example ',
            'sftp_port' => '23',
            'sftp_user' => 'u000000-sub1',
            'sftp_path' => 'relical/',
            'retention_daily' => '7',
            'retention_weekly' => '4',
            'retention_monthly' => '0',
            'backup_time' => '03:15',
            'limit_upload_kib' => '',
        ];
    }

    public function testValidatedFormIsStoredNormalised(): void
    {
        self::assertSame([], Settings::errors(self::form()));
        self::assertSame([
            'scope' => 'plan-items',
            'sftp_host' => 'u000000-sub1.your-storagebox.example',
            'sftp_port' => '23',
            'sftp_user' => 'u000000-sub1',
            'sftp_path' => 'relical',
            'retention_daily' => '7',
            'retention_weekly' => '4',
            'retention_monthly' => '0',
            'backup_time' => '03:15',
            'limit_upload_kib' => '20480',
        ], Settings::validated(self::form()));
    }

    public function testUploadLimitDefaultsTo20MiBAndZeroMeansNone(): void
    {
        $with = static fn (?string $limit): Settings => new Settings(
            static fn (string $name, ?string $default): ?string => $name === 'limit_upload_kib' && $limit !== null ? $limit : $default
        );
        self::assertSame(20480, $with(null)->limitUploadKib());
        self::assertSame(20480, $with('')->limitUploadKib());
        self::assertSame(0, $with('0')->limitUploadKib());
        self::assertSame('0', Settings::validated(['limit_upload_kib' => '0'] + self::form())['limit_upload_kib']);
    }

    public function testABlankPathAndTimeTakeTheirDefaults(): void
    {
        $form = ['sftp_path' => ' ', 'backup_time' => ''] + self::form();

        self::assertSame([], Settings::errors($form));
        $stored = Settings::validated($form);
        self::assertSame('relical', $stored['sftp_path']);
        self::assertSame('01:00', $stored['backup_time']);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function badForms(): iterable
    {
        yield 'no scope' => [['scope' => ''], 'scope', 'choose'];
        yield 'unknown scope' => [['scope' => 'some'], 'scope', 'choose'];
        yield 'no host' => [['sftp_host' => ''], 'sftp_host', 'host'];
        yield 'host as an option' => [['sftp_host' => '-oProxyCommand=id'], 'sftp_host', 'host'];
        yield 'port text' => [['sftp_port' => '23a'], 'sftp_port', 'port'];
        yield 'port too high' => [['sftp_port' => '70000'], 'sftp_port', 'port'];
        yield 'user' => [['sftp_user' => 'Admin'], 'sftp_user', 'user'];
        yield 'path' => [['sftp_path' => '../x'], 'sftp_path', '..'];
        yield 'weekly' => [['retention_weekly' => 'many'], 'retention_weekly', 'weekly'];
        yield 'nothing kept' => [['retention_daily' => '0', 'retention_weekly' => '0', 'retention_monthly' => '0'], 'retention_daily', 'at least one'];
        yield 'time' => [['backup_time' => '24:00'], 'backup_time', 'HH:MM'];
        yield 'time without colon' => [['backup_time' => '0100'], 'backup_time', 'HH:MM'];
        yield 'limit negative' => [['limit_upload_kib' => '-5'], 'limit_upload_kib', 'upload limit'];
        yield 'array value' => [['sftp_user' => ['x']], 'sftp_user', 'user'];
    }

    /**
     * @dataProvider badForms
     * @param array<string, mixed> $change
     */
    public function testErrorsNameTheField(array $change, string $field, string $message): void
    {
        $errors = Settings::errors($change + self::form());

        self::assertArrayHasKey($field, $errors);
        self::assertStringContainsString($message, $errors[$field]);
        $this->expectException(\InvalidArgumentException::class);
        Settings::validated($change + self::form());
    }

    // ----- email archiving (design 4.6, level 1) -----

    private const AGE1 = 'age1g7apd8qgl6d74hu449egryzhlexa042ru6pk3agas24kvz24epjq8tk7kj';
    private const AGE2 = 'age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqs3290gq';

    /** @param array<string, ?string> $stored */
    private static function stored(array $stored): Settings
    {
        return new Settings(static fn (string $name, ?string $default): ?string => array_key_exists($name, $stored) ? $stored[$name] : $default);
    }

    /** @return array<string, mixed> a complete, valid email archiving form as Plesk's form hands it over */
    private static function archiveForm(): array
    {
        return [
            'archive_interval_hours' => '12',
            'archive_mode' => 'copy',
            'archive_age_days' => ' 730 ',
            'archive_keep_flagged' => '1',
            'client_may' => ['domain_off', 'interval'],
            'client_intervals' => ['6', '24'],
            'client_min_age_days' => '180',
            'backup_last_max' => '30',
            'archive_hold_days' => '400',
            'archive_auto_purge' => '0',
            'escrow_recipients' => "\r\n " . self::AGE1 . " \r\n\r\n",
        ];
    }

    public function testTheArchiveDefaultsAreThoseOfTheDesign(): void
    {
        $settings = self::stored([]);

        self::assertSame(['mode' => 'copy', 'age_days' => 365, 'interval_hours' => 24, 'keep_flagged' => true], $settings->archiveDefaults());
        self::assertSame(['client_may' => ['interval', 'mode', 'copies'], 'client_intervals' => [24, 12, 6], 'client_min_age_days' => 90, 'backup_last_max' => 60], $settings->clientLimits());
        self::assertSame(365, $settings->archiveHoldDays());
        self::assertFalse($settings->archiveAutoPurge());
        self::assertSame([], $settings->escrowRecipients());
        // Blank fields store the defaults; the check boxes are what was ticked.
        self::assertSame(Settings::ARCHIVE_DEFAULTS, Settings::archiveValidated(['client_may' => ['copies', 'mode', 'interval'], 'client_intervals' => ['6', '12', '24'], 'archive_age_days' => ' ']));
        self::assertSame(['client_intervals'], array_keys(Settings::archiveErrors([])), 'nothing ticked offers clients no interval');
    }

    public function testStoredArchiveValuesAreRead(): void
    {
        $settings = self::stored([
            'archive_interval_hours' => '6', 'archive_mode' => 'copy-delete', 'archive_age_days' => '400', 'archive_keep_flagged' => '0',
            'archive_hold_days' => '30', 'archive_auto_purge' => '1', 'escrow_recipients' => self::AGE1 . "\n" . self::AGE2,
        ]);

        self::assertSame(['mode' => 'copy-delete', 'age_days' => 400, 'interval_hours' => 6, 'keep_flagged' => false], $settings->archiveDefaults());
        self::assertSame(30, $settings->archiveHoldDays());
        self::assertTrue($settings->archiveAutoPurge());
        self::assertSame([self::AGE1, self::AGE2], $settings->escrowRecipients());
    }

    public function testUnreadableStoredArchiveValuesRemoveTheLeastMail(): void
    {
        $settings = self::stored([
            'archive_interval_hours' => '7', 'archive_mode' => 'delete', 'archive_age_days' => '1', 'archive_keep_flagged' => 'no',
            'archive_hold_days' => '20', 'archive_auto_purge' => 'yes',
        ]);

        self::assertSame(['mode' => 'copy', 'age_days' => 36500, 'interval_hours' => 24, 'keep_flagged' => true], $settings->archiveDefaults());
        self::assertFalse($settings->archiveAutoPurge());
        self::assertSame([], self::stored(['client_may' => 'mode,mode'])->clientLimits()['client_may']);
        self::assertSame([], self::stored(['client_intervals' => '12,12'])->clientLimits()['client_intervals']);
        self::assertSame(-1, $settings->archiveHoldDays(), 'the configuration refuses it, so it is not written');
        $this->expectException(\InvalidArgumentException::class);
        \Noiz\Relical\ConfigWriter::render(\Noiz\Relical\ConfigWriter::input(['archive_hold_days' => $settings->archiveHoldDays()] + self::configFor(), [], []), 'host.example.test');
    }

    /** @return array<string, mixed> a valid configInput() without the archive keys */
    private static function configFor(): array
    {
        $input = self::stored([])->configInput();
        $input['sftp_host'] = 'u000000-sub1.your-storagebox.example';
        $input['sftp_user'] = 'u000000-sub1';

        return $input;
    }

    public function testAnEmptyClientMayIsStoredSoItCannotReadAsTheDefault(): void
    {
        $stored = Settings::archiveValidated(['client_may' => null] + self::archiveForm());
        self::assertSame(Settings::NONE, $stored['client_may']);
        self::assertSame([], self::stored(['client_may' => $stored['client_may']])->clientLimits()['client_may']);
        self::assertSame(Settings::NONE, Settings::archiveValidated(['client_may' => []] + self::archiveForm())['client_may']);
        // Should Plesk hand back the empty value it was given, it allows nothing either.
        self::assertSame([], self::stored(['client_may' => ''])->clientLimits()['client_may']);
    }

    public function testTheArchiveFormIsStoredNormalised(): void
    {
        self::assertSame([], Settings::archiveErrors(self::archiveForm()));
        self::assertSame([
            'archive_interval_hours' => '12',
            'archive_mode' => 'copy',
            'archive_age_days' => '730',
            'archive_keep_flagged' => '1',
            'client_may' => 'interval,domain_off',
            'client_intervals' => '24,6',
            'client_min_age_days' => '180',
            'backup_last_max' => '30',
            'archive_hold_days' => '400',
            'archive_auto_purge' => '0',
            'escrow_recipients' => self::AGE1,
        ], Settings::archiveValidated(self::archiveForm()));

        $stored = self::stored(Settings::archiveValidated(self::archiveForm()));
        self::assertSame(['client_may' => ['interval', 'domain_off'], 'client_intervals' => [24, 6], 'client_min_age_days' => 180, 'backup_last_max' => 30], $stored->clientLimits());
        self::assertSame(['mode' => 'copy', 'age_days' => 730, 'interval_hours' => 12, 'keep_flagged' => true], $stored->archiveDefaults());
    }

    public function testTheArchiveSettingsReachTheConfiguration(): void
    {
        $stored = self::stored(['archive_auto_purge' => '1', 'archive_hold_days' => '400', 'escrow_recipients' => self::AGE1 . "\n" . self::AGE2]
            + ['sftp_host' => 'u000000-sub1.your-storagebox.example', 'sftp_user' => 'u000000-sub1']);
        $config = \Noiz\Relical\ConfigWriter::render(\Noiz\Relical\ConfigWriter::input($stored->configInput(), [], []), 'host.example.test');

        self::assertSame(400, $config['archive']['hold_days']);
        self::assertTrue($config['archive']['auto_purge']);
        self::assertSame([self::AGE1, self::AGE2], $config['escrow']['recipients']);
    }

    public function testCopyAndDeleteNeedsAnEscrowRecipient(): void
    {
        $form = ['archive_mode' => 'copy-delete'] + self::archiveForm();
        self::assertSame([], Settings::archiveErrors($form));

        foreach (['', " \n ", null] as $none) {
            $errors = Settings::archiveErrors(['escrow_recipients' => $none] + $form);
            self::assertSame(['archive_mode'], array_keys($errors));
            self::assertStringContainsString('escrow recipient', $errors['archive_mode']);
        }
        // Copy only needs none.
        self::assertSame([], Settings::archiveErrors(['escrow_recipients' => ''] + self::archiveForm()));
        // A bad recipient is named on its own field, not as a missing one.
        $errors = Settings::archiveErrors(['escrow_recipients' => 'AGE-SECRET-KEY-1QQQ'] + $form);
        self::assertSame(['escrow_recipients'], array_keys($errors));
        self::assertStringNotContainsString('AGE-SECRET-KEY', $errors['escrow_recipients'], 'a pasted secret key is not repeated');
    }

    /**
     * The contract's test identity (cli/escrow-keygen.txt): it protects
     * nothing, and its public key is AGE1.
     */
    private const SECRET = 'AGE-SECRET-KEY-14NDUX5PLKL9P6RMGKYV9X6VGEM3XP89FA0W3U4GE06MFTLRA8YCS95QU7M';

    /**
     * A plugin identity (here the form age-plugin-yubikey prints): it
     * names a key held by the plugin, and is no public key either.
     */
    private const PLUGIN = 'AGE-PLUGIN-YUBIKEY-1QYQSZQGPQYQSZQGPQYQSZQGPQYQSZQGPQYQSZQGPQYQSZQGPQYQS3290GQ';

    /** @return iterable<string, array{string, string}> the pasted text, and a part of the identity it must never repeat */
    public static function pastedSecretKeys(): iterable
    {
        $secret = substr(self::SECRET, 16, 20);
        $plugin = substr(self::PLUGIN, 20, 20);
        yield 'the identity alone' => [self::SECRET, $secret];
        yield 'below a public key' => [self::AGE2 . "\n" . self::SECRET, $secret];
        yield 'in lower case' => [strtolower(self::SECRET), $secret];
        yield 'with spaces around it' => ["  " . self::SECRET . " \r\n", $secret];
        yield 'the whole age-keygen output' => [(string) file_get_contents(__DIR__ . '/fixtures/contract/cli/escrow-keygen.txt'), $secret];
        yield 'after a comma' => [self::AGE2 . ',' . self::SECRET, $secret];
        yield 'run together with a public key' => [self::AGE2 . self::SECRET, $secret];
        yield 'a plugin identity' => [self::PLUGIN, $plugin];
        yield 'a plugin identity in lower case' => [strtolower(self::PLUGIN), $plugin];
        yield 'a plugin identity below a public key' => [self::AGE1 . "\n" . self::PLUGIN, $plugin];
    }

    /**
     * A secret key pasted into the recipients is refused on its own field,
     * with a message that says what it is and never repeats it, and the
     * form's value is never stored; copy and delete is not refused as
     * "no recipient" on top.
     *
     * @dataProvider pastedSecretKeys
     */
    public function testASecretKeyIsNeverAcceptedAsARecipient(string $text, string $part): void
    {
        self::assertTrue(Settings::hasSecretKey($text));
        $errors = Settings::archiveErrors(['escrow_recipients' => $text, 'archive_mode' => 'copy-delete'] + self::archiveForm());

        self::assertSame(['escrow_recipients'], array_keys($errors));
        self::assertStringContainsString('secret key', $errors['escrow_recipients']);
        self::assertStringContainsString('public key', $errors['escrow_recipients']);
        self::assertStringNotContainsStringIgnoringCase('AGE-SECRET-KEY-1', $errors['escrow_recipients']);
        self::assertStringNotContainsStringIgnoringCase('AGE-PLUGIN-', $errors['escrow_recipients']);
        self::assertStringNotContainsStringIgnoringCase($part, $errors['escrow_recipients']);
        try {
            Settings::archiveValidated(['escrow_recipients' => $text] + self::archiveForm());
            self::fail('a secret key was accepted');
        } catch (\InvalidArgumentException $e) {
            self::assertStringNotContainsStringIgnoringCase($part, $e->getMessage());
        }
    }

    /**
     * A refused form shows each error on its own field, and a pasted
     * secret key is emptied from the field so the page never sends it
     * back; any other refused value is shown again for correcting.
     *
     * @dataProvider pastedSecretKeys
     */
    public function testARefusedFormDoesNotSendASecretKeyBack(string $text, string $part): void
    {
        $form = new FakeArchiveForm();
        self::assertTrue(Settings::refuseArchiveForm(['escrow_recipients' => $text] + self::archiveForm(), [$form, 'getElement']));

        self::assertSame([Settings::ESCROW_RECIPIENTS], array_keys($form->errors));
        self::assertStringContainsString('secret key', $form->errors[Settings::ESCROW_RECIPIENTS][0]);
        self::assertSame(['escrow_recipients' => ''], $form->values, 'the field is emptied');
        self::assertStringNotContainsStringIgnoringCase($part, (string) json_encode([$form->errors, $form->values]));
    }

    public function testARefusedFormKeepsTheOtherValues(): void
    {
        $form = new FakeArchiveForm();
        self::assertTrue(Settings::refuseArchiveForm(['escrow_recipients' => 'age1short', 'archive_age_days' => 'x'] + self::archiveForm(), [$form, 'getElement']));
        self::assertSame(['archive_age_days', 'escrow_recipients'], array_keys($form->errors));
        self::assertMatchesRegularExpression('/^[A-Z].*\.$/', $form->errors['escrow_recipients'][0], 'a sentence on the field');
        self::assertSame([], $form->values, 'nothing is emptied');

        $form = new FakeArchiveForm();
        self::assertFalse(Settings::refuseArchiveForm(self::archiveForm(), [$form, 'getElement']));
        self::assertSame([], $form->errors);
        self::assertSame([], $form->values);
    }

    public function testPublicKeysAreNotTakenForSecretKeys(): void
    {
        self::assertFalse(Settings::hasSecretKey(self::AGE1 . "\n" . self::AGE2));
        self::assertFalse(Settings::hasSecretKey(''));
        self::assertFalse(Settings::hasSecretKey('age1short'));
        self::assertSame([], Settings::archiveErrors(['escrow_recipients' => self::AGE1 . "\n" . self::AGE2] + self::archiveForm()));
    }

    public function testAStoredSecretKeyIsNeverRenderedIntoTheConfiguration(): void
    {
        // A value stored by hand around the form is still refused by the configuration.
        $settings = self::stored(['escrow_recipients' => self::AGE1 . ',' . self::SECRET]
            + ['sftp_host' => 'u000000-sub1.your-storagebox.example', 'sftp_user' => 'u000000-sub1']);
        try {
            \Noiz\Relical\ConfigWriter::render(\Noiz\Relical\ConfigWriter::input($settings->configInput(), [], []), 'host.example.test');
            self::fail('a stored secret key reached the configuration');
        } catch (\InvalidArgumentException $e) {
            self::assertStringNotContainsStringIgnoringCase(substr(self::SECRET, 16, 20), $e->getMessage());
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function badArchiveForms(): iterable
    {
        yield 'interval' => [['archive_interval_hours' => '8'], 'archive_interval_hours', '6, 12 or 24'];
        yield 'mode' => [['archive_mode' => 'delete'], 'archive_mode', 'copied'];
        yield 'age too young' => [['archive_age_days' => '29'], 'archive_age_days', '30 to 36,500'];
        yield 'age too old' => [['archive_age_days' => '36501'], 'archive_age_days', '30 to 36,500'];
        yield 'age text' => [['archive_age_days' => '1y'], 'archive_age_days', 'days'];
        yield 'keep flagged' => [['archive_keep_flagged' => 'yes'], 'archive_keep_flagged', 'on or off'];
        yield 'client may unknown' => [['client_may' => ['interval', 'everything']], 'client_may', 'from the list'];
        yield 'client may NONE with more' => [['client_may' => ['none', 'mode']], 'client_may', 'from the list'];
        yield 'no interval for clients' => [['client_intervals' => []], 'client_intervals', 'at least one'];
        yield 'client interval unknown' => [['client_intervals' => ['8']], 'client_intervals', '6, 12 and 24'];
        yield 'minimum age' => [['client_min_age_days' => '10'], 'client_min_age_days', '30 to 36,500'];
        yield 'most copies' => [['backup_last_max' => '10001'], 'backup_last_max', '0 to 10,000'];
        yield 'most copies negative' => [['backup_last_max' => '-1'], 'backup_last_max', '0 to 10,000'];
        yield 'hold too short' => [['archive_hold_days' => '29'], 'archive_hold_days', '30 to 3,650'];
        yield 'hold too long' => [['archive_hold_days' => '3651'], 'archive_hold_days', '30 to 3,650'];
        yield 'auto purge' => [['archive_auto_purge' => 'on'], 'archive_auto_purge', 'on or off'];
        yield 'recipient' => [['escrow_recipients' => 'age1short'], 'escrow_recipients', 'age public key'];
        yield 'recipient twice' => [['escrow_recipients' => self::AGE1 . "\n" . self::AGE1], 'escrow_recipients', 'twice'];
        yield 'eleven recipients' => [['escrow_recipients' => implode("\n", array_fill(0, 11, self::AGE1))], 'escrow_recipients', 'at most 10'];
        yield 'recipient not ASCII' => [['escrow_recipients' => self::AGE1 . "\u{00a0}"], 'escrow_recipients', 'age public key'];
        yield 'array value' => [['archive_age_days' => ['730']], 'archive_age_days', 'days'];
        yield 'array of arrays' => [['client_may' => [['mode']]], 'client_may', 'from the list'];
    }

    /**
     * @dataProvider badArchiveForms
     * @param array<string, mixed> $change
     */
    public function testArchiveErrorsNameTheField(array $change, string $field, string $message): void
    {
        $errors = Settings::archiveErrors($change + self::archiveForm());

        self::assertSame([$field], array_keys($errors));
        self::assertStringContainsString($message, $errors[$field]);
        $this->expectException(\InvalidArgumentException::class);
        Settings::archiveValidated($change + self::archiveForm());
    }

    public function testTheMainFormIsNotAffectedByTheArchiveSection(): void
    {
        self::assertSame(Settings::KEYS, array_keys(Settings::validated(self::form())));
        self::assertSame([], array_intersect(Settings::KEYS, Settings::ARCHIVE_KEYS));
        self::assertSame(array_merge(Settings::KEYS, Settings::ARCHIVE_KEYS), Settings::ALL_KEYS);
        self::assertSame(Settings::ARCHIVE_KEYS, array_keys(Settings::ARCHIVE_DEFAULTS));
    }

    // ----- the mirror -----

    public function testTheMirrorKeepsTheEmailArchivingSettings(): void
    {
        $stored = Settings::validated(self::form()) + Settings::archiveValidated(['escrow_recipients' => self::AGE1 . "\n" . self::AGE2] + self::archiveForm());
        $json = PanelSettingsMirror::encode(PanelSettingsMirror::stored(static fn (string $key): ?string => $stored[$key] ?? null));

        self::assertSame(Settings::ALL_KEYS, array_keys(PanelSettingsMirror::decode($json)));
        self::assertSame($stored[Settings::ESCROW_RECIPIENTS], PanelSettingsMirror::decode($json)[Settings::ESCROW_RECIPIENTS]);
        self::assertSame(self::AGE1 . ',' . self::AGE2, $stored[Settings::ESCROW_RECIPIENTS], 'no line break, which the mirror refuses');
        self::assertSame([self::AGE1, self::AGE2], self::stored(PanelSettingsMirror::decode($json))->escrowRecipients());
        self::assertSame(Settings::archiveValidated(self::archiveForm()), array_intersect_key(
            Settings::archiveValidated(PanelSettingsMirror::decode(PanelSettingsMirror::encode(Settings::archiveValidated(self::archiveForm())))),
            array_flip(Settings::ARCHIVE_KEYS)
        ), 'a mirrored value passes the form check unchanged');
    }

    public function testWriteConfigChecksTheSettingsBeforeItReplacesTheMirror(): void
    {
        // write-config.php renders the configuration first, so settings it
        // refuses (none at all after a reinstall) never replace the mirror.
        $source = (string) file_get_contents(__DIR__ . '/../plib/scripts/write-config.php');
        $render = strpos($source, 'ConfigWriter::render(');
        $mirror = strpos($source, 'RootFile::write(Paths::PANEL_SETTINGS, PanelSettingsMirror::encode(');
        $write = strpos($source, 'ConfigFiles::write(');
        self::assertIsInt($render);
        self::assertIsInt($mirror);
        self::assertIsInt($write);
        self::assertLessThan($mirror, $render);
        self::assertLessThan($write, $mirror);
        self::assertSame('/etc/relical/panel-settings.json', \Noiz\Relical\Paths::PANEL_SETTINGS);
    }
}

/** The elements of a Plesk form as Settings::refuseArchiveForm() uses them. */
final class FakeArchiveForm
{
    /** @var array<string, list<string>> */
    public array $errors = [];
    /** @var array<string, mixed> */
    public array $values = [];

    public function getElement(string $name): object
    {
        $form = $this;

        return new class ($form, $name) {
            public function __construct(private FakeArchiveForm $form, private string $name)
            {
            }

            public function addError(string $message): self
            {
                $this->form->errors[$this->name][] = $message;

                return $this;
            }

            public function setValue(mixed $value): self
            {
                $this->form->values[$this->name] = $value;

                return $this;
            }
        };
    }
}
