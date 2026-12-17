# VCF Donation & Fundraising Management System

## 1. Project Overview

The **VCF Donation & Fundraising Management System** is a web-based application developed to support donation record management and transaction verification for VinaCapital Foundation (VCF).

The system aims to improve the consistency, traceability, and management of donation and transaction records.

The donor impact summary is an automated summary based on donation/campaign data and fixed templates; it does not use generative AI.

## 2. Project Objectives

* Manage donation information.
* Support donation transaction verification.
* Track verification statuses and verification history.
* Provide role-based access to system functions.
* Maintain accurate and consistent donation records.

## 3. Technologies

* **Frontend:** HTML, CSS, JavaScript
* **Backend:** PHP
* **Database:** MySQL
* **Local Development Environment:** XAMPP
* **Database Management:** phpMyAdmin
* **Version Control:** Git and GitHub
* **Hosting:** InfinityFree
* **Domain & Deployment:** https://vcf-transaction-system.wuaze.com/
* **CI/CD:** GitHub Actions

## 4. Project Structure

```text
CapstoneProject2/
├── assets/          # Stylesheets, scripts, and other assets
├── auth/            # Authentication-related files
├── campaign_staff/  # Campaign staff functions
├── config/          # Application configuration
├── database/        # Database scripts
├── donor/           # Donor functions
├── finance_staff/   # Transaction verification functions
├── includes/        # Shared application components
├── manager/         # Management functions
├── index.php        # Application entry point
└── README.md         # Project documentation
```

## 5. Prerequisites

Before running the application, install:

* XAMPP with Apache, PHP, and MySQL.
* A web browser.
* Git (if cloning the repository).
* Composer (to install the PHP mail dependency locally).

## 6. Installation and Setup

### Step 1: Clone the Repository

```bash
git clone https://github.com/linhbui58/CapstoneProject2.git
```

### Step 2: Move the Project

Move or clone the project into the XAMPP web directory:

```text
C:\xampp\htdocs\CapstoneProject2
```

### Step 3: Start XAMPP

1. Open the XAMPP Control Panel.
2. Start **Apache**.
3. Start **MySQL**.

### Step 4: Configure the Database

1. Open phpMyAdmin at `http://localhost/phpmyadmin`.
2. For a fresh installation, import `database/full_setup.sql` into the database it creates (`vcf_donation`). For an existing installation, select the database configured by `DB_NAME` in your local `config/db.php` before importing a dump or migration.
3. `database/seed_data.sql` is optional demo data and stops if existing users, campaigns, or financial records are present. It never clears application data.

Donation creation, status checks, and finance verification use the application's existing database connection from `config/db.php`. On InfinityFree, create `config/vietqr.php` on the server (next to `db.php`) with the following contents, replacing the example values with the fund account details. This file is excluded from Git and deployment uploads so it remains private and is not overwritten:

The application sets PHP and every database connection to Vietnam time (`Asia/Ho_Chi_Minh`, UTC+07:00), so database timestamps and displayed dates use Hanoi local time.

```php
<?php
return [
    'bank_id' => 'your_vietqr_bank_code_or_bin',
    'bank_name' => 'your_bank_name',
    'account_no' => 'your_fund_account_number',
    'account_name' => 'your_fund_account_name',
];
```

The same `VIETQR_BANK_ID`, `VIETQR_BANK_NAME`, `VIETQR_ACCOUNT_NO`, and `VIETQR_ACCOUNT_NAME` PHP environment variables or constants are also supported; environment variables take precedence. Do not commit database credentials or the fund account configuration to the repository.

Bank donations use payOS checkout. On InfinityFree free hosting, do not depend on incoming webhooks: the site's browser security blocks server-to-server callbacks. The donor's donation detail page asks the payOS API for payment status. The Finance Staff pending page also checks up to five recent, unrecorded payOS orders (created within the last 24 hours) when opened, so a paid order can be recovered even if the donor does not return to the detail page. Only a confirmed `PAID` status with an exact amount match creates a transaction waiting for finance staff verification.

Copy `config/payos.example.php` to `config/payos.php` on the server and add the payOS credentials from the payment channel:

```php
<?php
return [
    'client_id' => 'your_payos_client_id',
    'api_key' => 'your_payos_api_key',
    'checksum_key' => 'your_payos_checksum_key',
];
```

The private `config/payos.php` file is excluded from Git. Configure `SITE_URL` as the public HTTPS address. Do not configure a payOS webhook to point at InfinityFree free hosting; its callback cannot reach the application. The current integration does not need an inbound webhook. Keep the payOS API credentials private and rotate any credentials that have been exposed.

### AI Campaign Generator

The campaign generator uses Google's Gemini `generateContent` API from PHP; the API key is never sent to browser JavaScript. Set `GEMINI_API_KEY` in the environment inherited by Apache, then restart Apache. On Windows, a user environment variable can be created with:

```powershell
setx GEMINI_API_KEY "your_gemini_api_key"
```

The default model is `gemini-3.8-flash`; optionally set `GEMINI_MODEL` to another supported Gemini model. Campaign staff should not submit donor details or other sensitive personal information in campaign ideas. The idea text and generation instructions are sent to Google; no application database records are included.

Gemini requests retry transient HTTP 408, 429, 500, 502, 503, and 504 responses up to three attempts with bounded exponential backoff.

For FTP deployments, `config/gemini.php` is excluded. Configure `GEMINI_API_KEY` and optionally `GEMINI_MODEL` in the hosting PHP environment, or create the private `config/gemini.php` directly on the server. Never commit the API key.

Before using the feature, select the application's database in phpMyAdmin and import `database/migrations/20261208_campaign_ai_plans.sql`. The migration creates a separate table for AI campaign planning and review data; it does not modify existing campaign rows. Generated campaigns remain drafts until a manager approves them from **AI Campaign Reviews**.

### Transaction Risk Screening

The Verification Center shows a local, rules-based risk score; it does not send transaction or donor data to an AI provider and never approves or rejects a transaction automatically. A reused reference code adds 60 points, an amount mismatch adds 50, and another same-donor/same-amount donation within 24 hours adds 25. Scores are capped at 100; Low is below 25, Medium is 25–59, and High is 60 or above. These signals support finance review and are not proof of fraud.

### AI Fund Use Auditor & OCR

Finance staff and managers can upload JPG, PNG, WebP, GIF, or PDF evidence from the **AI Fund Auditor** page. Gemini OCR is optional and is only used when `GEMINI_API_KEY` is configured. Extracted fields are stored in `fund_audit_documents` for human review; OCR output never authorizes or rejects a document. The auditor cross-checks linked fund allocations and disbursement requests, highlights amount mismatches and over-budget documents, and identifies existing allocations or disbursements that lack supporting evidence.

### Campaign & Transparency Copilot

Managers and finance staff can use the **Campaign & Transparency Copilot** to ask natural-language questions about live database records. Gemini explains facts retrieved by fixed read-only queries; it never generates or executes SQL. General answers use aggregate campaign/fundraising data only, and donor identities are not sent to Gemini. Top-donor answers are permission-protected and generated directly from verified non-anonymous donations.

For temporary public-chat troubleshooting on hosts without PHP logs, add `'diagnostics' => true` to the private `config/gemini.php` file. The chat will show a limited error detail without exposing the API key. Remove the setting or set it to `false` after testing because the public chat displays this detail to visitors.

### Donor Wall, Impact Map, and Impact Reports

Existing installations should import `database/migrations/20261209_impact_recognition_map.sql` to add donor public-recognition controls and optional campaign location fields, followed by `database/migrations/20261210_campaign_schema_alignment.sql` to align the campaign status ENUM and ensure map columns exist. Review any deployment-specific status values before applying the ENUM migration. The Donor Wall only shows donors who opt in and hides anonymous contributions. The Impact Map plots only campaigns with a location name and valid coordinates stored in the database; it never invents locations. The manager Campaign Impact Report combines verified donations, allocations, disbursements, human-confirmed audit documents, and published activity updates and can be printed or saved as PDF from the browser.

For existing installations, import `database/migrations/20261028_payos_payment_provider.sql` to add the provider marker used to distinguish new payOS donations from older SePay donations. New installations include this column in `database/full_setup.sql`. Old SePay IPN and bank-webhook endpoints remain for legacy records but are not used to start new bank-transfer donations.

Credit card donations are processed by VNPay in VND. Create `config/vnpay.php` on the server with the merchant credentials provided by VNPay:

```php
<?php
return [
    'tmn_code' => 'YOUR_VNPAY_TMN_CODE',
    'hash_secret' => 'YOUR_VNPAY_HASH_SECRET',
    'mode' => 'sandbox',
];
```

Use the sandbox credentials and test gateway first. Before going live, replace them with the live merchant credentials and set `mode` to `live`. Register `https://vcf-transaction-system.wuaze.com/donor/vnpay_ipn.php` as the IPN URL in the VNPay merchant portal. The return URL is generated from the application's `SITE_URL`; use the site's public HTTPS address. The private config file is excluded from Git and deployment uploads. Card entry and processing take place on VNPay; this application never collects or stores card numbers. The card option requests VNPay's domestic bank-card method (`VNBANK`); payment methods depend on the merchant account. VNPay card donations must be at least 5,000 VND.

Finance verification sends a thank-you email to the donor after a donation is verified. Install PHP dependencies locally with `composer install`; the deployment workflow installs them before uploading the application. On the hosting server, create `config/mailer.php` (or `config.php` at the site root) with the SMTP credentials below. The root `config.php` location is supported for existing hosting setups; `config/mailer.php` is preferred.

```php
<?php
return [
    'SMTP_USER' => 'your-sender@gmail.com',
    'SMTP_PASS' => 'your-Google-app-password',
];
```

For Gmail, use a Google App Password with 2-Step Verification enabled, not the account password. Do not commit the SMTP config. If verification succeeds but mail delivery fails, the finance staff page shows a warning; check the server's PHP error log for the SMTP failure. Gmail SMTP uses STARTTLS on port 587.

Use the actual database script and configuration required by the repository. Do not commit database passwords or other secrets to GitHub.

For an existing installation, import `database/migrations/20261026_disbursement_requests.sql`, `database/migrations/20261027_campaign_updates.sql`, `database/migrations/20261028_campaign_update_images.sql`, and `database/migrations/20261028_payos_payment_provider.sql` into the application's selected database using phpMyAdmin. These add disbursement/campaign update tables, ensure the campaign update image column exists, add evidence columns, and add the payOS provider marker. Import `database/migrations/20261028_sepay_webhook.sql` only if you continue using the separate SePay bank-account webhook for legacy donations. New installations get this schema from `database/full_setup.sql`.

For existing installations, import `database/migrations/20261113_email_logs.sql` to enable thank-you email reporting, `database/migrations/20261209_fund_audit_documents.sql` to enable document upload and human review, and `database/migrations/20261113_sync_campaign_raised_amount.sql` to synchronize campaign totals with verified campaign-linked donations. `database/full_setup.sql` and `database/seed_data.sql` include demo-data loading only for empty databases and stop rather than deleting existing records. `database/full_setup.sql` creates the email log and audit document tables for new installations.

Keep the `.htaccess` files in `assets/uploads/` and `assets/images/campaigns/` when deploying. They use Apache 2.4 authorization rules to block direct requests for executable script extensions while still allowing uploaded images and evidence to be served.

### Step 5: Run the Application

Open the following URL in your browser:

```text
http://localhost/CapstoneProject2/
```

## 7. Main Modules

| Module         | Purpose                                  |
| -------------- | ---------------------------------------- |
| Authentication | User login and access control            |
| Donor          | Donation-related functions               |
| Campaign Staff | Campaign and programme-related functions |
| Finance Staff  | Donation transaction verification        |
| Manager        | Management functions                     |

The available functions depend on the current implementation.

Managers can export campaign performance, and finance staff can export transactions and verification history as UTF-8 CSV files that open in Excel. Finance exports retain the selected page filters.

## 8. Git Workflow

To keep the `main` branch stable, team members should work on separate feature branches.

Create a branch:

```bash
git switch -c feature/your-feature
```

Commit and push changes:

```bash
git add .
git commit -m "Describe your changes"
git push -u origin feature/your-feature
```

Then create a **Pull Request (PR)** on GitHub to merge the feature branch into `main`.

Before merging, review the changes and run the relevant tests.

## 9. Security Guidelines

* Do not commit passwords, API keys, or other sensitive information.
* Keep environment-specific configuration separate from application code.
* Validate user input on the server side.
* Restrict functions according to user roles.
* Test authentication and authorization before deployment.

## 10. Current Development Status

The project is under development. Features, testing evidence, and deployment instructions should be updated as implementation progresses.

## 11. Team Contributions

Record each member's responsibilities and contributions through Git commits, issues, task assignments, and Pull Requests.
