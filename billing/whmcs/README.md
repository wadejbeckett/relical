# Relical for WHMCS

The WHMCS module pair that sells and bills Relical's Email Archiving and drives Relical for Plesk through its control interface. It lives in the Relical repository beside the core (`core/`) and the Plesk extension (`panels/plesk/`), so the contract between them and both sides' tests change in one commit. It is released under the GNU General Public License, version 3 or later, with its own version (`CHANGELOG.md`).

Version 0.1.0 is in development: the two modules install and load, and do nothing yet.

## What it is

- `modules/servers/relical/`: the provisioning module, attached to a product addon of type Independent Product. WHMCS calls it when the addon is created, suspended, unsuspended and terminated. Its library is under `lib/` (namespace `WHMCS\Module\Server\Relical\`), with its own autoloader.
- `modules/addons/relicalbilling/`: the addon module, which holds the settings, the module's tables, every hook (`hooks.php`), the administrator page and the client page. It loads the server module's library.

Both folders are copied into the WHMCS installation's `modules/` folder as they are. They need PHP 8.2 or later and nothing from composer.

## Development

The tests and the static analysis need PHP 8.2 or later and composer; composer installs the development tools only (PHPUnit and PHPStan), never anything the modules ship with. From the repository root:

    make whmcs-test

installs the tools from `composer.lock` and runs both PHPUnit suites and PHPStan at level 6. From this folder the same steps are:

    composer install
    vendor/bin/phpunit --testsuite unit
    vendor/bin/phpunit --testsuite module
    vendor/bin/phpstan analyse

- `tests/Unit`: the library on its own.
- `tests/Module`: the real entry points (`relical_*()`, `relicalbilling_*()`, the callbacks `hooks.php` registers) with WHMCS doubled.
- `tests/stubs`: the doubles of WHMCS's functions (`logModuleCall`, `add_hook`, `logActivity`, `localAPI`) and of the models a module call receives. Each keeps the shape of its page on developers.whmcs.com, cited beside it, and nothing more; `localAPI` records every call and answers only what the test scripted.

WHMCS itself is never needed to run the tests, and the tests contact nothing.
