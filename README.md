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
docker compose exec wordpress php /var/www/html/wp-content/plugins/wp-ai-agent/vendor/bin/phpunit -c /var/www/html/wp-content/plugins/wp-ai-agent/phpunit.xml.dist
docker compose --profile tools run --rm --user 33:33 --entrypoint wp wpcli eval-file /var/www/html/wp-content/plugins/wp-ai-agent/docker/e2e.php
```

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
- REST API — `wp-ai-agent/v1`, `manage_options` on every route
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
- Uninstall removes the agent’s tables, keys, snapshots, and the guard. It leaves `wp-ai-agent-custom` in place so a checkout field you approved does not disappear with the agent.
- The stub provider is for this Docker demo and the test suite. It is not a model.
