import hashlib
import json
from pathlib import Path
import tempfile
import unittest

from hardened_toolchain_artifact import TOOLS, context, pinned_digests, transfer, verify, verify_tool


class ArtifactTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.source = self.root / "source"
        self.source.mkdir()
        header = bytearray(b"\x7fELF\x02\x01\x01" + b"\0" * 13)
        header[18:20] = (62).to_bytes(2, "little")
        self.expected = {}
        for name in TOOLS:
            contents = header + name.encode()
            (self.source / name).write_bytes(contents)
            self.expected[name] = hashlib.sha256(contents).hexdigest()
        self.pinned = self.root / "SHA256SUMS"
        self.pinned.write_text("".join(f"{self.expected[name]}  {name}\n" for name in TOOLS))
        self.workflow = context("a" * 40, "12345", "2", "amd64")
        self.artifact = self.root / "artifact"

    def test_roundtrip(self):
        expected = pinned_digests(self.pinned)
        verify(self.source, expected, "amd64")
        transfer(self.source, self.artifact, expected, self.workflow, True)
        output = self.root / "verified"
        transfer(self.artifact, output, expected, self.workflow, False)
        verify(output, expected, "amd64")
        self.assertTrue((output / "trivy").stat().st_mode & 0o100)

    def test_wrong_workflow_context(self):
        transfer(self.source, self.artifact, self.expected, self.workflow, True)
        for key, value in (("commit", "b" * 40), ("run_id", "32"), ("attempt", "1"), ("architecture", "arm64")):
            with self.subTest(key=key):
                output = self.root / "rejected"
                with self.assertRaises(ValueError):
                    transfer(self.artifact, output, self.expected, self.workflow | {key: value}, False)
                self.assertFalse(output.exists())

    def test_wrong_digest_no_partial_output(self):
        transfer(self.source, self.artifact, self.expected, self.workflow, True)
        (self.artifact / "gitleaks").write_bytes((self.artifact / "gitleaks").read_bytes() + b"altered")
        output = self.root / "rejected"
        with self.assertRaises(ValueError):
            transfer(self.artifact, output, self.expected, self.workflow, False)
        self.assertFalse(output.exists())

    def test_symlink_and_extra_member_rejected(self):
        transfer(self.source, self.artifact, self.expected, self.workflow, True)
        output = self.root / "rejected"
        extra = self.artifact / "unexpected"
        extra.write_text("unexpected")
        with self.assertRaises(ValueError):
            transfer(self.artifact, output, self.expected, self.workflow, False)
        extra.unlink()
        (self.artifact / "actionlint").unlink()
        (self.artifact / "actionlint").symlink_to(self.source / "actionlint")
        with self.assertRaises(OSError):
            transfer(self.artifact, output, self.expected, self.workflow, False)
        self.assertFalse(output.exists())

    def test_wrong_elf_native_architecture(self):
        with self.assertRaises(ValueError):
            verify(self.source, self.expected, "arm64")

    def test_selected_tool_is_independently_verified(self):
        (self.source / "trivy").unlink()
        verify_tool(self.source, self.expected, "amd64", "docker-compose")
        with self.assertRaises(OSError):
            verify_tool(self.source, self.expected, "amd64", "trivy")
        with self.assertRaises(ValueError):
            verify_tool(self.source, self.expected, "amd64", "../foreign")
        (self.source / "docker-compose").write_bytes(b"corrupt")
        with self.assertRaises(ValueError):
            verify_tool(self.source, self.expected, "amd64", "docker-compose")

    def test_k6_is_a_required_verified_native_artifact(self):
        expected = pinned_digests(self.pinned)
        self.assertIn("k6", expected)
        verify_tool(self.source, expected, "amd64", "k6")
        (self.source / "k6").unlink()
        with self.assertRaises(OSError):
            verify(self.source, expected, "amd64")

    def test_pinned_manifest_must_be_exact(self):
        with self.pinned.open("a") as out:
            out.write(f"{self.expected['trivy']}  trivy\n")
        with self.assertRaises(ValueError):
            pinned_digests(self.pinned)


if __name__ == "__main__":
    unittest.main()
