# Testing Relical for WHMCS

How to run the suites is in the README (section Development). This file records what each level of testing proves and what only a licensed WHMCS can settle.

## What the suites cannot settle

Some behaviour belongs to WHMCS itself and is checked only on a licensed WHMCS, with the scope guard limited to one test client (the live test plan).

### The add-on's admin page

The provisioning module offers, for the archiving add-on in the client's profile:

- two custom buttons (`relical_AdminCustomButtonArray`): "Check state", which calls `relical_CheckState` (archive-get, the answer kept for the fields), and "Read usage now", which calls `relical_ReadUsageNow` (the add-on's usage read by the daily read's rules);
- fields on the add-on's tab (`relical_AdminServicesTabFields`): the domain, its Plesk ids, Plesk's state as last checked, the size and blocks, the last usage read, the charged and peak blocks of the current slot, and a link to the module page.

`tests/Module/AdminAddonViewTest.php` tests each function's output against the fake Relical for Plesk. Whether WHMCS renders the buttons and the fields on a product add-on's admin page, and passes `addonId` to them, is not documented for add-ons and is settled only by the licensed run (plan task W25). Where WHMCS does not render them, the module page (Addons > Relical for WHMCS, plan task W17) is to be the place for the same facts: the fields are built by `lib/Admin/AddonFacts.php`, which the module page is to use for its row of each add-on, opened by the fields' link `addonmodules.php?module=relicalbilling&addon=<id>`, and the test checks that the fields hold exactly its facts. Until W17 is built, that fallback does not exist yet. The buttons' work can also be had without them: the daily read records the size, and the module page (W17) is to show the state.
