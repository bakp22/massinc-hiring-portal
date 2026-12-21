# Deploying the MassINC Hiring Portal

This guide is for the team that puts the plugin on MassINC's live WordPress site. It covers what to upload, every setting the plugin reads, the pages and accounts to create, and a go-live checklist.

Developer setup (wp-env, tests) is in the [README](../README.md). This page is only about the live site.

---

## 1. Requirements

- A WordPress site you can install plugins on, served over **HTTPS**.
- Developed and tested with WordPress 7.2 and PHP 8.4.
- A [Resend](https://resend.com/) account for email (see section 5).
- Optional: a Cloudflare account for Turnstile (see section 6).

## 2. What to upload

Upload the plugin folder **without** these development-only files and folders:

| Leave out | Why |
|---|---|
| `.git/`, `node_modules/`, `vendor/` | Development tools only. Large, and not needed to run the plugin. |
| `tests/` | Test code. `tests/standalone/notifications.php` can be opened by URL on some servers. |
| `.env` | Never put secrets in a file inside the plugin folder on a live site (see section 4). |
| `.wp-env.json`, `.wp-env.override.json` | Local Docker settings. |

Everything else stays, including both `src/` and `build/`.

**To install:** zip the folder, then in WordPress go to **Plugins → Add New → Upload Plugin**, choose the zip and click **Activate**. Activation creates the plugin's database tables and the "Hiring Staff" role.

## 3. Pages to create

The plugin adds five blocks. Create one published page for each and add the block in the block editor. The plugin finds these pages by the block they contain, so the page titles and addresses can be anything.

| Page (suggested title) | Block to add | Who sees it |
|---|---|---|
| Careers | **Hiring Job List** | Public: lists open jobs, each linking to the application form |
| Apply | **Hiring Application Form** | Public: the form opens for the job in the link (`?job_id=`) |
| Staff Login | **Hiring Staff Login** | Staff and admins sign in here |
| Candidates | **Hiring Candidate Dashboard** | Staff only: table of candidates |
| Candidate | **Hiring Candidate Detail** | Staff only: one candidate's materials, ratings, notes and stage |

Jobs are created in **WordPress admin → Hiring → Jobs**. Only jobs marked **Open** appear on the Careers page and accept applications.

## 4. Settings

The plugin reads every setting from a PHP constant or an environment variable with the same name. **On the live site, put them in `wp-config.php`**, above the line `/* That's all, stop editing! */`:

```php
// MassINC Hiring Portal
define('RESEND_API_KEY', 're_xxxxxxxxxxxx');
define('RESEND_FROM_EMAIL', 'no-reply@hiring.massinc.org');
define('RESEND_FROM_NAME', 'MassINC Hiring Portal');
define('MASSINC_STAFF_NOTIFICATION_EMAIL', 'hiring@massinc.org');

// Optional: Cloudflare Turnstile (section 6). Set both or neither.
// define('MASSINC_TURNSTILE_SITE_KEY', '');
// define('MASSINC_TURNSTILE_SECRET_KEY', '');

// Only if the site is behind a proxy or CDN (section 7).
// define('MASSINC_TRUSTED_IP_HEADER', 'HTTP_CF_CONNECTING_IP');
```

| Setting | Required? | What it does | If not set |
|---|---|---|---|
| `RESEND_API_KEY` | **Yes**, for email | Sends the "application received" emails | No emails are sent. Failures are logged and retried 3 times. |
| `RESEND_FROM_EMAIL` | Recommended | Sender address. Must be on a domain verified in Resend. | `no-reply@hiring.massinc.org` |
| `RESEND_FROM_NAME` | No | Sender name | The site title |
| `MASSINC_STAFF_NOTIFICATION_EMAIL` | Recommended | Who gets "new applicant" emails. Separate several addresses with commas. | The list saved in **Hiring → Email Notifications** |
| `MASSINC_TURNSTILE_SITE_KEY`, `MASSINC_TURNSTILE_SECRET_KEY` | No | Turns on Cloudflare Turnstile | Turnstile is off. The honeypot and rate limit still run. |
| `MASSINC_TRUSTED_IP_HEADER` | Only behind a proxy | Where to read the visitor's real IP | The connecting address (`REMOTE_ADDR`) is used |

**Do not use a `.env` file on the live site.** The plugin can read a `.env` file in its own folder, which is convenient for local development. On a live server, many setups would let anyone download that file at `/wp-content/plugins/massinc-hiring-portal/.env`, which would expose the Resend and Turnstile secret keys. `wp-config.php` is not downloadable.

## 5. Email (Resend)

1. Create a Resend account and add MassINC's sending domain, `hiring.massinc.org`, under **Domains**. Add the DNS records Resend shows; the domain must show as verified.
2. Create an API key under **API Keys** and put it in `RESEND_API_KEY`.
3. Set `RESEND_FROM_EMAIL` to `no-reply@hiring.massinc.org` (the default if it isn't set), or another address on that verified domain.
4. Check your Resend plan's sending limits. Each application sends 1 email to the applicant plus 1 per staff address. For example, with 2 staff addresses, 100 applications = 300 emails.

Email templates (subject and body) can be edited without code in **Hiring → Email Notifications**, which also shows a log of sent and failed emails. More detail: [docs/email-notifications.md](email-notifications.md).

## 6. Bot protection

The public form runs three checks before anything is saved or emailed:

1. **Honeypot.** Always on, nothing to set up. Bots that fill in a hidden field get a fake "success" and nothing is saved. Each hit is written to the PHP error log with `reason=honeypot`, so a real person who was blocked by mistake can be found.
2. **Rate limit.** Always on: 20 attempts per IP address per hour. The 21st gets "Please wait N minutes and try again." **This depends on section 7 being right.**
3. **Cloudflare Turnstile.** Optional, and stronger. To turn it on:
   1. In the Cloudflare dashboard, go to **Turnstile → Add widget** and add the site's domain.
   2. Copy the **site key** and **secret key** into `MASSINC_TURNSTILE_SITE_KEY` and `MASSINC_TURNSTILE_SECRET_KEY`.
   3. Open the application form. A small Cloudflare check should appear above the Submit button.

   A free Cloudflare account is enough. Turnstile does not require moving the website to Cloudflare. If only one key is set, Turnstile stays off and a warning is written to the error log. If Cloudflare can't be reached, submissions are refused with "please wait a minute" rather than let through.

## 7. Proxy or CDN: check this before launch

The rate limit counts attempts per visitor IP address. If the site sits behind a proxy, CDN or load balancer, every request appears to come from the proxy's address. Then **all visitors share one limit**: after 20 applications in total in an hour, everyone else is blocked until the hour resets.

**How to check:** run this from any terminal (on Windows, PowerShell), using the live site's address:

```
curl -sI https://massinc.org
```

| What you see in the output | What to do |
|---|---|
| `server: cloudflare` or a `cf-ray:` line | Behind Cloudflare: set `define('MASSINC_TRUSTED_IP_HEADER', 'HTTP_CF_CONNECTING_IP');` |
| A managed WordPress host (WP Engine, Kinsta, Pantheon, etc.) or another proxy | Ask the host which header carries the visitor's real IP, and set `MASSINC_TRUSTED_IP_HEADER` to its PHP name (e.g. `X-Real-IP` becomes `HTTP_X_REAL_IP`) |
| None of the above, a plain server | Leave it unset |

**massinc.org (checked December 2026):** the response showed `Server: cloudflare`, a `CF-RAY` line and `X-Powered-By: WP Engine`, so the site is hosted on WP Engine with Cloudflare in front. If the portal goes on this site, set:

```php
define('MASSINC_TRUSTED_IP_HEADER', 'HTTP_CF_CONNECTING_IP');
```

This is safe even if WP Engine already passes the real visitor IP in `REMOTE_ADDR`: Cloudflare's header holds the same address, and if the header is missing the plugin falls back to `REMOTE_ADDR`.

Only set the header if **all** traffic goes through that proxy. Otherwise anyone can send the header with a fake address and get around the limit. (On WP Engine, the honeypot and Turnstile still apply even if someone did that; only the rate limit could be dodged.)

To change the limit itself, use the `massinc_application_rate_limit` filter (attempts per window; `0` turns it off) and `massinc_application_rate_window` (seconds).

## 8. Accounts

- **Admins** (who manage jobs, stages and email settings) use normal WordPress **Administrator** accounts, one per person.
- **Hiring staff** share one account with the **Hiring Staff** role. Create it in **Users → Add New** and choose the "Hiring Staff" role. Staff pick their own name on the candidate page when they rate or add notes, and can add their name to the list there. Hiring Staff accounts are kept out of the WordPress dashboard.
- Give the shared staff account a strong password and change it when someone leaves.

## 9. Uploaded files

Resumes, cover letters and writing samples are stored in `wp-content/uploads/massinc-hiring/` under random file names, and are only downloadable by signed-in staff through the plugin. The plugin writes an `.htaccess` file there that blocks direct access on **Apache**.

**On Nginx** (which ignores `.htaccess`), add this to the site's server block so the files can't be opened by URL:

```nginx
location ^~ /wp-content/uploads/massinc-hiring/ {
    deny all;
}
```

**On WP Engine** you can't edit the Nginx configuration yourself. Ask WP Engine support whether `.htaccess` rules are honored on the site. If they aren't, ask them to block direct web access to `/wp-content/uploads/massinc-hiring/`. To test it either way: after the first test application, open `https://YOUR-SITE/wp-content/uploads/massinc-hiring/index.php` in a browser. "403 Forbidden" or "404 Not Found" means the folder is protected. A blank white page means it is **not** protected, and you need the rule above.

Include this folder and the database in the site's backups. They hold applicants' personal information.

## 10. Go-live checklist

- [ ] Site is on HTTPS
- [ ] Plugin uploaded without `tests/`, `.env`, `vendor/`, `node_modules/` (section 2) and activated
- [ ] Settings added to `wp-config.php` (section 4), no `.env` file on the server
- [ ] Resend domain verified and `RESEND_API_KEY` set (section 5)
- [ ] Proxy checked and `MASSINC_TRUSTED_IP_HEADER` set if needed (section 7)
- [ ] Turnstile keys set, or a decision made to launch without it (section 6)
- [ ] Direct access to `wp-content/uploads/massinc-hiring/` blocked: Nginx rule, or confirmed with WP Engine support (section 9)
- [ ] The five pages created (section 3)
- [ ] Admin accounts and the shared Hiring Staff account created (section 8)
- [ ] One job created and marked Open
- [ ] **Test application:** apply to the job from the Careers page with a real email address. Check that the applicant email and the staff email both arrive, that the candidate shows up on the Candidates page, and that the resume downloads for staff.
- [ ] Delete the test application and close the test job
- [ ] Backups include the database and `wp-content/uploads/massinc-hiring/`

The remaining items in [docs/security-checklist.md](security-checklist.md) are worth reviewing before real applicants use the site.
