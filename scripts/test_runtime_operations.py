"""Non-Docker contract checks for refusing legacy rollback and image identity mismatches."""
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]


class RuntimeOperationsTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.bin = self.root / "bin"
        self.bin.mkdir()
        self.log = self.root / "docker.log"
        self.env = dict(os.environ, PATH=f"{self.bin}:{os.environ['PATH']}",
                        FARTURA_ROOT=str(self.root), DOCKER_LOG=str(self.log))
        self.legacy = self.root / "releases" / ("a" * 40)
        self.legacy.mkdir(parents=True)
        self.active = self.root / "releases" / ("b" * 40)
        self.active.mkdir()
        (self.legacy / ".env").write_text("FARTURA_DOMAIN=fixture.invalid\n")
        (self.root / "previous").symlink_to(self.legacy)
        (self.root / "current").symlink_to(self.active)
        self.command("git", """#!/bin/sh
case "$3" in
  rev-parse) printf '%s\\n' aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa ;;
  status) ;;
  *) exit 99 ;;
esac
""")
        self.command("docker", """#!/bin/sh
printf '%s\\n' "$*" >> "$DOCKER_LOG"
case "$*" in
  *"config --format json") cat "$MOCK_CONFIG" ;;
  *) exit 98 ;;
esac
""")

    def command(self, name, content):
        path = self.bin / name
        path.write_text(content)
        path.chmod(0o700)

    def test_legacy_rollback_rejected_before_any_image_launch_or_pointer_change(self):
        config = self.root / "config.json"
        config.write_text(json.dumps({"services": {
            name: {"image": "legacy:latest", "pull_policy": "always"}
            for name in ("app", "worker", "web", "database", "redis", "backup-cli")
        }}))
        self.env["MOCK_CONFIG"] = str(config)
        result = subprocess.run(["sh", str(ROOT / "ops/rollback.sh")],
                                env=self.env, cwd=ROOT, capture_output=True, text=True)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("Runtime image policy rejected", result.stderr)
        self.assertEqual((self.root / "current").resolve(), self.active)
        self.assertEqual(len(self.log.read_text().splitlines()), 1)
        self.assertIn("config --format json", self.log.read_text())

    def test_backup_preserves_dump_when_scan_cannot_complete(self):
        (self.active / ".env").write_text("FARTURA_DOMAIN=fixture.invalid\n")
        config = self.root / "config.json"
        config.write_text(json.dumps({"services": {
            name: {"image": image, "pull_policy": "never"}
            for name, image in (
                ("app", "fartura:" + "b" * 40), ("worker", "fartura:" + "b" * 40),
                ("web", "fartura-hardened-caddy:2.11.9-r1"),
                ("database", "fartura-hardened-postgres:17.12-r1"),
                ("redis", "fartura-hardened-redis:7.4.12-r1"),
                ("backup-cli", "amazon/aws-cli:2.44.9@sha256:3bf049eeb7a834034d466c5b3ccd7e7bd77a59ccbb6b47d1ddae058296bd01f1"),
            )
        }}))
        self.env["MOCK_CONFIG"] = str(config)
        # No real scanner or network in this synthetic failure test, including in CI.
        self.env.update(FARTURA_TOOLCHAIN_DIR="", GITHUB_ACTIONS="true")
        self.command("curl", "#!/bin/sh\nexit 1\n")
        self.command("docker", """#!/bin/sh
printf '%s\\n' "$*" >> "$DOCKER_LOG"
case "$*" in
  *"config --format json") cat "$MOCK_CONFIG" ;;
  "image inspect "*|"inspect --format "*) echo sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa ;;
  *"ps --status running -q database") echo fixture-container ;;
  *"pg_isready"*) ;;
  *"pg_dump"*) printf 'fixture dump' ;;
  *) exit 98 ;;
esac
""")
        result = subprocess.run(["sh", str(ROOT / "ops/backup.sh")],
                                env=self.env, cwd=ROOT, capture_output=True, text=True)
        self.assertNotEqual(result.returncode, 0)
        backups = list((self.root / "backups/daily").glob("*.dump"))
        self.assertEqual(len(backups), 1)
        self.assertEqual(backups[0].read_bytes(), b"fixture dump")
        self.assertTrue(backups[0].with_suffix(".dump.sha256").is_file())
        self.assertNotIn("run --rm", self.log.read_text())
        self.assertNotIn("up -d", self.log.read_text())

    def test_ci_scanner_never_falls_back_to_upstream(self):
        marker = self.root / "curl.log"
        self.env.update(GITHUB_ACTIONS="true", HARDENED_REPORT_DIR=str(self.root / "reports"),
                        CURL_LOG=str(marker))
        self.command("curl", "#!/bin/sh\nprintf 'unexpected request' > \"$CURL_LOG\"\nexit 1\n")
        for tool_dir in ("", str(self.root / "missing-toolchain")):
            with self.subTest(tool_dir=tool_dir):
                self.env["FARTURA_TOOLCHAIN_DIR"] = tool_dir
                result = subprocess.run(["sh", str(ROOT / "scripts/scan_hardened_images.sh"), "postgres"],
                                        env=self.env, cwd=ROOT, capture_output=True, text=True)
                self.assertNotEqual(result.returncode, 0)
                self.assertFalse(marker.exists())
                self.assertFalse(self.log.exists())

    def test_running_image_mismatch_rejected(self):
        self.command("docker", """#!/bin/sh
case "$1 $2" in
  "image inspect") echo sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa ;;
  "compose --project-name") echo fixture-container ;;
  "inspect --format") echo sha256:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb ;;
  *) exit 99 ;;
esac
""")
        result = subprocess.run(["sh", "-c",
                                 '. "$1"; PROJECT=fartura; RELEASE="$2"; runtime_verify_running database "$RUNTIME_POSTGRES"',
                                 "test", str(ROOT / "ops/runtime-images.sh"), str(self.active)],
                                env=self.env, cwd=ROOT, capture_output=True, text=True)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("Service image does not match", result.stderr)


if __name__ == "__main__":
    unittest.main()
