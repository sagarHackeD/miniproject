from __future__ import annotations

import csv
import io
import os
import re
import sqlite3
from contextlib import closing
from datetime import date, datetime, time, timedelta, timezone
from pathlib import Path
from typing import Any, Mapping
from zoneinfo import ZoneInfo, ZoneInfoNotFoundError

from flask import Flask, jsonify, render_template, request, send_file


DEFAULT_DATABASE_PATH = Path(__file__).with_name("attendance.db")
DATE_PATTERN = re.compile(r"^\d{4}-\d{2}-\d{2}$")
MAX_DATE_RANGE_DAYS = 366
MAX_RECORDS = 500
TIME_PATTERN = re.compile(r"^\d{2}:\d{2}$")
AttendanceRow = sqlite3.Row | Mapping[str, Any]


def create_app(database_path: str | Path | None = None) -> Flask:
    app = Flask(__name__)
    supabase_db_url = None if database_path is not None else os.environ.get("SUPABASE_DB_URL")
    app.config["SUPABASE_DB_URL"] = (
        supabase_db_url.strip() if supabase_db_url and supabase_db_url.strip() else None
    )
    app.config["DATABASE_PATH"] = (
        None
        if app.config["SUPABASE_DB_URL"]
        else Path(
            database_path or os.environ.get("ATTENDANCE_DATABASE", DEFAULT_DATABASE_PATH)
        ).expanduser()
    )
    app.config["MAX_CONTENT_LENGTH"] = 16 * 1024

    initialize_database(app.config["DATABASE_PATH"], app.config["SUPABASE_DB_URL"])

    @app.get("/")
    @app.get("/dashboard")
    def dashboard():
        return render_template("dashboard.html", today=date.today().isoformat())

    @app.get("/healthz")
    def health_check():
        return jsonify({"status": "ok"})

    @app.post("/api/attendance")
    def create_attendance():
        payload = read_json_object()
        if payload is None:
            return jsonify({"error": "A JSON object is required."}), 400

        required_fields = ("uid", "staff_name", "device_id", "action")
        values: dict[str, str] = {}
        for field in required_fields:
            value = payload.get(field)
            if not isinstance(value, str) or not value.strip():
                return jsonify({"error": f"{field} must be a non-empty string."}), 400
            values[field] = value.strip()

        if len(values["uid"]) > 32:
            return jsonify({"error": "uid must be at most 32 characters."}), 400
        if len(values["staff_name"]) > 40:
            return jsonify({"error": "staff_name must be at most 40 characters."}), 400
        if len(values["device_id"]) > 80:
            return jsonify({"error": "device_id must be at most 80 characters."}), 400

        values["action"] = values["action"].upper()
        if values["action"] not in {"IN", "OUT"}:
            return jsonify({"error": "action must be IN or OUT."}), 400

        timestamp_value = payload.get("timestamp")
        if timestamp_value is not None and not isinstance(timestamp_value, str):
            return jsonify({"error": "timestamp must be an ISO 8601 string."}), 400
        try:
            recorded_at = parse_timestamp(timestamp_value)
        except ValueError as error:
            return jsonify({"error": str(error)}), 400

        with closing(connect_app_database(app)) as connection, connection:
            insert_sql = """
                INSERT INTO attendance (uid, staff_name, device_id, action, "timestamp")
                VALUES (?, ?, ?, ?, ?)
            """
            if connection.is_postgres:
                insert_sql += " RETURNING id"
            cursor = connection.execute(
                insert_sql,
                (
                    values["uid"],
                    values["staff_name"],
                    values["device_id"],
                    values["action"],
                    recorded_at if connection.is_postgres else recorded_at.isoformat(),
                ),
            )
            record_id = (
                cursor.fetchone()["id"] if connection.is_postgres else cursor.lastrowid
            )

        return (
            jsonify(
                {
                    "id": record_id,
                    "uid": values["uid"],
                    "action": values["action"],
                    "timestamp": format_timestamp(recorded_at),
                }
            ),
            201,
        )

    @app.get("/api/attendance")
    def list_attendance():
        with closing(connect_app_database(app)) as connection, connection:
            rows = connection.execute(
                """
                SELECT id, uid, COALESCE(staff_name, uid) AS staff_name,
                       device_id, action, "timestamp"
                FROM attendance
                ORDER BY "timestamp" DESC, id DESC
                LIMIT ?
                """,
                (MAX_RECORDS,),
            ).fetchall()
        return jsonify({"records": [serialize_record(row) for row in rows]})

    @app.post("/api/attendance/dashboard")
    def attendance_dashboard():
        payload = read_json_object()
        if payload is None:
            return jsonify({"error": "A JSON object is required."}), 400

        try:
            start_day = parse_date(payload.get("p_start_date"), "p_start_date")
            end_day = parse_date(payload.get("p_end_date"), "p_end_date")
            time_zone_name = payload.get("p_timezone")
            if not isinstance(time_zone_name, str) or not time_zone_name.strip():
                raise ValueError("p_timezone must be a valid time zone name.")
            local_zone = ZoneInfo(time_zone_name.strip())
            validate_date_range(start_day, end_day)
            start_time = parse_time(payload.get("p_start_time"), "p_start_time", time.min)
            end_time = parse_time(
                payload.get("p_end_time"), "p_end_time", time(23, 59)
            )
            if start_time > end_time:
                raise ValueError("p_start_time must be on or before p_end_time.")
            action = payload.get("p_action", "ALL")
            if not isinstance(action, str) or action not in {"ALL", "IN", "OUT"}:
                raise ValueError("p_action must be ALL, IN, or OUT.")
            search = payload.get("p_search", "")
            if not isinstance(search, str) or len(search) > 100:
                raise ValueError("p_search must be a string of at most 100 characters.")
        except (ValueError, ZoneInfoNotFoundError) as error:
            return jsonify({"error": str(error)}), 400

        range_start, range_end = date_range_utc(start_day, end_day, local_zone)

        with closing(connect_app_database(app)) as connection, connection:
            date_rows = connection.execute(
                """
                SELECT id, uid, COALESCE(staff_name, uid) AS staff_name,
                       device_id, action, "timestamp"
                FROM attendance
                WHERE "timestamp" >= ? AND "timestamp" < ?
                ORDER BY "timestamp", id
                """,
                (
                    range_start if connection.is_postgres else range_start.isoformat(),
                    range_end if connection.is_postgres else range_end.isoformat(),
                ),
            ).fetchall()
            scoped_rows = [
                row
                for row in date_rows
                if time_matches(row["timestamp"], local_zone, start_time, end_time)
                and (action == "ALL" or row["action"] == action)
                and record_matches_search(row, search.strip())
            ]
            latest_actions = connection.execute(
                """
                SELECT current.uid, current.action
                FROM attendance AS current
                WHERE NOT EXISTS (
                    SELECT 1
                    FROM attendance AS newer
                    WHERE newer.uid = current.uid
                      AND (
                        newer."timestamp" > current."timestamp"
                        OR (
                            newer."timestamp" = current."timestamp"
                            AND newer.id > current.id
                        )
                      )
                )
                """
            ).fetchall()
            recent_rows = connection.execute(
                """
                SELECT id, uid, COALESCE(staff_name, uid) AS staff_name,
                       device_id, action, "timestamp"
                FROM attendance
                ORDER BY "timestamp" DESC, id DESC
                LIMIT ?
                """,
                (MAX_RECORDS,),
            ).fetchall()

        return jsonify(
            build_dashboard(
                scoped_rows,
                latest_actions,
                recent_rows,
                start_day,
                end_day,
                local_zone,
            )
        )

    @app.get("/api/attendance/records")
    def query_attendance():
        try:
            filters = read_record_filters(request.args)
        except (ValueError, ZoneInfoNotFoundError) as error:
            return jsonify({"error": str(error)}), 400

        range_start, range_end = date_range_utc(
            filters["start_day"], filters["end_day"], filters["time_zone"]
        )
        with closing(connect_app_database(app)) as connection, connection:
            rows = connection.execute(
                """
                SELECT id, uid, COALESCE(staff_name, uid) AS staff_name,
                       device_id, action, "timestamp"
                FROM attendance
                WHERE "timestamp" >= ? AND "timestamp" < ?
                ORDER BY "timestamp" DESC, id DESC
                """,
                (
                    range_start if connection.is_postgres else range_start.isoformat(),
                    range_end if connection.is_postgres else range_end.isoformat(),
                ),
            ).fetchall()

        records = [
            row
            for row in rows
            if time_matches(
                row["timestamp"],
                filters["time_zone"],
                filters["start_time"],
                filters["end_time"],
            )
            and (filters["action"] == "ALL" or row["action"] == filters["action"])
            and record_matches_search(row, filters["search"])
        ]
        return jsonify(
            {
                "records": [serialize_record(row) for row in records],
                "total": len(records),
            }
        )

    @app.get("/api/attendance/export/<file_format>")
    def export_attendance(file_format: str):
        if file_format not in {"csv", "xlsx", "pdf"}:
            return jsonify({"error": "Choose csv, xlsx, or pdf."}), 400
        try:
            filters = read_record_filters(request.args)
        except (ValueError, ZoneInfoNotFoundError) as error:
            return jsonify({"error": str(error)}), 400

        range_start, range_end = date_range_utc(
            filters["start_day"], filters["end_day"], filters["time_zone"]
        )
        with closing(connect_app_database(app)) as connection, connection:
            rows = connection.execute(
                """
                SELECT id, uid, COALESCE(staff_name, uid) AS staff_name,
                       device_id, action, "timestamp"
                FROM attendance
                WHERE "timestamp" >= ? AND "timestamp" < ?
                ORDER BY "timestamp" DESC, id DESC
                """,
                (
                    range_start if connection.is_postgres else range_start.isoformat(),
                    range_end if connection.is_postgres else range_end.isoformat(),
                ),
            ).fetchall()
        records = [
            serialize_record(row)
            for row in rows
            if time_matches(
                row["timestamp"],
                filters["time_zone"],
                filters["start_time"],
                filters["end_time"],
            )
            and (filters["action"] == "ALL" or row["action"] == filters["action"])
            and record_matches_search(row, filters["search"])
        ]
        headers = ["ID", "UID", "Staff name", "Device ID", "Action", "Timestamp"]
        values = [
            [
                record["id"],
                record["uid"],
                record["staff_name"],
                record["device_id"],
                record["action"],
                record["timestamp"],
            ]
            for record in records
        ]
        output = io.BytesIO()

        if file_format == "csv":
            text_output = io.StringIO(newline="")
            writer = csv.writer(text_output)
            writer.writerow(headers)
            writer.writerows(
                [[safe_spreadsheet_value(value) for value in row] for row in values]
            )
            output.write(text_output.getvalue().encode("utf-8-sig"))
            mimetype = "text/csv"
        elif file_format == "xlsx":
            from openpyxl import Workbook

            workbook = Workbook()
            sheet = workbook.active
            sheet.title = "Attendance"
            sheet.append(headers)
            for row in values:
                sheet.append([safe_spreadsheet_value(value) for value in row])
            sheet.freeze_panes = "A2"
            sheet.auto_filter.ref = sheet.dimensions
            workbook.save(output)
            mimetype = "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
        else:
            from reportlab.lib import colors
            from reportlab.lib.pagesizes import landscape, letter
            from reportlab.lib.units import inch
            from reportlab.platypus import SimpleDocTemplate, Table, TableStyle

            document = SimpleDocTemplate(
                output,
                pagesize=landscape(letter),
                rightMargin=0.4 * inch,
                leftMargin=0.4 * inch,
                topMargin=0.5 * inch,
                bottomMargin=0.5 * inch,
            )
            table = Table([headers, *values], repeatRows=1)
            table.setStyle(
                TableStyle(
                    [
                        ("BACKGROUND", (0, 0), (-1, 0), colors.HexColor("#183b56")),
                        ("TEXTCOLOR", (0, 0), (-1, 0), colors.white),
                        ("GRID", (0, 0), (-1, -1), 0.25, colors.HexColor("#d7e0e8")),
                        ("ROWBACKGROUNDS", (0, 1), (-1, -1), [colors.white, colors.HexColor("#f2f6f9")]),
                        ("FONTSIZE", (0, 0), (-1, -1), 8),
                        ("VALIGN", (0, 0), (-1, -1), "MIDDLE"),
                    ]
                )
            )
            document.build([table])
            mimetype = "application/pdf"

        output.seek(0)
        filename = f"attendance-{filters['start_day']}-to-{filters['end_day']}.{file_format}"
        return send_file(output, mimetype=mimetype, as_attachment=True, download_name=filename)

    @app.errorhandler(413)
    def request_too_large(_error):
        return jsonify({"error": "Request body is too large."}), 413

    return app


def initialize_database(database_path: Path | None, database_url: str | None = None) -> None:
    if database_url is None:
        if database_path is None:
            raise ValueError("A local database path is required when Supabase is not configured.")
        database_path.parent.mkdir(parents=True, exist_ok=True)
    with closing(connect_database(database_path, database_url)) as connection, connection:
        timestamp_type = "TIMESTAMPTZ" if connection.is_postgres else "TEXT"
        id_column = "BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY"
        if not connection.is_postgres:
            id_column = "INTEGER PRIMARY KEY AUTOINCREMENT"
        connection.execute(
            f"""
            CREATE TABLE IF NOT EXISTS attendance (
                id {id_column},
                uid TEXT NOT NULL,
                staff_name TEXT NOT NULL,
                device_id TEXT NOT NULL,
                action TEXT NOT NULL CHECK (action IN ('IN', 'OUT')),
                "timestamp" {timestamp_type} NOT NULL
            )
            """
        )
        connection.execute(
            "CREATE INDEX IF NOT EXISTS attendance_timestamp_id_idx "
            'ON attendance ("timestamp" DESC, id DESC)'
        )
        connection.execute(
            "CREATE INDEX IF NOT EXISTS attendance_uid_timestamp_id_idx "
            'ON attendance (uid, "timestamp" DESC, id DESC)'
        )


class DatabaseConnection:
    def __init__(self, connection: Any, is_postgres: bool):
        self._connection = connection
        self.is_postgres = is_postgres

    def execute(self, query: str, parameters: tuple[Any, ...] = ()) -> Any:
        if self.is_postgres:
            query = query.replace("?", "%s")
        return self._connection.execute(query, parameters)

    def __enter__(self) -> DatabaseConnection:
        self._connection.__enter__()
        return self

    def __exit__(self, exception_type: Any, exception: Any, traceback: Any) -> Any:
        return self._connection.__exit__(exception_type, exception, traceback)

    def close(self) -> None:
        self._connection.close()


def connect_app_database(app: Flask) -> DatabaseConnection:
    return connect_database(
        app.config["DATABASE_PATH"],
        app.config["SUPABASE_DB_URL"],
    )


def connect_database(
    database_path: Path | None, database_url: str | None = None
) -> DatabaseConnection:
    if database_url:
        import psycopg
        from psycopg.rows import dict_row

        def attendance_row_factory(cursor: Any) -> Any:
            make_row = dict_row(cursor)

            def make_attendance_row(values: Any) -> dict[str, Any]:
                row = make_row(values)
                timestamp_value = row.get("timestamp")
                if isinstance(timestamp_value, datetime):
                    row["timestamp"] = timestamp_value.isoformat()
                return row

            return make_attendance_row

        connection = psycopg.connect(
            database_url,
            row_factory=attendance_row_factory,
            prepare_threshold=None,
        )
        return DatabaseConnection(connection, is_postgres=True)

    if database_path is None:
        raise ValueError("A local database path is required when Supabase is not configured.")
    connection = sqlite3.connect(database_path, timeout=10)
    connection.row_factory = sqlite3.Row
    return DatabaseConnection(connection, is_postgres=False)


def read_json_object() -> dict[str, Any] | None:
    if not request.is_json:
        return None
    payload = request.get_json(silent=True)
    return payload if isinstance(payload, dict) else None


def parse_timestamp(value: str | None) -> datetime:
    if value is None:
        return datetime.now(timezone.utc)
    if len(value) > 40:
        raise ValueError("timestamp must be at most 40 characters.")
    try:
        parsed = datetime.fromisoformat(value.strip().replace("Z", "+00:00"))
    except ValueError as error:
        raise ValueError("timestamp must be a valid ISO 8601 timestamp.") from error
    if parsed.tzinfo is None or parsed.utcoffset() is None:
        raise ValueError("timestamp must include a UTC offset.")
    return parsed.astimezone(timezone.utc)


def parse_date(value: object, field: str) -> date:
    if not isinstance(value, str) or not DATE_PATTERN.fullmatch(value):
        raise ValueError(f"{field} must use YYYY-MM-DD format.")
    try:
        return date.fromisoformat(value)
    except ValueError as error:
        raise ValueError(f"{field} must be a valid calendar date.") from error


def parse_time(value: object, field: str, default: time) -> time:
    if value is None:
        return default
    if not isinstance(value, str) or not TIME_PATTERN.fullmatch(value):
        raise ValueError(f"{field} must use HH:MM format.")
    try:
        return time.fromisoformat(value)
    except ValueError as error:
        raise ValueError(f"{field} must be a valid time.") from error


def validate_date_range(start_day: date, end_day: date) -> None:
    if end_day < start_day:
        raise ValueError("p_end_date must be on or after p_start_date.")
    if (end_day - start_day).days >= MAX_DATE_RANGE_DAYS:
        raise ValueError("The date range cannot exceed 366 days.")


def date_range_utc(start_day: date, end_day: date, local_zone: ZoneInfo) -> tuple[datetime, datetime]:
    range_start = datetime.combine(start_day, time.min, local_zone).astimezone(timezone.utc)
    range_end = datetime.combine(
        end_day + timedelta(days=1), time.min, local_zone
    ).astimezone(timezone.utc)
    return range_start, range_end


def time_matches(
    timestamp: str, local_zone: ZoneInfo, start_time: time, end_time: time
) -> bool:
    local_time = datetime.fromisoformat(timestamp).astimezone(local_zone).time().replace(
        tzinfo=None
    )
    inclusive_end = end_time.replace(second=59, microsecond=999999)
    return start_time <= local_time <= inclusive_end


def read_record_filters(values: Any) -> dict[str, Any]:
    today = date.today().isoformat()
    start_day = parse_date(values.get("start_date", today), "start_date")
    end_day = parse_date(values.get("end_date", today), "end_date")
    validate_date_range(start_day, end_day)
    zone_name = values.get("time_zone", "UTC")
    if not isinstance(zone_name, str) or not zone_name.strip():
        raise ValueError("time_zone must be a valid time zone name.")
    local_zone = ZoneInfo(zone_name.strip())
    start_time = parse_time(values.get("start_time"), "start_time", time.min)
    end_time = parse_time(values.get("end_time"), "end_time", time(23, 59))
    if start_time > end_time:
        raise ValueError("start_time must be on or before end_time.")
    action = values.get("action", "ALL")
    if action not in {"ALL", "IN", "OUT"}:
        raise ValueError("action must be ALL, IN, or OUT.")
    search = values.get("search", "").strip()
    if len(search) > 100:
        raise ValueError("search must be at most 100 characters.")
    return {
        "start_day": start_day,
        "end_day": end_day,
        "time_zone": local_zone,
        "start_time": start_time,
        "end_time": end_time,
        "action": action,
        "search": search,
    }


def record_matches_search(row: AttendanceRow, search: str) -> bool:
    if not search:
        return True
    search = search.casefold()
    return search in row["staff_name"].casefold() or search in row["uid"].casefold()


def safe_spreadsheet_value(value: object) -> object:
    if isinstance(value, str) and value.startswith(("=", "+", "-", "@")):
        return "'" + value
    return value


def format_timestamp(value: datetime) -> str:
    return value.astimezone(timezone.utc).isoformat().replace("+00:00", "Z")


def serialize_record(row: AttendanceRow) -> dict[str, Any]:
    return {
        "id": row["id"],
        "uid": row["uid"],
        "staff_name": row["staff_name"],
        "device_id": row["device_id"],
        "action": row["action"],
        "timestamp": format_timestamp(datetime.fromisoformat(row["timestamp"])),
    }


def build_dashboard(
    scoped_rows: list[AttendanceRow],
    latest_actions: list[AttendanceRow],
    recent_rows: list[AttendanceRow],
    start_day: date,
    end_day: date,
    local_zone: ZoneInfo,
) -> dict[str, Any]:
    daily: dict[str, dict[str, Any]] = {}
    staff: dict[str, dict[str, Any]] = {}

    day = start_day
    while day <= end_day:
        daily[day.isoformat()] = {"date": day.isoformat(), "scans": 0, "staff_count": 0}
        day += timedelta(days=1)

    for row in scoped_rows:
        local_day = datetime.fromisoformat(row["timestamp"]).astimezone(local_zone).date().isoformat()
        daily_entry = daily[local_day]
        daily_entry["scans"] += 1

        person = staff.setdefault(
            row["uid"],
            {
                "uid": row["uid"],
                "staff_name": row["staff_name"],
                "days": set(),
                "scans": 0,
                "first_in": None,
                "last_out": None,
                "last_action": row["action"],
                "last_scan": row["timestamp"],
                "latest_key": (row["timestamp"], row["id"]),
            },
        )
        person["days"].add(local_day)
        person["scans"] += 1
        daily_entry.setdefault("uids", set()).add(row["uid"])

        timestamp = row["timestamp"]
        if row["action"] == "IN" and (
            person["first_in"] is None or timestamp < person["first_in"]
        ):
            person["first_in"] = timestamp
        if row["action"] == "OUT" and (
            person["last_out"] is None or timestamp > person["last_out"]
        ):
            person["last_out"] = timestamp
        if (timestamp, row["id"]) >= person["latest_key"]:
            person["staff_name"] = row["staff_name"]
            person["last_action"] = row["action"]
            person["last_scan"] = timestamp
            person["latest_key"] = (timestamp, row["id"])

    for entry in daily.values():
        entry["staff_count"] = len(entry.pop("uids", set()))

    latest_uid_actions: dict[str, str] = {}
    for row in latest_actions:
        latest_uid_actions.setdefault(row["uid"], row["action"])

    staff_summaries = []
    for person in staff.values():
        staff_summaries.append(
            {
                "uid": person["uid"],
                "staff_name": person["staff_name"],
                "days_present": len(person["days"]),
                "scans": person["scans"],
                "first_in": (
                    format_timestamp(datetime.fromisoformat(person["first_in"]))
                    if person["first_in"]
                    else None
                ),
                "last_out": (
                    format_timestamp(datetime.fromisoformat(person["last_out"]))
                    if person["last_out"]
                    else None
                ),
                "last_action": person["last_action"],
                "last_scan": format_timestamp(datetime.fromisoformat(person["last_scan"])),
            }
        )
    staff_summaries.sort(key=lambda person: (person["staff_name"], person["uid"]))

    return {
        "summary": {
            "checked_in_now": sum(action == "IN" for action in latest_uid_actions.values()),
            "scans_in_range": len(scoped_rows),
            "staff_in_range": len(staff),
        },
        "daily": list(daily.values()),
        "staff": staff_summaries,
        "records": [serialize_record(row) for row in recent_rows],
    }


app = create_app()


if __name__ == "__main__":
    app.run(
        host=os.environ.get("FLASK_HOST", "0.0.0.0"),
        port=int(os.environ.get("FLASK_PORT", "5000")),
        debug=False,
    )