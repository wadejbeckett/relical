# Relical for WHMCS

The WHMCS module pair that sells and bills Relical's Email Archiving and drives Relical for Plesk through its control interface. It lives in the Relical repository beside the core (`core/`) and the Plesk extension (`panels/plesk/`), so the contract between them and both sides' tests change in one commit. It is released under the GNU General Public License, version 3 or later, with its own version (`CHANGELOG.md`).

It sells Email Archiving as a product add-on on hosting services whose subscriptions live on a Plesk server running Relical for Plesk 0.3.0 or later. Each add-on archives one mail domain. WHMCS bills the add-on's own price; the module adds the storage the archive uses (every started block of space, with a minimum) to the client's invoices, in every currency the installation bills. Suspending, unsuspending and terminating the add-on freeze, resume and end archiving in Plesk, and a daily reconciliation mails the administrators every difference between WHMCS and Plesk with the monthly amount at stake.

## Documents

- [docs/INSTALL.md](docs/INSTALL.md): installing and running it, for the WHMCS administrator: requirements, the Plesk secret key (what it can do, and rotating it), the server record, the settings, the product add-on and the effect of its options on income, the hooks, the module page and the daily mail, the recovery fee, trying it on one client, upgrading and uninstalling.
- [docs/BILLING.md](docs/BILLING.md): how the storage charge is worked out and reaches invoices, with worked examples.
- [CHANGELOG.md](CHANGELOG.md): what each version changed.
- [docs/TESTING.md](docs/TESTING.md): for developers, what the tests prove and what only a licensed WHMCS can settle.

## What it is

- `modules/servers/relical/`: the provisioning module, attached to a product addon of type Independent Product. WHMCS calls it when the addon is created, suspended, unsuspended and terminated. Its library is under `lib/` (namespace `WHMCS\Module\Server\Relical\`), with its own autoloader.
- `modules/addons/relicalbilling/`: the addon module, which holds the settings, the module's tables, every hook (`hooks.php`), the administrator page and the client page. It loads the server module's library.

Both folders are copied into the WHMCS installation's `modules/` folder as they are (docs/INSTALL.md, section 3). They need PHP 8.2 or later and nothing from composer.

## Development

The tests and the static analysis need PHP 8.2 or later and composer; composer installs the development tools only (PHPUnit, PHPStan and `illuminate/database`, the database component WHMCS's Capsule is built on), never anything the modules ship with. The tests keep WHMCS's tables in SQLite in memory, so PHPUnit needs PHP's `pdo_sqlite` extension; `tools/test-php` runs PHPUnit with the PHP on the PATH when it has the extension, and otherwise in a local `php:8.4-cli` image without network (it never pulls one; `RELICAL_WHMCS_PHP_IMAGE` names another). From the repository root:

    make whmcs-test

installs the tools from `composer.lock` and runs the three PHPUnit suites and PHPStan at level 6. The release suite tests `tools/release.sh` with git, tar and zip and needs no database, so it runs on the PHP on the PATH. From this folder the same steps are:

    composer install
    tools/test-php vendor/bin/phpunit --testsuite unit
    tools/test-php vendor/bin/phpunit --testsuite module
    php vendor/bin/phpunit --testsuite release
    vendor/bin/phpstan analyse

- `tests/Unit`: the library on its own, and `ReleaseScriptTest.php`, the release suite.
- `tests/Module`: the real entry points (`relical_*()`, `relicalbilling_*()`, the callbacks `hooks.php` registers) with WHMCS doubled.
- `tests/Support/schema`: the MariaDB structures of the WHMCS tables the module reads, structure only and never rows; `tests/Support/WhmcsTables.php` is the column list generated from them (`php tests/Support/schema/generate.php`), from which the tests build the same tables in SQLite, and a test fails while the two disagree.
- `tests/Support/FakeRelicalPlesk.php`: the fake Relical for Plesk, a transport that answers the control interface as Plesk and the extension do, with the contract's sample server read in place from `panels/plesk/tests/fixtures/contract/`; renames, moves, removals, the core's next run and faults (busy, 1006, timeouts, malformed answers) are scripted by the tests. `tests/Unit/Fake/FakeRelicalPleskTest.php` replays every call under `api/` and fails when an answer differs from its fixture or a fixture has no scene.
- `tests/docker`: the Docker Plesk test, the module's own control client against the real Relical for Plesk in the `plesk/plesk` image (`run.sh`, with `client.php` making each call on the WHMCS side; docs/TESTING.md says how to run it).
- `tests/stubs`: the doubles of WHMCS's functions (`logModuleCall`, `add_hook`, `logActivity`, `localAPI`) and of the models a module call receives. Each keeps the shape of its page on developers.whmcs.com, cited beside it, and nothing more; `localAPI` records every call and answers only what the test scripted.

WHMCS itself is never needed to run the tests, and the tests contact nothing.

The release script's tests also need `git`, `zip`, `unzip` and `sha256sum`.

## Release

A release is built from its tag, never from the working tree. Set the version in `modules/servers/relical/lib/Support/Module.php`, `modules/servers/relical/whmcs.json` and the newest `CHANGELOG.md` entry (with its date in place of "unreleased"), commit, tag the commit `whmcs-vX.Y.Z`, then from the repository root:

    make whmcs-module

runs `tools/release.sh` for the version in `Module.php` (or `make whmcs-module WHMCS_VERSION=X.Y.Z`). It writes `dist/relical-for-whmcs-X.Y.Z.zip` and `dist/relical-for-whmcs-X.Y.Z.zip.sha256` at the repository root. The archive holds `modules/servers/relical/`, `modules/addons/relicalbilling/`, `LICENSE`, `README.md`, `CHANGELOG.md`, `docs/INSTALL.md` and `docs/BILLING.md` under one folder named after the release, and nothing else: no tests, no composer files, no developers' documents. The script refuses when the tag is missing, the working tree has uncommitted changes, or the three versions at the tag differ from the one asked for.
