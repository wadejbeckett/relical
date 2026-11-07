<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Client;

use Illuminate\Database\Connection;
use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Exception\ControlRefusedException;
use WHMCS\Module\Server\Relical\Api\HttpTransportInterface;
use WHMCS\Module\Server\Relical\Api\Result\Subscription;
use WHMCS\Module\Server\Relical\Api\Result\SubscriptionDomain;
use WHMCS\Module\Server\Relical\Api\Target;
use WHMCS\Module\Server\Relical\Billing\Day;
use WHMCS\Module\Server\Relical\Billing\TermsStore;
use WHMCS\Module\Server\Relical\Binding\BindingRefusedException;
use WHMCS\Module\Server\Relical\Binding\Resolver;
use WHMCS\Module\Server\Relical\Support\DifferenceTable;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\ResolvedServer;
use WHMCS\Module\Server\Relical\Support\ServerResolutionException;
use WHMCS\Module\Server\Relical\Support\ServerResolver;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Text\ClientText;
use WHMCS\Module\Server\Relical\Whmcs\AddonRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\DateFormat;
use WHMCS\Module\Server\Relical\Whmcs\Repository;
use WHMCS\Module\Server\Relical\Whmcs\ServiceRow;

/**
 * The client page, index.php?m=relicalbilling (plan D2.3, D2.4, D6).
 *
 * - service=<id>: the domains of the service's Plesk subscription that
 *   have mail, whose archiving is off and that no live addon (and no order
 *   under way) holds, with the price a buyer needs; "Order" orders the
 *   archiving addon for one of them.
 * - service=<id>&addon=<id>: for a Pending archiving addon of the service
 *   that waits for a domain, the same list; "Choose" chooses its domain,
 *   which the converger then switches on once the addon is paid for.
 *
 * Every request first checks that the logged-in client owns the service
 * (and the addon), that the client is within the scope guard, and that the
 * logged-in user may place orders (ordering) or manage the products and
 * services (choosing) on the account (UserRights); nothing else is read and
 * Plesk is not called before. Nothing is offered on a service that is not
 * Active (Offer). Showing the list reads a
 * subscription-get answer kept for five minutes; ordering and choosing
 * read it live. Every call to Plesk from the page is taken from the
 * client's CallBudget (10 a minute). A POST is acted on only with WHMCS's
 * CSRF token.
 *
 * Ordering (D2.3): the posted domain is checked against the live answer,
 * its GUID held (OrderReservations: the addon id, the binding's key, is
 * known only from AddOrder's answer), the addon of archive_addon_id
 * ordered with AddOrder on the service with the service's payment method,
 * and the domain chosen for the addon AddOrder created. The hold is given
 * up at the end whatever happened, so a failed order leaves the domain free
 * (D2.5). The page sends the client to the order's invoice.
 *
 * The result is the view and its values, for relicalbilling_clientarea:
 * every value is plain text, which the templates escape.
 */
final class ClientPage
{
    public const VIEW_DOMAINS = 'domains';
    public const VIEW_CHOOSE = 'choose';
    public const VIEW_MESSAGE = 'message';

    /** WHMCS's settings for terms acceptance at checkout (tblconfiguration). */
    public const TOS_SETTING = 'EnableTOSAccept';
    public const TOS_URL_SETTING = 'TermsOfService';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @var \Closure(): HttpTransportInterface */
    private readonly \Closure $transport;

    /** @var \Closure(string, array<string, mixed>): array<string, mixed> */
    private readonly \Closure $api;

    /**
     * @param \Closure(): \DateTimeImmutable $clock
     * @param \Closure(): HttpTransportInterface $transport the transport to Plesk before the budget
     * @param (\Closure(string, array<string, mixed>): array<string, mixed>)|null $api localAPI by default
     */
    public function __construct(
        private readonly Repository $whmcs,
        private readonly Settings $settings,
        private readonly TermsStore $terms,
        private readonly ServerResolver $servers,
        private readonly Resolver $resolver,
        private readonly SubscriptionCache $cache,
        private readonly OrderReservations $reservations,
        private readonly CallBudget $budget,
        private readonly PageLog $log,
        private readonly ClientText $text,
        \Closure $clock,
        \Closure $transport,
        ?\Closure $api = null,
    ) {
        $this->clock = $clock;
        $this->transport = $transport;
        $this->api = $api ?? static fn (string $command, array $values): array => localAPI($command, $values);
    }

    public static function fromWhmcs(): self
    {
        $db = \WHMCS\Database\Capsule::connection();
        if (!$db instanceof Connection) {
            throw new \LogicException('WHMCS gave no database connection');
        }
        $clock = static fn (): \DateTimeImmutable => Factory::now();
        $whmcs = new CapsuleRepository($db, $clock);
        $settings = Settings::load($whmcs);

        return new self(
            $whmcs,
            $settings,
            new TermsStore($db, $whmcs, $clock),
            new ServerResolver($whmcs, $settings->tlsPins()),
            new Resolver($whmcs, $clock),
            new SubscriptionCache($db, $clock),
            new OrderReservations($db, $whmcs, $clock),
            new CallBudget($db, $clock),
            new PageLog(new DifferenceTable(static fn (): Connection => $db, Day::installationZone(), $clock)),
            new ClientText(DateFormat::fromWhmcs($whmcs)),
            $clock,
            static fn (): HttpTransportInterface => Factory::transport(),
        );
    }

    /** The page's address for a service, and for a Pending addon of it. */
    public static function url(int $serviceId, ?int $addonId = null): string
    {
        return 'index.php?m=relicalbilling&service=' . $serviceId . ($addonId === null ? '' : '&addon=' . $addonId);
    }

    /** The service's own page in the client area. */
    public static function serviceUrl(int $serviceId): string
    {
        return 'clientarea.php?action=productdetails&id=' . $serviceId;
    }

    /**
     * One request of the logged-in client $clientId (0 when none).
     *
     * @param array<string, mixed> $query the request's GET values
     * @param array<string, mixed>|null $post its POST values, null for a GET
     * @param bool $tokenValid whether a POST carried WHMCS's CSRF token
     * @param UserRights $rights what the logged-in user may do on the client's account
     * @return array{view: string, vars: array<string, mixed>}
     */
    public function handle(int $clientId, array $query, ?array $post, bool $tokenValid, UserRights $rights): array
    {
        $serviceId = self::id($query['service'] ?? null);
        $service = $serviceId === null || $clientId <= 0 ? null : $this->whmcs->service($serviceId);
        if ($service === null || $service->clientId !== $clientId) {
            return $this->message($this->text->notFound(), null);
        }
        if (!$this->settings->inScope($clientId)) {
            return $this->message($this->text->notAvailable(), $service->id);
        }
        if (array_key_exists('addon', $query)) {
            $addon = $this->ownAddon($query['addon'], $service);
            if ($addon === null) {
                return $this->message($this->text->notFound(), $service->id);
            }
            if (!$rights->may(UserRights::PRODUCTS)) {
                return $this->message($this->text->notAvailable(), $service->id);
            }

            return $this->chooseFor($addon, $service, $post, $tokenValid);
        }
        if (!$rights->may(UserRights::ORDERS)) {
            return $this->message($this->text->notAvailable(), $service->id);
        }

        return $this->orderOn($service, $post, $tokenValid);
    }

    // ---- choosing the domain of a Pending addon (D2.4) ----------------

    /**
     * @param array<string, mixed>|null $post
     * @return array{view: string, vars: array<string, mixed>}
     */
    private function chooseFor(AddonRow $addon, ServiceRow $service, ?array $post, bool $tokenValid): array
    {
        $binding = $this->whmcs->binding($addon->id);
        if ($addon->status !== 'Pending' || ($binding !== null && $binding->live())) {
            return $this->message($this->text->nothingToChoose(), $service->id);
        }
        try {
            try {
                $server = $this->servers->forAddon($addon->id);
            } catch (ServerResolutionException) {
                $server = $this->serverOf($service);
            }
        } catch (\Throwable $e) {
            return $this->failed($service, PageLog::SERVER, $e->getMessage(), $addon->id);
        }

        if ($post === null) {
            return $this->listing($server, $service, self::VIEW_CHOOSE, $addon->id, null);
        }
        if (!$tokenValid) {
            return $this->message($this->text->expired(), $service->id);
        }
        $name = is_string($post['domain'] ?? null) ? $post['domain'] : '';
        try {
            $subscription = $this->live($server, $service);
            $domain = $this->offered($subscription, $name);
            if ($domain === null) {
                return $this->listing($server, $service, self::VIEW_CHOOSE, $addon->id, $this->text->domainUnavailable());
            }
            $chosen = $this->resolver->chooseFrom($subscription, $addon, $service, $server->serverId, $domain->domain->name, self::chosenBy($service->clientId));
        } catch (BudgetExceededException) {
            return $this->message($this->text->busy(), $service->id);
        } catch (BindingRefusedException) {
            $this->cache->forget($service->id);

            return $this->listing($server, $service, self::VIEW_CHOOSE, $addon->id, $this->text->domainUnavailable());
        } catch (\Throwable $e) {
            return $this->failed($service, PageLog::CHOICE, $e->getMessage(), $addon->id);
        }
        $this->cache->forget($service->id);

        return $this->message($this->text->chosen($chosen->domainName), $service->id);
    }

    // ---- ordering the addon for a further domain (D2.3) ---------------

    /**
     * @param array<string, mixed>|null $post
     * @return array{view: string, vars: array<string, mixed>}
     */
    private function orderOn(ServiceRow $service, ?array $post, bool $tokenValid): array
    {
        $offer = Offer::for($this->whmcs, $this->settings, $this->terms, $service);
        if ($offer === null) {
            return $this->message($this->text->notAvailable(), $service->id);
        }
        try {
            $server = $this->serverOf($service);
        } catch (\Throwable $e) {
            return $this->failed($service, PageLog::SERVER, $e->getMessage());
        }

        if ($post === null) {
            return $this->listing($server, $service, self::VIEW_DOMAINS, null, null, $offer);
        }
        if (!$tokenValid) {
            return $this->message($this->text->expired(), $service->id);
        }
        if ($this->termsRequired() && ($post['accepttos'] ?? null) === null) {
            return $this->listing($server, $service, self::VIEW_DOMAINS, null, $this->text->termsRequired(), $offer);
        }
        $name = is_string($post['domain'] ?? null) ? $post['domain'] : '';

        try {
            $subscription = $this->live($server, $service);
        } catch (BudgetExceededException) {
            return $this->message($this->text->busy(), $service->id);
        } catch (\Throwable $e) {
            return $this->failed($service, PageLog::SUBSCRIPTION, $e->getMessage());
        }
        $domain = $this->offered($subscription, $name);
        if ($domain === null || !$this->reservations->take($domain->domain->guid, $service->clientId, $service->id)) {
            return $this->listing($server, $service, self::VIEW_DOMAINS, null, $this->text->domainUnavailable(), $offer);
        }

        try {
            return $this->placeOrder($service, $server, $subscription, $domain, $offer);
        } finally {
            $this->reservations->release($domain->domain->guid);
            $this->cache->forget($service->id);
        }
    }

    /** @return array{view: string, vars: array<string, mixed>} */
    private function placeOrder(ServiceRow $service, ResolvedServer $server, Subscription $subscription, SubscriptionDomain $domain, Offer $offer): array
    {
        try {
            $answer = ($this->api)('AddOrder', [
                'clientid' => $service->clientId,
                'serviceid' => $service->id,
                'addonid' => $offer->product->id,
                'paymentmethod' => $service->paymentMethod,
            ]);
        } catch (\Throwable $e) {
            return $this->failed($service, PageLog::ORDER, $domain->domain->name . ': ' . $e->getMessage());
        }
        if (($answer['result'] ?? null) !== 'success') {
            $why = PageLog::addOrderRefused(is_string($answer['message'] ?? null) ? $answer['message'] : null);

            return $this->failed($service, PageLog::ORDER, $domain->domain->name . ': ' . $why);
        }

        $ids = self::ids($answer['addonids'] ?? null);
        $invoiceId = self::id($answer['invoiceid'] ?? null);
        $addon = count($ids) === 1 ? $this->whmcs->addon($ids[0]) : null;
        if ($addon === null) {
            $this->log->unbound($service->clientId, $service->id, $domain->domain->name, $ids, null, null);
        } else {
            try {
                $this->resolver->chooseFrom($subscription, $addon, $service, $server->serverId, $domain->domain->name, self::chosenBy($service->clientId));
            } catch (\Throwable $e) {
                $this->log->unbound($service->clientId, $service->id, $domain->domain->name, $ids, $addon->id, $e->getMessage());
            }
        }
        $this->log->ordered($service->clientId, $service->id, $domain->domain->name, $ids, $invoiceId);

        return [
            'view' => self::VIEW_MESSAGE,
            'vars' => $this->common($service->id) + [
                'message' => $this->text->ordered($domain->domain->name),
                'link' => $invoiceId === null ? null : ['url' => 'viewinvoice.php?id=' . $invoiceId, 'label' => $this->text->viewInvoice()],
            ],
        ];
    }

    // ---- the list of domains -------------------------------------------

    /** @return array{view: string, vars: array<string, mixed>} */
    private function listing(ResolvedServer $server, ServiceRow $service, string $view, ?int $addonId, ?string $error, ?Offer $offer = null): array
    {
        try {
            $subscription = $this->cache->get($server->serverId, $service->id, fn (): Subscription => $this->fetch($server, $service));
        } catch (BudgetExceededException) {
            return $this->message($this->text->busy(), $service->id);
        } catch (\Throwable $e) {
            return $this->failed($service, PageLog::SUBSCRIPTION, $e->getMessage(), $addonId);
        }
        $names = [];
        foreach ($subscription->domains as $domain) {
            if ($this->free($domain)) {
                $names[] = $domain->domain->name;
            }
        }
        sort($names, SORT_STRING);

        $vars = $this->common($service->id) + [
            'intro' => $view === self::VIEW_CHOOSE ? $this->text->chooseIntro() : $this->text->orderIntro($service->domain),
            'domains' => $names,
            'none' => $names === [] ? $this->text->noDomains($service->domain) : null,
            'error' => $error,
            'action' => self::url($service->id, $addonId),
            'button' => $view === self::VIEW_CHOOSE ? $this->text->choose() : $this->text->order(),
            'price' => null,
            'terms' => null,
        ];
        if ($view === self::VIEW_DOMAINS && $offer !== null) {
            $vars['price'] = $offer->text($this->text);
            $vars['terms'] = $this->termsRequired()
                ? ['label' => $this->text->acceptTerms(), 'url' => (string) $this->whmcs->configuration(self::TOS_URL_SETTING)]
                : null;
        }

        return ['view' => $view, 'vars' => $vars];
    }

    /** The posted domain when the page offers it on this live answer, else null. */
    private function offered(Subscription $subscription, string $name): ?SubscriptionDomain
    {
        try {
            $name = $this->resolver->asciiName($name);
        } catch (BindingRefusedException) {
            return null;
        }
        $domain = $subscription->domainByName($name);

        return $domain !== null && $this->free($domain) ? $domain : null;
    }

    /** A domain with mail, archiving off, held by no live addon and no order under way. */
    private function free(SubscriptionDomain $domain): bool
    {
        if (!$domain->mail || $domain->archive !== 'off') {
            return false;
        }
        try {
            if ($this->whmcs->guidHolder($domain->domain->guid) !== null) {
                return false;
            }
        } catch (\InvalidArgumentException) {
            return false;
        }

        return !$this->reservations->held($domain->domain->guid);
    }

    // ---- Plesk ---------------------------------------------------------

    private function live(ResolvedServer $server, ServiceRow $service): Subscription
    {
        $subscription = $this->fetch($server, $service);
        $this->cache->put($server->serverId, $service->id, $subscription, ($this->clock)());

        return $subscription;
    }

    private function fetch(ResolvedServer $server, ServiceRow $service): Subscription
    {
        $client = new ControlClient(
            $server->credentials,
            new BudgetedTransport(($this->transport)(), $this->budget, $service->clientId),
            false,
            null,
            $this->clock,
        );
        $name = $this->resolver->asciiName($service->domain);
        try {
            return $client->subscriptionGet(Target::subscription(null, $name));
        } catch (ControlRefusedException $refusal) {
            throw new \RuntimeException(PageLog::refused('subscription-get', $name, $refusal->getMessage()), 0, $refusal);
        }
    }

    /** The server of a service: the one its live bindings use, else the record of its own server's host. */
    private function serverOf(ServiceRow $service): ResolvedServer
    {
        foreach ($this->whmcs->bindingsForService($service->id) as $binding) {
            if ($binding->live() && $binding->clientId === $service->clientId) {
                return $this->servers->forServer($binding->serverId);
            }
        }

        return $this->servers->forService($service);
    }

    // ---- helpers -------------------------------------------------------

    /** The archiving addon of the service named by $value, when the client owns it; else null. */
    private function ownAddon(mixed $value, ServiceRow $service): ?AddonRow
    {
        $addonId = self::id($value);
        $addon = $addonId === null ? null : $this->whmcs->addon($addonId);
        if ($addon === null || $addon->serviceId !== $service->id || $addon->clientId !== $service->clientId) {
            return null;
        }
        $product = $this->whmcs->addonProduct($addon->addonProductId);

        return $product !== null && $product->module === Settings::ADDON_MODULE ? $addon : null;
    }

    private function termsRequired(): bool
    {
        $value = strtolower(trim((string) $this->whmcs->configuration(self::TOS_SETTING)));

        return $value === 'on' || $value === '1' || $value === 'yes' || $value === 'true';
    }

    /** @return array<string, mixed> */
    private function common(?int $serviceId): array
    {
        return [
            'title' => $this->text->title(),
            'back' => $serviceId === null ? null : ['url' => self::serviceUrl($serviceId), 'label' => $this->text->backToService()],
        ];
    }

    /** @return array{view: string, vars: array<string, mixed>} */
    private function message(string $message, ?int $serviceId): array
    {
        return ['view' => self::VIEW_MESSAGE, 'vars' => $this->common($serviceId) + ['message' => $message, 'link' => null]];
    }

    /** @return array{view: string, vars: array<string, mixed>} */
    private function failed(ServiceRow $service, string $what, string $why, ?int $addonId = null): array
    {
        $this->log->failed($service->clientId, $service->id, $what, $why, $addonId);

        return $this->message($this->text->failed(), $service->id);
    }

    private static function chosenBy(int $clientId): string
    {
        return 'client:' . $clientId;
    }

    private static function id(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/D', $value) === 1 && (int) $value <= 4_294_967_295) {
            return (int) $value;
        }

        return null;
    }

    /** @return list<int> AddOrder's addonids: a list, or ids separated by commas */
    private static function ids(mixed $value): array
    {
        $parts = is_array($value) ? $value : (is_scalar($value) ? explode(',', (string) $value) : []);
        $ids = [];
        foreach ($parts as $part) {
            $id = self::id(is_string($part) ? trim($part) : $part);
            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
