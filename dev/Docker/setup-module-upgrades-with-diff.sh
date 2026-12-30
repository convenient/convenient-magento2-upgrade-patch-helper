#!/bin/bash
# shellcheck source=/dev/null
source /root/.bashrc
set -euo pipefail
[[ "$ID" == m24nodb-module-upgrades && "$NODB" == 1 ]] || exit 1
if [[ -z "${MODULE_UPGRADES//[[:space:]]/}" ]]; then
  echo "Set MODULE_UPGRADES in Compose" >&2
  exit 1
fi
git config --global --add safe.directory /src

cd /src/dev
export COMPOSER_MEMORY_LIMIT=-1
export XDEBUG_MODE=off

if test -d "./instances/magento$ID"; then
  echo "rm -rf ./instances/magento$ID"
  rm -rf "./instances/magento$ID"
fi

echo "setting php to version $PHP_VERSION"
phpenv global "$PHP_VERSION"
php --version

# Prepare composer project
echo "Preparing project at $MAGE_VERSION using composer2"
composer2 create-project --repository=https://repo-magento-mirror.fooman.co.nz/ "magento/project-community-edition=$MAGE_VERSION" "./instances/magento$ID/" --no-install --no-interaction
cd "instances/magento$ID/"
composer2 config --json audit.block-insecure false # to allow install of older versions
# https://github.com/composer/composer/issues/12623#issuecomment-3551953185
composer2 config --unset repositories || true
composer2 config --unset repo.0
composer2 config repo.foomanmirror composer https://repo-magento-mirror.fooman.co.nz/
composer2 config minimum-stability dev
composer2 config prefer-stable true

packages=()
after=()
while read -r package from to; do
  [[ -n "$package" ]] || continue
  composer2 require "$package:$from" --no-update --no-interaction
  packages+=("$package")
  after+=("$package:$to")
done <<< "$MODULE_UPGRADES"

for devpackage in $(composer2 show -s | sed -n '/requires (dev)$/,/^$/p' | grep -v 'requires (dev)' | cut -d ' ' -f1); do
  echo "composer2 remove --dev $devpackage --no-update"
  composer2 remove --dev "$devpackage" --no-update
done
composer2 config --no-interaction allow-plugins.dealerdirect/phpcodesniffer-composer-installer true
composer2 config --no-interaction allow-plugins.laminas/laminas-dependency-plugin true
composer2 config --no-interaction 'allow-plugins.magento/*' true
composer2 install --no-interaction

# Backup vendor
echo "mv vendor/ vendor_orig/"
mv vendor/ vendor_orig/

# Keep Magento locked and update only the selected modules and required dependencies.
echo "Upgrading modules to ${after[*]}"
composer2 require "${after[@]}" --no-update --no-interaction
composer2 update "${packages[@]}" --with-dependencies --minimal-changes --no-interaction

echo "Installing test module"
cd -
cp -r TestModuleUpgrades/app/code "./instances/magento$ID/app/"
cd -
php bin/magento module:enable --all

echo "Generate patch file for analysis"
# diff returns 1 when files differ and >1 on failure.
diff -ur -N vendor_orig/ vendor/ > vendor.patch || [[ $? -eq 1 ]]

cd /src/
composer2 install --no-interaction --ignore-platform-reqs
