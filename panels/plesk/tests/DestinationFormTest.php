<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\DestinationRecord;
use Noiz\Relical\DestinationsView;
use PHPUnit\Framework\TestCase;

/**
 * The destination form per type (SCREENS-3.md 4a, 4b, 4c, 4d, 4e, 4f and
 * section 5): the fields DestinationsView gives the controller, what a post
 * of each type reads as and sends to destinations.php, where each refusal
 * stands, the page script's buttons and their answers, and the Zend options
 * the controller adds, so that no Zend word reaches a screen.
 */
final class DestinationFormTest extends TestCase
{
    /** @return array<string, array<string, mixed>> the fields by element name */
    private static function fields(?array $record): array
    {
        $out = [];
        foreach (DestinationsView::formFields($record) as $field) {
            $out[$field['name']] = $field;
        }

        return $out;
    }

    /** @param array<string, mixed> $post a form post by element name */
    private static function reader(array $post): callable
    {
        return static fn (string $element): mixed => $post[$element] ?? null;
    }

    /** @return array<string, mixed> */
    private static function sftpRecord(): array
    {
        return DestinationRecord::create('d1', ['name' => 'Backup host'] + DestinationFakes::VALUES, ['time' => DestinationFakes::NOW, 'ok' => true, 'message' => 'Connected.'], 'admin', DestinationFakes::NOW);
    }

    /** @return array<string, mixed> */
    private static function folderRecord(): array
    {
        return DestinationRecord::create('d2', DestinationFakes::FOLDER, ['time' => DestinationFakes::NOW, 'ok' => true, 'message' => 'Written.'], 'admin', DestinationFakes::NOW, DestinationRecord::TYPE_FOLDER);
    }

    public function testAddADestinationHasTheFieldsOf4aWithTheTypeSelectOf4b(): void
    {
        $fields = DestinationsView::formFields(null);
        self::assertSame(['dest_name', 'dest_type', 'dest_host', 'dest_port', 'dest_user', 'dest_path', 'dest_folder_path'], array_column($fields, 'name'));
        self::assertSame(['Name', 'Destination type', 'Host', 'Port', 'User', 'Folder', 'Path'], array_column($fields, 'label'));
        self::assertSame([true, true, true, false, true, true, true], array_column($fields, 'required'));
        self::assertSame(['text', 'select', 'text', 'text', 'text', 'text', 'text'], array_column($fields, 'type'));
        self::assertSame(['', 'sftp', '', '22', '', '', ''], array_column($fields, 'value'));
        self::assertSame([
            'For example: Offsite backup server',
            '',
            '',
            '',
            '',
            "Created if it does not exist. A folder name starts in the user's home folder; a name starting with / is a full path.",
            'An absolute path on this server, for example a disk or share you mounted. Created if it does not exist.',
        ], array_column($fields, 'description'));

        $type = self::fields(null)['dest_type'];
        self::assertSame([
            'sftp' => 'SFTP server',
            'folder' => 'A folder on this server',
            's3' => 'S3-compatible storage (not yet available)',
            'other-cloud' => 'Other cloud storage (not yet available)',
            'rest' => 'restic REST server (not yet available)',
            'rclone' => 'FTP and other services, through rclone (not yet available)',
        ], $type['options']);
        self::assertSame(['s3', 'other-cloud', 'rest', 'rclone'], $type['disabled'], 'the four types not built are greyed');
        self::assertNotContains($type['value'], $type['disabled'], 'a greyed type is never chosen');
        foreach ($fields as $field) {
            if ($field['name'] !== 'dest_type') {
                self::assertSame([], $field['disabled'], $field['name']);
            }
        }
    }

    /** Section 5: no type select on a saved page, and only the fields of the record's type. */
    public function testASavedPageHasOnlyTheFieldsOfItsType(): void
    {
        $sftp = DestinationsView::formFields(self::sftpRecord());
        self::assertSame(['dest_name', 'dest_host', 'dest_port', 'dest_user', 'dest_path'], array_column($sftp, 'name'));
        self::assertSame(['Backup host', 'backup.example.test', '22', 'relical', 'relical'], array_column($sftp, 'value'));
        self::assertSame(['Name', 'Host', 'Port', 'User', 'Folder'], array_column($sftp, 'label'));

        $folder = DestinationsView::formFields(self::folderRecord());
        self::assertSame(['dest_name', 'dest_folder_path'], array_column($folder, 'name'));
        self::assertSame(['Local disk', '/var/backups/relical'], array_column($folder, 'value'));
        self::assertSame(['Name', 'Path'], array_column($folder, 'label'));

        // A record saved by releases 1 to 3, with preset, opens as an SFTP server with its values.
        $old = DestinationRecord::decode((string) file_get_contents(__DIR__ . '/fixtures/destination-records/release-1-preset-hetzner.json'), 'd1');
        self::assertSame(['Backup host', 'backup.example.test', '22', 'relical', 'relical'], array_column(DestinationsView::formFields($old), 'value'));
        self::assertSame('SFTP server', DestinationRecord::typeLabel($old));
    }

    /**
     * 4a's rows top to bottom: on Add a destination the type select and the
     * Test row; on a saved page the type as plain text and no Test row,
     * with only the record type's rows.
     */
    public function testTheRowsOrderPerPageAndType(): void
    {
        self::assertSame([
            'dest_name', 'dest_type', 'dest_host', 'dest_port', 'dest_user', 'dest_path', 'dest_folder_path',
            '#relical-dest-auth', '#relical-dest-key', '#relical-dest-connection', '#relical-dest-more', '#relical-dest-more-box',
        ], DestinationsView::formOrder('add'));
        self::assertSame([
            'dest_name', '#relical-dest-type', 'dest_host', 'dest_port', 'dest_user', 'dest_path',
            '#relical-dest-auth', '#relical-dest-key', '#relical-dest-more', '#relical-dest-more-box',
        ], DestinationsView::formOrder('edit', 'sftp'));
        self::assertSame(['dest_name', '#relical-dest-type', 'dest_folder_path', '#relical-dest-more', '#relical-dest-more-box'], DestinationsView::formOrder('edit', 'folder'));
        self::assertSame([
            'sftp' => ['dest_host', 'dest_port', 'dest_user', 'dest_path', '#relical-dest-auth', '#relical-dest-key'],
            'folder' => ['dest_folder_path'],
        ], DestinationsView::typeRows());
        self::assertSame(['box' => 'relical-dest-host-key', 'field' => 'dest_host', 'port' => 'dest_port'], DestinationsView::hostKey());
    }

    /** 4a, 4b: a post reads only the fields of its type; no dest_type reads as sftp. */
    public function testAPostReadsTheFieldsOfItsType(): void
    {
        $sftp = ['dest_name' => 'Backup host', 'dest_host' => 'backup.example.test', 'dest_port' => '22', 'dest_user' => 'relical', 'dest_path' => 'relical', 'dest_folder_path' => '/var/backups/typed-before'];
        self::assertSame(
            ['name' => 'Backup host', 'host' => 'backup.example.test', 'port' => '22', 'user' => 'relical', 'path' => 'relical'],
            DestinationsView::posted(self::reader($sftp)),
            'a post without dest_type reads as releases 1 to 3 posted'
        );
        self::assertSame(
            ['type' => 'sftp', 'name' => 'Backup host', 'host' => 'backup.example.test', 'port' => '22', 'user' => 'relical', 'path' => 'relical'],
            DestinationsView::posted(self::reader(['dest_type' => 'sftp'] + $sftp)),
            'the Path typed while A folder was chosen is not read'
        );
        $folder = ['dest_type' => 'folder', 'dest_name' => 'Local disk', 'dest_host' => '', 'dest_port' => '22', 'dest_user' => '', 'dest_path' => '', 'dest_folder_path' => '/var/backups/relical'];
        self::assertSame(['type' => 'folder', 'name' => 'Local disk', 'folder_path' => '/var/backups/relical'], DestinationsView::posted(self::reader($folder)));
        self::assertSame([], DestinationRecord::errors(DestinationsView::posted(self::reader($folder))), 'a folder post with an empty Host is not refused for Host');

        foreach (['s3', 'other-cloud', 'rest', 'rclone', 'ftp', ''] as $other) {
            $input = DestinationsView::posted(self::reader(['dest_type' => $other] + $sftp));
            self::assertSame(['type' => 'Choose SFTP server or A folder on this server'], DestinationRecord::errors($input), $other);
            self::assertSame('dest_type', DestinationsView::errorElement('type'), 'refused under the select');
        }

        // A saved page has no dest_type: the type is the record's, whatever is posted.
        self::assertSame(
            ['type' => 'folder', 'name' => 'Local disk', 'folder_path' => '/var/backups/relical'],
            DestinationsView::posted(self::reader(['dest_type' => 'sftp'] + $folder), 'folder')
        );
        self::assertSame(
            ['type' => 'sftp', 'name' => 'Backup host', 'host' => 'backup.example.test', 'port' => '22', 'user' => 'relical', 'path' => 'relical'],
            DestinationsView::posted(self::reader(['dest_type' => 'folder'] + $sftp), 'sftp')
        );
    }

    /** 4d, 4f: what Save sends, per type, and that destinations.php reads exactly that. */
    public function testTheSavePayloadsPerType(): void
    {
        $sftp = ['dest_name' => 'Backup host', 'dest_host' => 'backup.example.test', 'dest_port' => '22', 'dest_user' => 'relical', 'dest_path' => 'relical', 'dest_folder_path' => '/var/backups/x'];
        $today = DestinationsView::savePayload(DestinationRecord::values(DestinationsView::posted(self::reader($sftp))), '', null, DestinationsView::posted(self::reader($sftp))['type'] ?? null);
        self::assertSame('{"name":"Backup host","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":""}', $today, 'no dest_type: today\'s payload');

        $input = DestinationsView::posted(self::reader(['dest_type' => 'sftp'] + $sftp));
        $typed = DestinationsView::savePayload(DestinationRecord::values($input), DestinationFakes::FINGERPRINT, null, $input['type']);
        self::assertSame('{"type":"sftp","name":"Backup host","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":"' . DestinationFakes::FINGERPRINT . '"}', $typed);
        self::assertSame(['type' => 'sftp', 'rev' => null, 'values' => ['name' => 'Backup host'] + DestinationFakes::VALUES, 'fingerprint' => DestinationFakes::FINGERPRINT], DestinationRecord::savePayload($typed, false));

        $folder = ['dest_type' => 'folder', 'dest_name' => 'Local disk', 'dest_host' => 'typed.example.test', 'dest_user' => 'x', 'dest_path' => 'y', 'dest_folder_path' => '/var/backups/relical/'];
        $input = DestinationsView::posted(self::reader($folder));
        $json = DestinationsView::savePayload(DestinationRecord::values($input), '', null, $input['type']);
        self::assertSame('{"type":"folder","name":"Local disk","path":"/var/backups/relical"}', $json, 'the other type\'s typed values are not sent');
        self::assertSame(['type' => 'folder', 'rev' => null, 'values' => DestinationFakes::FOLDER, 'fingerprint' => ''], DestinationRecord::savePayload($json, false));

        // Save on a saved folder page (no dest_type field), and on a saved SFTP page.
        $input = DestinationsView::posted(self::reader(['dest_name' => 'Local disk', 'dest_folder_path' => '/var/backups/relical']), 'folder');
        $json = DestinationsView::savePayload(DestinationRecord::values($input), '', 4, $input['type']);
        self::assertSame('{"type":"folder","rev":4,"name":"Local disk","path":"/var/backups/relical"}', $json);
        self::assertSame(['type' => 'folder', 'rev' => 4, 'values' => DestinationFakes::FOLDER, 'fingerprint' => ''], DestinationRecord::savePayload($json, true));
        $input = DestinationsView::posted(self::reader($sftp), 'sftp');
        $json = DestinationsView::savePayload(DestinationRecord::values($input), '', 2, $input['type']);
        self::assertSame('{"type":"sftp","rev":2,"name":"Backup host","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":""}', $json);
        self::assertSame(['type' => 'sftp', 'rev' => 2, 'values' => ['name' => 'Backup host'] + DestinationFakes::VALUES, 'fingerprint' => ''], DestinationRecord::savePayload($json, true));
    }

    /** 4e, 4f: where each refusal stands. */
    public function testEachRefusalStandsUnderItsField(): void
    {
        self::assertSame(
            ['folder_path' => 'Use a full path that starts with /, for example /var/backups/relical'],
            DestinationRecord::errors(DestinationsView::posted(self::reader(['dest_type' => 'folder', 'dest_name' => 'Local disk', 'dest_folder_path' => 'backups'])))
        );
        self::assertSame('dest_folder_path', DestinationsView::errorElement('folder_path'));
        $errors = DestinationRecord::errors(DestinationsView::posted(self::reader(['dest_type' => 'folder', 'dest_name' => 'Local disk', 'dest_folder_path' => '/var/www/vhosts/x'])));
        self::assertSame(["/var/www/vhosts/x is inside /var/www/vhosts, which holds the subscriptions' websites. Choose a folder outside it, for example /var/backups/relical"], array_values($errors));
        self::assertSame(['folder_path'], array_keys($errors));
        foreach (['name' => 'dest_name', 'host' => 'dest_host', 'port' => 'dest_port', 'user' => 'dest_user', 'path' => 'dest_path', 'type' => 'dest_type'] as $field => $element) {
            self::assertSame($element, DestinationsView::errorElement($field));
        }

        // A failed test: under Host (SFTP) or Path (folder), and at the top.
        self::assertSame('dest_host', DestinationsView::testElement('sftp'));
        self::assertSame('dest_folder_path', DestinationsView::testElement('folder'));
        self::assertSame(
            'Not saved: the test failed. The backup server refused this server\'s key. Add the key above to .ssh/authorized_keys of the user relical, then test again.',
            DestinationsView::notSaved("The backup server refused this server's key. Add the key above to .ssh/authorized_keys of the user relical, then test again.")
        );
        // A root script's refusal: under Name when it is about the name, else under Host or Path.
        self::assertSame('dest_name', DestinationsView::refusalElement('sftp', 'Name is already used by another destination'));
        self::assertSame('dest_name', DestinationsView::refusalElement('folder', 'Name is already used by another destination'));
        self::assertSame('dest_host', DestinationsView::refusalElement('sftp', 'A backup is using this destination. Save again when it has finished.'));
        self::assertSame('dest_folder_path', DestinationsView::refusalElement('folder', 'A job stores its backups here, so the path cannot be changed. Add a new destination instead.'));
    }

    /** 4c, 4d: what the page script's buttons send to destinations.php. */
    public function testTheButtonsSendPerType(): void
    {
        $sent = [];
        $run = static function (array $args) use (&$sent): array {
            $sent[] = $args;

            return ['code' => 0, 'data' => ['ok' => true, 'message' => 'Done.'], 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        };
        DestinationsView::check(['op' => 'test', 'type' => 'sftp', 'id' => '', 'host' => 'sftp.example.test', 'port' => '2222', 'user' => 'u000000-sub1', 'path' => 'relical3', 'fingerprint' => DestinationFakes::FINGERPRINT], 'admin', $run);
        DestinationsView::check(['op' => 'test', 'type' => 'folder', 'id' => 'd2', 'path' => '/var/backups/relical-lab'], 'admin', $run);
        DestinationsView::check(['op' => 'test', 'id' => '', 'host' => 'sftp.example.test', 'port' => '22', 'user' => 'relical', 'path' => 'relical', 'fingerprint' => ''], 'admin', $run);
        DestinationsView::check(['op' => 'probe', 'id' => 'd1'], 'admin', $run);
        DestinationsView::check(['op' => 'scan', 'id' => '', 'host' => 'sftp.example.test', 'port' => '2222'], 'admin', $run);

        self::assertSame(['test', '{"id":"","type":"sftp","host":"sftp.example.test","port":2222,"user":"u000000-sub1","path":"relical3","fingerprint":"' . DestinationFakes::FINGERPRINT . '"}'], $sent[0]);
        self::assertSame(['test', '{"id":"d2","type":"folder","path":"/var/backups/relical-lab"}'], $sent[1]);
        self::assertSame(['type' => 'folder', 'id' => 'd2', 'path' => '/var/backups/relical-lab', 'fingerprint' => ''], DestinationRecord::testPayload($sent[1][1]), 'what the page sends is what the script reads');
        self::assertSame(['test', '{"id":"","type":"sftp","host":"sftp.example.test","port":22,"user":"relical","path":"relical","fingerprint":""}'], $sent[2], 'a test without type is an SFTP test');
        self::assertSame(['test-saved', 'd1', 'admin'], $sent[3]);
        self::assertSame(['scan', '{"id":"","host":"sftp.example.test","port":2222}'], $sent[4]);

        // Refused before anything runs: the field's message, with a full stop.
        $refused = static function (): array {
            throw new \LogicException('nothing runs for a refused field');
        };
        self::assertSame(['ok' => false, 'message' => 'Choose SFTP server or A folder on this server.'], DestinationsView::check(['op' => 'test', 'type' => 's3', 'id' => ''], 'admin', $refused));
        self::assertSame(['ok' => false, 'message' => 'Host is required.'], DestinationsView::check(['op' => 'scan', 'id' => '', 'host' => '', 'port' => '22'], 'admin', $refused));
        self::assertSame(['ok' => false, 'message' => 'Use a full path that starts with /, for example /var/backups/relical.'], DestinationsView::check(['op' => 'test', 'type' => 'folder', 'id' => '', 'path' => 'backups'], 'admin', $refused));
        self::assertSame(
            ['ok' => false, 'message' => "/var/www/vhosts/x is inside /var/www/vhosts, which holds the subscriptions' websites. Choose a folder outside it, for example /var/backups/relical."],
            DestinationsView::check(['op' => 'test', 'type' => 'folder', 'id' => '', 'path' => '/var/www/vhosts/x'], 'admin', $refused)
        );
        self::assertSame(['ok' => false, 'message' => 'Test connection needs a saved destination.'], DestinationsView::check(['op' => 'probe', 'id' => ''], 'admin', $refused));
        self::assertSame(['ok' => false, 'message' => 'A destination id is d followed by a number (d1, d2, ...).'], DestinationsView::check(['op' => 'scan', 'id' => 'x', 'host' => 'a.example.test', 'port' => '22'], 'admin', $refused));
        self::assertSame(['ok' => false, 'message' => 'Unknown request.'], DestinationsView::check(['op' => 'remove', 'id' => 'd1'], 'admin', $refused));
    }

    /** 4c: the answer of Check host key, with trusted none, same or other, and no answer. */
    public function testTheAnswersOfTheButtons(): void
    {
        $reply = static fn (int $code, $data, string $stderr = ''): callable => static fn (array $args): array => ['code' => $code, 'data' => $data, 'stdout' => '', 'stderr' => $stderr, 'timed_out' => false];
        $scan = ['op' => 'scan', 'id' => 'd1', 'host' => 'sftp.example.test', 'port' => '2222'];
        foreach (['none', 'same', 'other'] as $trusted) {
            self::assertSame(
                ['ok' => true, 'fingerprint' => DestinationFakes::FINGERPRINT, 'trusted' => $trusted],
                DestinationsView::check($scan, 'admin', $reply(0, ['ok' => true, 'host' => 'sftp.example.test', 'port' => 2222, 'fingerprint' => DestinationFakes::FINGERPRINT, 'pinned' => $trusted === 'same', 'trusted' => $trusted]))
            );
        }
        self::assertSame(
            ['ok' => true, 'fingerprint' => DestinationFakes::FINGERPRINT, 'trusted' => 'none'],
            DestinationsView::check($scan, 'admin', $reply(0, ['ok' => true, 'fingerprint' => DestinationFakes::FINGERPRINT, 'pinned' => true])),
            'a reply without trusted (a root script of release 3) reads as none'
        );
        $noAnswer = 'No answer from sftp.example.test on port 2222 within 15 seconds. Check the host name and the port, and that the backup server lets this server in, then press Check host key again.';
        self::assertSame(['ok' => false, 'message' => $noAnswer], DestinationsView::check($scan, 'admin', $reply(0, ['ok' => false, 'message' => $noAnswer])));
        self::assertSame(
            ['ok' => false, 'message' => 'Name is already used by another destination'],
            DestinationsView::check(['op' => 'probe', 'id' => 'd1'], 'admin', $reply(2, null, 'refused: name is already used by another destination'))
        );
        self::assertSame(
            ['ok' => false, 'message' => 'Not answered.'],
            DestinationsView::check(['op' => 'test', 'type' => 'folder', 'id' => '', 'path' => '/var/backups/relical'], 'admin', $reply(0, ['ok' => false, 'message' => 'Not answered.']))
        );
        self::assertSame(
            ['ok' => true, 'message' => 'Relical wrote, read back and removed a test file in /var/backups/relical.'],
            DestinationsView::check(['op' => 'test', 'type' => 'folder', 'id' => '', 'path' => '/var/backups/relical'], 'admin', $reply(0, ['ok' => true, 'message' => 'Relical wrote, read back and removed a test file in /var/backups/relical.']))
        );
    }

    /**
     * 4a: every refusal is the record's or the page's, never Zend's. The
     * controller adds each field as JobsController::form does: a required
     * field without Zend's NotEmpty, a select without Zend's InArray, and
     * the greyed types as the select's disable list.
     */
    public function testTheControllerAddsTheFieldsWithoutZendsOwnRefusals(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/controllers/IndexController.php');
        self::assertSame(1, preg_match('/private function destinationForm\(\?array \$record\): pm_Form_Simple\s*\{(.*?)\n    \}/s', $source, $m));
        $body = $m[1];
        self::assertStringContainsString("foreach (DestinationsView::formFields(\$record) as \$field) {", $body);
        self::assertSame(1, preg_match("/if \(\\\$field\['required'\]\) \{\s*\\\$options\['autoInsertNotEmptyValidator'\] = false;\s*\}/", $body), 'no Zend NotEmpty on a required field');
        self::assertSame(1, preg_match("/if \(\\\$field\['options'\] !== \[\]\) \{\s*\\\$options\['multiOptions'\] = \\\$field\['options'\];\s*\\\$options\['registerInArrayValidator'\] = false;/", $body), 'no Zend InArray on the select');
        self::assertSame(1, preg_match("/if \(\\\$field\['disabled'\] !== \[\]\) \{\s*\\\$options\['disable'\] = \\\$field\['disabled'\];\s*\}/", $body), 'the greyed types are Zend\'s disable list');

        self::assertSame(1, preg_match('/public function destinationAddAction\(\)\s*\{(.*?)\n    \}/s', $source, $m));
        self::assertStringContainsString("\$this->view->pageTitle = DestinationsView::ADD;", $m[1]);
        self::assertSame('Add a destination', DestinationsView::ADD);

        self::assertSame(1, preg_match('/public function destinationAction\(\)\s*\{(.*?)\n    \}/s', $source, $m));
        self::assertStringContainsString("\$this->view->destinationType = (string) \$record['type'];", $m[1], 'a saved destination\'s page is drawn for its own type');

        self::assertSame(1, preg_match('/public function destinationCheckAction\(\)\s*\{(.*?)\n    \}/s', $source, $m));
        self::assertStringContainsString('DestinationsView::check($request->getPost(), $this->actor(), ', $m[1]);

        self::assertSame(1, preg_match('/private function saveDestination\(pm_Form_Simple \$form, \?array \$record\): bool\s*\{(.*?)\n    \}/s', $source, $m));
        $save = $m[1];
        self::assertStringContainsString("DestinationsView::posted([\$form, 'getValue'], \$record === null ? null : (string) \$record['type'])", $save);
        self::assertStringContainsString('DestinationsView::errorElement($field)', $save);
        self::assertStringContainsString('DestinationsView::refusalElement($type, $message)', $save);
        self::assertStringContainsString('DestinationsView::testElement($type)', $save);
        self::assertStringContainsString("DestinationsView::savePayload(\$values, \$fingerprint, \$rev, \$input['type'] ?? null)", $save);
        self::assertStringNotContainsString("ELEMENTS['host']", $save, 'no refusal is fixed under Host');
        // Plesk's form post is answered as JSON with the field errors only: a
        // status message queued by a refused save would wait in the session
        // for the next page (browser-check.md, slice 3, finding 2). Every
        // refusal goes under a field and nowhere else; only a stored
        // destination queues its message, for the list it is sent back to.
        self::assertSame(1, substr_count($save, '_status->addMessage('), 'one status message');
        self::assertStringContainsString("\$this->_status->addMessage('info', DestinationsView::saved((string) \$values['name'], \$record === null));\n\n        return true;", $save, 'only on the stored path');
        self::assertSame(4, substr_count($save, '$this->destinationError($form, '), 'every refusal under a field');
        self::assertSame(1, preg_match('/private function destinationError\(pm_Form_Simple \$form, string \$element, string \$message\): void\s*\{(.*?)\n    \}/s', $source, $m));
        self::assertStringNotContainsString('_status', $m[1]);
    }
}
