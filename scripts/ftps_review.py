"""Exercise backup and rollback with fixed text fixtures in an isolated FTPS account.

The local suite exercises run_simulation through a filesystem-backed FTP client.
"""

import ssl
from contextlib import contextmanager, suppress
from ftplib import FTP_TLS, all_errors
from hashlib import sha256
from io import BytesIO
from threading import Lock
from uuid import uuid4


_TARGET = "review-dummy.txt"
_BACKUP = "review-dummy.backup.txt"
_STAGED = "review-dummy.incoming.txt"
_RESTORE = "review-dummy.restore.txt"
_PREVIOUS = b"DaxiaPro rollback simulation: previous dummy file\n"
_REPLACEMENT = b"DaxiaPro rollback simulation: replacement dummy file\n"
_ALLOWED_WRITES = {
    _TARGET: _PREVIOUS,
    _BACKUP: _PREVIOUS,
    _STAGED: _REPLACEMENT,
    _RESTORE: _PREVIOUS,
}
_FTPS_ERRORS = all_errors + (ValueError,)


class ReviewError(RuntimeError):
    """A simulation operation failed."""


class IntegrityError(ReviewError):
    """The downloaded file did not match the expected state."""


class RollbackError(ReviewError):
    """Rollback could not be verified and the scratch directory was retained."""


class _ForcedFailure(ReviewError):
    pass


class FTPSReviewStorage:
    """Use one fresh directory per instance at the root of a dedicated FTPS account."""

    def __init__(self, host: str, port: int, username: str, password: str):
        self._host = host
        self._port = port
        self._username = username
        self._password = password
        self._directory = f"/daxiapro-rollback-{uuid4().hex}"
        self._start_lock = Lock()
        self._started = False
        self._created = False
        self._owned_files: set[str] = set()

    @property
    def directory(self) -> str:
        """The generated scratch path, which is safe to include in diagnostics."""
        return self._directory

    @contextmanager
    def _session(self, operation: str, *, in_scratch: bool = True):
        if in_scratch and not self._created:
            raise ReviewError("No scratch directory has been created by this storage instance")

        # A fresh control connection avoids stale replies after an interrupted data transfer.
        ftp = None
        try:
            context = ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
            context.minimum_version = ssl.TLSVersion.TLSv1_2
            context.load_default_certs()
            ftp = FTP_TLS(context=context, timeout=30)
            ftp.connect(self._host, self._port)
            ftp.auth()
            ftp.login(self._username, self._password)
            ftp.prot_p()
            if ftp.pwd() != "/":
                raise ReviewError("Unexpected FTPS login directory")
            if in_scratch:
                ftp.cwd(self._directory)
                if ftp.pwd() != self._directory:
                    raise ReviewError("Unexpected FTPS scratch directory")
            yield ftp
        except _FTPS_ERRORS:
            # FTP replies and connection exceptions can contain connection details.
            raise ReviewError(f"Secure FTPS operation failed ({operation})") from None
        finally:
            if ftp is not None:
                with suppress(OSError):
                    ftp.close()

    def _create(self) -> None:
        with self._start_lock:
            if self._started:
                raise ReviewError("Each storage instance supports one simulation run")
            self._started = True
        with self._session("create scratch directory", in_scratch=False) as ftp:
            ftp.mkd(self._directory)
        self._created = True

    @staticmethod
    def _files(ftp: FTP_TLS) -> set[str]:
        files = set()
        try:
            for name, facts in ftp.mlsd(facts=["type"]):
                entry_type = facts.get("type", "").lower()
                if not name or not entry_type:
                    raise ReviewError("FTPS MLSD returned an entry without a name or type")
                if name in _ALLOWED_WRITES:
                    if entry_type != "file" or name in files:
                        raise ReviewError(f"Unexpected FTPS directory entry for {name}")
                    files.add(name)
        except _FTPS_ERRORS:
            raise ReviewError("FTPS MLSD with type facts is required for the review simulation") from None
        return files

    def _read(self, name: str) -> bytes | None:
        if name not in _ALLOWED_WRITES:
            raise ReviewError("Read path is outside the dummy file allowlist")
        with self._session(f"read {name}") as ftp:
            # A failed RETR is ambiguous. Only a successful listing can establish absence.
            if name not in self._files(ftp):
                return None
            content = BytesIO()

            def collect(chunk: bytes) -> None:
                if content.tell() + len(chunk) > 1024:
                    raise IntegrityError(f"Dummy file exceeds the size limit ({name})")
                content.write(chunk)

            ftp.retrbinary(f"RETR {name}", collect)
            return content.getvalue()

    def _write(self, name: str, content: bytes) -> None:
        if name not in _ALLOWED_WRITES or content != _ALLOWED_WRITES[name]:
            raise ReviewError("Write is outside the allowed dummy paths or contents")
        with self._session(f"write {name}") as ftp:
            if name in self._files(ftp):
                raise ReviewError(f"Refusing to overwrite an existing scratch file ({name})")
            self._owned_files.add(name)
            ftp.storbinary(f"STOR {name}", BytesIO(content))

    def _promote(self, name: str) -> None:
        if name not in (_STAGED, _RESTORE):
            raise ReviewError("Rename source is outside the dummy file allowlist")
        with self._session(f"rename {name} to {_TARGET}") as ftp:
            files = self._files(ftp)
            if name not in files or name not in self._owned_files:
                raise ReviewError(f"Missing rename source ({name})")
            if _TARGET in files and _TARGET not in self._owned_files:
                raise ReviewError(f"Refusing to replace an unowned file ({_TARGET})")
            self._owned_files.add(_TARGET)
            try:
                ftp.rename(name, _TARGET)
            except _FTPS_ERRORS:
                requirement = ". Rename-over-existing is required" if _TARGET in files else ""
                raise ReviewError(f"Could not rename {name} to {_TARGET}{requirement}") from None
            self._owned_files.remove(name)

    def _delete_target(self) -> None:
        with self._session(f"delete {_TARGET}") as ftp:
            if _TARGET in self._owned_files and _TARGET in self._files(ftp):
                ftp.delete(_TARGET)
                self._owned_files.remove(_TARGET)

    def _cleanup(self) -> None:
        with self._session(f"clean {self._directory}") as ftp:
            if self._owned_files:
                for name in sorted(self._owned_files & self._files(ftp)):
                    ftp.delete(name)
                    self._owned_files.remove(name)
            ftp.cwd("/")
            if ftp.pwd() != "/":
                raise ReviewError("Unexpected FTPS directory before scratch removal")
            # RMD fails if the directory contains any unowned entries.
            ftp.rmd(self._directory)
        self._created = False
        self._owned_files.clear()


def _verify(storage: FTPSReviewStorage, name: str, expected: bytes | None) -> bytes | None:
    actual = storage._read(name)
    if actual is None and expected is None:
        return None
    if (
        actual is None
        or expected is None
        or sha256(actual).digest() != sha256(expected).digest()
    ):
        raise IntegrityError(f"Unexpected state or SHA256 mismatch ({name})")
    return actual


def _upload_verified(storage: FTPSReviewStorage, name: str, content: bytes) -> None:
    storage._write(name, content)
    _verify(storage, name, content)


def _rollback(storage: FTPSReviewStorage, previous: bytes | None, promotion_attempted: bool) -> None:
    try:
        _verify(storage, _TARGET, previous)
        return
    except ReviewError:
        if not promotion_attempted:
            raise

    if previous is not None:
        # Preserve the verified backup until the restored target has passed verification.
        backup = _verify(storage, _BACKUP, previous)
        assert backup is not None
        _upload_verified(storage, _RESTORE, backup)

    change_error = None
    try:
        if previous is None:
            storage._delete_target()
        else:
            storage._promote(_RESTORE)
    except ReviewError as error:
        # The change may have taken effect even if its reply was lost.
        change_error = error

    try:
        _verify(storage, _TARGET, previous)
    except ReviewError as error:
        raise error from change_error


def run_simulation(
    storage: FTPSReviewStorage, *, seed_previous: bool = True, force_rollback: bool = True
) -> None:
    """Verify replacement, optionally force a failure, and verify rollback and cleanup.

    Transfer failures are reported even after successful recovery. If recovery
    cannot be verified, the isolated directory is retained for inspection.
    """
    storage._create()
    failure = None
    try:
        if seed_previous:
            storage._write(_TARGET, _PREVIOUS)
        previous = _verify(storage, _TARGET, _PREVIOUS if seed_previous else None)
        if previous is not None:
            _upload_verified(storage, _BACKUP, previous)

        promotion_attempted = False
        try:
            _upload_verified(storage, _STAGED, _REPLACEMENT)
            promotion_attempted = True
            storage._promote(_STAGED)
            _verify(storage, _TARGET, _REPLACEMENT)
            if force_rollback:
                raise _ForcedFailure("Intentional failure after verifying the replacement")
        except ReviewError as error:
            try:
                _rollback(storage, previous, promotion_attempted)
            except ReviewError as recovery_error:
                raise RollbackError(
                    f"Could not verify rollback in {storage.directory}"
                ) from recovery_error
            if not isinstance(error, _ForcedFailure):
                raise
    except ReviewError as error:
        failure = error
        raise
    finally:
        if not isinstance(failure, RollbackError):
            try:
                storage._cleanup()
            except ReviewError as error:
                raise error from failure
