# MassINC Hiring Portal — Developer Onboarding Guide

Welcome to the MassINC Hiring Portal plugin repository! This guide contains setup instructions, code architecture overview, engineering task assignments, and our Git workflow.

Deploying to the live site? See [docs/deployment.md](docs/deployment.md).

---

## 1. Environment Setup (`wp-env`)

All database migrations, REST API endpoints, and Gutenberg block assets run inside isolated local Docker containers managed by `@wordpress/env`.

### System Prerequisites
Ensure you have the following installed on your machine before beginning:
* **Node.js:** v18+ and `npm`
* **Docker Engine & Docker Desktop:** Installed and actively running
* **Git**
* **Local WordPress Environment:** Managed automatically via `@wordpress/env` (Docker)

---

### Quickstart Setup

1. **Clone & Checkout Main:**
   ```bash
   git clone git@github.com:bakp22/massinc-hiring-portal.git
   cd massinc-hiring-portal
   git checkout main
   git pull origin main
   ```

2. **Install Dependencies & Build Assets:**
   ```bash
   npm install
   npm run build
   ```

3. **Launch Local WordPress Instance:**
   ```bash
   npx @wordpress/env start
   ```
   * **Site Front-End:** `http://localhost:8888`
   * **WP Admin:** `http://localhost:8888/wp-admin` *(Username: `admin`, Password: `password`)*
   * **Database Access:** Port `3306` via `wp-env`

4. **Useful Environment Commands:**
   | Action | Command |
   | :--- | :--- |
   | **Start Instance** | `npx @wordpress/env start` |
   | **Stop Instance** | `npx @wordpress/env stop` |
   | **Hard Reset DB** | `npx @wordpress/env clean --all` |
   | **Run WP-CLI** | `npx @wordpress/env cli <command>` |
   | **Query MySQL DB** | `npx @wordpress/env cli db query "SHOW TABLES LIKE 'wp_massinc%';" ` |
   | **Watch Block Build** | `npm run start` |

5. **Run the Tests** (the environment must be started first):
   | Action | Command |
   | :--- | :--- |
   | **Everything** | `npm test` |
   | **Backend (PHPUnit: API, database, roles, login)** | `npm run test:php` |
   | **Email notifications (mocked, no WordPress)** | `npm run test:notifications` |
   | **One test class** | `npm run test:php -- --filter Test_Ratings_Notes_API` |
   | **One test method** | `npm run test:php -- --filter test_first_rating_is_saved` |

   Tests run in a separate WordPress site with its own database (port `8889`), so they never touch the data on your dev site. They never send real email: `tests/bootstrap.php` fakes the Resend API and Cloudflare Turnstile and blocks any other outside request. It also lifts the rate limit and keeps Turnstile off, except in `tests/test-bot-protection.php`.

---

## 2. Code Architecture Overview

```text
massinc-hiring-portal/
├── docs/                   # DB schema specs & architecture notes
├── inc/
│   ├── database.php        # Custom table creation & migration hooks (Engineer 1)
│   ├── api.php             # REST API routes & controllers (Engineer 2)
│   ├── BotProtection.php   # Honeypot, rate limit & Turnstile for the application form
│   └── Models/             # $wpdb database query models (Engineer 1)
└── src/
    ├── application-form/   # Candidate application form block (Engineer 2)
    └── job-list/           # Dynamic job listings block (Engineer 2)
```

---

## 3. Bot Protection (Application Form)

The public form (`POST /massinc/v1/applications`) runs three checks, in this order, before anything is saved or emailed. The code is in `inc/BotProtection.php`.

1. **Honeypot.** A hidden field (`minc_contact_pref`, a name browser autofill and password managers don't recognize) that people never see. If it is filled in, the bot gets a normal-looking success reply, but nothing is saved and no email is sent. Each hit writes one line to the PHP error log with the time and the email address entered (never the IP), so staff can find a real person who got caught by mistake: search the log for `reason=honeypot`. Always on.
2. **Rate limit.** At most **20 attempts per IP address per hour**. Every attempt counts, including rejected ones. The 21st gets HTTP 429 and the form shows "Please wait N minutes and try again." Always on. To change it, use the `massinc_application_rate_limit` filter (the number of attempts; `0` turns the limit off) and the `massinc_application_rate_window` filter (seconds).
3. **Cloudflare Turnstile.** An "are you human?" check, usually invisible. It is **off until both keys are set**.

### Turning Turnstile on

Set both keys as environment variables (or in `.env`), or as PHP constants, the same way as `RESEND_API_KEY`:

```
MASSINC_TURNSTILE_SITE_KEY=...
MASSINC_TURNSTILE_SECRET_KEY=...
```

Get real keys from the Cloudflare dashboard (**Turnstile → Add widget**, then add your site's domain). For local testing, use Cloudflare's test keys:

| Key | Value | Behavior |
| :--- | :--- | :--- |
| Site key | `1x00000000000000000000AA` | Widget always passes |
| Secret key | `1x0000000000000000000000000000000AA` | Server check always passes |
| Secret key | `2x0000000000000000000000000000000AA` | Server check always fails |

With `wp-env`, put them under `"config"` in your `.wp-env.override.json`, then run `npx @wordpress/env start --update`:

```json
{
  "config": {
    "MASSINC_TURNSTILE_SITE_KEY": "1x00000000000000000000AA",
    "MASSINC_TURNSTILE_SECRET_KEY": "1x0000000000000000000000000000000AA"
  }
}
```

If only one key is set, Turnstile stays off and a warning goes to the PHP error log. If Cloudflare can't be reached, submissions are refused (HTTP 503) rather than let through.

### Behind a proxy or CDN

The rate limit uses `REMOTE_ADDR`, the address that actually connected to the server. Behind a proxy or CDN, that is the proxy's address, so every visitor would share one limit. In that case, name the header your proxy sets, but **only if all traffic really goes through that proxy**. Otherwise anyone can send the header and pick their own IP. For Cloudflare:

```php
define('MASSINC_TRUSTED_IP_HEADER', 'HTTP_CF_CONNECTING_IP');
```

(The `massinc_trusted_ip_header` filter does the same.) `X-Forwarded-For` is never trusted unless you name it here.

---


## 4. Git Workflow & PR Submission

### Step 1: Update Main & Create a Feature Branch
Create a separate feature branch for **each** individual task or feature you work on, branching directly off the latest `main`:

```bash
# Ensure local main is up to date
git checkout main
git pull origin main

# Create and switch to a dedicated branch for your specific feature
git checkout -b feature/your-feature-name
```

### Step 2: Code & Security Standards
1. **SQL Injection Security:** Wrap all raw queries with `$wpdb->prepare()`.
2. **Input Sanitization:** Process request inputs through `sanitize_text_field()`, `sanitize_email()`, or `absint()`.
3. **Output Escaping:** Escape PHP values rendered in templates using `esc_html()`, `esc_attr()`, or `esc_url()`.

### Step 3: Commit & Push
If you modify block assets inside `src/`, compile build files before staging:

```bash
npm run build
git add .
git commit -m "feat: description of implemented feature"
git push -u origin feature/your-feature-name
```

### Step 4: Submit Pull Request to Main
1. Go to the repository on GitHub.
2. Open a Pull Request setting **Base Branch:** `main` $\leftarrow$ **Compare Branch:** `feature/your-feature-name`.
3. Fill out the PR summary detailing completed items and test results, then tag a team member for code review.
4. Once approved, merge the PR directly into `main`.
