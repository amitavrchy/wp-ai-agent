# WP AI Agent

AI changes your WordPress site, but never breaks it.

WP AI Agent is a WordPress plugin for administrators. You describe a change in plain language. The agent plans it, shows a diff, and waits. Nothing is written until you press **Approve and apply**. Approval takes a snapshot, checks PHP, then requests the front end and wp-admin. If either one errors, the change is rolled back.

Author: Amitav Roy Chowdhury (Code Saucer).

## What you need on Windows

- [Docker Desktop](https://www.docker.com/products/docker-desktop/), started, using Linux containers
- Git
- No local PHP and no local Node are required. Composer runs in a container. The admin screen is already built.

## Start the site

Open PowerShell in this folder.

```powershell
docker compose up -d
docker run --rm -v "${PWD}:/app" -w /app composer:2 install --no-interaction --ignore-platform-reqs
docker compose --profile tools run --rm --user 33:33 --entrypoint bash wpcli /var/www/html/wp-content/plugins/wp-ai-agent/docker/setup.sh
```

The first start downloads WordPress, MySQL, WooCommerce, and Elementor. That can take several minutes.

Then open [http://localhost:8080/wp-admin](http://localhost:8080/wp-admin).

- User: `admin`
- Password: `admin`

Change that password if this machine is reachable by anyone else. The site is bound to port 8080 on your PC.

In wp-admin, open **WP AI Agent**. The Docker setup turns on a local stub provider, so this request works without an API key:

> add a custom checkout field in WooCommerce

You get a diff for a companion plugin. Approve it. The field is registered with `woocommerce_checkout_fields`. WooCommerce itself is not edited.

## Use your own model

In **Settings**, pick a provider, paste a key, and save. The key is encrypted with a secret derived from the WordPress salts. The screen never shows it again. Leave the key field blank to keep the stored key.

| Provider | Notes |
| --- | --- |
| OpenAI | Default model `gpt-4o-mini` |
| Anthropic | Claude models |
| Google Gemini | Gemini models |
| OpenRouter | OpenAI-compatible API |
| OpenAI-compatible endpoint | Any local server. From Docker, Ollama on the Windows host is `http://host.docker.internal:11434/v1` |
| WordPress AI Client | On the WordPress 7.0 image in Docker, this provider appears when **Settings → Connectors** has a key. This plugin does not read that key. |

Turn the stub off on a real site: remove `WP_AI_AGENT_STUB_PROVIDER` from `wp-config.php`, or set it to `false`. It also stays off unless `WP_DEBUG` is true.

## How a change is applied

1. **Decision ladder.** Use a plugin you picked, configure one that is already installed, search WordPress.org, write hooks in the companion plugin `wp-ai-agent-custom`, patch a third-party plugin only as a last resort, or generate a new plugin.
2. **Diff.** You see the files, options, or post content before anything is written.
3. **Snapshot.** Files, options, and post meta are copied under `wp-content/wp-ai-agent-data/`.
4. **PHP check.** `php -l` when PHP is on the PATH, otherwise `token_get_all`.
5. **Health check.** A loopback request to the front end and wp-admin. A fatal rolls the snapshot back.
6. **Guard.** The must-use plugin `wp-ai-agent-guard.php` rolls back the last change if a later request white-screens inside a file that change wrote.
7. **Timeline.** **Restore site to here** undoes every later applied change. The audit log records who did what, and when.

A direct edit of another plugin is stored as a patch. After that plugin updates (`upgrader_process_complete`), the patch is applied again. If the updated file no longer matches, the patch is marked failed and the file is left as the update wrote it.

Page content can be staged as Gutenberg block markup or as Elementor `_elementor_data`. Applying Elementor data clears the Elementor CSS cache.

## AI Debug mode

Turn it on in Settings. The plugin tails `debug.log`, records PHP fatals, and records JavaScript errors from wp-admin. Errors in the companion plugin (or any plugin the agent created) are marked **From code this agent wrote**. **Explain** describes the error in plain language.

## Run the tests

With the site up and `composer install` already done:

```powershell
docker compose exec --user www-data wordpress php /var/www/html/wp-content/plugins/wp-ai-agent/vendor/bin/phpunit -c /var/www/html/wp-content/plugins/wp-ai-agent/phpunit.xml.dist
docker compose --profile tools run --rm --user 33:33 --entrypoint wp wpcli eval-file /var/www/html/wp-content/plugins/wp-ai-agent/docker/e2e.php
```

Always run PHP as `www-data` (uid 33), never as root. The tests write plugin files, snapshots, and the rollback marker under `wp-content`. Run as root, those files end up owned by root, and Apache (running as `www-data`) can then no longer update, roll back, or delete them, which breaks the site and later test runs. If that already happened, fix it with `docker compose exec wordpress chown -R www-data:www-data /var/www/html/wp-content`.

The test suite runs against the dev site's own database and `wp-content`, not a separate test database. It creates and removes its own fixtures, but it does stage, apply, and roll back real change sets on that site, so do not run it against a site whose data you care about.

PHPUnit covers the safety pipeline, fatal rollback, Gutenberg and Elementor adapters, patch re-apply, the decision ladder, and the OpenAI adapter against a fake HTTP response. `docker/e2e.php` drives the REST API on the running site, including the stub checkout request and a fatal that must roll back.

## Develop the admin screen

The React app lives in `assets/src` and is built with `@wordpress/scripts`.

```powershell
npm install
npm run build
```

Commit the `build/` folder when you change the UI. WordPress loads that build; it does not compile the source.

## Stop

```powershell
docker compose --profile tools down
```

Add `-v` only when you want to delete the database and WordPress files. That does not delete this plugin folder.

## Layout

- `src/` — PHP, PSR-4 namespace `CodeSaucer\WpAiAgent`
- REST API — `wp-ai-agent/v1`, `manage_options` on every route, plus an active trial or license on feature routes
- `src/Licensing` — trial, license manager, clients, and gating; `config/pricing.php` — plans and prices
- `assets/src` — React admin UI
- `mu-plugin/wp-ai-agent-guard.php` — copied into `mu-plugins` on activation
- `docker-compose.yml` — WordPress 7.0, MySQL 8, WP-CLI

## Extension points

These hooks are intentionally empty. They are the places for the features that are not in this MVP:

| Hook | For |
| --- | --- |
| `wp_ai_agent_register_providers` | Another model provider |
| `wp_ai_agent_register_tools` | WooCommerce chat helper, explain-this-plugin |
| `wp_ai_agent_system_prompt` | Multi-language chat |
| `wp_ai_agent_decision` | Conflict detector |
| `wp_ai_agent_before_apply` | Conflict detector |
| `wp_ai_agent_health_checks` | Speed or security scan |
| `wp_ai_agent_after_apply` | GitHub export |
| `wp_ai_agent_after_rollback` | Notifications |

## V2 features

- **Streaming chat.** OpenAI-compatible providers stream tokens over server-sent events. Other providers, and any stream that fails, fall back to a normal reply that the screen still shows in pieces when it can.
- **Third-party edits.** Several unique replacements in one file become a multi-hunk patch. Replacing a whole third-party file needs a second confirmation. After that plugin updates, the patch is applied again, or merged when the upstream edit does not overlap. Overlapping edits are marked as conflicts and left untouched.
- **Health checks.** The front page, wp-admin, WooCommerce shop/cart/checkout when WooCommerce is active, any published page the change edited, and extra URLs you list in Settings.
- **Costs.** A cost the provider returns is stored as a provider figure. Otherwise the log keeps an estimate.
- **Conflicts.** Recent fatals are grouped by plugin. Probe loads the front page once with that plugin skipped. It does not deactivate anything.
- **Scan.** Autoload size, object cache, the file editor, `readme.html`, XML-RPC, displayed debug output, plugin updates, and large images. The XML-RPC fix is staged in the companion plugin and still needs approval.
- **Shop.** Chat can look up orders, report revenue, and stage product or coupon changes through WooCommerce. The Shop screen shows the monthly report.
- **Explain.** Pick a plugin or file. The screen lists hooks, REST routes, options, and tables it can see.
- **Languages.** The agent answers in the language of the message, including Bangla and Banglish. Settings can force English or Bangla. The admin UI has a Bangla translation.
- **GitHub.** Save a token and `owner/name`. Export creates a branch with the companion plugin. The site itself is not changed.

## Limits

- OpenAI-compatible providers stream tokens from the API. Anthropic and Gemini deliver the finished reply in pieces, and a failed stream falls back to a normal reply.
- A cost returned by the provider is stored as a provider figure. Otherwise the log keeps an estimate.
- The health check covers the front page, wp-admin, WooCommerce shop, cart, and checkout, published pages a change edited, and extra URLs from Settings. For three minutes after a change, a fatal under plugins or themes also rolls that change back.
- Replacing a whole third-party file needs a second confirmation. If a later update edits the same lines, the patch is marked as a conflict and is not forced.
- Generated PHP cannot call `eval` or shell functions.
- Uninstall removes the agent’s tables, keys, snapshots, the stored license, and the guard. It leaves `wp-ai-agent-custom` in place so a checkout field you approved does not disappear with the agent. It also keeps the trial records and `wpaa_instance_id`, so reinstalling does not restart the trial.
- The stub provider is for this Docker demo and the test suite. It is not a model.

## Premium, pricing and trial

### The model

- Every feature is premium. A new domain gets a **3-day free trial** that starts on the first activation (or the first admin page load if it is missing). It is tied to the domain (`home_url()` host, lowercase, no `www.`, no port) and is never reset by deactivating, reactivating, deleting, or reinstalling the plugin.
- After the trial a **yearly license** is needed: Personal (1 site, $49), Pro (5 sites, $99), Agency (unlimited sites, $199).
- A license that was valid keeps working for `grace_days` (7) after the last successful check plus 2 days when the license server cannot be reached ("grace"). After that it is "unverified" and premium pauses until a check succeeds. A license past `expires_at` is expired immediately.
- A daily WP-cron event, `wpaa_daily_license_check`, re-checks the license and retries the trial registration with the license server. It is scheduled on activation and on admin load when missing, and removed on deactivation.
- The **Pricing & License** submenu (`admin.php?page=wp-ai-agent-license`) is always available: plan cards with Buy buttons, trial time left, license status (masked key), a license key form, **Check now** and **Deactivate**.

### Change prices and URLs

- Edit `config/pricing.php`: `plans` (id, name, price, period, sites, features, highlight), `currency`, `currency_sign`, `trial_days`, `grace_days`, `checkout_url`, `account_url`, `license_server`.
- Or change it at runtime: `add_filter( 'wp_ai_agent_pricing', function ( $config ) { $config['plans'][1]['price'] = 129; return $config; } );`
- Buy buttons open `checkout_url?site=<domain>&plan=<id>` in a new tab. Constants in `wp-config.php` override the file:

```php
define( 'WP_AI_AGENT_CHECKOUT_URL', 'https://your-store.example/checkout' );
define( 'WP_AI_AGENT_LICENSE_SERVER', 'https://licenses.example/wp-json/wpaa-license/v1' );
```

With no license server and no custom client, keys cannot be activated ("No license server is configured"); the trial still works locally.

### Local development (mock mode)

`docker/setup.sh` runs `wp config set WP_AI_AGENT_LICENSE_MOCK true --raw`. In mock mode no network calls are made and these keys work:

| Key | Result |
| --- | --- |
| `WPAA-MOCK-PERSONAL-…`, `WPAA-MOCK-PRO-…`, `WPAA-MOCK-AGENCY-…` | Active for a year on that plan |
| `WPAA-MOCK-EXPIRED-…` | Expired |
| `WPAA-MOCK-OFFLINE-…` | Activates, then every check fails like an unreachable server (shows grace, then unverified) |
| anything else | Invalid |

`define( 'WP_AI_AGENT_DEV_TIME_OFFSET', 4 * DAY_IN_SECONDS );` shifts the licensing clock forward so you can see the trial end or the grace period without waiting. It is ignored unless mock mode is on. Never enable mock mode on a public site.

### What is gated, and what keeps working

Gated server-side when there is no valid license, grace period, or running trial:

- Every existing REST route under `wp-ai-agent/v1` returns `403` with code `wpaa_premium_required` and `data.upgrade_url` (non-administrators still get a plain refusal). `GET /license`, `POST /license/activate` (`{license_key}`), `POST /license/deactivate` and `POST /license/check` are never gated.
- The React admin app is not loaded; the screen shows a locked panel with an upgrade link.
- AJAX actions starting with `wpaa_` (except `wpaa_license_*`) get a `403` JSON error.
- `AgentLoop::send` (chat and streaming), tool dispatch, `Pipeline::stage` and `Pipeline::approve`, GitHub export, and debug capture (PHP fatals and the admin JS capture script).

Always working, on purpose:

- The site front end and every change already applied. Nothing is deleted when premium pauses.
- The mu-plugin fatal-error guard, `Pipeline::sync_guard` (finishes rollbacks the guard started), and patch re-apply after plugin and theme updates. They protect changes that were already approved; switching them off after a trial could leave a site broken.

Administrators see a notice on every admin screen when premium is paused, and a "Trial: X days Y hours left" notice on the plugin screens during the trial.

### Honest limits of the trial

The trial start is stored in three places, each signed with an HMAC keyed by the site's `AUTH_SALT`: the `wpaa_trial` option (per host), a second option with a hashed name, and a hidden file in `wp-content/uploads`. The earliest validly signed copy wins, deleted copies are re-created, and if copies exist but none is valid the trial counts as ended. This stops casual resets (reinstalling, deleting one option), but **anyone with file and database access can bypass a client-side trial**, for example by deleting all three copies or editing the plugin. Registering the trial with a license server (`POST /trials/register`) makes the server's start time authoritative: the plugin uses the earlier of the local and server start times, and stores the server's start too.

### Use Freemius, Lemon Squeezy, or another backend

Implement `CodeSaucer\WpAiAgent\Licensing\LicenseClientInterface` (`activate`, `deactivate`, `validate` return a `LicenseResult`; `register_trial` returns the server's trial start or `null`) and return it from a filter:

```php
add_filter( 'wp_ai_agent_license_client', function () {
	return new My_Lemon_Squeezy_Client(); // implements LicenseClientInterface
} );
```

Client selection: the filter, then the mock client when `WP_AI_AGENT_LICENSE_MOCK` is on, then the built-in HTTP client when a license server URL is set, otherwise none. Use `LicenseResult::network( $message )` when the backend cannot be reached so the grace period applies.

### License server API

The built-in `HttpLicenseClient` sends `POST` requests with a JSON body to the configured base URL:

| Endpoint | Purpose |
| --- | --- |
| `POST {base}/licenses/activate` | Activate the key for this site |
| `POST {base}/licenses/deactivate` | Release this site's activation |
| `POST {base}/licenses/validate` | Daily or manual re-check |
| `POST {base}/trials/register` | Register the trial; the server answers with its own start time |

Request body:

```json
{
  "license_key": "ABCD-1234",
  "site_url": "https://example.com",
  "host": "example.com",
  "instance_id": "2f1c…-uuid",
  "plugin_version": "0.1.0",
  "local_started_at": 1765700000
}
```

`license_key` is sent to the `/licenses/*` endpoints; `local_started_at` (unix time) only to `/trials/register`.

License response:

```json
{ "status": "active", "plan": "pro", "expires_at": "2027-12-14T00:00:00Z", "message": "Thanks!" }
```

- `status`: `active`, `expired`, `invalid`, `disabled`, `site_limit`, or `deactivated`.
- `expires_at`: unix time or ISO 8601; `0` or missing means lifetime.
- `message`: shown to the administrator.
- HTTP 5xx, a non-JSON body, or a connection error count as "server unreachable": the previous status is kept and the grace period applies.

Trial response:

```json
{ "trial_started_at": 1765700000, "trial_ends_at": 1765959200 }
```

Both accept unix time or ISO 8601. The plugin uses the earlier of its local start and `trial_started_at`.
