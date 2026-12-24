# Email Notifications (Resend)

The MassINC Hiring Portal sends transactional emails through the **Resend Emails API** (`https://api.resend.com/emails`).

By default, two email triggers fire automatically once a new application and all its attachments have been saved (`massinc_application_submitted`, fired by `Application::announce_submitted()` from the submission route; `Application::create()` on its own sends nothing):

1. **`application_submitted_applicant`** — Confirmation email sent to the candidate through a published Resend template.
2. **`application_submitted_staff`** — Separate email sent to MassINC employers/hiring staff using the locally editable template.

---

## 1. Setup & Environment Variables

The Resend API key and sender overrides are loaded from environment variables
(or a local `.env` file during development) and are **never stored in source
code**. The sender defaults to `no-reply@hiring.massinc.org`.

Copy `.env.example` to `.env` in the plugin root (or configure your hosting environment / container variables):

```dotenv
# Required: Resend API key
RESEND_API_KEY=your_resend_api_key_here

# Optional: Verified Resend Sender Identity (defaults to no-reply@hiring.massinc.org)
RESEND_FROM_EMAIL=no-reply@hiring.massinc.org
RESEND_FROM_NAME="MassINC Hiring Portal"

# Applicant template ID or alias (defaults to the supplied alias; override if needed)
RESEND_APPLICANT_TEMPLATE_ID=application-confirmation

# Optional: Comma-separated staff notification recipients (falls back to WP Admin setting or admin_email)
MASSINC_STAFF_NOTIFICATION_EMAIL=hiring@massinc.org,hr@massinc.org
```

### Resend Account Checklist
1. Log in to [Resend](https://resend.com/).
2. Verify the sender domain `hiring.massinc.org` (the domain of `RESEND_FROM_EMAIL`) under **Domains**.
3. Create an API key with sending access under **API Keys** and assign it to `RESEND_API_KEY`.
4. Create and publish the applicant confirmation template, including its subject. Its alias should be `application-confirmation`; if you use a different ID or alias, set it in `RESEND_APPLICANT_TEMPLATE_ID`.
5. Add these exact variables to the Resend template where needed:
   - `APPLICANT_NAME` — applicant's full name
   - `APPLICANT_FIRST_NAME` — applicant's first name
   - `JOB_TITLE` — position title
   - `APPLICATION_ID` — application reference
   - `SUBMITTED_AT` — application submission date/time

The applicant template's subject and content are managed in Resend. WordPress
does not send an HTML/text body with this template request. If the template
alias does not identify a published template, the delivery failure is
recorded; the locally editable applicant email is not used as a fallback.

---

## 2. Editing the Staff Email Template Without Code Changes

The staff notification template can be edited without modifying PHP code via
the WordPress admin:

1. Log in to WordPress Admin with a user that has the `manage_minc_hiring` capability (Administrators).
2. Navigate to **Hiring → Email Notifications**.
3. Enable or disable either notification.
4. For the staff notification, edit the **Subject Line** and **Email Body (HTML)** stored in `wp_options` (`minc_email_templates`).
5. Use supported staff-template merge placeholders:
   - `{{applicant_name}}` — Full name of the candidate
   - `{{first_name}}` / `{{last_name}}` — Candidate first or last name
   - `{{candidate_email}}` / `{{candidate_phone}}` — Candidate contact details
   - `{{job_title}}` / `{{job_location}}` / `{{employment_type}}` — Job details
   - `{{application_id}}` / `{{submitted_at}}` / `{{status}}` — Application metadata
   - `{{admin_applications_url}}` — Direct link to the WP Admin Applications page

---

## 3. Delivery Logging & Retry Handling

Every email delivery attempt is recorded in the `wp_massinc_notifications` table and logged to PHP `error_log` on failure:

- **Status lifecycle:** `pending` → `sent` (on HTTP `2xx`) or `retrying` → `failed`.
- **Automatic retries:** When a Resend request fails (network timeout, `5xx`, or rate limit), the plugin logs the error and schedules a WP-Cron single event (`massinc_retry_failed_email`) with exponential backoff:
  - Attempt 1 (initial send) fails → Retry #2 scheduled in **1 minute** (`60s`)
  - Attempt 2 fails → Retry #3 scheduled in **3 minutes** (`180s`)
  - Attempt 3 fails → Marked as **`failed`**
- **Manual retry:** Staff can inspect recent deliveries, view the exact error message, and click **Retry Now** under **Hiring → Email Notifications → Delivery Log & Retry Queue**.
- **Customizing retry behavior:**
  - Filter `massinc_email_max_retries` (default `3`)
  - Filter `massinc_email_retry_delay_seconds` (default `60 * 3^($attempt - 1)`)

---

## 4. How to Add New Email Triggers

Adding a new automated email trigger takes two steps:

### Step 1: Register the Trigger
Register your trigger using `\MassINC\Hiring\Notifications::register_trigger()` (or the `massinc_email_triggers` filter). Once registered, its template automatically appears in **Hiring → Email Notifications** so staff can edit its subject or HTML body without future code changes.

```php
add_action('init', function () {
    \MassINC\Hiring\Notifications::register_trigger('application_status_interview', [
        'label'          => 'Applicant Interview Invitation',
        'description'    => 'Sent to the applicant when their application status moves to interview.',
        'recipient_type' => 'applicant',
        'enabled'        => true,
        'subject'        => 'Interview Invitation: {{job_title}} — MassINC',
        'body'           => '<p>Hi {{first_name}},</p><p>We would like to invite you to interview for <strong>{{job_title}}</strong>.</p>',
    ]);
});
```

### Step 2: Dispatch the Trigger from a WordPress Action Hook
When the domain event occurs (for example, when an application's status is updated), build the variable context and call `\MassINC\Hiring\Notifications::dispatch_trigger()`:

```php
add_action('massinc_application_status_changed', function ($application_id, $new_status) {
    if ($new_status !== 'interview') {
        return;
    }

    $context = \MassINC\Hiring\Notifications::build_application_context($application_id);
    if (!$context) {
        return;
    }

    \MassINC\Hiring\Notifications::dispatch_trigger(
        'application_status_interview',
        $context['candidate_email'],
        $context,
        (int) $application_id,
        $context['applicant_name']
    );
}, 10, 2);
```

---

## 5. Testing Without `wp-env`

You can run the standalone test suite in [`tests/standalone/notifications.php`](../tests/standalone/notifications.php) without starting `wp-env` or MySQL:

### Automated Mock Suite (No Resend API Key Required)
```bash
php tests/standalone/notifications.php
# Or via Docker:
docker run --rm -v "${PWD}:/app" -w /app php:8.2-cli php tests/standalone/notifications.php
```

### Live Resend Delivery Test
Set `RESEND_API_KEY` and `RESEND_FROM_EMAIL` in `.env`, and confirm the sender
domain and `application-confirmation` template are ready in Resend. Set
`RESEND_APPLICANT_TEMPLATE_ID` only if you use a different ID or alias. Then
pass `--live` and `--to` using a controlled test inbox:
```bash
php tests/standalone/notifications.php --live --to=your-email@example.com
```

