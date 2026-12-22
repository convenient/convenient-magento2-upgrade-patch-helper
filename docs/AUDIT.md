# Audit an installed project

Run `audit` on a local Magento project to check for customisations and declarations. It runs the same checks as `analyse` against an empty baseline and prints the report without reading or writing upgrade patches.

```bash
php bin/patch-helper.php audit /path/to/magento2/ --show-info \
  --vendor-namespaces-ignore=Meta,Magefan \
  --ignore-info-paths=vendor/magento/,vendor/adobe/,vendor/adobe-commerce/
```