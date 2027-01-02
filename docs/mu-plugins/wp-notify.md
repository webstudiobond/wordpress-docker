# UNIX Socket Mail Dispatcher

* **Slug:** `notify`
* **Source:** `mu-plugins/sbs-platform/wp-notify.php`
* **Activation:** Enabled by default (or explicitly `WP_ENABLED_MU_PLUGINS=notify`)

## Overview

Dispatches WordPress transactional email over an isolated UNIX domain socket to `go-notifier`:

* In hardened environments, the PHP-FPM container runs with no local mail transfer agent (`sendmail`/`postfix`) and no interactive shell tools.
* Overrides `wp_mail()` by packing email headers (`Content-Type`, `Reply-To`, `Cc`, `Bcc`), recipients (`to`, `cc`, `bcc`), attachments, and MIME bodies into a compact JSON payload.
* Transmits the JSON payload over a local UNIX socket (`/var/run/sockets/notify/notify.sock`) to the asynchronous daemon `go-notifier`.
* Supports `NOTIFY_LOG_LEVEL=debug` in `wordpress.env` to log outbound dispatch metadata (`to`, `cc`, `bcc`, `subject`, `reply_to`, attachment count, delivery outcome) to the PHP-FPM error log, and fires `wp_mail_failed` on delivery errors.
* Eliminates the need for third-party SMTP plugins and prevents database storage of email server credentials.

## Attachment Security

Attachment paths passed to `wp_mail()` are validated with a fail-closed allowlist before reading any file:

* **Default directory:** `<WP_CONTENT_DIR>/uploads`, resolved strictly from the immutable `WP_CONTENT_DIR` constant or the `WORDPRESS_CONTENT_DIR` environment variable (never `wp_options.upload_path` or `upload_dir` filters). This stays immune to database tampering and WP Hide PRO URL rewrites.
* **Default allowed extensions (19):** `pdf`, `doc`, `docx`, `xls`, `xlsx`, `ppt`, `pptx`, `odt`, `ods`, `rtf`, `txt`, `csv`, `jpg`, `jpeg`, `png`, `gif`, `webp`, `avif`, `heic`.
* **Environment overrides (`wordpress.env`):** Both `NOTIFY_ALLOWED_ATTACHMENT_DIRS` and `NOTIFY_ALLOWED_ATTACHMENT_EXTENSIONS` use colon-delimited syntax:
  * Empty or unset: use the secure default.
  * `'none'`: disable all attachments completely.
  * Leading colon (`':/var/www/tmp/exports'` or `':zip:xml'`): append entries to the default list.
  * No leading colon (`'/var/www/html/content/uploads/wpcf7_uploads'` or `'pdf:docx'`): strictly replace the default list (allowing you to narrow defaults).
  * Empty segments from trailing or repeated colons are ignored.
* **Non-overridable hard ceilings:** Even if added via environment variables, the following are always rejected:
  * System prefixes (`/etc/`, `/private/etc/`, `/run/`, `/var/run/`, `/private/var/run/`, `/proc/`, `/sys/`, `/dev/`, `/root/`, `/usr/`, `/var/www/.wp-cli/`).
  * Broad root directories (`/`, `/private`, `/var`, `/private/var`, `/var/www`, `/var/www/html`, `<WP_CONTENT_DIR>`, `/tmp`, `/private/tmp`, `/var/www/tmp`). Dedicated subdirectories such as `/var/www/tmp/exports` are allowed when explicitly listed.
  * Executable, configuration, secret, database, log, and backup extensions (`php*`, `pht*`, `phar`, `inc`, `env`, `ini`, `conf`, `sh`, `bash`, `cgi`, `pl`, `py`, `rb`, `jsp`, `asp`, `aspx`, `key`, `pem`, `crt`, `p12`, `pfx`, `sock`, `sql`, `sqlite*`, `db`, `log`, `bak`, `old`, `orig`, `swp`, `swo`, `htaccess`, `htpasswd`).
  * Symlinks, extensionless files, dotfiles, `*wp-config*`, and `sess_*` filenames.
* **Canonical reads & rejection logging:** Files are verified and read strictly via their resolved `realpath()`. Rejected attachments are logged to the PHP error log at standard (`info`) level (`wp-notify attachment rejected (<reason>): <path>`) while the email message itself continues to be delivered.

## Socket Configuration

The socket location defaults to `/var/run/sockets/notify/notify.sock` and is shared between containers via the Docker volume `sockets_notify`.

Testing socket connectivity from the WordPress container:

```bash
docker compose -f /home/${SITE_USER}/docker-compose.yaml run --rm --no-deps wp-cli eval \
  '$fp = @fsockopen("unix:///var/run/sockets/notify/notify.sock", -1, $errno, $errstr, 2); if ($fp) { echo "Socket connected\n"; fclose($fp); } else { echo "Failed: $errstr ($errno)\n"; }'
```
