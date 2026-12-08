# MageSuite_LazyResize

## Overview

- Module: `MageSuite_LazyResize`
- Namespace: `MageSuite\LazyResize`
- Package: `creativestyle/magesuite-lazy-resize`
- GitLab repo: `magesuite/lazy-resize`
- Project: reusable MageSuite module
- Depends on:
  - `Magento_Catalog`: image helper and view asset image it replaces, gallery resource model and read handler it plugs into
  - `MageSuite_Frontend`: sequenced, no class used directly
  - `MageSuite_ImageResize` (composer only, not sequenced): `Service\Image\Resize`, `Model\WatermarkConfiguration`, used for the actual resize, watermark and file storage
  - `Magento_Theme`: design config `MetadataProvider` for watermark offsets and upload dir
  - `symfony/routing`, `symfony/http-foundation`: URL matching/generation and the standalone endpoint
- Admin config: MageSuite tab, section `images`, group `images_optimization`; watermark offsets in Content > Design > Configuration
- ACL: `MageSuite_LazyResize::config_imagesoptimization`, `MageSuite_LazyResize::add_file_size` (REST)
- Config reader: `Helper/Configuration.php`, `Helper/Configuration/DesignConfiguration.php`

## Summary

Replaces Magento's product image resizing with on-demand ("lazy") resizing: product image URLs encode type, size, flags, optimisation level, watermark and file size plus a signed token under `/media/catalog/product/thumbnail/...`, and the first request for such a URL is served by the standalone `pub/resize.php`, which validates the token, resizes (and optionally watermarks) the original through MageSuite_ImageResize, saves the file under that path and returns it. It stores original file sizes in `catalog_product_entity_media_gallery.file_size` so URLs change when an image is replaced, exposes a REST endpoint for an external image optimisation worker to update those sizes, adds watermark offsets to the design configuration and shows resized images in the admin product gallery.

## Features

### 1. Lazy image URLs

- Entry: preferences in `etc/di.xml` (global): `Magento\Catalog\Helper\Image` → `Helper/Image.php`, `Magento\Catalog\Model\View\Asset\Image` → `Model/Catalog/View/Asset/Image.php`; URL building in `Service/ImageUrlHandler.php`, token in `Service/TokenGenerator.php`
- Config: `images/images_optimization/enable_optimization` (default `0`, read at default scope), `dev/images_optimization/images_optimization_level` (default `0`, read at website scope, no admin field)
- Logic:
  - four Symfony routes: with/without file size, with/without watermark (`w-<watermark>` segment); URLs are always generated with file size
  - token = `sha3-224` of secret + `sha1(type)` + file size + width + height + 3 flags + watermark string + image file + optimisation level
  - `Helper\Image::applyScheduledActions()` is a no-op: nothing is resized while rendering a page; missing/`no_selection` image returns the configured or default placeholder
  - `Asset\Image` caches generated URLs statically by attribute hash
- Gotchas:
  - any change to the token formula or URL parts changes every image URL in all shops: the image optimisation worker re-processes the whole catalogue and old resized files stay on disk (HAAR-5326 was about validating exactly this)
  - `ImageUrlHandler` sets `$_FILES = []` in its constructor (needed for tests with uploads)
  - `Helper/Image.php::getWatermarkConfiguration()` sets the Y offset from `getWatermarkOffsetX()` (Asset\Image takes both offsets correctly from the params builder)

### 2. Resize endpoint `pub/resize.php`

- Entry: `pub/resize.php` (no Magento bootstrap; classes created with `new`), `Controller/Resize.php`, `Service/ImageProcessor.php`; `Setup/Recurring.php` copies the file to `<root>/pub/resize.php` on every `setup:upgrade` when `pub` is writable
- Logic:
  - 404 when the URL does not match a route or the token does not match
  - on success the image is saved at the requested path below `media/` (so the web server serves it directly next time) and returned
  - missing original or Imagick error redirects to `/media/placeholders/<type>.png`
- Gotchas:
  - routing requests for missing `/media/catalog/product/thumbnail/...` files to `pub/resize.php` is web server configuration, not part of this package
  - runs without Magento: no DI, plugins, config or logging; the secret is read by including `app/etc/env.php`

### 3. Token secret (MGS-5679)

- Entry: `Service/Resize/TokenSecretProvider.php` (preference for `Api/TokenSecretProviderInterface`), data patches `Setup/Patch/Data/GenerateTokenSecret.php` → `MoveTokenFromDbToEnvConfiguration.php`
- Config: `app/etc/env.php` `lazy_resize/secret` (see README); legacy `dev/lazy_resize/token_secret` is removed from `core_config_data` by the patch
- Logic:
  - patches generate a random secret into `core_config_data`, then move it to `env.php` unless `env.php` already has one
  - missing secret throws `LocalizedException`
- Gotchas:
  - in CLI the provider first reads `var/global/lazy_resize_secret`; only the integration test helper writes that file (`Test/Integration/TokenSecretHelper.php`, fixed test secret). If tests ran on an environment, CLI-generated URLs (cron, feeds, consumers) there use the test secret while `resize.php` uses `env.php`, and those images return 404
  - `etc/events.xml` (global) registers the test observer `Test\Integration\Observer\RegenerateSecret` on `core_app_init_current_store_after`, which only the integration test framework dispatches

### 4. Image file sizes

- Entry: plugins in `etc/di.xml` (global) on `Magento\Catalog\Model\ResourceModel\Product\Gallery`: `AddFileSizeColumnToSqlQuery` (`afterCreateBatchBaseSelect`, 10), `AddFileSizeForUploadedImage` (`beforeInsertGallery`, `beforeSaveDataRow`, 20); `GatherFileSizesFromMediaEntries` on `Product\Gallery\ReadHandler::addMediaDataToProduct` (10); `AddImageFileSizeToRepository` on `Product::getMediaGalleryImages` (frontend `etc/frontend/di.xml`, 10); observer `Observer/RegisterImageFileSize.php` on `google_structured_data_product_image_url_before` (MGS-5842)
- DB: `catalog_product_entity_media_gallery.file_size` (int, default 0) and a btree index on `value`
- Logic:
  - sizes are taken from disk when a gallery row is saved, and collected in `Model/FileSizeRepository.php` (in-process cache) when galleries load, so URL generation needs no extra query
  - unknown paths fall back to one query on `value`
- Gotchas:
  - the file size is part of the URL and token: replacing an image file under the same name changes its URLs only once `file_size` is updated
  - `MageSuite_GoogleStructuredData` dispatches the event with `file` / `file_size` before building structured data image URLs through `Asset\Image`

### 5. REST endpoint for the image optimisation worker

- Entry: `etc/webapi.xml` `POST /V1/images/file_size` → `Api/FileSizeRepositoryInterface::save()` (`Model/FileSizeRepository.php`)
- ACL: `MageSuite_LazyResize::add_file_size`
- Logic:
  - one `UPDATE ... CASE value` for all posted paths (prefixed with `/`), then `Model/Cache/ClearCacheForProductsWithUpdatedImages.php` cleans `cat_p_<id>` tags in batches of 500
- Gotchas:
  - any exception is swallowed (rollback, no log), and the posted array is returned as if saved
  - the cache cleaner reads `entity_id` from `catalog_product_entity_media_gallery_value_to_entity`; on Adobe Commerce that column is `row_id`, so the query fails there and is silently swallowed

### 6. Watermark offsets (KRA-1736, KRA-1806)

- Entry: `etc/di.xml` `MetadataProvider` metadata + `view/adminhtml/ui_component/design_config_form.xml` (fields under Other Settings > Product Image Watermarks); `Plugin/Magento/Catalog/Model/Product/Image/ParamsBuilder/AddWatermarkOffsetParams.php` (`afterBuild`, 10); `Service/WatermarkBuilder.php`
- Config: `design/watermark/watermark_{image,thumbnail,small_image}_imageOffset{X,Y}`, store scope
- Logic:
  - watermark file is resolved from the design config upload dir; a missing file gives an invalid configuration and the URL has no watermark segment
- Gotchas:
  - the watermark (with its file size) is part of the token, so changing a watermark setting changes all image URLs of that type

### 7. Resized images in the admin gallery (RK-1331)

- Why: lets the image import drop its image-cloning step, since the admin shows the same thumbnail URLs the worker optimises
- Entry: `Plugin/Catalog/Block/Adminhtml/Product/Helper/Form/Gallery/Content/ReplaceOriginalUrlsWithResizedVersions.php` (`afterGetImagesJson`, `etc/adminhtml/di.xml`, 50); mixin `view/adminhtml/web/js/product-gallery-ext.js` on `Magento_Catalog/js/product-gallery`
- Logic:
  - image URLs use `product_page_image_large` (1000x1000 in `etc/view.xml`); original dimensions are read from the file and shown instead of the resized ones
  - non-image media (video, RK-1619) are skipped
- Gotchas:
  - `etc/view.xml` defining `product_page_image_large` is also needed by the sitemap

## Known inaccuracies

- `etc/events.xml` registers a class from `Test/Integration` in the production configuration
- `etc/adminhtml/system.xml` still declares the hidden field `dev/lazy_resize/token_secret`, which is no longer read
- `etc/module.xml` does not sequence `MageSuite_ImageResize`, `Magento_Theme` or `Magento_Webapi`
- `etc/changelog.xml` ends at v4.0.14 (2024) and mixes `4.0.6` and `v4.0.7` versions; RK-164 (autosuggest data) is cited for the URL boolean-to-int fix

## Tests

- Unit (`Test/Unit/`): resize controller (404, placeholder, save, output), asset image paths, image processor (resize, transparency), token generator
- Integration (`Test/Integration/`): URL generation and parsing incl. watermark and file size, image helper (optimisation level, placeholders, `index.php` URLs), asset image, structured data file size observer
- `vendor/bin/phing tests:integration -Dfolder=vendor/creativestyle/magesuite-lazy-resize/Test/` (run as in `mgs-cli`)
- Not covered: REST file size save and cache cleaning, admin gallery plugin, watermark Y offset in the image helper
