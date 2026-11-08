# Docker Plesk test of the control client

What `run.sh` (plan D7, level 5; task W23) proves against the real Relical
for Plesk hook in the `plesk/plesk` image, beyond what the unit and module
suites prove against the fake Relical for Plesk. Every call is made by
`client.php` through the module's own `ControlClient` and `CurlTransport`,
from a PHP container on the panel's network, with a Plesk secret key bound
to that container's address and the panel's certificate pinned
(verification stays on). Each check reads what the call answered: the
typed result the module builds, the answer as decoded, and what the module
gave `logModuleCall`; none passes on an exit code alone.

Where an answer is compared with a contract fixture
(`panels/plesk/tests/fixtures/contract/api/<name>.json`, read in place),
`client.php` lists every field the real answer has that the fixture never
has, every field the fixture always has that the real answer lacks, and
every value whose JSON type (null, bool, int, float, string, list, object)
no contract fixture has at that path (`tests/Support/AnswerShape.php`: a
field the fixture shows as null accepts the type other fixtures give it,
and a field null in every fixture accepts only null); all three lists
must be empty. A difference is settled by changing the fixtures
through the phase 3 contract first, then the fake Relical for Plesk and
the module.

Run it from the repository root:

    make plesk-ext && flock /tmp/relical-docker-plesk.lock billing/whmcs/tests/docker/run.sh

`NAME=<prefix>` names the containers and the network (default
`relical-whmcs`); `KEEP=1` leaves them running.

## Steps

1. The panel: steps 1 to 4 of `panels/plesk/tests/docker/run.sh` (Plesk,
   example.test with its subdomain sub.example.test, the customer cust1,
   the extension installed, the destination and the archiving settings
   saved, the Storage Box's host key trusted), with its own container
   names.
2. The panel's certificate: a self-signed certificate naming
   plesk.example.test and the container's address, installed with
   `plesk bin certificate --create <name> -admin ... -default`, which
   makes it the certificate that secures the panel; the test waits until
   the panel serves it and pins its SHA-256.
3. The WHMCS side: `php:8.4-cli` on the panel's network; three keys from
   `plesk bin secret_key --create`: the administrator's and cust1's bound
   to the client container's address, and the administrator's bound to
   192.0.2.10. Each key reaches the container through standard input and a
   0600 file, never a command line.
4. Who may call: `info` with the administrator's key answers as its
   fixture (API 1, the server id, every operation the module uses, the
   plan item); cust1's key is refused with 1006
   (`PermissionDeniedException`); the key bound to another address is
   refused with 11003 before the hook; a wrong pin fails the TLS check
   before anything is sent.
5. `subscription-get` by id (as its fixture) and by name: both domains,
   the main one marked main, the subdomain with mail on and archive off,
   and its GUID; `archive-get` before anything is switched on (as its
   fixture); cust1's `archive-enable` is refused with 1006 and the domain
   stays off.
6. `archive-enable` with an addon's request id (as its fixture, changed,
   enabled by the API, `request_id` `whmcs-101-archive-enable-<time>`),
   repeated (as `archive-enable-repeated`, changed false); the inventory
   shows the domain enabled by the API; the core's run archives its three
   messages, and `archive-get` shows the archive id and the run.
7. `archive-freeze` (as its fixture; frozen by the API, also in the
   inventory) and again (changed false); `archive-unfreeze` (as its
   fixture) and again (changed false).
8. `usage` of the server, of the subscription and of the domain, each as
   its fixture, with the archive's size; the module log keeps only the
   summary of each usage answer, and no domain name or GUID.
9. A rename (`subdomain --update -new_name`): `archive-get` by ids follows
   it (same GUID, id and archive); by ids and the old name it is refused
   with `name_mismatch` (as `error-name-mismatch`); by the new name it
   answers.
10. A panel suspension (`subscription --webspace-off`): `archive-get`
    shows the subscription suspended and the archive frozen by the panel;
    `archive-unfreeze` leaves it frozen; after `--webspace-on` and the
    hourly run it is active again.
11. `archive-end` (as its fixture) and again (changed false); after two
    hourly runs an hour apart (time injected, as in step 14 of the
    extension's test) `archive-get` shows the archive held (as
    `archive-get-held`), and `usage` of the subscription and of the server
    lists it among the held archives by the domain's GUID, the server's
    answer compared with the `usage` fixture, whose `held_archives` holds a
    full entry, so the real entry's fields and types are checked;
    `archive-enable` resumes it (as `archive-enable-resumed`): after the
    next hourly run the same archive is active again and no longer held.
12. `plesk bin secret_key --delete -key <key>`: the deleted key is refused
    with 11003 ("key is not found"). None of the three keys is anywhere in
    what the module gave `logModuleCall` or in any answer, every log entry
    shows the request with `KEY: ***`, and every call gave the key to
    `logModuleCall` as a value to mask.

## Not covered here

- A domain moved between two subscriptions of one account (`moved_from`)
  and to another account (`moved`): the image's trial licence allows one
  domain and one customer (the extension's test records the same limit).
  The fake Relical for Plesk answers both as their fixtures say.
- `busy`: the extension's settings lock is held only for the moment a
  settings save takes, so a call cannot be made to meet it on demand. The
  unit tests cover the one retry against the fake.
- What WHMCS itself does with the answers: the live harness (W24) and the
  licensed run (W25).

## Runs

### 8 November 2026

`run.sh` passed end to end (12 steps, 12 ok lines, about three minutes
after the image is on the machine) against `plesk/plesk:latest` (Plesk
Obsidian 18.0.81.4, the image's trial licence) with the package built by
`make plesk-ext` from this tree, the client in `php:8.4-cli` (PHP 8.4.27,
curl 8.14.1). Every answer had exactly the fields of its fixture; nothing
in `F/` had to change.

What the run settled:

- `plesk bin certificate --create <name> -admin -key-file ... -cert-file
  ... -default` makes the certificate the one that secures the panel on
  port 8443, so a pinned self-signed certificate can name the address the
  module calls.
- A key deleted with `plesk bin secret_key --delete -key <key>` is refused
  with 11003, "PleskAPIInvalidSecretKeyException : key is not found"; a key
  used from an address it is not bound to gets 11003 with "Invalid secret
  key usage". The module reads both as `PleskErrorException` 11003.
- A packet whose operation has no fields, written `<info/>` by the module,
  is answered like `<info></info>` (the form the extension's own test
  sends).

A mutation run in which `Logging` handed the key to `logModuleCall`
unmasked failed at step 12 ("a secret key reached the module log").

A second run the same day, after the comparison also checked JSON types
and step 11 compared the server-wide `usage` answer (holding the real held
archive) with the `usage` fixture, passed end to end as well: every real
answer, the held archive's entry included, had the fields and types of
the contract's fixtures.
