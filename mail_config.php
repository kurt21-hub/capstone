<?php
/**
 * mail_config.php — MotoMaster email (SMTP) configuration.
 *
 * SETUP (Gmail):
 *   1. Use a Google account and create an App Password:
 *      Google Account -> Security -> 2-Step Verification -> App passwords.
 *   2. Fill in SMTP_USER (full Gmail address) and SMTP_PASS (the 16-char app password).
 *   3. APP_BASE_URL must be the URL users use to open the system
 *      (used inside email links). For local testing keep localhost/motomaster.
 */

const SMTP_HOST       = 'smtp.gmail.com';
const SMTP_PORT       = 587;
const SMTP_ENCRYPTION = 'tls';           // 'tls' (STARTTLS, port 587) or 'ssl' (port 465)
const SMTP_USER       = '';              // e.g. 'motomaster.app@gmail.com'
const SMTP_PASS       = '';              // 16-character Gmail App Password
const SMTP_TIMEOUT    = 20;

const MAIL_FROM_NAME  = 'MotoMaster';
const MAIL_FROM_EMAIL = '';              // defaults to SMTP_USER when empty

// Public base URL used to build links inside emails.
const APP_BASE_URL    = 'http://localhost/motomaster';
