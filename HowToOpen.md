# How to Open SUTURA (Windows and macOS)

You need **two terminals**: **Terminal 1** for the backend (`sutura-server`) and **Terminal 2** for the frontend (`sutura-client`). Keep both open while you use the system.

## Direct Copy-Paste (Works From Any Folder — macOS)

Copy and paste directly into your terminal, no matter what folder you are currently in:

**Terminal 1 — Server (`http://127.0.0.1:8000`):**

```bash
cd "/Users/joshuawaymanarabejo/Documents/Projects/Websites/Sutura-Tailoring-Tracking-System/Joshua/sutura-server" && brew services start mysql@8.4 >/dev/null 2>&1; php artisan serve --host=127.0.0.1 --port=8000
```

**Terminal 2 — Client (`http://localhost:3000`):**

```bash
cd "/Users/joshuawaymanarabejo/Documents/Projects/Websites/Sutura-Tailoring-Tracking-System/Joshua/sutura-client" && NEXT_PUBLIC_API_URL=http://127.0.0.1:8000/api/v1 npm run dev
```

Then open **http://localhost:3000** in your browser.

> **To stop:** Press `Ctrl + C` in both terminals (MySQL can stay running).

### Direct Copy-Paste — If Port 8000 Is Busy (Use Port 8001)

Also set `APP_URL=http://localhost:8001` in `sutura-server/.env` if you switch to `8001`, otherwise uploaded pictures won't show.

**Terminal 1 — Server (`8001`):**

```bash
cd "/Users/joshuawaymanarabejo/Documents/Projects/Websites/Sutura-Tailoring-Tracking-System/Joshua/sutura-server" && brew services start mysql@8.4 >/dev/null 2>&1; php artisan serve --host=127.0.0.1 --port=8001
```

**Terminal 2 — Client (`3000` → `8001`):**

```bash
cd "/Users/joshuawaymanarabejo/Documents/Projects/Websites/Sutura-Tailoring-Tracking-System/Joshua/sutura-client" && NEXT_PUBLIC_API_URL=http://127.0.0.1:8001/api/v1 npm run dev
```

### Quick Start (One Terminal Only — macOS)

Starts MySQL, backend, frontend, and opens the browser in a single terminal (`Ctrl + C` stops both):

```bash
"/Users/joshuawaymanarabejo/Documents/Projects/Websites/Sutura-Tailoring-Tracking-System/Joshua/sutura-server/start-sutura.sh"
```

---

## Reference

| Part | Folder | Address |
|---|---|---|
| Backend (Laravel API) | `sutura-server` | http://127.0.0.1:8000 |
| Frontend (Next.js) | `sutura-client` | http://localhost:3000 |
| Database (MySQL) | — | 127.0.0.1:3306 |

New computer? Do the [one-time setup](#one-time-setup-new-computer) first.

## Windows (Other Computers)

**Quick start:** double-click `start-sutura.bat` (in `sutura-server` or `sutura-client`), or run `.\start-sutura.bat` in PowerShell. It opens two windows ("SUTURA Backend" and "SUTURA Frontend"). Close both windows to stop.

**Manual (PowerShell):**

1. Open XAMPP Control Panel and click **Start** on **MySQL** (Apache is not needed).
2. **Terminal 1 (Server):**

```powershell
cd path\to\sutura-server; php artisan serve --host=127.0.0.1 --port=8000
```

If PowerShell says `php` is not recognized, use XAMPP's PHP:

```powershell
cd path\to\sutura-server; & "C:\xampp\php\php.exe" artisan serve --host=127.0.0.1 --port=8000
```

3. **Terminal 2 (Client):**

```powershell
cd path\to\sutura-client; $env:NEXT_PUBLIC_API_URL = "http://127.0.0.1:8000/api/v1"; npm run dev
```

4. Open **http://localhost:3000** (if using port `8001`, change `8000` to `8001` in both commands and in `sutura-server\.env` `APP_URL`).

## After `git pull`

**Terminal 1 (Server):**

```bash
cd "/Users/joshuawaymanarabejo/Documents/Projects/Websites/Sutura-Tailoring-Tracking-System/Joshua/sutura-server" && composer install && php artisan migrate
```

**Terminal 2 (Client):**

```bash
cd "/Users/joshuawaymanarabejo/Documents/Projects/Websites/Sutura-Tailoring-Tracking-System/Joshua/sutura-client" && npm install
```

> **Warning:** `php artisan migrate:fresh` and `php artisan db:seed` delete the data in the database. Back it up first with `mysqldump`. Before `php artisan test`, run `php artisan config:clear` so the tests don't use the real database.

## Common Problems

| Problem | Fix |
|---|---|
| Login says "Network Error" or pages don't load data | Terminal 1 (backend) is not running, or its port doesn't match `NEXT_PUBLIC_API_URL`. |
| `SQLSTATE[HY000] [2002] Connection refused` | MySQL is not started (`brew services start mysql@8.4` on macOS, XAMPP on Windows). |
| `Unknown database` | The database in `DB_DATABASE` (`sutura-server/.env`) doesn't exist. Create it in MySQL. The default name is `sutura`. |
| Pictures don't show | Run `php artisan storage:link` once in `sutura-server`, and check that `APP_URL` uses the backend's port. |
| `php` is not recognized (Windows) | Use `& "C:\xampp\php\php.exe"` or add `C:\xampp\php` to PATH. |
| Frontend complains about the Node version | Install Node.js 20.9 or newer. |

## One-time setup (new computer)

Requirements: PHP 8.2+, Composer, Node.js 20.9+, MySQL 8.

**Windows:** start MySQL in XAMPP, then double-click `setup-windows.bat` in `sutura-server`, then the one in `sutura-client`.

**macOS:**

```bash
# Backend
cd "/Users/joshuawaymanarabejo/Documents/Projects/Websites/Sutura-Tailoring-Tracking-System/Joshua/sutura-server"
composer install
cp .env.example .env
php artisan key:generate
mysql -u root -e "CREATE DATABASE IF NOT EXISTS sutura CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
php artisan migrate --seed
php artisan storage:link

# Frontend
cd "/Users/joshuawaymanarabejo/Documents/Projects/Websites/Sutura-Tailoring-Tracking-System/Joshua/sutura-client"
npm install
```

Note: on Joshua's MacBook, `DB_DATABASE` is `sutura_merge_preview` (the merged data with Bongo's changes). Everyone else uses `sutura`.

## Demo Accounts

### Sakuragi Embroidery Davao (Active Shop)
| Role | Email | Password |
|---|---|---|
| Shop Account (Owner) | `sakuragiembroiderydavao@sutura.shop` | `Password!1` |
| Staff Account | `itzjoshuawaymantest@gmail.com` | `ItzFrosty6932!` |

### Seeded Demo Accounts
| Role | Email | Password |
|---|---|---|
| Shop Owner (Seeded) | `maria.cruz@gmail.com` | `password` |
| Staff (Seeded) | `juan.delacruz@sutura.com` | `password` |
| Branch Manager | `miguel.manager@sutura.com` | `password` |
| Admin (login at `/admin/login`) | `admin@sutura.com` | `password` |
| Customer | `juan.delacruz@gmail.com` | `password` |
| Customer (no bookings yet — use this one to test booking) | `tess.tester@gmail.com` | `password` |
| Customer | `jose.rizal@gmail.com` | `password` |
