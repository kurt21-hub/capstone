# MotoMaster

**Web-Based Automotive Repair Simulation & Performance Tracking System**

MotoMaster is a capstone web application that combines interactive 3D motorcycle
maintenance simulations, step-by-step repair guides, knowledge assessments, and a
complete role-based portal for **Students**, **Teachers/Instructors**, and
**Administrators** — with real-time notifications, email verification, secure
password flows, and a full audit trail.

- **Live demo / landing page:** _<!-- TODO: add hosted URL before submission -->_
- **Documentation:** `docu/MotoMaster_User_Manual.pdf`, `docu/Capstone_Final_Submission_Checklist_Checked.pdf`

---

## Table of Contents

- [Features](#features)
- [Technologies](#technologies)
- [System Requirements](#system-requirements)
- [Installation & Configuration](#installation--configuration)
  - [1. Prerequisites](#1-prerequisites)
  - [2. Database setup](#2-database-setup)
  - [3. Application configuration](#3-application-configuration)
  - [4. Email (SMTP) configuration](#4-email-smtp-configuration)
  - [5. Scheduled notifications (cron)](#5-scheduled-notifications-cron)
  - [6. Run locally](#6-run-locally)
- [User Roles & Portals](#user-roles--portals)
- [Security Features](#security-features)
- [Project Structure](#project-structure)
- [Testing / Demo Accounts](#testing--demo-accounts)
- [Troubleshooting](#troubleshooting)

---

## Features

### For Students
- Six interactive **3D practice simulations** (Three.js) — Engine Oil Change, Air Filter, Fuel Filter, Spark Plug, Brake Pad, Battery Maintenance — with ordered steps, tool selection, scoring, and engine audio.
- **Learning modules** with theory content; simulations and assessments unlock progressively as modules are completed.
- Printable **repair guides** and **checklists** for every topic.
- **Assessments/quizzes** per module with recorded scores.
- **Real-time notifications** (Server-Sent Events) — teacher feedback, announcements, and system alerts appear instantly without refresh; mark read/unread per item.
- **Messages inbox**, profile editing, and progress tracking (`trackperf.html`).

### For Teachers / Instructors
- Dashboard, student roster by section, module completion, assessment results, and practice-attempt review.
- **Feedback comments** on student work — pushes a real-time notification to the student's bell and writes an audit-log entry.
- Class **analytics** and exportable **reports**.
- Real-time notification center and account settings.

### For Administrators
- Full **user management**: create/edit/delete students, teachers, and admin accounts. Admin-created accounts receive a crypto-random temporary password (`MM-xxxxxxxx`) by email and must change it on first login.
- **Content management** for modules, assessments, and practice simulations.
- **Reports**: Student Progress, Module Performance, Assessment Results, Teacher Activity, Engagement & Retention, Practice Session — generate and download.
- **Notification center**: real-time alerts (registrations, failed logins, feedback, daily digest) plus broadcast notifications to Students/Teachers/All.
- **Activity logs & audit trail**: every significant action (login/logout, registration, verification, password changes, CRUD, submissions, feedback, broadcasts, danger-zone, backups, cron) is recorded with user, role, action, module, status, description, IP, and timestamp — searchable, filterable, exportable to CSV. Admin-session protected.
- **System backup & restore**, scheduled backups, and a guarded **danger zone** (progress reset, archive modules, clear logs, factory reset) — every execution audited.

### Platform-wide
- **Email verification** for all self-registrations — hard server-side block (HTTP 403) until verified; 24h single-use tokens (SHA-256 hashed).
- **Secure password reset** — single-use 1-hour emailed links; no administrator involvement.
- **Google Sign-In/Sign-Up** for all three roles (auto-verified emails).
- **Real-time push notifications** via SSE (`sse.php` + `js/sse-bus.js`), with polling fallback.
- **Scheduled daily digest** for admins via `cron_notifications.php` (Task Scheduler / cron / `?key=` endpoint).
- Branded responsive **HTML email templates** (logo, navy/blue theme); every email archived to `mail_outbox/` and `email_log` table.

---

## Technologies

| Layer | Technology |
|---|---|
| Backend | PHP 8.x (procedural + helper libraries), MySQL 8 / MariaDB via `mysqli` |
| Frontend | HTML5, CSS3, Vanilla JavaScript, Bootstrap-style layouts |
| 3D | Three.js (vehicle models, tools, raycasting interactions) |
| Real-time | Server-Sent Events (SSE) — `EventSource` API |
| Email | Gmail SMTP (STARTTLS/SSL) via custom `mailer.php`; `.eml` outbox fallback |
| Auth | PHP sessions, `password_hash`/`password_verify`, SHA-256 token storage, Google OAuth |
| Scheduled tasks | `cron_notifications.php` (CLI or HTTP `?key=`) |
| Local stack | XAMPP (Apache + MySQL) |

---

## System Requirements

**Client**
- Any modern browser: Chrome, Edge, or Firefox (latest). JavaScript and cookies required.
- 4 GB RAM recommended for smooth 3D simulations.

**Server**
- Apache with PHP 8.x, MySQL 8.x / MariaDB.
- Internet access for SMTP email delivery, Google Sign-In, and CDN libraries.

---

## Installation & Configuration

### 1. Prerequisites
1. Install **XAMPP** (or equivalent Apache + PHP + MySQL stack).
2. Ensure Apache and MySQL are running.
3. Place the project folder at `C:\xampp\htdocs\motomaster` (or your web root).

### 2. Database setup
```bash
# Option A — phpMyAdmin: import database/motomaster_schema.sql
# Option B — automated setup:
php database/setup_database.php
```
This creates the `motomaster` database and all tables (`students`, `instructors`,
`admin`, `student_module_progress`, `simulation`, `assessment`,
`assessment_results`, `notifications`, `messages`, `activity_logs`,
`auth_tokens`, `email_log`, settings tables, …). Several tables self-create on
first use (`notify_lib.php`, `auth_tokens.php` ensure their schemas).

### 3. Application configuration
Database credentials are defined per-file as `$dbHost`, `$dbUser`, `$dbPass`,
`$dbName` (defaults: `127.0.0.1` / `root` / *(empty)* / `motomaster`). For
production, update these constants — or better, centralize them in `db.php` and
include it — and **never commit real credentials**.

### 4. Email (SMTP) configuration
Edit **`mail_config.php`**:
```php
const SMTP_USER = 'you@gmail.com';                  // Gmail address
const SMTP_PASS = 'xxxx-xxxx-xxxx-xxxx';            // Google App Password
const APP_BASE_URL = 'https://your-domain.edu/mm';  // public base URL for email links
```
- Create a Gmail **App Password**: Google Account → Security → 2-Step Verification → App passwords.
- If SMTP credentials are left empty, every email is still generated and archived as `.eml` files in `mail_outbox/` and logged in the `email_log` table — fully functional for offline demos.

### 5. Scheduled notifications (cron)
`cron_notifications.php` sends a once-daily activity digest to admins.

- **Windows (recommended for XAMPP):** Task Scheduler → run daily:
  `C:\xampp\php\php.exe C:\xampp\htdocs\motomaster\cron_notifications.php`
- **Web/cron URL:** `cron_notifications.php?key=CRON_SECRET` — change `CRON_SECRET` in the file first.

### 6. Run locally
Start Apache + MySQL in XAMPP, then open:
- Landing page: `http://localhost/motomaster/`
- Student sign-in: `http://localhost/motomaster/signin.html`
- Teacher sign-in: `http://localhost/motomaster/teacherlogin.html`
- Admin sign-in: `http://localhost/motomaster/adminlogin.html`

---

## User Roles & Portals

| Role | Sign-in | Dashboard | Self sign-up |
|---|---|---|---|
| Student | `signin.html` | `modules.html` | `signup.html` |
| Teacher | `teacherlogin.html` | `teacherdash.html` | `teachersignup.html` |
| Admin | `adminlogin.html` | `admindash.html` | `adminsignup.html` |

All portals include: real-time notification bell/badge (SSE), messages, profile,
settings, and audited logout via `logout.php`.

---

## Security Features

| Feature | Implementation |
|---|---|
| Email verification | `auth_tokens.php` + `verify_email.php`; 24h single-use hashed tokens; 403 hard-block until verified |
| Temp passwords (admin-created) | `mmGenerateTempPassword()`; `must_change_password` flag → forced change via `changepassword.html` / `change_password.php` |
| Password reset | `forgot_password.php` → 1h single-use emailed link → `reset_password.html` |
| Access control | `auth_session.php` (`motoMasterRequire*` helpers) enforces role + verification/password-change gates on every protected endpoint |
| Audit trail | `activity_logs` via `mmLogActivity()`; admin-only `get_activity_logs` |
| Brute-force awareness | Failed logins → throttled admin alert (1/hour/email) + audit row |

---

## Project Structure

```
motomaster/
├── index.html, signin.html, signup.html        # Landing + student auth
├── teacherlogin.html, teachersignup.html       # Teacher auth
├── adminlogin.html, adminsignup.html           # Admin auth
├── *module.html                                # 6 learning modules
├── *_guide.html / *_checklist.html             # Repair guides & checklists
├── practicearea_*.html                         # 6 interactive 3D simulations
├── assessmentarea_*.html                       # 6 assessments
├── modules.html, trackperf.html, editprofile.html, messages.html  # Student portal
├── teacherdash.html, teacher*.html             # Teacher portal
├── admindash.html, admin*.html                 # Admin portal (12 pages)
├── login_*.php, register_*.php                 # Auth endpoints (3 roles)
├── auth_session.php, auth_tokens.php           # Session + token/verification guards
├── mail_config.php, mailer.php, email_templates.php  # Email system
├── notify_lib.php                              # Notifications/activity-log helpers
├── sse.php, js/sse-bus.js                      # Real-time push channel
├── js/notifications.js, js/teacher-notif-badge.js, *-live-refresh.js
├── student_messages.php, teacher_comments.php, teacher_data_api.php
├── save_assessment.php, save_practice_simulation.php, get_practice_progress.php
├── admin_data_api.php                          # All admin backend actions
├── forgot_password.php, verify_email.php, resend_verification.php,
│   change_password.php, logout.php             # Account flows
├── cron_notifications.php                      # Daily digest scheduled task
├── db.php, database/motomaster_schema.sql, database/setup_database.php
├── mail_outbox/                                # Archived .eml copies (runtime)
├── docu/                                       # Checklist + user manual PDFs
└── assets: images/, models/, css/, js/
```

> `promo/` and `records/` (large video assets) are intentionally excluded via `.gitignore`.

---

## Testing / Demo Accounts

No credentials are committed. To create demo accounts:

1. **Student/Teacher:** use the public sign-up pages — a verification email is sent (check `mail_outbox/` if SMTP is unset).
2. **Admin:** either self-register via `adminsignup.html` + email verification, or have an existing admin create accounts from the portal (temporary password is emailed).
3. **Verify quickly without email:** set `email_verified = 1` on the user row in phpMyAdmin.

---

## Troubleshooting

| Issue | Fix |
|---|---|
| "Access denied" / 403 after login | Email not verified or temp password not yet changed — check `verify_notice.html` / `changepassword.html` flows. |
| No email received | Confirm `SMTP_USER`/`SMTP_PASS` in `mail_config.php`; check `mail_outbox/` and `email_log` table. |
| DB connection error | Verify MySQL is running and `$dbHost/$dbUser/$dbPass/$dbName` match your setup. |
| Notifications not live | Ensure `sse.php` is reachable; polling fallback runs every 60s. |
| 3D models missing | Confirm `models/` assets are present (large binaries may be hosted separately). |

---

## Hosted System
- motomaster.click

## Development Team

| Name | Role |
|---|---|
| Jazzine Joy V. Cabuyadao | Project Manager |
| Albea T. Pallado | Programmer |
| Kurt Angelo A. Daquigan | System Analyst |

---

*Capstone Project — MotoMaster · Final Submission*
