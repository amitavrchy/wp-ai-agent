#!/bin/bash
# Installs WordPress, WooCommerce, Elementor, and WP AI Agent inside Docker.
set -euo pipefail

cd /var/www/html

echo "Waiting for WordPress files..."
for _ in $(seq 1 60); do
	if [[ -f /var/www/html/wp-load.php ]]; then
		break
	fi
	sleep 2
done

if [[ ! -f /var/www/html/wp-load.php ]]; then
	echo "wp-load.php did not appear. Start the wordpress service and run this again."
	exit 1
fi

echo "Waiting for the database..."
for _ in $(seq 1 60); do
	# PHP's mysqlnd speaks MySQL 8. The wp-cli image's mariadb-check client does not.
	if php -r 'mysqli_report(MYSQLI_REPORT_OFF); $m=@new mysqli("db","wordpress","wordpress","wordpress",3306); exit($m->connect_errno?1:0);'; then
		break
	fi
	sleep 2
done

if ! wp core is-installed >/dev/null 2>&1; then
	wp core install \
		--url="http://localhost:8080" \
		--title="WP AI Agent Dev" \
		--admin_user="admin" \
		--admin_password="admin" \
		--admin_email="dev@example.com" \
		--skip-email
fi

wp config set WP_DEBUG true --raw
wp config set WP_DEBUG_LOG true --raw
wp config set WP_DEBUG_DISPLAY false --raw
wp config set WP_AI_AGENT_STUB_PROVIDER true --raw
# Local licensing: mock keys (WPAA-MOCK-PRO-1234, ...) and WP_AI_AGENT_DEV_TIME_OFFSET work. Never on a public site.
wp config set WP_AI_AGENT_LICENSE_MOCK true --raw
wp config set WP_MEMORY_LIMIT "512M"

wp rewrite structure '/%postname%/' --hard

install_plugin() {
	local slug="$1"
	if wp plugin is-installed "$slug"; then
		wp plugin activate "$slug" || true
		return
	fi
	if wp plugin install "$slug" --activate; then
		return
	fi
	local zip="/var/www/html/wp-content/plugins/wp-ai-agent/docker/${slug}.zip"
	if [[ -f "$zip" ]]; then
		echo "Installing ${slug} from ${zip}"
		wp plugin install "$zip" --activate
		return
	fi
	echo "Could not install ${slug} from WordPress.org."
	exit 1
}

install_plugin woocommerce
install_plugin elementor

wp plugin activate wp-ai-agent

echo ""
echo "Ready: http://localhost:8080/wp-admin"
echo "User: admin"
echo "Password: admin"
echo "Change that password before this site is reachable by anyone else."
echo "The stub AI provider is on, so the checkout-field demo works without an API key."
