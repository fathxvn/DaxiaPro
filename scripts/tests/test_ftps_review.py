"""Run from the repository root with python3 -B -m unittest discover -s scripts/tests -v."""

import ssl
import traceback
import unittest
from ftplib import error_perm
from pathlib import Path
from tempfile import TemporaryDirectory
from unittest.mock import Mock, call, patch

from scripts import ftps_review as review


class LocalServer:
    """Implement the FTPS client boundary using files under a temporary directory."""

    def __init__(self, root):
        self.root = root
        self.events = []
        self.faults = {}
        self.connections = 0
        self.closed_connections = 0
        self.login_directory = "/"

    def connect_client(self, *, context, timeout):
        assert context.verify_mode == ssl.CERT_REQUIRED
        assert context.check_hostname
        assert context.minimum_version == ssl.TLSVersion.TLSv1_2
        self.connections += 1
        return LocalClient(self)

    def perform(self, operation, path, action):
        self.events.append((operation, path.name))
        before = self.faults.pop((operation, path.name, "before"), None)
        if before:
            before(path)
        result = action()
        after = self.faults.pop((operation, path.name, "after"), None)
        if after:
            after(path)
        return result


class LocalClient:
    def __init__(self, server):
        self.server = server
        self.directory = server.login_directory
        self.control_secure = False
        self.authenticated = False
        self.data_secure = False

    def connect(self, host, port):
        pass

    def auth(self):
        self.control_secure = True

    def login(self, username, password):
        assert self.control_secure
        self.authenticated = True

    def prot_p(self):
        assert self.authenticated
        self.data_secure = True

    def pwd(self):
        return self.directory

    def cwd(self, directory):
        path = self.server.root / directory.lstrip("/")
        if not path.is_dir():
            raise error_perm("550 Cannot change directory")
        relative = path.resolve().relative_to(self.server.root)
        self.directory = "/" if relative == Path(".") else f"/{relative.as_posix()}"

    def _path(self, name):
        assert self.data_secure
        return self.server.root / self.directory.lstrip("/") / name

    def mkd(self, directory):
        path = self._path(directory.lstrip("/"))
        return self.server.perform("mkd", path, path.mkdir)

    def mlsd(self, *, facts):
        def entries():
            result = []
            for path in self._path("").iterdir():
                file_type = "file"
                if path.is_symlink():
                    file_type = "OS.unix=slink"
                elif path.is_dir():
                    file_type = "dir"
                result.append((path.name, {"type": file_type}))
            return result

        return self.server.perform("mlsd", self._path(""), entries)

    def storbinary(self, command, data):
        verb, name = command.split(" ", 1)
        assert verb == "STOR"
        path = self._path(name)
        self.server.perform("store", path, lambda: path.write_bytes(data.read()))

    def retrbinary(self, command, callback):
        verb, name = command.split(" ", 1)
        assert verb == "RETR"
        path = self._path(name)
        self.server.perform("retrieve", path, lambda: callback(path.read_bytes()))

    def rename(self, source, target):
        path = self._path(source)
        self.server.perform("rename", path, lambda: path.replace(self._path(target)))

    def delete(self, name):
        path = self._path(name)
        self.server.perform("delete", path, path.unlink)

    def rmd(self, directory):
        path = self._path(directory.lstrip("/"))
        self.server.perform("rmd", path, path.rmdir)

    def close(self):
        self.server.closed_connections += 1


class SimulationTests(unittest.TestCase):
    def setUp(self):
        temp = self.enterContext(TemporaryDirectory())
        self.root = Path(temp).resolve()
        self.sentinel = self.root / "unrelated.txt"
        self.sentinel.write_bytes(b"Unrelated dummy file\n")
        self.server = LocalServer(self.root)
        self.enterContext(patch.object(review, "FTP_TLS", side_effect=self.server.connect_client))
        self.storage = review.FTPSReviewStorage("test.invalid", 21, "fixture-user", "fixture-password")
        self.scratch = self.root / self.storage.directory.lstrip("/")
        self.target = self.scratch / review._TARGET
        self.backup = self.scratch / review._BACKUP

    def inject(self, operation, name, action, *, after=False):
        self.server.faults[operation, name, "after" if after else "before"] = action

    def assert_cleaned(self):
        self.assertEqual(set(self.root.iterdir()), {self.sentinel})
        self.assertEqual(self.sentinel.read_bytes(), b"Unrelated dummy file\n")
        self.assertEqual(self.server.connections, self.server.closed_connections)

    def expect_target_at_cleanup(self, expected):
        def check(path):
            self.assertEqual(path.read_bytes(), expected)

        return check

    def test_successful_replacement_with_verified_backup_and_staging(self):
        def check_promotion(path):
            self.assertEqual(self.backup.read_bytes(), review._PREVIOUS)
            self.assertEqual(path.read_bytes(), review._REPLACEMENT)
            self.assertEqual(self.target.read_bytes(), review._PREVIOUS)

        rename = ("rename", review._STAGED)
        self.inject(*rename, check_promotion)
        self.inject("delete", review._TARGET, self.expect_target_at_cleanup(review._REPLACEMENT))
        review.run_simulation(self.storage, force_rollback=False)
        events = self.server.events
        self.assertLess(events.index(("retrieve", review._BACKUP)), events.index(rename))
        self.assertLess(events.index(("retrieve", review._STAGED)), events.index(rename))
        self.assert_cleaned()

    def test_forced_failure_restores_original_and_verifies_it_before_cleanup(self):
        def check_restore(path):
            self.assertEqual(self.target.read_bytes(), review._REPLACEMENT)
            self.assertEqual(self.backup.read_bytes(), review._PREVIOUS)

        restore = ("rename", review._RESTORE)
        self.inject(*restore, check_restore)
        self.inject("delete", review._TARGET, self.expect_target_at_cleanup(review._PREVIOUS))
        review.run_simulation(self.storage)
        events = self.server.events
        self.assertIn(("retrieve", review._TARGET), events[events.index(restore) + 1 :])
        self.assert_cleaned()

    def test_forced_failure_without_previous_file_restores_absence(self):
        def check_deletion(path):
            self.assertEqual(path.read_bytes(), review._REPLACEMENT)
            self.assertFalse(self.backup.exists())

        self.inject("delete", review._TARGET, check_deletion)
        review.run_simulation(self.storage, seed_previous=False)
        self.assertEqual(self.server.events.count(("delete", review._TARGET)), 1)
        self.assertNotIn(("store", review._BACKUP), self.server.events)
        self.assert_cleaned()

    def test_interrupted_staging_upload_preserves_original_and_cleans_partial_file(self):
        def interrupt(path):
            path.write_bytes(b"Partial dummy upload\n")
            raise EOFError("Transfer interrupted")

        self.inject("store", review._STAGED, interrupt)
        self.inject("delete", review._TARGET, self.expect_target_at_cleanup(review._PREVIOUS))
        with self.assertRaisesRegex(review.ReviewError, "write review-dummy.incoming.txt"):
            review.run_simulation(self.storage)
        self.assertNotIn(("rename", review._STAGED), self.server.events)
        self.assertIn(("delete", review._STAGED), self.server.events)
        self.assert_cleaned()

    def test_staged_checksum_mismatch_keeps_original(self):
        self.inject("store", review._STAGED, self.corrupt, after=True)
        self.inject("delete", review._TARGET, self.expect_target_at_cleanup(review._PREVIOUS))
        with self.assertRaisesRegex(review.IntegrityError, "SHA256 mismatch"):
            review.run_simulation(self.storage)
        self.assertNotIn(("rename", review._STAGED), self.server.events)
        self.assert_cleaned()

    def test_backup_checksum_mismatch_stops_replacement(self):
        self.inject("store", review._BACKUP, self.corrupt, after=True)
        self.inject("delete", review._TARGET, self.expect_target_at_cleanup(review._PREVIOUS))
        with self.assertRaisesRegex(review.IntegrityError, "SHA256 mismatch"):
            review.run_simulation(self.storage)
        self.assertNotIn(("store", review._STAGED), self.server.events)
        self.assert_cleaned()

    def test_promoted_checksum_mismatch_restores_original(self):
        self.inject("rename", review._STAGED, lambda _: self.corrupt(self.target), after=True)
        self.inject("delete", review._TARGET, self.expect_target_at_cleanup(review._PREVIOUS))
        with self.assertRaisesRegex(review.IntegrityError, "SHA256 mismatch"):
            review.run_simulation(self.storage)
        self.assertIn(("rename", review._RESTORE), self.server.events)
        self.assert_cleaned()

    def test_lost_promotion_reply_still_restores_original(self):
        self.inject("rename", review._STAGED, self.lose_reply, after=True)
        self.inject("delete", review._TARGET, self.expect_target_at_cleanup(review._PREVIOUS))
        with self.assertRaisesRegex(review.ReviewError, "rename review-dummy.incoming.txt"):
            review.run_simulation(self.storage)
        self.assertIn(("rename", review._RESTORE), self.server.events)
        self.assert_cleaned()

    def test_rejected_promotion_verifies_original_without_rewriting_it(self):
        def reject(_):
            raise error_perm("550 Rename denied")

        self.inject("rename", review._STAGED, reject)
        self.inject("delete", review._TARGET, self.expect_target_at_cleanup(review._PREVIOUS))
        with self.assertRaisesRegex(review.ReviewError, "Rename-over-existing is required"):
            review.run_simulation(self.storage)
        self.assertNotIn(("store", review._RESTORE), self.server.events)
        self.assert_cleaned()

    def test_lost_restore_reply_is_resolved_by_verifying_original(self):
        self.inject("rename", review._RESTORE, self.lose_reply, after=True)
        review.run_simulation(self.storage)
        self.assert_cleaned()

    def test_lost_delete_reply_is_resolved_by_verifying_absence(self):
        self.inject("delete", review._TARGET, self.lose_reply, after=True)
        review.run_simulation(self.storage, seed_previous=False)
        self.assert_cleaned()

    def test_restore_checksum_mismatch_preserves_verified_backup(self):
        self.inject("rename", review._RESTORE, lambda _: self.corrupt(self.target), after=True)
        with self.assertRaisesRegex(review.RollbackError, self.storage.directory) as failure:
            review.run_simulation(self.storage)
        self.assertIsInstance(failure.exception.__cause__, review.IntegrityError)
        self.assertEqual(self.backup.read_bytes(), review._PREVIOUS)
        self.assertEqual(self.target.read_bytes(), b"Corrupt dummy file\n")
        self.assertNotIn(("rmd", self.scratch.name), self.server.events)

    def test_rollback_refuses_backup_corrupted_after_promotion(self):
        self.inject("rename", review._STAGED, lambda _: self.corrupt(self.backup), after=True)
        with self.assertRaisesRegex(review.RollbackError, self.storage.directory) as failure:
            review.run_simulation(self.storage)
        self.assertIsInstance(failure.exception.__cause__, review.IntegrityError)
        self.assertEqual(self.target.read_bytes(), review._REPLACEMENT)
        self.assertNotIn(("store", review._RESTORE), self.server.events)

    def test_ambiguous_listing_error_prevents_treating_target_as_absent(self):
        def deny_listing(_):
            raise error_perm("550 Permission denied")

        self.inject("mlsd", self.scratch.name, deny_listing)
        with self.assertRaisesRegex(review.ReviewError, "MLSD with type facts is required"):
            review.run_simulation(self.storage, seed_previous=False)
        self.assertNotIn(("store", review._STAGED), self.server.events)
        self.assert_cleaned()

    def test_unsupported_mlsd_fails_before_writes_and_removes_empty_scratch(self):
        with patch.object(LocalClient, "mlsd", side_effect=error_perm("502 MLSD unsupported")) as listing:
            with self.assertRaisesRegex(review.ReviewError, "MLSD with type facts is required"):
                review.run_simulation(self.storage)
        listing.assert_called_once_with(facts=["type"])
        self.assertEqual(self.server.events, [("mkd", self.scratch.name), ("rmd", self.scratch.name)])
        self.assert_cleaned()

    def test_incomplete_mlsd_entries_do_not_prove_absence(self):
        with patch.object(LocalClient, "mlsd", return_value=[("other-dummy.txt", {})]):
            with self.assertRaisesRegex(review.ReviewError, "entry without a name or type"):
                review.run_simulation(self.storage, seed_previous=False)
        self.assertEqual(self.server.events, [("mkd", self.scratch.name), ("rmd", self.scratch.name)])
        self.assert_cleaned()

    def test_rejected_rollback_rename_fails_and_reports_capability_failure(self):
        def reject(_):
            raise error_perm("550 Restore denied")

        self.inject("rename", review._RESTORE, reject)
        with self.assertRaises(review.RollbackError) as failure:
            review.run_simulation(self.storage)
        rendered = "".join(traceback.format_exception(failure.exception))
        self.assertIn("Rename-over-existing is required", rendered)
        self.assertNotIn("550 Restore denied", rendered)
        self.assertEqual(self.target.read_bytes(), review._REPLACEMENT)
        self.assertEqual(self.backup.read_bytes(), review._PREVIOUS)

    def test_cleanup_preserves_unrelated_and_unowned_allowlisted_files(self):
        unrelated = self.scratch / "other-dummy.txt"

        def add_unowned_files(_):
            unrelated.write_bytes(b"Unowned dummy file\n")
            self.backup.write_bytes(review._PREVIOUS)

        self.inject("store", review._STAGED, add_unowned_files, after=True)
        with self.assertRaisesRegex(review.ReviewError, "clean "):
            review.run_simulation(self.storage, seed_previous=False)
        self.assertEqual(set(self.scratch.iterdir()), {self.backup, unrelated})
        self.assertEqual(unrelated.read_bytes(), b"Unowned dummy file\n")
        self.assertEqual(self.backup.read_bytes(), review._PREVIOUS)

    def test_refuses_existing_scratch_directory_without_cleaning_it(self):
        self.scratch.mkdir()
        self.target.write_bytes(review._PREVIOUS)
        with self.assertRaisesRegex(review.ReviewError, "create scratch directory"):
            review.run_simulation(self.storage)
        self.assertEqual(self.target.read_bytes(), review._PREVIOUS)
        self.assertEqual(self.server.events, [("mkd", self.scratch.name)])

    def test_lost_mkdir_reply_leaves_unconfirmed_directory_untouched(self):
        self.inject("mkd", self.scratch.name, self.lose_reply, after=True)
        with self.assertRaisesRegex(review.ReviewError, "create scratch directory"):
            review.run_simulation(self.storage)
        self.assertEqual(self.server.events, [("mkd", self.scratch.name)])
        self.assertEqual(list(self.scratch.iterdir()), [])

    def test_storage_cannot_reuse_a_scratch_path(self):
        review.run_simulation(self.storage)
        operations = self.server.events.copy()
        with self.assertRaisesRegex(review.ReviewError, "one simulation run"):
            review.run_simulation(self.storage)
        self.assertEqual(self.server.events, operations)
        self.assert_cleaned()

    def test_rejects_traversal_unexpected_paths_and_unapproved_payloads(self):
        for name in (
            "../unrelated.txt",
            "/review-dummy.txt",
            "nested/review-dummy.txt",
            "review-dummy.txt\r\nNOOP",
            "unexpected.txt",
        ):
            with self.subTest(name=name):
                with self.assertRaises(review.ReviewError):
                    self.storage._read(name)
                with self.assertRaises(review.ReviewError):
                    self.storage._write(name, review._PREVIOUS)
                with self.assertRaises(review.ReviewError):
                    self.storage._promote(name)
        with self.assertRaisesRegex(review.ReviewError, "allowed dummy paths or contents"):
            self.storage._write(review._TARGET, b"Unapproved dummy text\n")
        self.assertEqual(self.server.connections, 0)

    def test_rejects_non_root_login_before_writes(self):
        self.server.login_directory = "/some-other-directory"
        with self.assertRaisesRegex(review.ReviewError, "Unexpected FTPS login directory"):
            review.run_simulation(self.storage)
        self.assertEqual(self.server.events, [])
        self.assert_cleaned()

    def test_rejects_unexpected_working_directory_after_cwd(self):
        with patch.object(LocalClient, "cwd"):
            with self.assertRaisesRegex(review.ReviewError, "Unexpected FTPS scratch directory"):
                review.run_simulation(self.storage)
        self.assertEqual(self.server.events, [("mkd", self.scratch.name)])
        self.assertEqual(list(self.scratch.iterdir()), [])

    def test_rejects_allowlisted_symlink_without_dereferencing_or_deleting_it(self):
        self.inject("mkd", self.scratch.name, lambda _: self.target.symlink_to(self.sentinel), after=True)
        with self.assertRaisesRegex(review.ReviewError, "clean ") as failure:
            review.run_simulation(self.storage, seed_previous=False)
        self.assertIn("Unexpected FTPS directory entry", str(failure.exception.__cause__))
        self.assertTrue(self.target.is_symlink())
        self.assertEqual(self.sentinel.read_bytes(), b"Unrelated dummy file\n")
        self.assertNotIn(("retrieve", review._TARGET), self.server.events)
        self.assertNotIn(("delete", review._TARGET), self.server.events)

    @staticmethod
    def corrupt(path):
        path.write_bytes(b"Corrupt dummy file\n")

    @staticmethod
    def lose_reply(_):
        raise EOFError("Transfer reply lost")


class TLSFailureTests(unittest.TestCase):
    def test_certificate_failure_stops_before_login_and_redacts_error(self):
        ftp = Mock()
        ftp.auth.side_effect = ssl.SSLCertVerificationError("fixture-password")
        with patch.object(review, "FTP_TLS", return_value=ftp) as client:
            storage = review.FTPSReviewStorage("test.invalid", 21, "fixture-user", "fixture-password")
            with self.assertRaises(review.ReviewError) as failure:
                review.run_simulation(storage)

        context = client.call_args.kwargs["context"]
        self.assertTrue(context.check_hostname)
        self.assertEqual(context.verify_mode, ssl.CERT_REQUIRED)
        self.assertEqual(ftp.method_calls, [call.connect("test.invalid", 21), call.auth(), call.close()])
        self.assertNotIn("fixture-password", "".join(traceback.format_exception(failure.exception)))

    def test_private_data_connection_is_required_before_directory_access(self):
        ftp = Mock()
        ftp.prot_p.side_effect = error_perm("534 fixture-user fixture-password")
        with patch.object(review, "FTP_TLS", return_value=ftp):
            storage = review.FTPSReviewStorage("test.invalid", 21, "fixture-user", "fixture-password")
            with self.assertRaises(review.ReviewError) as failure:
                review.run_simulation(storage)

        self.assertEqual(ftp.method_calls, [
            call.connect("test.invalid", 21), call.auth(), call.login("fixture-user", "fixture-password"),
            call.prot_p(), call.close(),
        ])
        rendered = "".join(traceback.format_exception(failure.exception))
        self.assertNotIn("fixture-user", rendered)
        self.assertNotIn("fixture-password", rendered)
