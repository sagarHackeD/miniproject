# Flask attendance API

This server accepts attendance scans from the ESP8266. By default, it stores
records in a local SQLite database. Set `SUPABASE_DB_URL` to use a Supabase
Postgres database instead; when configured, the Flask dashboard and RFID API use
the same `public.attendance` table as the Vue app.

## Run

Use Python 3.10 or newer. From this directory, create and activate a Python
virtual environment, then run:

```powershell
python -m pip install -r requirements.txt
python app.py
```

The server listens on port `5000` on the local network by default. Allow Python
through the computer's private-network firewall, and use the computer's LAN IP
address in the device settings, for example:

```text
http://192.168.1.50:5000/api/attendance
```

Select **Local Flask** in the RFID device's storage settings. Do not expose this
unauthenticated local server directly to the public internet.

## Supabase

1. In the Supabase SQL Editor, run `app/supabase-attendance.sql` from the
   repository root. This creates the attendance table and dashboard RPC used by
   the Vue app.
2. Copy the database connection URI from **Project Settings → Database**. Set
   it as the server-only `SUPABASE_DB_URL` environment variable. Use a secure
   database password and keep this URI out of source control and browser code.
   The Flask server uses the database connection directly; it does not need the
   Supabase anon key or service-role key.
3. Install dependencies and start Flask as usual. On startup, Flask creates the
   attendance table and indexes if they do not already exist. Existing
   attendance rows remain in place.

For PowerShell, set the variable in the same terminal before starting Flask:

```powershell
$env:SUPABASE_DB_URL = "postgresql://postgres:<database-password>@<database-host>:5432/postgres?sslmode=require"
python app.py
```

Omit `SUPABASE_DB_URL` to continue using local SQLite. The optional
`ATTENDANCE_DATABASE` variable still selects a different SQLite file.

## API

- Open `http://127.0.0.1:5000/` to use the attendance dashboard. It supports
  date, local-time, time-zone, action, and staff/UID filters, plus manual IN/OUT
  entries. Manual entries are recorded as attendance events and do not modify
  existing scan history.
- Use the dashboard export buttons to download the currently filtered records
  as CSV, Excel (`.xlsx`), or PDF.
- `POST /api/attendance` records a scan. Required JSON fields: `uid`,
  `staff_name`, `device_id`, and `action` (`IN` or `OUT`). `timestamp` is
  optional and must be an ISO 8601 timestamp with a UTC offset; if omitted, the
  server's current UTC time is used.
- `GET /api/attendance` returns the latest 500 records.
- `POST /api/attendance/dashboard` returns dashboard data in the same shape as
  the existing attendance dashboard service. Send `p_start_date`, `p_end_date`
  (`YYYY-MM-DD`), and `p_timezone` (an IANA time-zone name such as
  `Asia/Kolkata`). Optional `p_start_time`, `p_end_time` (`HH:MM`), `p_action`
  (`ALL`, `IN`, or `OUT`), and `p_search` fields apply the dashboard filters.
  The date range is limited to 366 days.
- `GET /api/attendance/records` returns records filtered by `start_date`,
  `end_date`, `start_time`, `end_time`, `time_zone`, `action` (`ALL`, `IN`, or
  `OUT`), and `search`.
- `GET /api/attendance/export/csv`, `/api/attendance/export/xlsx`, and
  `/api/attendance/export/pdf` export records using the same query filters.
- `GET /healthz` checks that the server is responding.

The dashboard endpoint is available for clients, but the existing Vue app is
currently configured to read dashboard data from Supabase.
