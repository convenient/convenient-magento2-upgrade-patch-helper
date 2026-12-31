#!/bin/bash
source /root/.bashrc
set -euo pipefail
git config --global --add safe.directory /src

cd /src/dev
export COMPOSER_MEMORY_LIMIT=-1

# disable xdebug for performance
for ini in /root/.phpenv/versions/*/etc/conf.d/xdebug.ini; do
  if [ -f "$ini" ]; then
    mv "$ini" "$ini.bak"
  fi
done

# Run quick php -l check for all files for all versions of php
for phpbin in `ls  /root/.phpenv/versions/*/bin/php`; do
  rm -f /tmp/php-l-out.txt && touch /tmp/php-l-out.txt
  2>&1 find /src/bin /src/src -iname '*.php' -exec $phpbin -l {} \; | grep -v 'No syntax errors' > /tmp/php-l-out.txt || true
  if [ -s /tmp/php-l-out.txt ]; then echo "$phpbin" && cat /tmp/php-l-out.txt && false; fi;
done

HOSTNAME='host.docker.internal'
if [ ! "$NODB" == "0" ]; then
  echo "Setting up project without a database"
else
  # https://stackoverflow.com/a/61831812/4354325
  if ! getent ahosts $HOSTNAME; then
    IP=$(ip -4 route list match 0/0 | awk '{print $3}')
    echo "Host ip is $IP"
    echo "$IP   $HOSTNAME" | tee -a /etc/hosts
  fi
  getent ahosts $HOSTNAME
  echo "done"
fi

# Configure local database and directory
if test -d ./instances/magento$ID; then
  echo "rm -rf ./instances/magento$ID"
  rm -rf ./instances/magento$ID
fi

echo "ensuring we have necessary php versions"
phpenv global $PHP_TO && php --version
phpenv global $PHP_FROM && php --version

echo "setting php to version $PHP_FROM"
phpenv global $PHP_FROM

# Prepare composer project
# See https://store.fooman.co.nz/blog/no-authentication-needed-magento-2-mirror.html
echo "Preparing project at $MAGE_FROM using composer2"
composer2 create-project --repository=https://repo-magento-mirror.fooman.co.nz/ magento/project-community-edition=$MAGE_FROM ./instances/magento$ID/  --no-install
cd instances/magento$ID/
composer2 config --json audit.block-insecure false # to allow install of older versions
# https://github.com/composer/composer/issues/12623#issuecomment-3551953185
composer config --unset repositories || true
composer2 config --unset repo.0
composer2 config repositories.ampersandtestmodule '{"type": "path", "url": "./../../TestVendorModule/", "options": {"symlink":false}}'
composer2 config repositories.ampersandtestmoduletoberemoved '{"type": "path", "url": "./../../TestVendorModuleToBeRemoved/", "options": {"symlink":false}}'
composer2 config repositories.testamastygdprcookie '{"type": "path", "url": "./../../TestAmastyGdprCookie/", "options": {"symlink":false}}'
composer2 config repo.foomanmirror composer https://repo-magento-mirror.fooman.co.nz/
composer2 config minimum-stability dev
composer2 config prefer-stable true
composer2 require ampersand/upgrade-patch-helper-test-module:"*" --no-update
composer2 require ampersand/upgrade-patch-helper-test-module-to-be-removed:"*" --no-update
composer2 require amasty/gdpr-cookie:"*" --no-update
if [[ "${WITH_HYVA:-1}" == "1" ]]; then
  composer2 config repositories.ampersandtesthyvacms '{"type": "path", "url": "./../../TestHyvaCmsModule/", "options":{"symlink":false}}'
  composer2 require hyva-themes/upgrade-patch-helper-test-cms:"*" --no-update
fi
if [[ "${WITH_HYVA:-1}" == "1" ]]; then
  composer2 config repositories.ampersandtesthyvaextended '{"type": "path", "url": "./../../TestHyvaExtendedTheme/", "options": {"symlink":false}}'
  composer2 config repositories.ampersandtesthyvastub '{"type": "path", "url": "./../../TestHyvaThemeStub/", "options": {"symlink":false}}'
  composer2 config repositories.ampersandtesthyvafallback '{"type": "path", "url": "./../../TestHyvaFallbackTheme/", "options": {"symlink":false}}'
  composer2 config repositories.testamastygdprcookiehyva '{"type": "path", "url": "./../../TestAmastyGdprCookieHyva/", "options": {"symlink":false}}'
  composer2 config repositories.hyva-themes/magento2-theme-module git https://github.com/hyva-themes/magento2-theme-module.git
  composer2 config repositories.hyva-themes/magento2-default-theme git https://github.com/hyva-themes/magento2-default-theme.git
  composer2 config repositories.hyva-themes/magento2-default-theme-csp git https://github.com/hyva-themes/magento2-default-theme-csp.git
  composer2 config repositories.hyva-themes/magento2-base-layout-reset git https://github.com/hyva-themes/magento2-base-layout-reset.git
  composer2 config repositories.hyva-themes/magento2-compat-module-fallback git https://github.com/hyva-themes/magento2-compat-module-fallback.git
  composer2 config repositories.hyva-themes/magento2-luma-checkout git https://github.com/hyva-themes/magento2-luma-checkout.git
  composer2 config repositories.hyva-themes/magento2-theme-fallback git https://github.com/hyva-themes/magento2-theme-fallback.git
  composer2 config repositories.hyva-themes/magento2-order-cancellation-webapi git https://github.com/hyva-themes/magento2-order-cancellation-webapi.git
  composer2 config repositories.hyva-themes/magento2-email-module git https://github.com/hyva-themes/magento2-email-module.git
  composer2 require ampersand/upgrade-patch-helper-test-hyva-fallback-theme:"*" ampersand/upgrade-patch-helper-test-hyva-theme-stub:"*" ampersand/upgrade-patch-helper-test-hyva-theme-extended:"*" --no-update
  # Exclude the bundled payment integration; retain the real Hyva theme/fallback code.
  php -r '
      $composer = json_decode(file_get_contents("composer.json"), true);
      $composer["replace"]["hyva-themes/magento2-mollie-theme-bundle"] = "*";
      file_put_contents("composer.json", json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
  '
  # Composer selects theme and fallback versions compatible with the fixture.
  composer2 require amasty/module-gdpr-cookie-hyva:"*" hyva-themes/magento2-default-theme:"*" hyva-themes/magento2-compat-module-fallback:"*" hyva-themes/magento2-theme-fallback:"*" --no-update
  if [[ "$MAGE_TO" == 2.3* ]]; then
    composer2 config repositories.hyva-themes/magento2-reset-theme '{"type": "path", "url": "./../../TestHyvaResetTheme/", "options": {"symlink":false}}'
    composer2 require hyva-themes/magento2-default-theme:1.3.10 hyva-themes/magento2-theme-module:1.3.10 --no-update
  fi
fi
for devpackage in $(composer2 show -s | sed -n '/requires (dev)$/,/^$/p' | grep -v 'requires (dev)' | cut -d ' ' -f1); do
  echo "composer2 remove --dev $devpackage --no-update"
  composer2 remove --dev $devpackage --no-update
done
composer2 config --no-interaction allow-plugins.dealerdirect/phpcodesniffer-composer-installer true
composer2 config --no-interaction allow-plugins.laminas/laminas-dependency-plugin true
composer2 config --no-interaction allow-plugins.magento/* true
composer2 install --no-interaction --ignore-platform-reqs

# Backup vendor
echo "mv vendor/ vendor_orig/"
mv vendor/ vendor_orig/

echo "setting php to version $PHP_TO and composer2"
phpenv global $PHP_TO
php -v

echo "Upgrading magento to $MAGE_TO"
composer2 require magento/product-community-edition $MAGE_TO --no-update
composer2 config --no-interaction allow-plugins.dealerdirect/phpcodesniffer-composer-installer true
composer2 config --no-interaction allow-plugins.laminas/laminas-dependency-plugin true
composer2 config --no-interaction allow-plugins.magento/* true
composer2 update --with-all-dependencies --no-interaction
composer2 install --no-interaction --ignore-platform-reqs
# Spoof some changes into our "third party" test module so they appear in the diff
sed -i 's/<script type="text\/x-magento-init">/<script data-cfasync="false" type="text\/x-magento-init">/' vendor/amasty/gdpr-cookie/view/frontend/templates/widget/settings.phtml # issue 130
if [[ "${WITH_HYVA:-1}" == "1" ]]; then
  sed -i 's/data-cookie-settings="before"/data-cookie-settings="after"/' vendor/amasty/module-gdpr-cookie-hyva/view/frontend/templates/widget/settings.phtml # issue 130
  echo "<span/>"  >> vendor/ampersand/upgrade-patch-helper-test-hyva-fallback-theme/theme/Magento_Customer/templates/account/dashboard/info.phtml
  echo "<span/>"  >> vendor/ampersand/upgrade-patch-helper-test-hyva-theme-stub/theme/Magento_Checkout/templates/cart/form.phtml
fi
echo "<span/>"  >> vendor/ampersand/upgrade-patch-helper-test-module/src/module/view/frontend/templates/checkout/something.phtml
echo "<span/>"  >> vendor/ampersand/upgrade-patch-helper-test-module/src/theme/Magento_Checkout/templates/cart/form.phtml # ensure that third party theme modifications show as expected
# Remove a whole module and two view files in a module that stays installed.
rm -r vendor/ampersand/upgrade-patch-helper-test-module/src/removed
rm vendor/ampersand/upgrade-patch-helper-test-module/src/module/view/frontend/templates/orphan.phtml
rm vendor/ampersand/upgrade-patch-helper-test-module/src/module/view/frontend/web/js/orphan.js
rm vendor/ampersand/upgrade-patch-helper-test-module/src/module/Model/ToPreferenceAndDelete.php
rm vendor/ampersand/upgrade-patch-helper-test-module/src/module/Model/ToPreferenceAndExtendAndDelete.php
echo '//not-meaningful'  >> vendor/ampersand/upgrade-patch-helper-test-module/src/module/Model/ToPreferenceAndIgnore.php
echo '//not-meaningful'  >> vendor/ampersand/upgrade-patch-helper-test-module/src/module/Model/ToPluginAndIgnore.php
cp vendor/ampersand/upgrade-patch-helper-test-module/src/module/Model/InheritedPluginTarget.php.after vendor/ampersand/upgrade-patch-helper-test-module/src/module/Model/InheritedPluginTarget.php
cp vendor/ampersand/upgrade-patch-helper-test-module/src/module/Model/PluginChild.php.after vendor/ampersand/upgrade-patch-helper-test-module/src/module/Model/PluginChild.php
if [[ "$ID" == "m24nodb" ]]; then
  module=vendor/ampersand/upgrade-patch-helper-test-module/src/module
  # PluginChild becomes final and also drops its original parent in this suite.
  sed -i 's/ extends PluginParent//' "$module/Model/PluginChild.php"
  cp "$module/Api/ExampleThreeInterface.php.after" "$module/Api/ExampleThreeInterface.php"
  cp "$module/Model/ExampleTwo.php.after" "$module/Model/ExampleTwo.php"
  cp "$module/Model/ExampleThree.php.after" "$module/Model/ExampleThree.php"
  cp "$module/etc/frontend/di.after.xml" "$module/etc/frontend/di.xml"
  cp "$module/etc/adminhtml/di.after.xml" "$module/etc/adminhtml/di.xml"
  sed -i '/<\/config>/i\    <virtualType name="primaryGreeting" type="Ampersand\\TestVendor\\Model\\ExampleTwo" />' app/etc/di.xml
  sed -i '/<\/config>/i\    <virtualType name="primaryPaymentIframe" type="Ampersand\\TestVendor\\Plugin\\PaymentIframe" />' app/etc/di.xml
fi
echo '$b=1;'  >> vendor/ampersand/upgrade-patch-helper-test-module/src/module/Model/SomeClass.php
echo '$b=1;'  >> vendor/ampersand/upgrade-patch-helper-test-module/src/module/Api/ExampleInterface.php
echo '$b=1;'  >> vendor/ampersand/upgrade-patch-helper-test-module/src/module/Api/ExampleTwoInterface.php
echo '$b=1;'  >> vendor/ampersand/upgrade-patch-helper-test-module/src/module/Setup/Patch/Schema/SomeSchemaChanges.php
echo '$b=1;'  >> vendor/ampersand/upgrade-patch-helper-test-module/src/module/Setup/Patch/Data/SomeDataChanges.php
echo '//not-meaningful'  >> vendor/ampersand/upgrade-patch-helper-test-module/src/module/Setup/Patch/Schema/SomeSchemaNonChanges.php
echo '//not-meaningful'  >> vendor/ampersand/upgrade-patch-helper-test-module/src/module/Setup/Patch/Data/SomeDataNonChanges.php
echo '$b=1;'  >> vendor/ampersand/upgrade-patch-helper-test-module/src/module/Setup/InstallSchema.php
cp vendor/ampersand/upgrade-patch-helper-test-module/src/module/etc/db_schema.after.xml vendor/ampersand/upgrade-patch-helper-test-module/src/module/etc/db_schema.xml
cp vendor/ampersand/upgrade-patch-helper-test-module/src/module/etc/webapi.after.xml vendor/ampersand/upgrade-patch-helper-test-module/src/module/etc/webapi.xml
sed -i '0,/<route url="\/V1\/store\/storeViews" method="GET">/s//<route url="\/V1\/store\/storeViews" method="GET" secure="true">/' vendor/magento/module-store/etc/webapi.xml
cp vendor/ampersand/upgrade-patch-helper-test-module/src/module/etc/schema.after.graphqls vendor/ampersand/upgrade-patch-helper-test-module/src/module/etc/schema.graphqls
cp vendor/ampersand/upgrade-patch-helper-test-module/src/module/etc/indexer.after.xml vendor/ampersand/upgrade-patch-helper-test-module/src/module/etc/indexer.xml
cp vendor/ampersand/upgrade-patch-helper-test-module/src/module/etc/queue_consumer.after.xml vendor/ampersand/upgrade-patch-helper-test-module/src/module/etc/queue_consumer.xml
sed -i '0,/storeConfig : StoreConfig /s//storeConfig : StoreConfig! /' vendor/magento/module-store-graph-ql/etc/schema.graphqls
cat >> vendor/magento/module-store-graph-ql/etc/schema.graphqls <<'GRAPHQL'

extend type CustomerToken {
    upgradeHelperExtensionTarget: String
}
GRAPHQL
sed -i '0,/): CustomerToken @resolver/s//): CustomerToken! @resolver/' vendor/magento/module-customer-graph-ql/etc/schema.graphqls
if [[ "${WITH_HYVA:-1}" == "1" ]]; then
  cp vendor/hyva-themes/upgrade-patch-helper-test-cms/src/module/etc/hyva_cms/components.after.json vendor/hyva-themes/upgrade-patch-helper-test-cms/src/module/etc/hyva_cms/components.json
  cp vendor/hyva-themes/upgrade-patch-helper-test-cms/src/module/etc/hyva_cms/content-fields.after.json vendor/hyva-themes/upgrade-patch-helper-test-cms/src/module/etc/hyva_cms/content-fields.json
fi
rm vendor/ampersand/upgrade-patch-helper-test-module-to-be-removed/src/module/etc/db_schema.xml
cp vendor/ampersand/upgrade-patch-helper-test-module/src/module/etc/adminhtml/system/functional.after.xml vendor/ampersand/upgrade-patch-helper-test-module/src/module/etc/adminhtml/system/functional.xml

if [[ "$MAGE_TO" == 2.4* ]]; then
  sed -i 's|https://before.functional-csp.example|https://after.functional-csp.example|' vendor/ampersand/upgrade-patch-helper-test-module/src/module/etc/csp_whitelist.xml
  cp vendor/ampersand/upgrade-patch-helper-test-module/src/module/etc/adminhtml/csp_whitelist.after.xml vendor/ampersand/upgrade-patch-helper-test-module/src/module/etc/adminhtml/csp_whitelist.xml
  cp vendor/ampersand/upgrade-patch-helper-test-module/src/theme/etc/csp_whitelist.after.xml vendor/ampersand/upgrade-patch-helper-test-module/src/theme/etc/csp_whitelist.xml
fi

if [[ "$MAGE_TO" == 2.3* ]]; then
  echo "<span/>"  >> vendor/magento/module-bundle/view/frontend/templates/js/components.phtml
fi

# Ensure all test cases that were in the 2.2 series tests are represented in others
echo "//some change"  >> vendor/magento/module-sales/Block/Adminhtml/Order/Create/Form.php
echo "<!-- --><p>some change</p>"  >> vendor/magento/module-ui/view/base/web/templates/block-loader.html

# Redundant override
echo " "  >> vendor/ampersand/upgrade-patch-helper-test-module/src/theme/Magento_Ui/web/templates/redundant.html
echo " "  >> vendor/ampersand/upgrade-patch-helper-test-module/src/module/view/frontend/email/redundant.html
echo " "  >> vendor/ampersand/upgrade-patch-helper-test-module/src/theme/Magento_Checkout/web/js/redundant.js
if [[ "${WITH_HYVA:-1}" == "1" ]]; then
  echo " "  >> vendor/ampersand/upgrade-patch-helper-test-hyva-theme-stub/theme/Magento_Checkout/templates/cart/redundant.phtml
fi

# Ignored change
echo "<!-- -->"  >> vendor/ampersand/upgrade-patch-helper-test-module/src/theme/Magento_Ui/web/templates/ignore.html
echo "<!-- -->"  >> vendor/ampersand/upgrade-patch-helper-test-module/src/module/view/frontend/email/ignore.html
echo "/* some comment */"  >> vendor/ampersand/upgrade-patch-helper-test-module/src/theme/Magento_Checkout/web/js/ignore.js
if [[ "${WITH_HYVA:-1}" == "1" ]]; then
  echo "<!-- -->"  >> vendor/ampersand/upgrade-patch-helper-test-hyva-theme-stub/theme/Magento_Checkout/templates/cart/ignored.phtml
fi

echo "#"  >> vendor/magento/module-customer/view/frontend/web/js/model/authentication-popup.js

# Ensure change in catalog default.xml layout
echo "<!-- -->" >> vendor/magento/module-catalog/view/frontend/layout/default.xml
# Keep this ignored-layout fixture comment-only for the alpha1 no-DB scenarios.
# Its real upgrade adds an ifconfig attribute; use the frozen layout on the
# upgraded side so that change does not replace the intended IGNR coverage.
if [[ "$MAGE_TO" == "2.4.10-alpha1" && "$NODB" == "1" ]]; then
  cp vendor_orig/magento/module-catalog/view/frontend/layout/catalog_category_view_type_default.xml vendor/magento/module-catalog/view/frontend/layout/catalog_category_view_type_default.xml
fi
echo "<!-- -->" >> vendor/magento/module-catalog/view/frontend/layout/catalog_category_view_type_default.xml
echo "<!-- -->" >> vendor/magento/module-rss/view/frontend/layout/default.xml

# Install test module and theme
echo "Installing test module"
cd -
cp -r TestModule/app/code ./instances/magento$ID/app/
cp -r TestModule/app/design/frontend/Ampersand ./instances/magento$ID/app/design/frontend/
if [[ "${WITH_HYVA:-1}" == "1" ]]; then
  cp -r TestModule/app/design/frontend/Vendor ./instances/magento$ID/app/design/frontend/
fi
if [[ "$ID" == "m24nodb" ]]; then
  cp -R TestAudit/app TestAudit/packages "./instances/magento$ID/"
  ln -s ../../../packages/audit-source "./instances/magento$ID/app/code/Ampersand/AuditSource"
  ln -s ../../../../packages/audit-parent "./instances/magento$ID/app/design/frontend/Ampersand/audit-parent"
  ln -s ../../../../packages/audit-child "./instances/magento$ID/app/design/frontend/Ampersand/audit-child"
fi
cd -
if [ "$NODB" == "1" ]; then
  php bin/magento module:enable --all
  if [[ "$ID" == "m24nodb" ]]; then
    php bin/magento module:disable Ampersand_AuditDisabled
  fi
fi

if [ "$NODB" == "0" ]; then

  echo "Creating database testmagento$ID"
  mysql -uroot -hmysql57 --port=3306 -e "drop database if exists testmagento$ID;" -vvv
  mysql -uroot -hmysql57 --port=3306 -e "create database testmagento$ID;" -vvv

  SEARCH_ENGINE_VERSION="elasticsearch7"
  SEARCH_ENGINE_HOST="elasticsearch"
  if [[ "$MAGE_TO" == 2.4.8* ]]; then
    SEARCH_ENGINE_VERSION="elasticsearch8"
    SEARCH_ENGINE_HOST="elasticsearch8"
  fi
  if [[ "$MAGE_TO" == 2.4.9* ]]; then
    SEARCH_ENGINE_VERSION="elasticsearch8"
    SEARCH_ENGINE_HOST="elasticsearch8"
  fi

  ES_INSTALL_PARAM=''
  if [[ ! "$MAGE_TO" == 2.3* ]]; then
    if curl "http://$SEARCH_ENGINE_HOST:9200"; then
      ES_INSTALL_PARAM=" --search-engine=$SEARCH_ENGINE_VERSION --elasticsearch-host=$SEARCH_ENGINE_HOST "
    fi
  fi

  echo "Installing magento: $ES_INSTALL_PARAM"
  set -v
  # Install magento
  php -d memory_limit=1024M bin/magento setup:install \
      --admin-firstname=ampersand --admin-lastname=developer --admin-email=example@example.com \
      --admin-user=admin --admin-password=somepass123 \
      --db-name=testmagento$ID --db-user=root --db-host=mysql57:3306 $ES_INSTALL_PARAM \
      --backend-frontname=admin \
      --base-url=https://magento-$ID-develop.localhost/ \
      --language=en_GB --currency=GBP --timezone=Europe/London \
      --use-rewrites=1;

  # Set developer mode
  php bin/magento deploy:mode:set developer

  # See the comment in src/Ampersand/PatchHelper/Helper/Magento2Instance.php
  # This helps replicate a bug in which the tool exits with a 0 and no output
  php bin/magento config:set web/url/redirect_to_base 0

  if [[ "${WITH_HYVA:-1}" == "1" ]]; then
    # Hyva fallback theme configuration
    mysql -uroot -hmysql57 --port=3306 "testmagento$ID" -e "insert into core_config_data(path, value) values ('hyva_theme_fallback/general/enable', '1');";
    mysql -uroot -hmysql57 --port=3306 "testmagento$ID" -e "insert into core_config_data(path, value) values ('hyva_theme_fallback/general/theme_full_path', 'frontend/HyvaFallback/theme');";
  fi

  php bin/magento cache:flush
fi

echo "Generate patch file for analysis"
diff -ur -N vendor_orig/ vendor/ > vendor.patch || true

cd /src/
composer2 install --no-interaction --ignore-platform-reqs
set +e
