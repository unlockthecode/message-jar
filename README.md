# Message Jar 💌

<p align="center">
  <b>A private, romantic PHP 8 web application designed for secure, intimate message sharing between partners.</b>
</p>

<p align="center">
  <img src="https://img.shields.io/badge/PHP-8.x-777BB4?style=flat-square&logo=php&logoColor=white" alt="PHP 8">
  <img src="https://img.shields.io/badge/MySQL-8.x%20%2F%20MariaDB-003545?style=flat-square&logo=mysql&logoColor=white" alt="MySQL">
  <img src="https://img.shields.io/badge/ImageKit-CDN-orange?style=flat-square" alt="ImageKit CDN">
  <img src="https://img.shields.io/badge/Security-Argon2id%20%7C%20CSP%20%7C%20CSRF-success?style=flat-square" alt="Security">
  <img src="https://img.shields.io/badge/License-MIT-blue.svg?style=flat-square" alt="MIT License">
</p>

---

## Project Overview

**Message Jar** is a secure, self-hosted web application built for intimate message sharing. When logged in, your partner taps a themed jar (e.g., *"When You Miss Me"*, *"Good Night"*, *"Anniversary"*), triggering an animated lid-pop to draw a random, unread love note. 

Designed from scratch with a rigorous focus on security, performance, and clean architecture, Message Jar runs without heavy frameworks, external CDNs, trackers, or cookies — keeping personal memories completely private.

---

## Key Features

- **Interactive Jar UI** — Realistic jar illustrations with shake and lid-pop open animations.
- **Smart Random Selection** — Prefers unseen messages over recently viewed notes so she never sees the same note twice in a row.
- **Robust Client-Side PDF Export** — Instantly export all messages in any jar into a beautifully formatted PDF (named after the jar), complete with pre-warmed image loading and automatic YouTube thumbnail fallbacks.
- **Scheduled Messages** — Server-side enforced unlock and expiration dates for "Open When..." notes.
- **Rich Media Support** — Attach ImageKit-hosted photos, YouTube privacy-enhanced video embeds (`youtube-nocookie.com`), and secure HTTPS links.
- **Full Admin Panel** — Create, edit, delete, reorder, and activate/deactivate jars and messages with mobile-friendly design.
- **Server-Side JSON Backups & Restore** — Instant single-click full snapshots and transactional database restoration.
- **Two-Account Model** — Zero public registration. Strict two-user design (admin and partner).

---

## Application Interface & Screenshots

### 1. Dashboard & Themed Jars
*The main hub displaying active message jars with customized emojis, themes, and unread counts.*
*(Navigate jars, check live stats, and trigger backups from the secure admin dashboard).*

### 2. Jar Draw Experience
*Tapping a jar pops the lid and reveals a beautifully rendered message card with photos, YouTube video embeds, and encrypted timestamps.*

### 3. Robust PDF Export (`jar-photos.php`)
*Each jar can be exported to a dedicated PDF. The export pipeline pre-warms all attached photos in parallel with retry mechanisms (`imageTimeout: 0`) ensuring slow CDN images load completely before rendering.*

---

## Technology Stack

- **Backend:** Pure PHP 8.x (no framework overhead)
- **Database:** MySQL 8.x / MariaDB 10.4+ with PDO prepared statements
- **Frontend:** Vanilla JavaScript, HTML5, and custom CSS (no heavy UI frameworks)
- **Image CDN:** [ImageKit](https://imagekit.io) for fast, secure image delivery
- **Video Embeds:** YouTube privacy-enhanced mode (`youtube-nocookie.com`)
- **PDF Generation:** Client-side rendering via `jsPDF` and `html2canvas`

---

## Security Architecture

Security is enforced at the server level, never trusting the client browser:

- **Password Hashing:** `Argon2id` (with automatic bcrypt fallback).
- **CSRF Defense:** Cryptographic tokens required on all state-changing requests.
- **SQL Injection Prevention:** 100% prepared statements via PDO.
- **Session Hardening:** Strict mode, HttpOnly, `SameSite=Lax`, and secure flag propagation.
- **Rate Limiting:** IP-based login protection (5 attempts per 15-minute window).
- **Strict Content Security Policy (CSP):** `default-src 'none'`, no inline scripts (`'unsafe-inline'`).
- **Input & URL Sanitization:** Enforced HTTPS external links, ImageKit-only image validation, and regex-validated YouTube IDs.

See [`docs/security_checklist.md`](docs/security_checklist.md) for the complete audit log.

---

## Local Development Setup

### Prerequisites
- PHP 8.0+ with PDO MySQL extension
- MySQL 8.0+ or MariaDB 10.4+
- Git

### Installation Steps

1. **Clone the Repository**
   ```bash
   git clone https://github.com/unlockthecode/message-jar.git
   cd message-jar
   ```

2. **Create the Database**
   ```sql
   CREATE DATABASE message_jar
     CHARACTER SET utf8mb4
     COLLATE utf8mb4_unicode_ci;
   ```

3. **Import Database Schema**
   ```bash
   mysql -u root message_jar < database/schema.sql
   ```

4. **Configure Environment Variables**
   ```bash
   cp .env.example .env
   ```
   Edit `.env` and set your database credentials and `IMAGEKIT_URL_ENDPOINT`.

5. **Configure Web Server Root**
   Point your virtual host document root directly at the **`public/`** folder. 
   > ⚠️ **Important:** Never point the web root to the project root. The `.env`, `src/`, and `config/` directories must remain outside the web-accessible path.

6. **Create User Accounts**
   ```bash
   php scripts/create-user.php yourname admin
   php scripts/create-user.php partnername user
   ```

7. **Run Tests**
   ```bash
   php -d extension=pdo_mysql scripts/test-backup.php
   php -d extension=pdo_mysql scripts/test-imagekit-naming.php
   ```

---

## Project Structure

```text
message-jar/
├── public/              # Web root — the ONLY browser-accessible directory
│   ├── index.php        # Entry point / routing shim
│   ├── login.php        # Secure authentication
│   ├── dashboard.php    # Main user jar selection hub
│   ├── jar.php          # Jar message viewer & random draw
│   ├── admin/           # Admin panel (jars, messages, backups, PDF export)
│   └── assets/          # Stylesheets, JavaScript, and vendor libraries
├── src/                 # Application logic & security middleware
├── templates/           # Reusable HTML header/footer partials
├── config/              # Environment loader & configuration
├── database/            # Schema definition & seed scripts
├── scripts/             # CLI utilities (user creation, test runners)
├── docs/                # Deployment & security documentation
└── logs/                # Runtime error logs (gitignored)
```

---

## Deployment & Hosting

Message Jar is optimized for low-cost or free PHP hosting providers like **InfinityFree**:

1. **Deployment Workflow:** Automated via GitHub Actions (`.github/workflows/deploy.yml`) utilizing secure FTP upload (`SamKirkland/FTP-Deploy-Action`).
2. **Server Configuration:** Root `.htaccess` rules block direct access to `src/`, `config/`, and dotfiles while enabling strict asset caching and HSTS headers.
3. **Database Setup:** Remote MySQL database connected via encrypted environment variables (`.env` is server-only and preserved across deployments).

For full deployment instructions, see [`docs/deployment.md`](docs/deployment.md).

---

## License

Distributed under the **MIT License**. See [LICENSE](LICENSE) for details.
