# Plan: Move payment gateways, registrars, and server managers to `src/extensions`

Status: **Phases 0–3 implemented on this branch; §7 is the open question.**

## 0. Decisions

| # | Question | Decision |
|---|---|---|
| D1 | Class naming | **Real namespaces** — `FOSSBilling\Extension\...`, clean break, no shims |
| D2 | Directory shape | **Grouped by type** — `src/extensions/<type>/<Id>/` |
| D3 | Modules too? | **Deferred** — modules stay in `src/modules` for now; see §9 |
| D4 | Migration style | **Big-bang** — move core adapters and all call sites in one release |
| D5 | Manifest format | **Open** — see §4 |
| D6 | RedBean/`Box_Log` coupling | **Fix before** the registrar move |

D4 was chosen against the recommendation in an earlier draft. Combined with the
no-shims decision this is a hard break: extensions written against the old class
names stop working and must be updated.

## 1. Current state

### 1.1 Where things live

| Type | Adapters | Contract / base class | Bundled adapters |
|---|---|---|---|
| Payment gateway | `src/library/Payment/Adapter/*.php` | `Payment_AdapterAbstract` (`src/library/Payment/AdapterAbstract.php`) | ClientBalance, Custom, PayPalEmail, Stripe |
| Domain registrar | `src/library/Registrar/Adapter/*.php` | `Registrar_AdapterAbstract` | Custom, Email, Internetbs, Namecheap, Netearthone, Resellbiz, Resellerclub, Resellerid |
| Server manager | `src/library/Server/Manager/*.php` | `Server_Manager` (`src/library/Server/Manager.php`) | CWP, Custom, Directadmin, Hestia, Plesk, Whm |

Supporting value objects live alongside the contracts and are part of the public
adapter API: `Payment_Invoice`, `Payment_Transaction`, `Registrar_Domain`,
`Server_Account`, `Server_Client`, `Server_Package`, plus the three `*_Exception`
classes.

### 1.2 How they are loaded today

Three mechanisms, all of which the move has to account for:

1. **Composer PSR-0** — `composer.json` maps `Payment_`, `Registrar_`, `Server_`
   to `src/library/`. Works only for classes present at `composer install` time.
2. **Composer classmap** — `src/library/` is in the classmap. Same limitation:
   generated at install time, so a runtime-installed adapter is invisible to it.
3. **Ad-hoc `require_once` fallbacks** — because of (1) and (2), each call site
   hand-rolls file loading:
   - [ServicePayGateway.php:382](src/modules/Invoice/ServicePayGateway.php:382) —
     `getAdapterClassName()` tries `Adapter/{X}/{X}.php` then `Adapter/{X}.php`
   - [di.php:624](src/di.php:624) — `$di['server_manager']` requires
     `Server/Manager/{X}.php`
   - [Service.php:1042](src/modules/Servicedomain/Service.php:1042) —
     Servicedomain requires `Registrar/Adapter/{X}.php`

   This is the single clearest sign the current layout is wrong: there is no
   autoloader for third-party adapters, so every consumer reimplements one.

### 1.3 How they are discovered

Directory scans with Symfony `Finder`, each slightly different:

- Payment: [ServicePayGateway.php:83-110](src/modules/Invoice/ServicePayGateway.php:83) —
  scans depth 0 **and** one level of subdirectories (nested `Adapter/X/X.php` is
  already supported for payment gateways only).
- Server: [Service.php:815](src/modules/Servicehosting/Service.php:815) — depth
  unrestricted, flat files only in practice.
- Registrar: [Service.php:1006](src/modules/Servicedomain/Service.php:1006) —
  `depth('== 0')`, flat files only.

Metadata comes from a static `getConfig()` on each adapter class (form fields,
description, logo). There is no manifest file.

### 1.4 Extension-manager integration

`FOSSBilling\ExtensionManager` already declares `TYPE_PG`, `TYPE_SM`, `TYPE_DR`.
Only `TYPE_PG` is wired into `Box\Mod\Extension\Service::getExtensionBasePath()`
([Service.php:741](src/modules/Extension/Service.php:741)), pointing at
`PATH_LIBRARY/Payment/Adapter`. `TYPE_SM` and `TYPE_DR` throw
"Extension type is not supported". So server managers and registrars cannot be
installed or uninstalled through the extension directory at all today — this
migration is the natural moment to close that gap.

`Extension::TYPE_PG = 'pg'` (entity constant) vs `ExtensionManager::TYPE_PG =
'payment-gateway'` — two different vocabularies for the same concept, worth
unifying while we're here.

### 1.5 Other coupling worth naming now

- **Adapter source directories are web-served.**
  `resolveGatewayLogo()` ([ServicePayGateway.php:282](src/modules/Invoice/ServicePayGateway.php:282))
  emits `/library/Payment/Adapter/{logo}` URLs. `src/.htaccess` blocks `.php` by
  extension, but that is a blocklist protecting a directory of source code — an
  nginx install without the equivalent rules is exposed. Bundled logos otherwise
  live in `src/public/gateways/`.
- **`Registrar_AdapterAbstract::setOrder(Model_ClientOrder $order)`** takes a
  RedBean model. Turning the registrar interface into a stable published
  extension API would freeze that signature against a class we are actively
  migrating away from.
- **`Box_Log`** appears in all three contracts (`setLog()`), another legacy type
  in what would become public API.
- **PHPStan** excludes `src/library/Server/Manager/Custom.php` and `Whm.php` by
  path ([phpstan.neon](phpstan.neon)); the baseline will need regenerating.
- **Tests** reference the legacy class names heavily — ~40 call sites across
  `src/modules/{Invoice,Servicedomain,Servicehosting}/tests/Unit/`.

## 2. Why move

1. Kills the three hand-rolled `require_once` fallbacks in favour of one real
   autoloader.
2. Makes server managers and domain registrars installable/updatable via the
   extension directory, like payment gateways nearly are.
3. Lets an adapter be a *bundle* (class + manifest + assets + its own tests)
   instead of a bare `.php` file, so logos stop needing a hole in `.htaccess`.
4. Separates "core contracts we maintain" from "integrations that ship with us
   but are conceptually optional".

## 3. Target layout

```
src/extensions/
├── payment-gateway/
│   └── Stripe/
│       ├── manifest.json
│       ├── Stripe.php          # FOSSBilling\Extension\PaymentGateway\Stripe\Stripe
│       └── assets/stripe.png
├── domain-registrar/
│   └── Namecheap/
└── server-manager/
    └── Whm/
```

Modules are deferred (§9), but the type-grouped shape leaves room for a
`src/extensions/module/` sibling later without disturbing the three adapter
types.

Contracts and value objects **stay in core** — they are our API, not extensions.
Destination: `src/library/FOSSBilling/Extension/Contract/`, covering
`Payment_AdapterAbstract`, `Registrar_AdapterAbstract`, `Server_Manager`, the
value objects (`Payment_Invoice`, `Payment_Transaction`, `Registrar_Domain`,
`Server_Account`, `Server_Client`, `Server_Package`) and the three `*_Exception`
classes. No compatibility aliases are kept under the legacy names.

Autoload rule, registered in `src/load.php` rather than `composer.json` so it
also covers extensions installed at runtime:

```
FOSSBilling\Extension\<TypeNamespace>\<Id>\  →  src/extensions/<type-slug>/<Id>/
```

| Type slug | Namespace segment | `ExtensionManager` const |
|---|---|---|
| `payment-gateway` | `PaymentGateway` | `TYPE_PG` |
| `domain-registrar` | `DomainRegistrar` | `TYPE_DR` |
| `server-manager` | `ServerManager` | `TYPE_SM` |

## 4. D5 — manifest format (open)

This is the one decision still outstanding, and it is worth settling before
Phase 0 because the locator reads manifests.

**What we have.** Modules already ship `manifest.json`
(`{id, type, name, description, icon_url, version}`), read by
`FOSSBilling\Module` via `MANIFEST_FILENAME`. Adapters ship nothing — they
self-describe through a static `getConfig()` returning description, logo, and a
form-field array.

**The tension.** `getConfig()` mixes two concerns. Packaging metadata (name,
version, author, compatibility) must be readable *without loading the class* —
the locator needs it to build a list, and loading a PHP class just to list it is
what forces today's `require_once` gymnastics. But the `form` array is genuinely
runtime: it carries translatable labels and `required_when` conditions evaluated
against current config.

**Options.**

- **(i) Manifest alongside `getConfig()`.** `manifest.json` carries packaging
  metadata only; `getConfig()` keeps the form and is called lazily. Smallest
  change, and the module manifest schema extends naturally. Cost: `description`
  and `logo` exist in both places and need a precedence rule.
- **(ii) Manifest absorbs everything.** `getConfig()` disappears; forms become
  JSON. Cleanest conceptually and makes adapters introspectable without PHP, but
  it is a large rewrite of all 18 adapters plus the admin form renderers, and
  translation extraction from JSON needs solving.
- **(iii) Manifest + a separate `getFormDefinition()`.** Split `getConfig()`
  explicitly: static packaging data to the manifest, form definition to a
  narrower, better-named method. Middle cost, removes the duplication in (i).

**Suggested:** (iii). It gets the "listable without loading" property that
motivates the whole migration, avoids (i)'s two-sources-of-truth problem, and
defers the form-as-JSON question (which is really about the form builder, not
about where files live) to its own change.

Whichever we pick, the manifest should gain `min_fossbilling_version`,
`required_php_extensions`, and `author` — none of which we can express today,
and all of which the extension directory needs to gate installs.

## 5. Sequencing

D4 is big-bang per type: within a phase, files move and every call site is
updated in the same release. The phases themselves are still separate,
reviewable releases.

**Phase 0 — groundwork (no files move)**
- Define `PATH_EXTENSIONS` in `src/load.php` (and in `src/install/install.php`,
  which defines its path constants independently).
- Register the `FOSSBilling\Extension\` PSR-4 autoloader.
- Move contracts to `src/library/FOSSBilling/Extension/Contract/` with aliases.
- Replace the three duplicated `Finder` scans with one `ExtensionLocator` service
  on `$di`, and delete the three `require_once` fallbacks.
- Wire `TYPE_SM` and `TYPE_DR` into
  `Extension\Service::getExtensionBasePath()` / `getExtensionPath()`.
  `TYPE_MOD` keeps pointing at `PATH_MODS` and is untouched.
- Unify `Extension::TYPE_*` ('pg') with `ExtensionManager::TYPE_*`
  ('payment-gateway').
- Deny direct web access to `src/extensions` in `src/.htaccess` and in the nginx
  documentation; serve extension assets via controller or a published copy.
- Add the **relocation patcher** (see §6) and a preflight check.

**Phase 1 — payment gateways**
Four adapters. Already has nested-directory support and half-wired `TYPE_PG`.
Move logos out of `src/public/gateways/` into each bundle and drop the
`/library/Payment/Adapter/{logo}` URL path from `resolveGatewayLogo()`.

**Phase 2 — server managers**
Six managers. Drop the `$di['server_manager']` `require_once`. Fix or re-baseline
the two PHPStan path exclusions (`Server/Manager/Custom.php`, `Whm.php`).

**Phase 3 — D6 decoupling, then domain registrars**
First replace `Registrar_AdapterAbstract::setOrder(Model_ClientOrder)` with a
Doctrine entity or DTO, and `setLog(Box_Log)` across all three contracts. Then
move the eight registrars.

**Phase 4 — cleanup**
Remove PSR-0 mappings from `composer.json`, remove `class_alias` shims, remove
the relocation patcher. One major version after Phase 3.

## 6. Risks

The D4 big-bang choice concentrates the risk in one place, so the top row is the
one that needs real engineering rather than a note in the changelog.

| Risk | Mitigation |
|---|---|
| **Hand-installed third-party adapters break on upgrade.** People drop `.php` files into `src/library/Payment/Adapter/` today; a big-bang move makes them silently undiscoverable — a payment gateway that stops loading is a revenue outage, not a cosmetic bug. | An `UpdatePatcher` step that, on upgrade, enumerates every file in the three legacy directories, and for each one not shipped by core, creates `src/extensions/<type>/<Id>/` and moves it there with a generated stub manifest. Pair it with an `UpdateReadinessCheck` preflight that reports exactly which adapters will be relocated **before** the user commits to the upgrade, and log every relocation. |
| Relocated third-party adapters still declare legacy class names | The `class_alias` shims run in both directions for one major version, so a relocated `Payment_Adapter_Foo` keeps resolving. The locator must therefore accept both the namespaced and legacy class name for a bundle. |
| Extension directory API expects the old release-artifact shape | Confirm with whoever owns api.fossbilling.net **before** Phase 1. This is an external dependency and the only item here we cannot resolve in-repo. |
| Test churn (~40 legacy class-name references across `Invoice`, `Servicedomain`, `Servicehosting` unit tests) | Alias shims keep them green; migrate names within each phase's PR rather than in a separate sweep. |

## 7. What the move did not do — the extensions API

Phases 0–3 relocate files and give extensions a real autoloader. They do **not**
create an API boundary. An extension still receives the whole Pimple container
via `setDi()` and can reach anything the core can. "Portability" — an extension
built outside this tree, against a stable surface, that keeps working across
releases — is not yet achievable.

### 7.1 What the adapters actually touch

Counted across the 18 relocated adapters:

| Reach | payment-gateway | domain-registrar | server-manager |
|---|---|---|---|
| `$di['em']` (Doctrine EntityManager) | 47 | 0 | 0 |
| `$di['mod_service'](...)` | 39 | 0 | 0 |
| `$di['db']` (RedBean) | 34 | 0 | 0 |
| `$di['dbal']` (raw SQL) | 11 | 0 | 0 |
| `\Model_Invoice` (RedBean model) | 39 | 0 | 0 |
| `Box\Mod\Invoice\*` internals | 30 | 0 | 0 |
| `\Box_Period`, `\Box_Database` | 17 | 0 | 0 |

**Domain registrars and server managers reach into core zero times.** They take a
value object (`Registrar\Domain`, `Server\Account`, `Server\Package`), talk
HTTP, and return. That is already an extension API in everything but name — it
needs formalizing, not redesigning.

**Payment gateways have no boundary at all.** 131 raw container touches plus
direct use of another module's entities, repositories and services. This is the
whole problem, and it is confined to one extension type.

### 7.2 Why payment gateways are different

They genuinely need to do more than transform a request: look up an invoice,
record a transaction, create and cancel subscriptions. Today those needs are met
by handing over the container. They should be met by a narrow, versioned service
object passed to the adapter — roughly ten methods replacing 131 container
touches, with FOSSBilling DTOs instead of `\Model_Invoice` and
`Box\Mod\Invoice\Entity\Transaction` crossing the boundary.

### 7.3 Shape of the proposal

1. **Drop `InjectionAwareInterface` from extensions.** The container stops being
   part of the extension surface. Each type receives a context object built by
   core instead.
2. **Per-type context.** `ServerManager` and `DomainRegistrar` need almost
   nothing beyond logging and an HTTP client — close to what they already have.
   `PaymentGateway` needs a deliberately designed `PaymentContext`.
3. **DTOs at the boundary.** No RedBean models, no Doctrine entities, no
   `Box\Mod\*` types in a signature an extension implements.
4. **Declared API version.** An extension states the API version it targets; the
   locator refuses to load one it cannot satisfy. This is what makes a
   compatibility promise enforceable rather than aspirational.
5. **Contracts as a standalone package.** Once nothing but DTOs and interfaces
   cross the boundary, the contracts can ship as their own composer package that
   an out-of-tree extension depends on and tests against — the actual definition
   of portable.

### 7.4 Open questions

- Does the API version gate at load time, install time, or both?
- Do the three types share one context interface with capability sub-objects, or
  three unrelated ones? (Their needs differ so widely that three looks likelier.)
- `getConfig()` and D5 should be settled as part of this, not before it — the
  form definition is part of the API surface.
- Sequencing: does the API land before the file move ships, or does the move ship
  first as pure relocation with the API as the next change? The move is already
  done and green, which argues for the latter — but it means one release where
  extensions are relocated and still unbounded.

## 8. Explicitly out of scope

- Converting `getConfig()` form definitions to JSON (see D5 option (ii)).
- Moving any module out of `src/modules` (see §9).
- Changing how adapter config is stored in the database. Note the DB stores only
  short ids (`Stripe`, `Whm`, `Namecheap`), so D1's namespace change needs no
  data migration — only the id→class resolution in the locator.

## 9. Deferred: modules

Moving modules into `src/extensions/module/` is deferred. It is not blocked by
anything here — the type-grouped layout accommodates it — but it is a larger and
riskier change than all three adapter types combined, and keeping it out lets
Phases 0–3 ship independently.

Recorded here so the survey isn't lost. `PATH_MODS` is assumed to be a **single**
root in seven places, all of which would need to become multi-root:

| Location | What breaks |
|---|---|
| [Module.php:278](src/library/FOSSBilling/Module.php:278) | `getPath()` returns `PATH_MODS/<Name>/` unconditionally |
| [EntityManagerFactory.php:28](src/library/FOSSBilling/Doctrine/EntityManagerFactory.php:28) | Doctrine entity discovery globs `PATH_MODS/*/Entity` — a moved module's entities silently vanish from the metadata driver |
| [TwigLoader.php:98](src/library/FOSSBilling/Twig/TwigLoader.php:98) | Template path discovery scans `PATH_MODS` at depth 2 |
| [TwigLoader.php:76](src/library/FOSSBilling/Twig/TwigLoader.php:76) | `mod_<Name>_icon.svg` resolution |
| [Extension/Service.php:237](src/modules/Extension/Service.php:237) | Extension-list icon lookup |
| [SentryHelper.php:147](src/library/FOSSBilling/SentryHelper.php:147) | Module attribution for exceptions |
| `composer.json` | PSR-4 `Box\Mod\` → `src/modules/` would no longer cover moved modules |

If it is picked up later:

- Scope would be the ten non-core modules — Branding, Cookieconsent, Custompages,
  Embed, Massmailer, News, Notification, Redirect, Seo, Serviceapikey — with
  everything in `FOSSBilling\Module::CORE_MODULES` staying put.
- The composer mapping is the sharp edge. Adding a second PSR-4 root for
  `Box\Mod\` keeps class names stable and needs no module code changes;
  renamespacing to `FOSSBilling\Extension\Module\<Name>\` would be consistent
  with D1 but rewrites every service, controller, entity, and API class in those
  ten modules plus their `Box\Mod\` references elsewhere. The second root is the
  better trade: D1's namespace change earns its keep because adapter namespaces
  are part of the id→class resolution being fixed, which does not apply to
  modules.
- Sequence it as a multi-root groundwork step first (both roots pointing at
  `src/modules`, so nothing observable changes), then the file move.
