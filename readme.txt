=== WP AI Agent ===
Contributors: codesaucer
Tags: ai, admin, safety, rollback
Requires at least: 6.5
Tested up to: 7.0
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI changes your WordPress site, but never breaks it.

== Description ==

WP AI Agent is an administrator-only assistant in wp-admin. It turns a plain-language request into a staged change: a diff, a snapshot, a PHP check, and a health check of the front end and wp-admin. You approve it. If the site errors, the change is rolled back.

Bring your own key for OpenAI, Anthropic, Google Gemini, OpenRouter, or an OpenAI-compatible local model. On WordPress 7.0 the plugin can use the core AI Client and Connectors API instead, and it never reads those keys.

Generated code is written on your site from your own key. The only remote packages the plugin downloads are plugins from WordPress.org, and only after you approve.

Custom behavior goes in a companion plugin, `wp-ai-agent-custom`, instead of edits to other plugins. A direct edit of a third-party plugin is stored as a patch and re-applied after that plugin updates.

== Installation ==

1. Run `composer install` in the plugin directory.
2. The admin screen is prebuilt in `build/`. Rebuild it with `npm install` and `npm run build` if you change the React app.
3. Activate WP AI Agent.
4. Open WP AI Agent in wp-admin and choose a provider.

See README.md for Docker on Windows.

== Frequently Asked Questions ==

= Does it edit WordPress core? =

No. It reads files under wp-content and writes only through an approved change set, and it will not edit its own plugin.

= What if a change white-screens the site? =

A must-use plugin, installed on activation, restores the last change when the fatal error is in a file that change wrote.

== Changelog ==

= 0.1.0 =
* First MVP: providers, chat, decision ladder, safety pipeline, undo timeline, and debug mode.
