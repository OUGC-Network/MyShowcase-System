# MyShowcase application architecture

## Initialization entry point

`MyShowcase\Showcase` is the canonical application object. Construct it directly with MyBB host services:

```php
$showcase = new Showcase($db, $mybb, $cache, $lang, $showcaseId, $routeIdentifier);
```

After construction, these properties are ready without a second initialization step:

- `current_user` (canonical session user with showcase permissions)
- `showcase` (selected `ShowcaseEntity`)
- `routing`, managers, repositories, `event_dispatcher`, and field collections

`BuildShowcase::getShowcase()` remains a convenience wrapper around the same constructor.

## Removed abstractions

- `ShowcaseContext` — removed; its responsibilities live on `Showcase`.
- `Container` and Symfony DependencyInjection — removed.
- Plugin `composer.json` / `vendor/` — not required; Symfony routing, HTTP foundation, string slugger, and event dispatcher classes resolve through **MyBB's** `inc/vendor/` autoloader (loaded by `inc/init.php`).

## External migration

Replace `$showcase->context->…` with `$showcase->…`. Controllers now receive `Showcase $showcase` instead of `ShowcaseContext $context`.

## Multiple instances

`Showcase::newInstance()` builds a fresh graph (routing, event dispatcher, managers, permissions) while reusing host services (`$db`, `$mybb`, `$cache`, `$lang`).

## Hooks

`hooksRun('system_showcase_construct_end', $showcase)` runs after attachment types, field collections, listeners, routing, managers, and request pagination are initialized.

Narrow dependencies are preferred: entry-deletion listeners receive repositories; `FoldersManager` receives the database and selected `ShowcaseEntity`; `UsersManager` receives the database, selected entity, and permissions repository; `QuotesUtil` receives `Routing`; `TemplateSelection` receives `MyBB`, `Routing`, and the selected entity. Controllers and orchestration-heavy managers may still receive `Showcase`.

`Routing` is constructed with the owning `Showcase` instance and does not expose a public rebinding API.

## Development

Run PHPStan independently of plugin Composer (portable paths via environment):

```bash
export MYBB_BOARD_ROOT=/path/to/mybb-1.9-checkout-with-inc-vendor
export MYBB_VENDOR_AUTOLOAD="$MYBB_BOARD_ROOT/inc/vendor/autoload.php"
/path/to/mybb/vendor/bin/phpstan analyse -c Upload/inc/plugins/myshowcase/phpstan.neon
```

Use the approved MyBB reference revision when comparing results. Deploy the plugin without running Composer inside `inc/plugins/myshowcase/`.

### Existing installations

Manually remove obsolete plugin artifacts when convenient (not deleted automatically on upgrade):

- `inc/plugins/myshowcase/vendor/`
- `inc/plugins/myshowcase/composer.json`
- `inc/plugins/myshowcase/composer.lock`

Do **not** remove MyBB's own `inc/vendor/` directory.