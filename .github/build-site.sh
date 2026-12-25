#!/bin/sh
# Builds a Drupal 12 codebase with this module and Drupal's development tools,
# for CI. Usage: build-site.sh <site-dir> <module-dir>
set -eu

site=$1
module=$(cd "$2" && pwd)

composer create-project drupal/recommended-project:^12 "$site" --no-interaction --no-install
cd "$site"

# Symlinked rather than copied: a copy honours the export-ignore entries in
# .gitattributes and would leave out the phpcs and phpstan configuration.
composer config repositories.lws "{\"type\": \"path\", \"url\": \"$module\", \"options\": {\"symlink\": true}}"
composer config --no-plugins allow-plugins.dealerdirect/phpcodesniffer-composer-installer true
composer config --no-plugins allow-plugins.php-http/discovery true
composer config --no-plugins allow-plugins.phpstan/extension-installer true
composer config --no-plugins allow-plugins.symfony/runtime true
composer config --no-plugins allow-plugins.tbachert/spi false

# Drupal's packages have had no tests since 12.0, only its repository does, and
# the module's tests extend theirs.
composer config preferred-install.drupal/core source

# ebremer/lws-client is not on Packagist yet and has no release, so the site
# itself names its repository and requires the branch.
composer config repositories.lws-client vcs https://github.com/ebremer/lws-client
composer require 'ebremer/lws-client:dev-main' 'ebremer/lws-drupal:*@dev' --no-update
# For the lws_agent_users add-on, and its tests.
composer require 'drupal/externalauth:^2.1@beta' --no-update
composer require --dev 'drupal/core-dev:^12' --no-update
composer update --no-interaction --no-progress
