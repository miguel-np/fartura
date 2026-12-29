import os
import pathlib
import subprocess
import tempfile
import unittest

SCRIPT = pathlib.Path(__file__).with_name('verify_docker_engine_ready.sh')
PIN = '29.10.2'
FAKE_COMMAND = r'''#!/bin/sh
set -eu
command=${0##*/}
printf '%s %s\n' "$command" "$*" >> "$FAKE_ROOT/calls"
state="$FAKE_ROOT/state"
case "$command" in
    sleep) exit 0 ;;
    docker)
        [ "$*" = '--host unix:///var/run/docker.sock version --format {{.Client.Version}} {{.Server.Version}}' ] || exit 2
        [ "$(cat "$state")" != 'unavailable' ] || exit 1
        cat "$state"
        ;;
    sudo)
        case "$1 $2" in
            'systemctl is-active') [ "$(cat "$state")" != 'unavailable' ] ;;
            'systemctl reset-failed') exit 0 ;;
            'systemctl restart')
                count=0
                if [ -f "$FAKE_ROOT/restarts" ]; then count=$(cat "$FAKE_ROOT/restarts"); fi
                count=$((count + 1))
                printf '%s' "$count" > "$FAKE_ROOT/restarts"
                if [ "$FAKE_SCENARIO" = 'retry' ] && [ "$count" -eq 1 ]; then exit 1; fi
                case "$FAKE_SCENARIO" in
                    wrong-server|wrong-client) ;;
                    *) printf '29.10.2 29.10.2' > "$state" ;;
                esac
                ;;
            *) printf 'synthetic service diagnostics\n' ;;
        esac
        ;;
    *) exit 2 ;;
esac
'''


class DockerEngineReadyTest(unittest.TestCase):
    def run_scenario(self, scenario, state):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            (root / 'state').write_text(state)
            for name in ('sudo', 'docker', 'sleep'):
                command = root / name
                command.write_text(FAKE_COMMAND)
                command.chmod(0o755)
            env = dict(os.environ, PATH=f'{root}:{os.environ["PATH"]}', FAKE_ROOT=directory, FAKE_SCENARIO=scenario)
            result = subprocess.run(['sh', str(SCRIPT), PIN], env=env, text=True, capture_output=True, timeout=30)
            calls = (root / 'calls').read_text() if (root / 'calls').exists() else ''
            return result, calls

    def test_existing_pinned_local_engine_does_not_restart(self):
        result, calls = self.run_scenario('healthy', f'{PIN} {PIN}')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertNotIn('systemctl restart', calls)
        self.assertIn('verified', result.stdout)

    def test_outdated_or_unavailable_daemon_is_recovered(self):
        for state in (f'{PIN} 28.0.4', 'unavailable'):
            with self.subTest(state=state):
                result, calls = self.run_scenario('recover', state)
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertEqual(calls.count('systemctl restart'), 1)

    def test_intermediate_restart_failure_is_diagnosed_and_bounded(self):
        result, calls = self.run_scenario('retry', 'unavailable')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(calls.count('systemctl restart'), 2)
        self.assertIn('sudo journalctl', calls)

    def test_wrong_version_on_either_side_fails_closed(self):
        for scenario, state in [('wrong-server', f'{PIN} 28.0.4'), ('wrong-client', f'28.0.4 {PIN}')]:
            with self.subTest(scenario=scenario):
                result, calls = self.run_scenario(scenario, state)
                self.assertNotEqual(result.returncode, 0)
                self.assertEqual(calls.count('systemctl restart'), 2)
                self.assertIn('sudo journalctl', calls)
                self.assertNotIn('verified', result.stdout)


if __name__ == '__main__':
    unittest.main()
