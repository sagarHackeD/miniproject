import tempfile
import unittest
from pathlib import Path
from typing import Any

from app import DatabaseConnection, create_app


class DatabaseConnectionTests(unittest.TestCase):
    def test_postgres_connection_translates_sqlite_placeholders(self):
        class FakeConnection:
            def execute(self, query: str, parameters: tuple[Any, ...]) -> None:
                self.query = query
                self.parameters = parameters

        raw_connection = FakeConnection()
        connection = DatabaseConnection(raw_connection, is_postgres=True)

        connection.execute("SELECT * FROM attendance WHERE id = ?", (42,))

        self.assertEqual(
            raw_connection.query,
            "SELECT * FROM attendance WHERE id = %s",
        )
        self.assertEqual(raw_connection.parameters, (42,))

    def test_local_sqlite_api_still_records_and_filters_attendance(self):
        with tempfile.TemporaryDirectory() as temporary_directory:
            app = create_app(Path(temporary_directory) / "attendance.db")
            client = app.test_client()

            create_response = client.post(
                "/api/attendance",
                json={
                    "uid": "a1b2c3",
                    "staff_name": "Jordan Lee",
                    "device_id": "reader-1",
                    "action": "IN",
                    "timestamp": "2025-01-10T09:00:00Z",
                },
            )
            records_response = client.get(
                "/api/attendance/records"
                "?start_date=2025-01-10&end_date=2025-01-10&time_zone=UTC"
            )

        self.assertEqual(create_response.status_code, 201)
        self.assertEqual(records_response.status_code, 200)
        records = records_response.get_json()
        self.assertEqual(records["total"], 1)
        self.assertEqual(records["records"][0]["staff_name"], "Jordan Lee")
        self.assertEqual(records["records"][0]["action"], "IN")


if __name__ == "__main__":
    unittest.main()
