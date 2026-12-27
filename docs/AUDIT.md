# Audit an installed project

Run `audit` on a local Magento project to check for customisations and declarations. It scans `vendor/`, registered modules under `app/code/`, registered themes under `app/design/` and `app/etc/db_schema.xml`. It runs the same checks as `analyse` against an empty baseline and prints the report without reading or writing upgrade patches.

```bash
php bin/patch-helper.php audit /path/to/magento2/ --show-info \
  --vendor-namespaces-ignore=Magento,Adobe \
  --ignore-info-paths=vendor/magento/,vendor/adobe/,vendor/adobe-commerce/,vendor/hyva-themes/
```