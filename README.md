<div align="center">

# ArtCore Tracker

**A private BitTorrent tracker with a built-in forum, written in modern PHP 8.5 on top of MyBB 1.8.**

![PHP](https://img.shields.io/badge/PHP-8.4%20%7C%208.5-777BB4?logo=php&logoColor=white)
![MySQL](https://img.shields.io/badge/MySQL-8%2B-4479A1?logo=mysql&logoColor=white)
![Bootstrap](https://img.shields.io/badge/Bootstrap-5-7952B3?logo=bootstrap&logoColor=white)
![BitTorrent](https://img.shields.io/badge/BitTorrent-v1%20%2B%20v2-0a7)
![License](https://img.shields.io/badge/license-LGPL--3.0-blue)

English · Русский интерфейс · Actively developed

</div>

---

ArtCore Tracker is a complete platform for running a private torrent community: the announce server, the torrent catalogue, a forum, a chat, a notification center and a full staff panel, all in one PHP code base. It started as a fork of MyBB 1.8 and has been rewritten piece by piece for PHP 8.5 (`declare(strict_types=1)`, typed signatures, prepared statements everywhere).

## Screenshots

| Torrent page | Browse |
|---|---|
| ![Torrent page](docs/screenshots/details.png) | ![Browse](docs/screenshots/browse.png) |

| Forum | Staff panel |
|---|---|
| ![Forum](docs/screenshots/forum.png) | ![Staff panel](docs/screenshots/staff.png) |

## Features

### Torrents
- **BitTorrent v1, v2 and hybrid torrents** (BEP 52); announce reads its settings from a generated config file, never from the database
- **Client whitelist** by peer ID and **cheat detection** (real-time checks in announce + cron analysis)
- **Hit & Run** system with automatic warnings and bans
- **Promotions**: freeleech, 50% and 30% leech, 2× upload and combinations; time-limited per torrent, automatic on upload, plus site-wide events with a countdown
- Torrent page with **file tree** and file search, **screenshot gallery**, **NFO** viewer, **MediaInfo card** (resolution, HDR, codecs, audio) and **IMDb card**
- **10-star ratings**, bookmarks, similar torrents, magnet links for public torrents
- Comments with **file attachments**, **smilie reactions**, pinned comment and quick reply
- **Reseed requests**, a staff **mass-reseed** tool, and **claims** (users commit to seeding old torrents)
- **Requests and Offers** with voting, bounties in bonus points, and automatic matching of new uploads to open requests (by IMDb ID or title)

### Community
- **Forum** based on MyBB 1.8, with BBCode extras: `[spoiler]`, `[nfo]`, `[table]` and `[torrent=ID]` cards
- **AJAX chat** with history, replies, mentions, pinned message, private 1:1 dialogs (with block list) and a bot that announces new uploads, requests and offers
- **Notification center** (bell in the header) for comment replies, filled requests, reseed requests, awards and more
- **Private messages** with attachments and a BBCode editor

### Users
- **Bonus points** with a full log, **VIP** purchase, invites, ratio tools
- **Exams and tasks** for new members
- **TOTP two-factor authentication** for staff, bcrypt passwords, active session list with "log out everywhere"
- Full **English and Russian** interface, switchable per user

### Staff panel
- One consistent design for every page (dark theme supported), confirmation dialogs, Post/Redirect/Get after every change
- Torrent, user, group, promotion, cron, bonus, VIP, H&R, exam and settings management
- Site log, error log viewer, SQL profiler, language-file checker

### Under the hood
- PHP 8.5 with `strict_types`, `match`, typed signatures
- **Prepared statements only** (`sql_query_prepared()`), CSRF checks on every POST
- Bootstrap 5, Font Awesome 6, no external fonts or CDNs required
- Custom error handler: staff see full error details, visitors see a short error ID

## Requirements

| | |
|---|---|
| PHP | 8.4 or 8.5 |
| PHP extensions | `mysqli`, `mbstring`, `gd`, `curl`, `fileinfo`, `openssl`, `zip`, `bz2` (`imagick` optional) |
| Database | MySQL 8 or newer |
| Web server | Apache 2.4 or Nginx (also works behind an Nginx reverse proxy) |
| OS | Windows or Linux |

## Installation

1. Download the latest release or clone the repository into your web root:
   ```bash
   git clone https://github.com/Ruf790/mybb-based-torrent-tracker.git
   ```
2. PHP dependencies are already included in the `vendor/` folder, nothing to install. (If you prefer, you can rebuild it with `composer install --no-dev`.)
3. Create an empty MySQL database (`utf8mb4`) and a user for it.
4. Open `https://your-site/install.php` in the browser and follow the installer.
5. Log in with the administrator account you created and review the settings in the staff panel.
6. Set up the cron job so scheduled tasks (cleanups, H&R, promotions, notifications) run on time.
7. On a production site, delete `install.php` and the `sql/` folder after installing.

## Related project

[**ArtCore Client**](https://github.com/Ruf790/artcore-torrent-client) — a Windows torrent client by the same author. It works with any tracker.

## Contributing

Bug reports and pull requests are welcome. Please open an issue first for larger changes.

## License

Released under the [GNU LGPL v3](LICENSE). The forum core is derived from [MyBB](https://mybb.com/).
