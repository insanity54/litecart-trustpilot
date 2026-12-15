# LiteCart 2.x — Trustpilot Integration

A job module for LiteCart 2.x with two features:

1. **Review request emails** — 3 days (configurable) after an order is marked
   as delivered, the buyer receives an email asking them to review the store
   on Trustpilot.
2. **Homepage reviews box** — displays *n* random Trustpilot reviews on the
   homepage. Only reviews meeting a configurable star-rating threshold are
   eligible (default: 3★ and up). Reviews are synced from the Trustpilot API
   by the job module and cached in the database.

## Requirements

- LiteCart 2.x (tested against the 2.4 codebase)
- MySQL/MariaDB (tables are created on install)
- A system cron hitting LiteCart's `push_jobs` URL every 5 minutes
  (required for any LiteCart job module)
- A Trustpilot business account — for the homepage box you also need your
  **Business Unit ID** and an **API key**
  (Trustpilot Business → Settings → API / Developers)

## Installation

### 1. Copy the files

Copy the contents of this package's `public_html/` folder into your LiteCart
installation root, keeping the folder structure:

```
public_html/
├── includes/
│   ├── modules/jobs/job_trustpilot.inc.php
│   ├── boxes/box_trustpilot_reviews.inc.php
│   └── templates/default.catalog/views/box_trustpilot_reviews.inc.php
└── vmods/
    └── trustpilot_reviews_box.xml
```

Existing files are not overwritten (all file names are new), except that the
vmod modifies the default homepage template at runtime.

### 2. Install & configure the module

Go to **Admin → Modules → Job Modules → Trustpilot Integration** and click
**Install**. Then configure:

| Setting | Description |
|---|---|
| Status | Enable/disable the whole module |
| Review Request Emails | Enable/disable the emails |
| **Trustpilot URL** | Full URL of your Trustpilot review page, e.g. `https://www.trustpilot.com/review/example.com`. Emails are only sent when this is set and valid. |
| Email Delay (Days) | Days after delivery before the email is sent (default `3`) |
| Homepage Reviews Box | Enable/disable the homepage box |
| Number of Reviews | How many random reviews to show (default `3`) |
| **Minimum Star Rating** | Only reviews with at least this many stars are eligible (default `3`) |
| Trustpilot Business Unit ID | Used to sync reviews via the Trustpilot API |
| Trustpilot API Key | Used to sync reviews via the Trustpilot API |
| Priority | Job execution order (LiteCart convention) |

### 3. Set up the cron job

In **Admin → Modules → Job Modules**, click the **Cron Job** button and add
the suggested line to your server crontab:

```
*/5 * * * * curl --silent https://yourstore.com/push_jobs &>/dev/null
```

(Replace the domain with your store's. LiteCart shows the exact URL for
your installation in the prompt.)

### 4. Homepage box placement

The included vmod (`public_html/vmods/trustpilot_reviews_box.xml`)
automatically inserts the reviews box into the **default** homepage template,
right after the "Latest Products" box.

If you use a **custom template**, add this line to your homepage template
(`includes/templates/<your_template>/pages/index.inc.php`) wherever you want
the box to appear:

```php
<?php include vmod::check(FS_DIR_APP . 'includes/boxes/box_trustpilot_reviews.inc.php'); ?>
```

### 5. First review sync

After entering your Business Unit ID and API key, open
**Admin → Modules → Job Modules → Trustpilot Integration → Run Now** once to
sync reviews immediately. Afterwards the job syncs automatically (at most
once per hour). The box stays hidden until at least one review meets the
star threshold.

## How it works

### Review request emails

LiteCart orders have no "date delivered" column, so the job tracks delivery
in its own table (`lc_trustpilot_requests`):

- When the job first sees an order in a **delivered** order status
  (`order_statuses.state = 'delivered'`), it records the delivery date.
- Once the configured delay (default 3 days) has passed, and the order is
  *still* in a delivered status with a customer email address, the job sends
  the review request email (plain-text + HTML, in the buyer's language) and
  marks it as sent. Failed sends are retried on the next run.
- If an order leaves the delivered status before the email is sent, its
  tracking row is removed — if it is delivered again later, the delay starts
  over.
- To avoid emailing buyers of long-delivered orders when the module is
  first installed, only orders whose last update is within the past 30 days
  start being tracked.

One email is sent per order. The email subject/body are translatable via
**Admin → Translations** (search for `job_trustpilot:`) and support the
placeholders `%store_name`, `%firstname`, `%lastname`, `%order_id` and
`%trustpilot_url`.

### Homepage reviews

- The job fetches reviews from the Trustpilot API
  (`/v1/private/business-units/{id}/reviews`, up to 5 pages / 500 reviews),
  upserts them into `lc_trustpilot_reviews`, and prunes reviews that the API
  no longer returns. If the API is unreachable, previously synced reviews
  are kept.
- The box picks *n* random reviews with `stars >= minimum rating` and
  renders them via cached HTML (15 min), so page loads never call the API.

## Uninstalling

**Admin → Modules → Job Modules → Trustpilot Integration → Uninstall**
removes the module's settings and drops both database tables
(`lc_trustpilot_requests`, `lc_trustpilot_reviews`). Also delete the copied
files and the vmod XML if you no longer want them.

## Notes & limitations

- Delivery is detected via the order status whose **state** is `delivered`
  (the default LiteCart "Delivered" status). If you use a custom delivered
  status, make sure its state is also `delivered`.
- The delivery timestamp is when the job first observes the delivered state
  (within ~5 minutes, given the cron schedule) — precise enough for a
  multi-day delay.
- The Trustpilot link in emails points to the URL you configure; Trustpilot
  also offers per-invitation links via its own email system if you prefer
  verified invitations.
- Review text/dates are rendered as synced; the box shows the most recent
  500 reviews returned by the API.

## Files

| File | Purpose |
|---|---|
| `includes/modules/jobs/job_trustpilot.inc.php` | Job module: emails + API sync, settings, install/uninstall |
| `includes/boxes/box_trustpilot_reviews.inc.php` | Homepage box logic |
| `includes/templates/default.catalog/views/box_trustpilot_reviews.inc.php` | Box template |
| `vmods/trustpilot_reviews_box.xml` | Injects the box into the default homepage |

## Releases

Releases are automated with Husky hooks (run `npm install` once per clone
to activate them; `gh` must also be installed and authenticated):

- `.husky/pre-commit` bumps the semver version in the module source, the
  vmod XML and `package.json` on every commit (patch by default). Use
  `RELEASE_MINOR=1 git commit ...` or `RELEASE_MAJOR=1 git commit ...` for a
  minor/major bump, or `HUSKY_SKIP_RELEASE=1 git commit ...` to commit
  without bumping.
- `.husky/pre-push` tags HEAD (`vX.Y.Z`) and creates the GitHub release via
  `gh release create` on every push, provided the version is ahead of the
  latest tag.

## Development

`tests/` contains a smoke-test harness (stubbed LiteCart classes + real
MariaDB + a local TLS stub for the Trustpilot API). Run it with Docker:

```bash
docker network create lc-test
docker run -d --name lc-mariadb --network lc-test \
  -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=litecart_test mariadb:11
docker run --rm --network lc-test --add-host api.trustpilot.com:127.0.0.1 \
  -v "$PWD:/work" -e TP_DB_HOST=lc-mariadb php:8.2-cli bash /work/tests/run-tests.sh
```

CI runs the same suite nightly (PHP 8.1–8.4 × MariaDB 11) via
`.github/workflows/nightly.yml`.

