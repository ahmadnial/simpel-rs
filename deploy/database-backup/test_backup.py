import datetime as dt
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import backup


class BackupTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.request = self.root / "pending"
        self.clock = dt.datetime(2026, 12, 20, 1, 0, tzinfo=backup.WIB)

    def test_schedule_uses_wib_and_catches_up(self):
        self.assertEqual(backup.schedule_day(self.clock), "2026-12-20")
        self.assertEqual(backup.schedule_day(self.clock - dt.timedelta(minutes=1)), "2026-12-19")
        state = {}
        with patch.object(backup, "now", return_value=self.clock), \
             patch.object(backup, "save"), patch.object(backup, "REQUEST", self.request), \
             patch.object(backup, "backup", return_value={"file": "test.bak", "size": 12, "secondary": False}) as run:
            backup.tick(state)
            backup.tick(state)
            run.assert_called_once()
            self.assertEqual(state["last_success"]["status"], "success")

    def test_failure_retries_and_preserves_previous_success(self):
        previous = {"size": 12, "at": "2026-12-19T01:00:00+07:00"}
        state = {"last_success": previous}
        with patch.object(backup, "save"), patch.object(backup, "REQUEST", self.request), \
             patch.object(backup, "backup", side_effect=RuntimeError("backup error")) as run:
            for attempt in range(4):
                with patch.object(backup, "now", return_value=self.clock + dt.timedelta(minutes=15 * attempt)):
                    with self.assertRaises(SystemExit):
                        backup.tick(state)
                    backup.tick(state)
            self.assertEqual(run.call_count, 4)
            self.assertEqual(state["last_success"], previous)
            self.assertIsNone(state["active"])

    def test_manual_request_consumed_once(self):
        self.request.touch()
        state = {"scheduled_day": "2026-12-20"}
        with patch.object(backup, "now", return_value=self.clock), \
             patch.object(backup, "save"), patch.object(backup, "REQUEST", self.request), \
             patch.object(backup, "backup", return_value={"file": "test.bak", "size": 1, "secondary": False}) as run:
            backup.tick(state)
            backup.tick(state)
            run.assert_called_once()
            self.assertFalse(self.request.exists())
            self.assertEqual(state["current"]["kind"], "Manual")

    def test_retention_keeps_recent_week_month_and_ignores_foreign_files(self):
        for date in ["20261220", "20261219", "20261214", "20261213", "20261206",
                     "20261205", "20261129", "20261102", "20260101", "20251201"]:
            (self.root / f"sivera_{date}T010000_abcdef123456.bak").touch()
        (self.root / "other_20240101T010000_abcdef123456.bak").touch()
        expired = {file.name for file in backup.expired_files(self.root, "sivera", self.clock.date())}
        self.assertEqual(expired, {
            "sivera_20261213T010000_abcdef123456.bak",
            "sivera_20261102T010000_abcdef123456.bak",
            "sivera_20251201T010000_abcdef123456.bak",
        })

    def test_copy_verification_failure_does_not_publish(self):
        source = self.root / "source.bak"
        target = self.root / "target.bak"
        source.write_bytes(b"backup")
        with patch.object(backup, "ensure_space"), patch.object(backup, "digest", side_effect=["one", "two"]):
            with self.assertRaises(RuntimeError):
                backup.replicate(source, target)
        self.assertTrue(source.exists())
        self.assertFalse(target.exists())
        self.assertFalse(target.with_suffix(".partial").exists())

    def test_sql_validation_failure_keeps_previous_backup(self):
        previous = self.root / "sivera_20251201T010000_abcdef123456.bak"
        previous.write_bytes(b"previous")

        def execute(query):
            if query.startswith("BACKUP DATABASE"):
                filename = query.split("D:\\SQLBackups\\")[1].split("'")[0]
                (self.root / filename).write_bytes(b"new")
            else:
                raise RuntimeError("verification failed")

        with patch.dict("os.environ", {"BACKUP_DATABASE": "sivera", "BACKUP_SQL_DIRECTORY": r"D:\SQLBackups",
                                      "BACKUP_SECONDARY_MOUNT": "", "BACKUP_ENCRYPTION_CERTIFICATE": "SimpelRsBackupEncryption"}), \
             patch.object(backup, "mounted_root", return_value=self.root), \
             patch.object(backup, "ensure_space"), patch.object(backup, "now", return_value=self.clock), \
             patch.object(backup, "sql", side_effect=execute) as sql:
            with self.assertRaises(RuntimeError):
                backup.backup({})
            self.assertIn("COPY_ONLY", sql.call_args_list[0].args[0])
            self.assertIn("ENCRYPTION (ALGORITHM = AES_256", sql.call_args_list[0].args[0])
            self.assertIn("RESTORE VERIFYONLY", sql.call_args_list[1].args[0])
            self.assertEqual(list(self.root.iterdir()), [previous])

    def test_backup_requires_encryption_certificate(self):
        with patch.dict("os.environ", {"BACKUP_DATABASE": "sivera", "BACKUP_ENCRYPTION_CERTIFICATE": ""}), \
             patch.object(backup, "sql") as sql:
            with self.assertRaisesRegex(RuntimeError, "Sertifikat enkripsi"):
                backup.backup({})
            sql.assert_not_called()

    def test_tls_pin_uses_strict_encryption(self):
        certificate = self.root / "server.pem"
        certificate.touch()
        with patch.dict("os.environ", {
            "BACKUP_SQL_SERVER": "db.test",
            "BACKUP_SQL_USER": "backup",
            "SQLCMDPASSWORD": "example",
            "BACKUP_SQL_SERVER_CERTIFICATE": str(certificate),
        }), patch.object(backup.subprocess, "run") as run:
            run.return_value.returncode = 0
            backup.sql("SELECT 1")
            command = run.call_args.args[0]
            self.assertIn("-Ns", command)
            self.assertIn("-J", command)
            self.assertIn(str(certificate), command)
            self.assertNotIn("example", command)


if __name__ == "__main__":
    unittest.main()
