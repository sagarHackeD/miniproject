# PHP and MySQL attendance app

This is the PHP/MySQL version of the Flask attendance dashboard and API. It
provides the same dashboard filters, manual attendance entry, device API,
records API, health check, and CSV, Excel, and PDF exports. Timestamps are
stored as UTC in MySQL.

## Requirements

- PHP 8.1 or newer with `pdo_mysql`
- MySQL 8.0 or newer
- `zip` enabled in PHP for Excel (`.xlsx`) exports

## Configure and run

Create the database and table using `schema.sql`. Configure the connection with
these environment variables (the defaults are for a local MySQL installation):

```text
MYSQL_HOST=127.0.0.1
MYSQL_PORT=3306
MYSQL_DATABASE=attendance
MYSQL_USER=root
MYSQL_PASSWORD=
```

From the repository root, start PHP's built-in server with:

```powershell
php -S 0.0.0.0:8000 -t app/php app/php/router.php
```

Open `http://127.0.0.1:8000/`. When using Apache, enable `mod_rewrite` and
`.htaccess` support, then use `app/php` as the document root.

## API

- `POST /api/attendance` creates a scan. JSON fields `uid`, `staff_name`,
  `device_id`, and `action` (`IN` or `OUT`) are required. Optional `timestamp`
  must be an ISO 8601 timestamp with an explicit UTC offset.
- `GET /api/attendance` returns the latest 500 records.
- `POST /api/attendance/dashboard` accepts `p_start_date`, `p_end_date`
  (`YYYY-MM-DD`), and `p_timezone` (an IANA time-zone name). Optional
  `p_start_time`, `p_end_time` (`HH:MM`), `p_action` (`ALL`, `IN`, or `OUT`),
  and `p_search` filter its summary.
- `GET /api/attendance/records` accepts `start_date`, `end_date`,
  `start_time`, `end_time`, `time_zone`, `action`, and `search` filters.
- `GET /api/attendance/export/csv`, `/api/attendance/export/xlsx`, and
  `/api/attendance/export/pdf` export records with the same query filters.
- `GET /healthz` returns `{"status":"ok"}`.

Date ranges may span at most 366 days. Like the Flask version, the device API
does not authenticate requests; keep it on a trusted local network and do not
expose it directly to the public internet.
