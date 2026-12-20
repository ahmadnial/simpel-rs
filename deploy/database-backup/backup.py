"""Run independently of Laravel; all paths and credentials come from the service."""

import datetime as dt
import hashlib
import json
import logging
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import time
import uuid
WIB = dt.timezone(dt.timedelta(hours=7), "WIB")
STATE = Path("/var/lib/simpel-rs-backup/status")
REQUEST = Path("/var/lib/simpel-rs-backup/requests/pending")
STATUS = STATE / "status.json"
MAX_ATTEMPTS = 4  # Initial run plus three retries.
RETRY_SECONDS = 900
MIN_FREE = 512 * 1024 * 1024
LOG = logging.getLogger("simpel-rs-backup")


def now():
    return dt.datetime.now(WIB)


def save(state):
    # Atomic replacement ensures web readers never see incomplete JSON.
    with tempfile.NamedTemporaryFile(dir=STATE, delete=False, mode="w") as output:
        temporary = Path(output.name)
        try:
            json.dump(state, output)
            output.flush()
            os.fsync(output.fileno())
            os.chmod(temporary, 0o640)
            os.replace(temporary, STATUS)
        finally:
            temporary.unlink(missing_ok=True)


def sql_string(value):
    return "N'" + value.replace("'", "''") + "'"


def sql_identifier(value):
    return "[" + value.replace("]", "]]") + "]"


def sql(query):
    server_certificate = os.getenv("BACKUP_SQL_SERVER_CERTIFICATE")
    command = [
        os.getenv("BACKUP_SQLCMD", "/opt/mssql-tools18/bin/sqlcmd"),
        "-S", os.environ["BACKUP_SQL_SERVER"],
        "-U", os.environ["BACKUP_SQL_USER"],
        "-d", "master", "-Ns" if server_certificate else "-Nm", "-b", "-x", "-l", "30", "-t", "0",
    ]
    if server_certificate:
        if not Path(server_certificate).is_file():
            raise RuntimeError("File sertifikat TLS SQL Server tidak tersedia")
        command.extend(["-J", server_certificate])
    if not os.getenv("SQLCMDPASSWORD"):
        raise RuntimeError("SQLCMDPASSWORD belum dikonfigurasi")
    # Credentials stay in the service environment, outside arguments and logs.
    result = subprocess.run(command, input=query + "\nGO\n", text=True,
                            stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    if result.returncode:
        codes = re.findall(r"(?:Msg|Error:)\s*(\d+)", result.stdout + result.stderr)
        LOG.error("SQL Server operation %s failed; SQL error numbers: %s",
                  query.split(" ", 2)[0], ", ".join(codes) or "unknown")
        raise RuntimeError(f"SQL Server menolak operasi backup/validasi (exit {result.returncode})")


def mounted_root(variable):
    path = Path(os.environ[variable])
    if not path.is_absolute() or not os.path.ismount(path):
        raise RuntimeError(f"Mount {variable} tidak tersedia")
    return path


def ensure_space(directory, required):
    if shutil.disk_usage(directory).free < required + MIN_FREE:
        raise RuntimeError("Kapasitas penyimpanan backup tidak cukup")


def digest(path):
    with path.open("rb") as source:
        return hashlib.file_digest(source, "sha256").hexdigest()


def replicate(source, target):
    ensure_space(target.parent, source.stat().st_size)
    partial = target.with_suffix(".partial")
    try:
        shutil.copyfile(source, partial)
        if digest(source) != digest(partial):
            raise RuntimeError("Checksum salinan kedua berbeda")
        with partial.open("rb+") as file:
            os.fsync(file.fileno())
        partial.replace(target)
    finally:
        partial.unlink(missing_ok=True)


def expired_files(root, database, today):
    """Keep seven daily dates, four weekly periods, twelve monthly periods."""
    pattern = re.compile(re.escape(database) + r"_(\d{8}T\d{6}_[a-f0-9]{12})\.bak")
    candidates = []
    for path in root.iterdir():
        match = pattern.fullmatch(path.name)
        if match and path.is_file() and not path.is_symlink():
            try:
                date = dt.datetime.strptime(match[1][:8], "%Y%m%d").date()
            except ValueError:
                continue
            if date <= today:
                candidates.append((date, path))
    candidates.sort(reverse=True)
    keep = set()
    weeks, months = set(), set()
    current_week = today - dt.timedelta(days=(today.weekday() + 1) % 7)
    for date, path in candidates:
        week = date - dt.timedelta(days=(date.weekday() + 1) % 7)
        month_age = (today.year - date.year) * 12 + today.month - date.month
        if (today - date).days < 7:
            keep.add(path)
        if (current_week - week).days < 28 and week not in weeks:
            keep.add(path)
            weeks.add(week)
        if month_age < 12 and (date.year, date.month) not in months:
            keep.add(path)
            months.add((date.year, date.month))
    if candidates:
        keep.add(candidates[0][1])
    return [path for _, path in candidates if path not in keep]


def backup(state):
    database = os.environ["BACKUP_DATABASE"]
    if not re.fullmatch(r"[A-Za-z0-9_-]+", database):
        raise RuntimeError("Nama database backup tidak valid")
    certificate = os.getenv("BACKUP_ENCRYPTION_CERTIFICATE")
    if not certificate:
        raise RuntimeError("Sertifikat enkripsi backup belum dikonfigurasi")
    root = mounted_root("BACKUP_PRIMARY_MOUNT")
    secondary = mounted_root("BACKUP_SECONDARY_MOUNT") if os.getenv("BACKUP_SECONDARY_MOUNT") else None
    if secondary is not None and root.stat().st_dev == secondary.stat().st_dev:
        raise RuntimeError("Salinan kedua harus berada di filesystem terpisah")
    ensure_space(root, (state.get("last_success") or {}).get("size", 0))
    filename = f"{database}_{now():%Y%m%dT%H%M%S}_{uuid.uuid4().hex[:12]}"
    partial = root / (filename + ".partial")
    target = root / (filename + ".bak")
    # Both paths must refer to the same mounted directory, as seen by SQL Server and Linux.
    server_dir = os.environ["BACKUP_SQL_DIRECTORY"]
    separator = "\\" if "\\" in server_dir else "/"
    server_path = sql_string(server_dir.rstrip("/\\") + separator + partial.name)
    options = ["COPY_ONLY", "CHECKSUM", "STOP_ON_ERROR"]
    if os.getenv("BACKUP_COMPRESSION", "1") == "1":
        options.append("COMPRESSION")
    options.append(f"ENCRYPTION (ALGORITHM = AES_256, SERVER CERTIFICATE = {sql_identifier(certificate)})")
    try:
        sql(f"BACKUP DATABASE {sql_identifier(database)} TO DISK = {server_path} WITH " + ", ".join(options) + ";")
        sql(f"RESTORE VERIFYONLY FROM DISK = {server_path} WITH CHECKSUM, STOP_ON_ERROR;")
        if not partial.is_file() or partial.stat().st_size == 0:
            raise RuntimeError("File backup tidak terlihat pada mount")
        size = partial.stat().st_size
        partial.replace(target)
    except Exception:
        # Failed or interrupted SQL operations must never appear as verified .bak files.
        partial.unlink(missing_ok=True)
        raise
    if secondary is not None:
        replicate(target, secondary / target.name)
    for directory in filter(None, (root, secondary)):
        for expired in expired_files(directory, database, now().date()):
            expired.unlink()
        # Interrupted jobs leave uniquely named partial files. Remove only old ones.
        for entry in directory.glob(f"{database}_*.partial"):
            if re.fullmatch(re.escape(database) + r"_\d{8}T\d{6}_[a-f0-9]{12}\.partial", entry.name):
                if entry.is_file() and time.time() - entry.stat().st_mtime > 7 * 86400:
                    entry.unlink()
    return {"file": target.name, "size": size, "secondary": secondary is not None, "encryption": "AES-256"}


def schedule_day(at):
    return (at - dt.timedelta(hours=1)).date().isoformat()


def tick(state):
    at = now()
    day = schedule_day(at)
    active = state.get("active")
    if active and active["attempts"] >= MAX_ATTEMPTS:
        interrupted = dict(state.get("current", {}), status="failed",
                           at=at.isoformat(), message="Backup terhenti sebelum selesai.",
                           duration=round(at.timestamp() - active["started"]))
        state["current"] = interrupted
        state["history"] = [interrupted] + state.get("history", [])[:99]
        active = None
        state["active"] = None
        save(state)
    if active and at.timestamp() < active.get("retry_after", active["started"] + RETRY_SECONDS):
        return
    if not active:
        daily_due = state.get("scheduled_day") != day
        manual_due = REQUEST.exists()
        last_attempt = state.get("current", {}).get("at")
        if not daily_due and last_attempt:
            manual_due = manual_due and at.timestamp() - dt.datetime.fromisoformat(last_attempt).timestamp() >= RETRY_SECONDS
        if not daily_due and not manual_due:
            return
        active = {"kind": "Harian" if daily_due else "Manual", "attempts": 0, "started": 0}
        if daily_due:
            state["scheduled_day"] = day
        state["active"] = active
        save(state)
        REQUEST.unlink(missing_ok=True)
    active["attempts"] += 1
    active["started"] = at.timestamp()
    active["retry_after"] = at.timestamp() + RETRY_SECONDS
    state["current"] = {"status": "running", "at": at.isoformat(), "kind": active["kind"],
                        "attempt": active["attempts"]}
    save(state)
    record = dict(state["current"])
    try:
        result = backup(state)
        record.update(result, status="success", at=now().isoformat())
        state["active"] = None
        LOG.info("Backup terverifikasi: %s (%s bytes)", result["file"], result["size"])
    except Exception as error:
        # Only controlled RuntimeError messages are published; no environment or SQL output.
        message = str(error) if type(error) is RuntimeError else "Operasi backup gagal; periksa journal layanan."
        record.update(status="failed", at=now().isoformat(), message=message)
        LOG.error("Backup gagal: %s (%s)", message, type(error).__name__)
        if active["attempts"] >= MAX_ATTEMPTS:
            state["active"] = None
        else:
            active["retry_after"] = now().timestamp() + RETRY_SECONDS
    record["duration"] = round(now().timestamp() - at.timestamp())
    if record["status"] == "success":
        state["last_success"] = record.copy()
    state["current"] = record
    state["history"] = [record] + state.get("history", [])[:99]
    save(state)
    if record["status"] == "failed":
        raise SystemExit(1)


def main():
    import fcntl

    logging.basicConfig(level=logging.INFO, format="%(levelname)s %(message)s")
    with (STATE / "runner.lock").open("a") as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return
        state = json.loads(STATUS.read_text()) if STATUS.exists() else {}
        tick(state)


if __name__ == "__main__":
    main()
