# BaseBase — Multivendor Shop with Dropshipping
Site: https://www.basebase.ru

## Connection map
GitHub (gsmhero/basebase, `main`) → Actions `deploy.yml` → SSH rsync (or FTP via manual run) → `DEPLOY_PATH` on host.
Secrets are rendered into `.env` at deploy time; the app reads them in `src/bootstrap.php`.
`/health.php` returns JSON with DB and SMTP reachability.

Secrets: DB_HOST DB_NAME DB_USER DB_PASS · FTP_HOST FTP_USER FTP_PASS FTP_PATH · SSH_HOST SSH_PORT SSH_USER SSH_PASS · DEPLOY_PATH SITE_URL · SMTP_HOST SMTP_PORT SMTP_USER SMTP_PASS SMTP_FROM

## Setup
1. Import `database/schema.sql` into the DB once (phpMyAdmin).
2. Point the web root of basebase.ru at `DEPLOY_PATH/public` (otherwise the health check falls back to `/public/health.php`).
3. Push to `main` to deploy.

## Product import (cabinet → My products → Import)
Sellers upload an `.xlsx` / `.csv` export (OZON, Wildberries, Yandex Market or any table), map the columns in the Fields Converter, check the preview and import. Products are matched by SKU (Article), so re-importing updates instead of duplicating. Mappings can be saved as templates per seller (`import_templates`).
Code: `src/import/` (`SheetReader` dependency-free xlsx/csv reader, `ImportKit` shared header detection / mapping / templates, `catalog.php` field rules, `BbImport` validation + DB writes), page `src/pages/cabinet/import.php`. Working files live in `storage/import/` (removed after 2 days). Tests: `php tests/import-test.php`.

## Site pages: How to, About us, FAQ and legal pages (administrator → Site pages)
The administrator writes the How-to guides (`/howto`) and the About us page (`/about`), both linked in the footer. Each text has a Russian and an English version; an empty one falls back to the other. The text editor sets size and style (headings, bold, italic, underline, strikethrough, lists); only those tags are kept (`content_sanitize()`).
The names of the How to and About us pages (footer, breadcrumbs, heading) can be changed; own FAQ items are listed after the standard ones.
Disclaimer, Privacy policy and Cookies (`/disclaimer`, `/privacy`, `/cookies`) show the standard texts of `src/content_defaults.php` until edited; update those when data collection or cookies change.
Code: `src/content.php`, `src/pages/admin/content.php`, table `content_pages`. Test: `php tests/content-test.php`.

## Digital products and license keys (cabinet → Digital Products)
Software is sold as a link (`https://`, no uploads) plus a license key. Keys are generated at sale, or imported by the seller (the product is out of stock when they run out).
A **real key is released only when the administrator confirms the payment** (order page → *Confirm payment and send keys*). A test payment gives a `TEST-` key, which a release build of the seller's program must refuse. A refund or a returned item cancels the key.
A key is a **one-time payment** or a **subscription** (month / year, `license_term`). Renewing pays one more period for the same key at `/renew/{product}?key=…` (linked from the license, the order page, the email and the product page); nothing is charged automatically. An expired key gets `403 expired` with `renew_url`, and the signed license carries `expires_at`.
Activation API (public): `POST /api/v1/license/activate` with `{"product_id", "key", "device_id"}` returns `{"license", "signature", "test"}` (both base64; RSA SHA-256, one key pair per product). Sellers copy ready instructions for their AI coder from the product page.
The private signing keys are in the `product_signing` table: keep database backups private.
Code: `src/digital.php`, `src/pages/cabinet/digital.php`. Test: `php tests/digital-test.php`.

## Temporary: testing mode "Shipped counts as Delivered"
For testing money movement between wallets. Switch: Users manager (administrator) → *Testing mode*; stored as `settings.test_shipped_as_delivered` (`1` = on, anything else or missing = off, the default).
While on, moving an item to Shipped credits the wallets like Delivered, paid or not. Items already Shipped are not credited. Credits made this way have notes starting with `[test]` and stay after switching off.
Code: `src/finance.php` (marked TEMPORARY), the card in `src/pages/admin/users.php`. Test: `php tests/shipped-as-delivered-test.php`.
