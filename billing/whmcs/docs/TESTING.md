# Testing Relical for WHMCS

How to run the suites is in the README (section Development). This file records what each level of testing proves and what only a licensed WHMCS can settle.

## What the suites cannot settle

Some behaviour belongs to WHMCS itself and is checked only on a licensed WHMCS, with the scope guard limited to one test client (the live test plan).

### The add-on's admin page

The provisioning module offers, for the archiving add-on in the client's profile:

- two custom buttons (`relical_AdminCustomButtonArray`): "Check state", which calls `relical_CheckState` (archive-get, the answer kept for the fields), and "Read usage now", which calls `relical_ReadUsageNow` (the add-on's usage read by the daily read's rules);
- fields on the add-on's tab (`relical_AdminServicesTabFields`): the domain, its Plesk ids, Plesk's state as last checked, the size and blocks, the last usage read, the charged and peak blocks of the current slot, and a link to the module page.

`tests/Module/AdminAddonViewTest.php` tests each function's output against the fake Relical for Plesk. Whether WHMCS renders the buttons and the fields on a product add-on's admin page, and passes `addonId` to them, is not documented for add-ons and is settled only by the licensed run (plan task W25). Where WHMCS does not render them, the module page (Addons > Relical for WHMCS, plan task W17) is to be the place for the same facts: the fields are built by `lib/Admin/AddonFacts.php`, which the module page is to use for its row of each add-on, opened by the fields' link `addonmodules.php?module=relicalbilling&addon=<id>`, and the test checks that the fields hold exactly its facts. Until W17 is built, that fallback does not exist yet. The buttons' work can also be had without them: the daily read records the size, and the module page (W17) is to show the state.

### The users of a client account on the client page

The client page and the "Archive another domain" button act for the logged-in user (`lib/Client/UserRights.php`): the account's owner and an administrator logged in as the client may do everything; a user the owner invited may order only with the permission `orders` and choose a domain only with `products`. The owner is told by `CurrentUser::client()->isOwnedBy(CurrentUser::user())`; an invited user's permissions are read with the API action GetUserPermissions (`user_id`, `client_id`). Its reference page shows only `result` in the answer, so the module takes the names under `permissions` as a list, as a list under `permission` (the form of GetPermissionsList) or separated by commas, and grants nothing when it cannot read them. The licensed run (plan task W25) settles: the answer's shape for an invited user; that `isOwnedBy` is true for the owner and false for an invited user; that `isMasqueradingAdmin()` is true while an administrator uses "Login as Client"; and that `orders` and `products` are the permissions WHMCS's own client area requires to place an order and to see a service, by ordering from the page as an invited user without `orders` (refused) and with it (placed).

### An add-on created inside AddOrder

While the client page places an order it holds the domain for the service (`mod_relical_cache`, key `order:<GUID>`), and Create on an add-on of that service with no domain chosen answers that the order is under way instead of taking the service's own domain, without a mail or a listed difference, and leaves the create for the cron (an open "on" intent with the reason `deferred`); once AddOrder answers, the page binds the domain ordered, and the cron creates the add-on when its invoice is paid, with the domain chosen for it, else the service's own domain, else it asks for a domain to be chosen. Whether WHMCS runs auto-setup inside AddOrder when the client's credit pays the new invoice at once is settled by the licensed run (W25): order from the page for a test client holding credit that covers the add-on, and record the module calls and the binding of the new add-on.
