<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Relical\Whmcs\Tests\Stubs\ActivityLog;
use Relical\Whmcs\Tests\Stubs\Csrf;
use Relical\Whmcs\Tests\Stubs\HookRegistry;
use Relical\Whmcs\Tests\Stubs\LocalApi;
use Relical\Whmcs\Tests\Stubs\Users;
use Relical\Whmcs\Tests\Support\FakeRelicalPlesk;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Billing\Reading;
use WHMCS\Module\Server\Relical\Billing\ReadingStore;
use WHMCS\Module\Server\Relical\Billing\TermsStore;
use WHMCS\Module\Server\Relical\Client\ArchiveRuns;
use WHMCS\Module\Server\Relical\Client\CallBudget;
use WHMCS\Module\Server\Relical\Client\ClientPage;
use WHMCS\Module\Server\Relical\Client\OrderReservations;
use WHMCS\Module\Server\Relical\Client\SubscriptionCache;
use WHMCS\Module\Server\Relical\Text\ClientText;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\DateFormat;

/**
 * The client panel on a hosting service's page and the client page
 * index.php?m=relicalbilling (plan W19, D6, D2.3-D2.5), through the real
 * entry points (the ClientAreaProductDetailsOutput hook and
 * relicalbilling_clientarea) against the fake Relical for Plesk.
 *
 * The scene: client 301's service 101 on the Plesk subscription
 * example.test, which also holds shop.example.test and blog.example.test
 * with mail and nomail.example.test without; addon 201 archives
 * example.test. The archiving addon applies to product 3 and costs
 * R60.00 a month; storage is R10.00 a month for every 100 GB.
 */
final class ClientAreaTest extends LifecycleSceneTestCase
{
    private const BLOG = '2c3d4e5f-6a7b-4c8d-9e0f-1a2b3c4d5e6f';

    private const NOMAIL = '3d4e5f6a-7b8c-4d9e-8f0a-1b2c3d4e5f6a';

    private const OTHER_CLIENT = 302;

    private const OTHER_SERVICE = 102;

    private int $zar = 0;

    /** @var list<int> the addon ids AddOrder created, in order */
    private array $ordered = [];

    private int $nextAddon = 400;

    /**
     * Runs once inside the next AddOrder, after WHMCS created the addon and
     * its invoice and before AddOrder answers: what WHMCS or the client does
     * meanwhile (a second click, auto-setup on a paid invoice).
     *
     * @var (\Closure(int): void)|null
     */
    private ?\Closure $insideAddOrder = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->zar = (int) $this->db->table('tblcurrencies')->where('code', 'ZAR')->value('id');
        $this->db->table('tblcurrencies')->where('id', $this->zar)->update(['prefix' => 'R', 'format' => 2]);
        $this->configuration('DateFormat', 'DD/MM/YYYY');
        $this->db->table('tbladdons')->where('id', $this->product)->update(['packages' => '3,9']);
        $this->setting('archive_addon_id', (string) $this->product);
        $this->setting('archive_block_gb', '100');
        $this->setting('archive_floor_blocks', '1');
        $this->pricing($this->zar, '60.00');
        $this->syncTerms();

        $this->fake->addDomain('17', '24', 'blog.example.test', self::BLOG);
        $this->fake->addDomain('17', '25', 'nomail.example.test', self::NOMAIL, false);

        WhmcsTables::insert($this->db, 'tblclients', ['id' => self::OTHER_CLIENT, 'currency' => $this->zar]);
        WhmcsTables::insert($this->db, 'tblhosting', [
            'id' => self::OTHER_SERVICE, 'userid' => self::OTHER_CLIENT, 'packageid' => 3, 'server' => 0, 'domain' => 'other.example.test',
            'paymentmethod' => 'banktransfer', 'billingcycle' => 'Monthly', 'nextduedate' => '2026-12-01', 'domainstatus' => 'Active',
        ]);

        LocalApi::answer('AddOrder', function (array $values): array {
            $id = $this->nextAddon++;
            $this->addon($id, [
                'hostingid' => (int) $values['serviceid'], 'addonid' => (int) $values['addonid'], 'userid' => (int) $values['clientid'],
                'server' => 0, 'paymentmethod' => (string) $values['paymentmethod'],
            ]);
            $invoice = $this->invoice($id, 'Unpaid', '2026-11-06');
            $this->ordered[] = $id;
            $inside = $this->insideAddOrder;
            $this->insideAddOrder = null;
            if ($inside !== null) {
                $inside($id);
            }

            return ['result' => 'success', 'orderid' => 900 + $id, 'addonids' => (string) $id, 'invoiceid' => $invoice];
        });

        $this->created(201);
    }

    protected function tearDown(): void
    {
        unset($_SESSION['uid']);
        $_GET = [];
        $_POST = [];
        unset($_SERVER['REQUEST_METHOD']);
        parent::tearDown();
    }

    // ---- ownership (the reviewer's IDOR attack) ----------------------------

    public function testAnotherClientsServiceIsRefused(): void
    {
        $before = count($this->operations());

        $page = $this->page(self::OTHER_CLIENT, ['service' => (string) self::SERVICE]);
        self::assertSame('templates/client/message', $page['templatefile']);
        self::assertSame($this->text()->notFound(), $page['vars']['message']);
        self::assertNull($page['vars']['back'], 'not even a link to the service is given');

        $post = $this->page(self::OTHER_CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);
        self::assertSame($this->text()->notFound(), $post['vars']['message']);

        $choose = $this->page(self::OTHER_CLIENT, ['service' => (string) self::SERVICE, 'addon' => '201'], ['domain' => 'shop.example.test']);
        self::assertSame($this->text()->notFound(), $choose['vars']['message']);

        // The addon of another service, named on the client's own service.
        $this->addon(202, ['hostingid' => self::OTHER_SERVICE, 'userid' => self::OTHER_CLIENT]);
        $foreign = $this->page(self::CLIENT, ['service' => (string) self::SERVICE, 'addon' => '202'], ['domain' => 'shop.example.test']);
        self::assertSame($this->text()->notFound(), $foreign['vars']['message']);

        // Not logged in, and nonsense ids.
        self::assertSame($this->text()->notFound(), $this->page(0, ['service' => (string) self::SERVICE])['vars']['message']);
        self::assertSame($this->text()->notFound(), $this->page(self::CLIENT, ['service' => '101 OR 1=1'])['vars']['message']);

        self::assertSame([], $this->operationsSince($before), 'Plesk is never called for a service the client does not own');
        self::assertSame([], LocalApi::callsOf('AddOrder'));
        self::assertNull($this->repo->binding(202));
        self::assertSame('', $this->panel(self::SERVICE, self::OTHER_CLIENT), 'no panel on a service the client does not own');
    }

    // ---- what the page lists and orders --------------------------------

    public function testTheListAndThePrice(): void
    {
        $page = $this->page(self::CLIENT, ['service' => (string) self::SERVICE]);

        self::assertSame('templates/client/domains', $page['templatefile']);
        self::assertTrue($page['requirelogin']);
        self::assertSame(['blog.example.test', 'shop.example.test'], $page['vars']['domains'], 'mail domains whose archiving is off');
        self::assertSame(
            'R60.00 a month for each domain, plus R10.00 a month for every 100 GB the archive uses on our storage, '
            . 'at least 100 GB; nothing extra on your own storage.',
            $page['vars']['price'],
        );
        self::assertNull($page['vars']['terms']);
        self::assertSame('index.php?m=relicalbilling&service=101', $page['vars']['action']);
        self::assertSame(Csrf::TOKEN, $page['vars']['token']);
    }

    public function testADomainOutsideTheSubscriptionIsRefused(): void
    {
        foreach (['other.example.test', 'nomail.example.test', 'example.test', '<b>x</b>', ''] as $domain) {
            $page = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => $domain]);
            self::assertSame('templates/client/domains', $page['templatefile'], $domain);
            self::assertSame($this->text()->domainUnavailable(), $page['vars']['error'], $domain);
        }
        self::assertSame([], LocalApi::callsOf('AddOrder'));
        self::assertSame([], $this->ordered);
    }

    public function testADomainHeldByAnotherAddonIsNotListed(): void
    {
        $this->addon(203);
        $this->chosen(203, self::BLOG, 24, 'blog.example.test');

        $page = $this->page(self::CLIENT, ['service' => (string) self::SERVICE]);
        self::assertSame(['shop.example.test'], $page['vars']['domains']);

        $post = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'blog.example.test']);
        self::assertSame($this->text()->domainUnavailable(), $post['vars']['error']);
        self::assertSame([], LocalApi::callsOf('AddOrder'));
        self::assertSame(203, $this->repo->guidHolder(self::BLOG));
    }

    public function testADoubleClickPlacesOneOrder(): void
    {
        $first = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);
        $second = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);

        self::assertSame($this->text()->ordered('shop.example.test'), $first['vars']['message']);
        self::assertSame($this->text()->domainUnavailable(), $second['vars']['error']);
        self::assertCount(1, LocalApi::callsOf('AddOrder'));
        self::assertSame([400], $this->ordered);
        self::assertSame(400, $this->repo->guidHolder(self::SHOP));

        // A second tab while the first order is still under way: the hold.
        $hold = new OrderReservations($this->db, $this->repo, fn (): \DateTimeImmutable => $this->now);
        self::assertTrue($hold->take(self::BLOG, self::CLIENT, self::SERVICE));
        $third = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'blog.example.test']);
        self::assertSame($this->text()->domainUnavailable(), $third['vars']['error']);
        self::assertCount(1, LocalApi::callsOf('AddOrder'));
        self::assertSame([], $third['vars']['domains'], 'a domain on order is not offered either');
    }

    public function testASecondClickWhileTheOrderIsUnderWayOrdersNothing(): void
    {
        $second = [];
        $this->insideAddOrder = function () use (&$second): void {
            // The same domain clicked again, and written differently in a second tab.
            $second[] = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);
            $second[] = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'SHOP.Example.Test.']);
        };

        $first = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);

        self::assertSame($this->text()->ordered('shop.example.test'), $first['vars']['message']);
        self::assertCount(2, $second);
        foreach ($second as $page) {
            self::assertSame('templates/client/domains', $page['templatefile']);
            self::assertSame($this->text()->domainUnavailable(), $page['vars']['error']);
            self::assertSame(['blog.example.test'], $page['vars']['domains'], 'the domain on order is not offered');
        }
        self::assertCount(1, LocalApi::callsOf('AddOrder'));
        self::assertSame([400], $this->ordered, 'one addon');
        self::assertSame(1, $this->db->table('tblinvoiceitems')->where('type', 'Addon')->whereIn('relid', [400, 401])->count(), 'one invoice');
        self::assertSame(400, $this->repo->guidHolder(self::SHOP));
    }

    public function testAnAddonPaidAndCreatedInsideAddOrderArchivesTheDomainOrdered(): void
    {
        // The client archives no domain yet, so the main domain example.test is free;
        // the service names its own Plesk server.
        self::assertSame('success', $this->call('TerminateAccount', 201));
        $this->db->table('tblhosting')->where('id', self::SERVICE)->update(['server' => $this->serverId]);
        self::assertNull($this->repo->guidHolder(self::MAIN));

        // WHMCS applies the client's credit to the new invoice and runs auto-setup inside AddOrder.
        $created = null;
        $this->insideAddOrder = function (int $id) use (&$created): void {
            $invoice = (int) $this->db->table('tblinvoiceitems')->where('relid', $id)->value('invoiceid');
            $this->setInvoiceStatus($invoice, 'Paid');
            $created = $this->call('CreateAccount', $id);
        };

        $page = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'blog.example.test']);
        self::assertSame($this->text()->ordered('blog.example.test'), $page['vars']['message']);
        self::assertIsString($created);
        self::assertNotSame('success', $created);
        self::assertStringNotContainsString('Choose which domain', $created, 'no false request to the administrator');
        self::assertStringContainsString('client page', $created);
        self::assertNull($this->repo->guidHolder(self::MAIN), 'the main domain was not taken');
        $binding = $this->repo->binding(400);
        self::assertNotNull($binding);
        self::assertSame([BindingRow::CHOSEN, self::BLOG], [$binding->state, $binding->domainGuid]);
        self::assertSame('Pending', $this->addonStatus(400));
        self::assertSame([], $this->mails(), 'a create left for the cron is no failure to mail');
        self::assertSame([], $this->differences(400), 'nor one to list');

        // The converger creates the paid addon with the domain ordered.
        $this->cron();
        self::assertSame('Active', $this->addonStatus(400));
        self::assertSame('on', $this->record(self::BLOG)['api']);
        self::assertNotSame('on', $this->record(self::MAIN)['api']);
        self::assertSame([], $this->mails());
        self::assertSame([], $this->differences(400));
    }

    public function testACartAddonPaidWhileAPageOrderIsUnderWayIsCreatedByTheCron(): void
    {
        // The client archives no domain yet, so the main domain example.test is free.
        self::assertSame('success', $this->call('TerminateAccount', 201));
        $this->db->table('tblhosting')->where('id', self::SERVICE)->update(['server' => $this->serverId]);
        self::assertNull($this->repo->guidHolder(self::MAIN));

        // Another addon from the cart, paid, is set up by WHMCS while the
        // page's order for blog.example.test is inside AddOrder.
        $this->addon(210);
        $this->invoice(210, 'Paid', '2026-11-06');
        $created = null;
        $this->insideAddOrder = function () use (&$created): void {
            $created = $this->call('CreateAccount', 210);
        };

        $page = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'blog.example.test']);
        self::assertSame($this->text()->ordered('blog.example.test'), $page['vars']['message']);
        self::assertIsString($created);
        self::assertNotSame('success', $created);
        self::assertSame('Pending', $this->addonStatus(210));
        self::assertNull($this->repo->binding(210));
        self::assertSame([], $this->mails());
        self::assertSame([], $this->differences(210));

        // Once the page's order is placed, the cron creates the paid addon
        // on the service's own domain.
        $this->cron();
        self::assertSame('Active', $this->addonStatus(210));
        $binding = $this->repo->binding(210);
        self::assertNotNull($binding);
        self::assertSame([BindingRow::BOUND, self::MAIN], [$binding->state, $binding->domainGuid]);
        self::assertSame('on', $this->record(self::MAIN)['api']);
        self::assertSame('Pending', $this->addonStatus(400), 'the page\'s own addon waits for its invoice');
        self::assertSame([], $this->mails());
    }

    public function testACartAddonDeferredByAPageOrderIsAskedForItsDomainWhenTheMainOneIsTaken(): void
    {
        // Addon 201 archives example.test, so a second addon needs a choice.
        $this->db->table('tblhosting')->where('id', self::SERVICE)->update(['server' => $this->serverId]);
        $this->addon(210);
        $this->invoice(210, 'Paid', '2026-11-06');
        $this->insideAddOrder = function (): void {
            self::assertNotSame('success', $this->call('CreateAccount', 210));
        };
        $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'blog.example.test']);
        self::assertSame([], $this->mails());

        $this->cron();
        self::assertSame('Pending', $this->addonStatus(210));
        self::assertNull($this->repo->binding(210));
        $intent = $this->intent(210);
        self::assertNotNull($intent);
        self::assertStringContainsString('Choose which domain', (string) $intent->lastError, 'the real reason, for the administrator');
        self::assertStringContainsString('Choose the domain', $this->panel(self::SERVICE, self::CLIENT), 'and the client can choose');

        // The client chooses; the next cron run creates it.
        $this->page(self::CLIENT, ['service' => (string) self::SERVICE, 'addon' => '210'], ['domain' => 'shop.example.test']);
        $this->later('+1 hour');
        $this->cron();
        self::assertSame('Active', $this->addonStatus(210));
        self::assertSame('on', $this->record(self::SHOP)['api']);
    }

    public function testAnAddonOfTheClientsOtherServiceIsRefused(): void
    {
        WhmcsTables::insert($this->db, 'tblhosting', [
            'id' => 103, 'userid' => self::CLIENT, 'packageid' => 3, 'server' => 0, 'domain' => 'second.example.test',
            'paymentmethod' => 'banktransfer', 'billingcycle' => 'Monthly', 'nextduedate' => '2026-12-01', 'domainstatus' => 'Active',
        ]);
        $this->addon(209, ['hostingid' => 103]);
        $before = count($this->operations());

        $get = $this->page(self::CLIENT, ['service' => (string) self::SERVICE, 'addon' => '209']);
        self::assertSame($this->text()->notFound(), $get['vars']['message']);
        $post = $this->page(self::CLIENT, ['service' => (string) self::SERVICE, 'addon' => '209'], ['domain' => 'shop.example.test']);
        self::assertSame($this->text()->notFound(), $post['vars']['message']);

        self::assertNull($this->repo->binding(209));
        self::assertSame([], $this->operationsSince($before), 'Plesk is not called');
        self::assertSame([], LocalApi::callsOf('AddOrder'));
    }

    /** @return iterable<string, array{string}> */
    public static function serviceStatusesNotActive(): iterable
    {
        foreach (['Pending', 'Suspended', 'Terminated', 'Cancelled', 'Fraud'] as $status) {
            yield $status => [$status];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('serviceStatusesNotActive')]
    public function testNothingIsOfferedOnAServiceThatIsNotActive(string $status): void
    {
        $this->db->table('tblhosting')->where('id', self::SERVICE)->update(['domainstatus' => $status]);
        $before = count($this->operations());

        $page = $this->page(self::CLIENT, ['service' => (string) self::SERVICE]);
        self::assertSame($this->text()->notAvailable(), $page['vars']['message']);
        $post = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);
        self::assertSame($this->text()->notAvailable(), $post['vars']['message']);

        self::assertSame([], LocalApi::callsOf('AddOrder'));
        self::assertSame([], $this->operationsSince($before), 'Plesk is not called');
        self::assertNull($this->repo->guidHolder(self::SHOP));
        self::assertStringNotContainsString($this->text()->archiveAnother(), $this->panel(self::SERVICE, self::CLIENT));
    }

    // ---- the users of a client account (WHMCS 8) ------------------------

    public function testAUserWithoutTheOrdersPermissionCannotOrder(): void
    {
        Users::$userId = 7;
        LocalApi::answer('GetUserPermissions', ['result' => 'success', 'permissions' => ['profile', 'products', 'invoices']]);

        $page = $this->page(self::CLIENT, ['service' => (string) self::SERVICE]);
        self::assertSame($this->text()->notAvailable(), $page['vars']['message']);
        $post = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);
        self::assertSame($this->text()->notAvailable(), $post['vars']['message']);

        self::assertSame([], LocalApi::callsOf('AddOrder'));
        self::assertNull($this->repo->guidHolder(self::SHOP));
        self::assertSame(['user_id' => 7, 'client_id' => self::CLIENT], LocalApi::callsOf('GetUserPermissions')[0]['values']);
        self::assertStringNotContainsString($this->text()->archiveAnother(), $this->panel(self::SERVICE, self::CLIENT));
    }

    public function testAUserWithTheOrdersPermissionOrders(): void
    {
        Users::$userId = 7;
        LocalApi::answer('GetUserPermissions', ['result' => 'success', 'permissions' => 'products,orders']);

        $page = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);
        self::assertSame($this->text()->ordered('shop.example.test'), $page['vars']['message']);
        self::assertCount(1, LocalApi::callsOf('AddOrder'));
        self::assertStringContainsString($this->text()->archiveAnother(), $this->panel(self::SERVICE, self::CLIENT));
    }

    public function testAUserWithoutTheProductsPermissionCannotChoose(): void
    {
        $this->addon(210);
        Users::$userId = 7;
        LocalApi::answer('GetUserPermissions', ['result' => 'success', 'permissions' => ['orders', 'invoices']]);

        $get = $this->page(self::CLIENT, ['service' => (string) self::SERVICE, 'addon' => '210']);
        self::assertSame($this->text()->notAvailable(), $get['vars']['message']);
        $post = $this->page(self::CLIENT, ['service' => (string) self::SERVICE, 'addon' => '210'], ['domain' => 'shop.example.test']);
        self::assertSame($this->text()->notAvailable(), $post['vars']['message']);
        self::assertNull($this->repo->binding(210));
    }

    public function testPermissionsThatCannotBeReadRefuseTheUser(): void
    {
        Users::$userId = 7;
        LocalApi::answer('GetUserPermissions', ['result' => 'error', 'message' => 'User is not associated with client']);
        $post = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);
        self::assertSame($this->text()->notAvailable(), $post['vars']['message']);

        LocalApi::answer('GetUserPermissions', ['result' => 'success']);
        $post = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);
        self::assertSame($this->text()->notAvailable(), $post['vars']['message']);

        // No user logged in at all.
        Users::$userId = null;
        $post = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);
        self::assertSame($this->text()->notAvailable(), $post['vars']['message']);
        self::assertSame([], LocalApi::callsOf('AddOrder'));
    }

    public function testTheOwnerAndAnAdministratorLoggedInAsTheClientMayOrder(): void
    {
        // The owner: no permission list is read.
        $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);
        self::assertSame([], LocalApi::callsOf('GetUserPermissions'));

        Users::$userId = null;
        Users::$masquerading = true;
        $page = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'blog.example.test']);
        self::assertSame($this->text()->ordered('blog.example.test'), $page['vars']['message']);
        self::assertCount(2, LocalApi::callsOf('AddOrder'));
    }

    public function testTheOrderNamesTheServiceTheAddonAndThePaymentMethod(): void
    {
        $before = count($this->operations());
        $page = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);

        self::assertSame([[
            'clientid' => self::CLIENT,
            'serviceid' => self::SERVICE,
            'addonid' => $this->product,
            'paymentmethod' => 'banktransfer',
        ]], array_column(LocalApi::callsOf('AddOrder'), 'values'));
        $binding = $this->repo->binding(400);
        self::assertNotNull($binding);
        self::assertSame(BindingRow::CHOSEN, $binding->state);
        self::assertSame([self::SHOP, 23, 17, 'client:301'], [$binding->domainGuid, $binding->domainId, $binding->subscriptionId, $binding->chosenBy]);
        self::assertSame(['url' => 'viewinvoice.php?id=7001', 'label' => $this->text()->viewInvoice()], $page['vars']['link']);
        self::assertSame(['subscription-get'], $this->operationsSince($before), 'one live call');
        self::assertFalse((new OrderReservations($this->db, $this->repo, fn (): \DateTimeImmutable => $this->now))->held(self::SHOP));
    }

    public function testAFailedOrderLeavesTheDomainFree(): void
    {
        LocalApi::reset();
        LocalApi::answer('DecryptPassword', ['result' => 'success', 'password' => FakeRelicalPlesk::ADMIN_KEY]);
        LocalApi::answer('AddOrder', ['result' => 'error', 'message' => 'Payment method not valid']);

        $page = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);
        self::assertSame($this->text()->failed(), $page['vars']['message']);
        self::assertCount(1, LocalApi::callsOf('AddOrder'));
        self::assertNull($this->repo->guidHolder(self::SHOP));
        self::assertFalse((new OrderReservations($this->db, $this->repo, fn (): \DateTimeImmutable => $this->now))->held(self::SHOP));
        self::assertContains('shop.example.test', $this->page(self::CLIENT, ['service' => (string) self::SERVICE])['vars']['domains']);
        self::assertStringContainsString('Payment method not valid', implode("\n", ActivityLog::messages()));
    }

    public function testAnAddonNotApplicableToTheProductIsRefused(): void
    {
        $this->db->table('tbladdons')->where('id', $this->product)->update(['packages' => '30,4']);

        $page = $this->page(self::CLIENT, ['service' => (string) self::SERVICE]);
        self::assertSame($this->text()->notAvailable(), $page['vars']['message']);
        $post = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);
        self::assertSame($this->text()->notAvailable(), $post['vars']['message']);
        self::assertSame([], LocalApi::callsOf('AddOrder'));
        self::assertStringNotContainsString($this->text()->archiveAnother(), $this->panel(self::SERVICE, self::CLIENT));
    }

    public function testOnlyTheArchivingAddonOfTheSettingIsOrdered(): void
    {
        // A hidden test addon of the same module is never what the page orders.
        $test = WhmcsTables::insert($this->db, 'tbladdons', [
            'name' => 'Email archiving test', 'packages' => '3', 'billingcycle' => 'recurring', 'type' => 'other', 'module' => 'relical', 'hidden' => 1,
        ]);
        $this->pricing($this->zar, '0.00', $test);
        $this->page(self::CLIENT, ['service' => (string) self::SERVICE, 'addonid' => (string) $test], ['domain' => 'shop.example.test', 'addonid' => (string) $test]);
        self::assertSame([$this->product], array_map(static fn (array $call): int => (int) $call['values']['addonid'], LocalApi::callsOf('AddOrder')));

        // No setting, or a retired addon: nothing is offered.
        $this->setting('archive_addon_id', '');
        self::assertSame($this->text()->notAvailable(), $this->page(self::CLIENT, ['service' => (string) self::SERVICE])['vars']['message']);
        $this->setting('archive_addon_id', (string) $this->product);
        $this->db->table('tbladdons')->where('id', $this->product)->update(['retired' => 1]);
        self::assertSame($this->text()->notAvailable(), $this->page(self::CLIENT, ['service' => (string) self::SERVICE])['vars']['message']);
    }

    public function testThePriceIsShownInEurForAnEurClient(): void
    {
        $eur = WhmcsTables::insert($this->db, 'tblcurrencies', ['code' => 'EUR', 'prefix' => '€', 'suffix' => '', 'format' => 3, 'rate' => '0.05000', 'default' => 0]);
        $this->db->table('tblclients')->where('id', self::CLIENT)->update(['currency' => $eur]);
        $this->pricing($eur, '4.25');
        $this->setting('archive_prices_other', 'EUR=0.80');
        $this->syncTerms();

        $page = $this->page(self::CLIENT, ['service' => (string) self::SERVICE]);
        self::assertSame(
            '€4,25 a month for each domain, plus €0,80 a month for every 100 GB the archive uses on our storage, '
            . 'at least 100 GB; nothing extra on your own storage.',
            $page['vars']['price'],
        );

        // Without a price of its own, WHMCS's rate, rounded up: 10.00 × 0.05.
        $this->setting('archive_prices_other', '');
        $this->syncTerms();
        self::assertStringContainsString('plus €0,50 a month', (string) $this->page(self::CLIENT, ['service' => (string) self::SERVICE])['vars']['price']);

        // No WHMCS price for the addon in EUR: nothing is offered at a price the page cannot show.
        $this->db->table('tblpricing')->where('currency', $eur)->delete();
        self::assertSame($this->text()->notAvailable(), $this->page(self::CLIENT, ['service' => (string) self::SERVICE])['vars']['message']);
    }

    public function testTheTermsAreTickedWhereWhmcsRequiresThem(): void
    {
        $this->configuration(ClientPage::TOS_SETTING, 'on');
        $this->configuration(ClientPage::TOS_URL_SETTING, 'https://www.example.test/terms');

        $page = $this->page(self::CLIENT, ['service' => (string) self::SERVICE]);
        self::assertSame(['label' => $this->text()->acceptTerms(), 'url' => 'https://www.example.test/terms'], $page['vars']['terms']);

        $refused = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);
        self::assertSame($this->text()->termsRequired(), $refused['vars']['error']);
        self::assertSame([], LocalApi::callsOf('AddOrder'));

        $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test', 'accepttos' => '1']);
        self::assertCount(1, LocalApi::callsOf('AddOrder'));
    }

    public function testAPostWithoutTheCsrfTokenDoesNothing(): void
    {
        Csrf::$valid = false;
        try {
            $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);
            self::fail('a POST without the token went through');
        } catch (\RuntimeException $e) {
            self::assertSame('Invalid CSRF Protection Token', $e->getMessage());
        }
        self::assertSame(['WHMCS.default'], Csrf::checks());
        self::assertSame([], LocalApi::callsOf('AddOrder'));
        self::assertNull($this->repo->guidHolder(self::SHOP));
    }

    // ---- Plesk: the cache and the limit --------------------------------

    public function testACachedAnswerIsUsedWithinFiveMinutes(): void
    {
        $before = count($this->operations());
        $this->page(self::CLIENT, ['service' => (string) self::SERVICE]);
        $this->later('+4 minutes 59 seconds');
        $this->page(self::CLIENT, ['service' => (string) self::SERVICE]);
        self::assertSame(['subscription-get'], $this->operationsSince($before));

        $this->later('+2 seconds');
        $this->page(self::CLIENT, ['service' => (string) self::SERVICE]);
        self::assertSame(['subscription-get', 'subscription-get'], $this->operationsSince($before));

        // An order always reads Plesk live, and a change in Plesk shows at once after it.
        $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);
        self::assertSame(['subscription-get', 'subscription-get', 'subscription-get'], $this->operationsSince($before));
        self::assertSame(['blog.example.test'], $this->page(self::CLIENT, ['service' => (string) self::SERVICE])['vars']['domains']);
    }

    public function testTheEleventhCallInAMinuteIsRefused(): void
    {
        $before = count($this->operations());
        for ($i = 1; $i <= CallBudget::LIMIT; $i++) {
            $page = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'other.example.test']);
            self::assertSame($this->text()->domainUnavailable(), $page['vars']['error'], 'call ' . $i);
            $this->later('+5 seconds');
        }
        $eleventh = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);
        self::assertSame($this->text()->busy(), $eleventh['vars']['message']);
        self::assertCount(CallBudget::LIMIT, $this->operationsSince($before));
        self::assertSame([], LocalApi::callsOf('AddOrder'));
        self::assertNull($this->repo->guidHolder(self::SHOP));

        // Another client is not held back, and a minute after the first call the client may call again.
        $this->later('+11 seconds');
        $again = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);
        self::assertSame($this->text()->ordered('shop.example.test'), $again['vars']['message']);
    }

    // ---- the panel ---------------------------------------------------------

    public function testThePanelOfAnArchivingAddon(): void
    {
        (new ReadingStore($this->db, new \DateTimeZone(self::ZONE)))->keep(
            201,
            Reading::measured(141_734_000_000, 'provider', $this->now->modify('-2 hours'), $this->now, new \DateTimeZone(self::ZONE)),
        );
        (new ArchiveRuns($this->db))->keep(201, $this->serverId, '2026-11-06T03:10:00Z', $this->now);

        $html = $this->panel(self::SERVICE, self::CLIENT);
        self::assertStringContainsString('<strong>example.test</strong> &middot; Active', $html);
        self::assertStringContainsString('<p>Space used: 141.7 GB, billed as 200 GB</p>', $html);
        self::assertStringContainsString('<p>Last archived: 06/11/2026</p>', $html);
        self::assertStringContainsString('<p>Manage archiving and restore mail in your control panel</p>', $html);
        self::assertStringContainsString('href="index.php?m=relicalbilling&amp;service=101">Archive another domain</a>', $html);
        self::assertStringNotContainsString($this->text()->chooseDomain(), $html);

        $this->later('+1 day');
        (new ReadingStore($this->db, new \DateTimeZone(self::ZONE)))->keep(
            201,
            Reading::measured(0, 'client', $this->now->modify('-1 hour'), $this->now, new \DateTimeZone(self::ZONE)),
        );
        self::assertStringContainsString('<p>Stored on your own storage</p>', $this->panel(self::SERVICE, self::CLIENT));

        $this->setStatus(201, 'Suspended');
        self::assertStringContainsString('&middot; Suspended', $this->panel(self::SERVICE, self::CLIENT));
        $this->setStatus(201, 'Terminated');
        self::assertSame('', $this->panel(self::SERVICE, self::CLIENT));
    }

    public function testThePanelShowsWhatTheDailyUsageReadFound(): void
    {
        // At creation the module assumes an empty archive, billed at the floor.
        self::assertStringContainsString('<p>Space used: 0.0 GB, billed as 100 GB</p><p>Last archived: not yet</p>', $this->panel(self::SERVICE, self::CLIENT));

        $this->fake->coreRun('2026-11-06T13:30:00Z');
        $this->fake->setSizes(self::MAIN, 150_000_000_000, 250_000_000_000, '2026-11-06T13:40:00Z');
        $this->fake->setLastSuccess(self::MAIN, '2026-11-06T13:35:00Z');
        $this->later('+1 hour');
        $this->newProcess();
        HookRegistry::fire('PreCronJob', []);

        $html = $this->panel(self::SERVICE, self::CLIENT);
        self::assertStringContainsString('<p>Space used: 250.0 GB, billed as 300 GB</p>', $html);
        self::assertStringContainsString('<p>Last archived: 06/11/2026</p>', $html);
    }

    public function testSpaceThatFallsWithinAPeriodIsShownBilledAtThePeriodsPeak(): void
    {
        $this->fake->coreRun('2026-11-06T13:30:00Z');
        $this->fake->setSizes(self::MAIN, 150_000_000_000, 250_000_000_000, '2026-11-06T13:40:00Z');
        $this->later('+1 hour');
        $this->newProcess();
        HookRegistry::fire('PreCronJob', []);
        self::assertStringContainsString('<p>Space used: 250.0 GB, billed as 300 GB</p>', $this->panel(self::SERVICE, self::CLIENT));

        // The next day of the same monthly period the archive is smaller:
        // the period is still billed at its highest, 300 GB.
        $this->later('+1 day');
        (new ReadingStore($this->db, new \DateTimeZone(self::ZONE)))->keep(
            201,
            Reading::measured(141_734_000_000, 'provider', $this->now->modify('-1 hour'), $this->now, new \DateTimeZone(self::ZONE)),
        );

        self::assertStringContainsString('<p>Space used: 141.7 GB, billed as 300 GB</p>', $this->panel(self::SERVICE, self::CLIENT));
    }

    public function testAPeriodAlreadyChargedForMoreIsShownAtWhatWasCharged(): void
    {
        $terms = (int) $this->db->table('mod_relical_terms')->max('id');
        $this->db->table('mod_relical_slots')->insert([
            'addon_id' => 201, 'slot_start' => '2026-11-06', 'slot_end' => '2026-12-05', 'terms_id' => $terms,
            'currency_code' => 'ZAR', 'block_cents' => 1000, 'block_bytes' => 100_000_000_000, 'floor_blocks' => 1,
            'charged_blocks' => 4, 'version' => 1,
        ]);
        (new ReadingStore($this->db, new \DateTimeZone(self::ZONE)))->keep(
            201,
            Reading::measured(141_734_000_000, 'provider', $this->now->modify('-1 hour'), $this->now, new \DateTimeZone(self::ZONE)),
        );

        self::assertStringContainsString('<p>Space used: 141.7 GB, billed as 400 GB</p>', $this->panel(self::SERVICE, self::CLIENT));

        $this->db->table('mod_relical_slots')->where('addon_id', 201)->update(['charged_blocks' => 1]);
        self::assertStringContainsString('<p>Space used: 141.7 GB, billed as 200 GB</p>', $this->panel(self::SERVICE, self::CLIENT));
    }

    public function testAPendingAddonShowsOnlyWhatTheClientCanAct(): void
    {
        $this->addon(204);
        $this->addon(205);
        $this->chosen(205, self::BLOG, 24, 'blog.example.test');

        $html = $this->panel(self::SERVICE, self::CLIENT);
        self::assertStringContainsString('<strong>No domain chosen yet</strong> &middot; Awaiting your choice of domain', $html);
        self::assertStringContainsString('href="index.php?m=relicalbilling&amp;service=101&amp;addon=204">Choose the domain</a>', $html);
        self::assertStringContainsString('<strong>blog.example.test</strong> &middot; Awaiting activation</p></div>', $html, 'nothing else, a hold included');
        self::assertSame(1, substr_count($html, 'Choose the domain'));

        // Outside the scope guard the client sees nothing.
        $this->setting('scope_client_ids', '999');
        self::assertSame('', $this->panel(self::SERVICE, self::CLIENT));
        self::assertSame($this->text()->notAvailable(), $this->page(self::CLIENT, ['service' => (string) self::SERVICE])['vars']['message']);
    }

    public function testTheClientAreaPrintsOnlyClientText(): void
    {
        $root = __DIR__ . '/../../modules';
        foreach (glob($root . '/addons/relicalbilling/templates/client/*.tpl') ?: [] as $template) {
            $source = (string) file_get_contents($template);
            $printed = preg_replace(['/\{\*.*?\*\}/s', '/\{[^}]*\}/', '/<[^>]*>/'], ' ', $source);
            self::assertSame('', trim((string) preg_replace('/\s+|&middot;/', '', (string) $printed)), basename($template) . ' prints text of its own');
            preg_match_all('/\{\$[^}]*\}/', $source, $values);
            foreach ($values[0] as $value) {
                self::assertStringEndsWith("|escape:'html'}", $value, basename($template) . ' prints ' . $value . ' unescaped');
            }
        }
        self::assertCount(3, glob($root . '/addons/relicalbilling/templates/client/*.tpl') ?: []);

        foreach (glob($root . '/servers/relical/lib/Client/*.php') ?: [] as $file) {
            if (basename($file) === 'PageLog.php') {
                // The administrator's lines, which the client never reads.
                continue;
            }
            foreach (token_get_all((string) file_get_contents($file)) as $token) {
                if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
                    continue;
                }
                $literal = (string) preg_replace('/<[^>]*>/', ' ', substr($token[1], 1, -1));
                self::assertDoesNotMatchRegularExpression('/^[A-Z][a-z]+ [a-z]+ [a-z]+/', trim($literal), basename($file) . ' writes client text of its own: ' . $token[1]);
            }
        }

        // Every client-area string: no tax, no mechanism, no system.
        $text = $this->text();
        $strings = [
            $text->title(), $text->noDomainYet(), $text->statusActive(), $text->statusSuspended(), $text->statusAwaitingDomain(),
            $text->statusAwaitingActivation(), $text->spaceUsed('1.0', '100'), $text->ownStorage(), $text->notMeasured(),
            $text->lastArchived('2026-11-06'), $text->notArchivedYet(), $text->manage(), $text->chooseDomain(), $text->archiveAnother(),
            $text->backToService(), $text->orderIntro('example.test'), $text->price('R1.00', 'Annually', 'R2.00', 'R3.00', '100', '100'),
            $text->order(), $text->acceptTerms(), $text->noDomains('example.test'), $text->chooseIntro(), $text->choose(),
            $text->ordered('example.test'), $text->viewInvoice(), $text->chosen('example.test'), $text->notFound(), $text->notAvailable(),
            $text->domainUnavailable(), $text->termsRequired(), $text->busy(), $text->failed(), $text->expired(), $text->nothingToChoose(),
        ];
        foreach ($strings as $string) {
            self::assertDoesNotMatchRegularExpression('/\b(tax|vat|incl|excl|block|slot|floor|ledger|plesk|whmcs|guid|cron|module|binding|peak|round)/i', $string);
        }
    }

    // ---- acceptance --------------------------------------------------------

    public function testAClientOrdersASecondDomainAndSeesItArchivingAfterPaying(): void
    {
        $page = $this->page(self::CLIENT, ['service' => (string) self::SERVICE], ['domain' => 'shop.example.test']);
        self::assertSame($this->text()->ordered('shop.example.test'), $page['vars']['message']);
        self::assertStringContainsString('<strong>shop.example.test</strong> &middot; Awaiting activation', $this->panel(self::SERVICE, self::CLIENT));

        // Not paid: the cron does nothing for it.
        $this->cron();
        self::assertSame('Pending', $this->addonStatus(400));

        // Paid: WHMCS runs Create for the addon, which finds the chosen domain.
        $invoice = (int) $this->db->table('tblinvoiceitems')->where('relid', 400)->value('invoiceid');
        $this->setInvoiceStatus($invoice, 'Paid');
        self::assertSame('success', $this->call('CreateAccount', 400));
        self::assertSame('Active', $this->addonStatus(400));
        self::assertSame('on', $this->record(self::SHOP)['api']);
        self::assertSame(BindingRow::BOUND, $this->repo->binding(400)?->state);
        self::assertStringContainsString('<strong>shop.example.test</strong> &middot; Active', $this->panel(self::SERVICE, self::CLIENT));
    }

    public function testACartAddonIsChosenOnThePanelAndArchivesWithinOneCronRun(): void
    {
        $this->addon(206);
        $this->setInvoiceStatus($this->invoice(206, 'Unpaid', '2026-11-06'), 'Paid');
        self::assertSame('Choose which domain of example.test this add-on archives (Addons > Relical for WHMCS, or the client\'s service page)', $this->call('CreateAccount', 206));

        $html = $this->panel(self::SERVICE, self::CLIENT);
        self::assertStringContainsString('addon=206">Choose the domain</a>', $html);

        $form = $this->page(self::CLIENT, ['service' => (string) self::SERVICE, 'addon' => '206']);
        self::assertSame('templates/client/choose', $form['templatefile']);
        self::assertSame(['blog.example.test', 'shop.example.test'], $form['vars']['domains']);
        self::assertSame('index.php?m=relicalbilling&service=101&addon=206', $form['vars']['action']);

        $chosen = $this->page(self::CLIENT, ['service' => (string) self::SERVICE, 'addon' => '206'], ['domain' => 'shop.example.test']);
        self::assertSame($this->text()->chosen('shop.example.test'), $chosen['vars']['message']);
        self::assertSame('client:301', $this->repo->binding(206)?->chosenBy);
        self::assertSame([], LocalApi::callsOf('AddOrder'), 'choosing orders nothing');

        $this->cron();
        self::assertSame('Active', $this->addonStatus(206));
        self::assertSame('on', $this->record(self::SHOP)['api']);
        self::assertStringContainsString('<strong>shop.example.test</strong> &middot; Active', $this->panel(self::SERVICE, self::CLIENT));

        // Chosen once: the form is gone.
        $again = $this->page(self::CLIENT, ['service' => (string) self::SERVICE, 'addon' => '206'], ['domain' => 'blog.example.test']);
        self::assertSame($this->text()->nothingToChoose(), $again['vars']['message']);
    }

    public function testAChoiceIsOnlyOfTheListedDomains(): void
    {
        $this->addon(207);
        foreach (['example.test', 'nomail.example.test', 'other.example.test'] as $domain) {
            $page = $this->page(self::CLIENT, ['service' => (string) self::SERVICE, 'addon' => '207'], ['domain' => $domain]);
            self::assertSame($this->text()->domainUnavailable(), $page['vars']['error'], $domain);
        }
        self::assertNull($this->repo->binding(207));

        // An addon of another module on the same service is not the page's.
        $other = WhmcsTables::insert($this->db, 'tbladdons', ['name' => 'Backups', 'type' => 'other', 'module' => '']);
        $this->addon(208, ['addonid' => $other]);
        self::assertSame($this->text()->notFound(), $this->page(self::CLIENT, ['service' => (string) self::SERVICE, 'addon' => '208'])['vars']['message']);
    }

    // ---- the cache keys of the module's table ----------------------------

    public function testThePageKeepsItsAnswersUnderItsOwnKeys(): void
    {
        $this->page(self::CLIENT, ['service' => (string) self::SERVICE]);
        $keys = $this->db->table('mod_relical_cache')->orderBy('cache_key')->pluck('cache_key')->all();
        self::assertSame([CallBudget::key(self::CLIENT), SubscriptionCache::key(self::SERVICE)], $keys);
    }

    // ---- helpers -----------------------------------------------------------

    private function text(): ClientText
    {
        return new ClientText(DateFormat::of('DD/MM/YYYY'));
    }

    private function syncTerms(): void
    {
        (new TermsStore($this->db, $this->repo, fn (): \DateTimeImmutable => $this->now))->sync('test');
    }

    /** The addon's WHMCS price: Monthly only, the other cycles not offered. */
    private function pricing(int $currency, string $monthly, ?int $addonProduct = null): void
    {
        WhmcsTables::insert($this->db, 'tblpricing', [
            'type' => 'addon', 'currency' => $currency, 'relid' => $addonProduct ?? $this->product,
            'msetupfee' => '0.00', 'qsetupfee' => '0.00', 'ssetupfee' => '0.00', 'asetupfee' => '0.00', 'bsetupfee' => '0.00', 'tsetupfee' => '0.00',
            'monthly' => $monthly, 'quarterly' => '-1.00', 'semiannually' => '-1.00', 'annually' => '-1.00', 'biennially' => '-1.00', 'triennially' => '-1.00',
        ]);
    }

    /**
     * One request to index.php?m=relicalbilling as WHMCS makes it, a new
     * PHP process (every circuit breaker closed).
     *
     * @param array<string, string> $query
     * @param array<string, string>|null $post
     * @return array<string, mixed>
     */
    private function page(int $clientId, array $query, ?array $post = null): array
    {
        $this->newProcess();
        if ($clientId > 0) {
            $_SESSION['uid'] = $clientId;
        } else {
            unset($_SESSION['uid']);
        }
        $_GET = ['m' => 'relicalbilling'] + $query;
        $_POST = $post ?? [];
        $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
        if ($post !== null) {
            $_POST['token'] = Csrf::TOKEN;
        }

        return relicalbilling_clientarea([]);
    }

    private function panel(int $serviceId, int $clientId): string
    {
        $_SESSION['uid'] = $clientId;
        $service = new \stdClass();
        $service->id = $serviceId;
        $out = HookRegistry::fire('ClientAreaProductDetailsOutput', ['service' => $service]);
        self::assertCount(1, $out);

        return (string) $out[0];
    }
}
