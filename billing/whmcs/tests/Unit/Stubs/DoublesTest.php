<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Stubs;

use PHPUnit\Framework\TestCase;
use Relical\Whmcs\Tests\Stubs\ActivityLog;
use Relical\Whmcs\Tests\Stubs\HookRegistry;
use Relical\Whmcs\Tests\Stubs\LocalApi;
use Relical\Whmcs\Tests\Stubs\ModuleCallLog;
use Relical\Whmcs\Tests\Stubs\ServicePropertiesDouble;

/**
 * The WHMCS doubles behave as their pages say and offer nothing more, so a
 * test that passes on them would pass on WHMCS's own functions and classes.
 */
final class DoublesTest extends TestCase
{
    protected function setUp(): void
    {
        ModuleCallLog::reset();
        HookRegistry::reset();
        ActivityLog::reset();
        LocalApi::reset();
    }

    public function testLogModuleCallRecordsAndMasksReplaceVars(): void
    {
        logModuleCall('relical', 'info', ['KEY' => 'secret-1', 'op' => 'info'], 'answer secret-1', ['ok' => true], ['secret-1', '']);

        $entries = ModuleCallLog::entries();
        self::assertCount(1, $entries);
        self::assertSame('relical', $entries[0]['module']);
        self::assertSame('info', $entries[0]['action']);
        self::assertSame(['secret-1', ''], $entries[0]['replaceVars']);
        self::assertStringNotContainsString('secret-1', ModuleCallLog::masked(0));
        self::assertStringContainsString('***', ModuleCallLog::masked(0));
    }

    public function testMaskingReplacesTheLongerValueWhole(): void
    {
        logModuleCall('relical', 'info', 'key abc-def', '', '', ['abc', 'abc-def']);

        self::assertStringNotContainsString('-def', ModuleCallLog::masked(0));
    }

    public function testMaskedRefusesAnEntryThatDoesNotExist(): void
    {
        $this->expectException(\OutOfRangeException::class);
        ModuleCallLog::masked(0);
    }

    public function testAddHookRegistersAndFiresInPriorityOrder(): void
    {
        $ran = [];
        add_hook('DailyCronJob', 5, static function (array $vars) use (&$ran): string {
            $ran[] = 'late';
            return 'late';
        });
        add_hook('DailyCronJob', 1, static function (array $vars) use (&$ran): string {
            $ran[] = 'early:' . $vars['x'];
            return 'early';
        });
        add_hook('DailyCronJob', 1, static function () use (&$ran): string {
            $ran[] = 'early-second';
            return 'early-second';
        });

        self::assertCount(3, HookRegistry::for('DailyCronJob'));
        self::assertSame(['early', 'early-second', 'late'], HookRegistry::fire('DailyCronJob', ['x' => 'y']));
        self::assertSame(['early:y', 'early-second', 'late'], $ran);
        self::assertSame([], HookRegistry::fire('AfterCronJob'));
    }

    public function testAddHookRefusesToFireWhatCannotBeCalled(): void
    {
        add_hook('PreCronJob', 1, 'no_such_function_anywhere');

        $this->expectException(\LogicException::class);
        HookRegistry::fire('PreCronJob');
    }

    public function testLogActivityRecordsMessageAndUser(): void
    {
        logActivity('first line');
        logActivity('second line', 301);

        self::assertSame(
            [['message' => 'first line', 'userId' => 0], ['message' => 'second line', 'userId' => 301]],
            ActivityLog::entries()
        );
        self::assertSame(['first line', 'second line'], ActivityLog::messages());
    }

    public function testLocalApiAnswersFromTheScriptInOrderAndRepeatsTheLast(): void
    {
        LocalApi::answer('GetInvoice', ['result' => 'success', 'invoiceid' => 1]);
        LocalApi::answer('GetInvoice', ['result' => 'success', 'invoiceid' => 2]);

        self::assertSame(1, localAPI('GetInvoice', ['invoiceid' => 1])['invoiceid']);
        self::assertSame(2, localAPI('GetInvoice', ['invoiceid' => 2])['invoiceid']);
        self::assertSame(2, localAPI('GetInvoice', ['invoiceid' => 3])['invoiceid']);
    }

    public function testLocalApiRecordsEveryCall(): void
    {
        LocalApi::answer('SendAdminEmail', ['result' => 'success']);
        LocalApi::answer('GetInvoice', ['result' => 'success']);

        localAPI('SendAdminEmail', ['customsubject' => 'a', 'type' => 'system']);
        localAPI('GetInvoice', ['invoiceid' => 7], 'admin');

        self::assertSame(
            [
                ['command' => 'SendAdminEmail', 'values' => ['customsubject' => 'a', 'type' => 'system'], 'admin' => ''],
                ['command' => 'GetInvoice', 'values' => ['invoiceid' => 7], 'admin' => 'admin'],
            ],
            LocalApi::calls()
        );
        self::assertCount(1, LocalApi::callsOf('GetInvoice'));
    }

    public function testLocalApiAnswerCanDependOnTheValuesSent(): void
    {
        LocalApi::answer('DecryptPassword', static fn (array $v): array => [
            'result' => 'success',
            'password' => 'clear-' . $v['password2'],
        ]);

        self::assertSame('clear-x', localAPI('DecryptPassword', ['password2' => 'x'])['password']);
    }

    public function testLocalApiRefusesACommandTheTestDidNotScript(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('UpdateInvoice');
        localAPI('UpdateInvoice', ['invoiceid' => 1]);
    }

    public function testResetForgetsCallsAndScript(): void
    {
        LocalApi::answer('GetInvoice', ['result' => 'success']);
        localAPI('GetInvoice');
        LocalApi::reset();

        self::assertSame([], LocalApi::calls());
        $this->expectException(\LogicException::class);
        localAPI('GetInvoice');
    }

    public function testServicePropertiesGetAndSave(): void
    {
        $properties = new ServicePropertiesDouble(['Domain' => 'example.test']);

        self::assertSame('example.test', $properties->get('Domain'));
        self::assertNull($properties->get('Archive'));

        $properties->save(['Archive' => 'a1']);
        $properties->save(['Domain' => 'other.example.test']);

        self::assertSame('a1', $properties->get('Archive'));
        self::assertSame('other.example.test', $properties->get('Domain'));
        self::assertSame([['Archive' => 'a1'], ['Domain' => 'other.example.test']], $properties->saves);
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function models(): array
    {
        return [
            'service' => [\WHMCS\Service\Service::class],
            'addon' => [\WHMCS\Service\Addon::class],
        ];
    }

    /**
     * The Service Properties page shows a model's serviceProperties and
     * nothing else of it; the double carries exactly that.
     *
     * @param class-string $class
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('models')]
    public function testModelDoublesCarryOnlyServiceProperties(string $class): void
    {
        $reflection = new \ReflectionClass($class);

        self::assertSame(
            ['serviceProperties'],
            array_map(static fn (\ReflectionProperty $p): string => $p->getName(), $reflection->getProperties())
        );
        self::assertSame(
            ['__construct'],
            array_map(static fn (\ReflectionMethod $m): string => $m->getName(), $reflection->getMethods())
        );

        $model = new $class();
        self::assertInstanceOf(ServicePropertiesDouble::class, $model->serviceProperties);
    }

    public function testPropertiesDoubleOffersOnlyGetAndSave(): void
    {
        $methods = array_map(
            static fn (\ReflectionMethod $m): string => $m->getName(),
            (new \ReflectionClass(ServicePropertiesDouble::class))->getMethods(\ReflectionMethod::IS_PUBLIC)
        );
        sort($methods);

        self::assertSame(['__construct', 'get', 'save'], $methods);
    }
}
