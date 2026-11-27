# Local Flask attendance API

This server accepts attendance scans from the ESP8266 and stores them in a local
SQLite database. The default database is `attendance.db` beside `app.py`; set
`ATTENDANCE_DATABASE` to use another path.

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
