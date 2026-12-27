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

Built from scratch with a rigorous focus on security, performance, and clean architecture: no framework, no trackers, no analytics — just your own PHP server and MySQL database. The only third-party services it talks to are the ones you opt into: [ImageKit](https://imagekit.io) for photo storage and delivery, Google Fonts for typography, and `youtube-nocookie.com` for video embeds. The only cookie ever set is your own PHP session cookie (`HttpOnly`, `SameSite=Lax`) — personal memories stay on your server.

---

## Key Features

- **Interactive Jar UI** — Realistic jar illustrations with shake and lid-pop open animations.
- **Smart Random Selection** — Prefers unseen messages over recently viewed notes so she never sees the same note twice in a row.
- **Keepsake Album PDF Export** — One click turns any jar into a keepsake PDF album: a themed cover page (jar emoji, name and colour), then the messages laid out a few per page in white frames with date captions — roughly 10× smaller than the old one-card-per-page export, with pre-warmed image loading and automatic YouTube thumbnail fallbacks.
- **Scheduled Messages** — Server-side enforced unlock and expiration dates for "Open When..." notes.
- **Rich Media Support** — Attach ImageKit-hosted photos, YouTube privacy-enhanced video embeds (`youtube-nocookie.com`), and secure HTTPS links.
- **Full Admin Panel** — Create, edit, delete, reorder, and activate/deactivate jars and messages with mobile-friendly design.
- **Server-Side JSON Backups & Restore** — Instant single-click full snapshots and transactional database restoration.
- **Two-Account Model** — Zero public registration. Strict two-user design (admin and partner).

---

## Application Interface & Screenshots

Every screenshot below was captured from a real local run of this codebase, seeded with the sample jars in [`database/seed.sql`](database/seed.sql) — no mockups.

### 1. Dashboard & Themed Jars

*Jars are grouped into collapsible categories, each showing its jar count, with the jar card carrying its emoji, name and description.*

![Partner dashboard: message jars grouped by category](docs/screenshots/dashboard.png)

### 2. Jar Draw Experience

*Tapping a jar plays the lid-pop animation and reveals one message card — text plus ImageKit-hosted photos or privacy-enhanced YouTube embeds. The same draw at a 390 px mobile width is on the right.*

<table>
  <tr>
    <td width="66%"><img src="docs/screenshots/jar-open.png" alt="Open jar revealing a message card with a photo"></td>
    <td width="32%"><img src="docs/screenshots/jar-open-mobile.png" alt="The same jar drawn at mobile width"></td>
  </tr>
</table>

### 3. Admin Panel — Jars & Messages

*Create, edit, activate/deactivate, delete and drag-reorder jars; messages carry type badges (photo, video, link) and thumbnails of their hosted attachments.*

<table>
  <tr>
    <td width="49%"><img src="docs/screenshots/admin-jars.png" alt="Admin jar management with categories and drag sorting"></td>
    <td width="49%"><img src="docs/screenshots/admin-message-editor.png" alt="Admin message list with media badges and thumbnails"></td>
  </tr>
</table>

### 4. Keepsake Album PDF Export (`jar-photos.php`)

*Each jar exports to a keepsake album PDF named after the jar: a vector cover page with the jar's emoji, name and theme colour, then the message cards shared across album pages in white frames with date captions and a jar-name + page-number footer (here `when-you-miss-me.pdf`, 2 messages). The pipeline pre-warms every attached photo in parallel with retries so slow CDN images finish loading before rendering, falls back to YouTube thumbnails for video messages, and captures cards at scale 1.5 as JPEG to keep the file roughly 10× smaller than a per-page PNG export.*

![Photo album cover page after a completed PDF export](docs/screenshots/admin-photo-pack-exported.png)

### 5. Backup & Restore

*One-click full JSON snapshot (jars, categories, messages, attachment links, view history, accounts), per-jar exports, and a dry-run "Check file" step before any atomic restore.*

![Admin backup and restore page](docs/screenshots/admin-backup.png)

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
