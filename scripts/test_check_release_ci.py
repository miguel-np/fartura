import copy
import unittest
from check_release_ci import REQUIRED_JOBS, approved_jobs, approved_run

COMMIT = "a" * 40


def run(identity=123, **changes):
    return dict(id=identity, run_attempt=1, head_sha=COMMIT, head_branch="main",
                event="push", path=".github/workflows/ci.yml", status="completed",
                conclusion="success") | changes


def result(*runs):
    return {"total_count": len(runs), "workflow_runs": list(runs)}


def jobs():
    return {"total_count": len(REQUIRED_JOBS), "jobs": [
        dict(name=name, run_id=123, run_attempt=1, head_sha=COMMIT,
             status="completed", conclusion="success") for name in REQUIRED_JOBS]}


class ReleaseCiTest(unittest.TestCase):
    def test_exact_main_push_and_latest_recheck(self):
        self.assertEqual(approved_run(result(run()), COMMIT), (123, 1))
        self.assertEqual(approved_run(result(run(), run(124, event="schedule")), COMMIT), (124, 1))

    def test_failed_or_pending_latest_cannot_use_older_success(self):
        for change in (dict(conclusion="failure"), dict(status="in_progress", conclusion=None)):
            with self.assertRaises(ValueError):
                approved_run(result(run(), run(124, event="schedule", **change)), COMMIT)

    def test_wrong_commit_branch_workflow_or_event_cannot_authorize(self):
        for change in (dict(head_sha="b" * 40), dict(head_branch="feature"), dict(event="pull_request"),
                       dict(path=".github/workflows/other.yml"), dict(conclusion="failure")):
            with self.assertRaises(ValueError):
                approved_run(result(run(**change)), COMMIT)

    def test_missing_postmerge_or_truncated_list(self):
        with self.assertRaises(ValueError):
            approved_run(result(run(event="schedule")), COMMIT)
        truncated = result(run()) | {"total_count": 1000}
        with self.assertRaises(ValueError):
            approved_run(truncated, COMMIT)

    def test_all_exact_jobs_required(self):
        approved_jobs(jobs(), 123, 1, COMMIT)
        for change in (dict(conclusion="skipped"), dict(status="in_progress"), dict(run_attempt=2),
                       dict(run_id=124), dict(head_sha="b"*40)):
            altered = jobs()
            altered["jobs"][0].update(change)
            with self.assertRaises(ValueError):
                approved_jobs(altered, 123, 1, COMMIT)
        missing = jobs()
        missing["jobs"].pop()
        missing["total_count"] -= 1
        with self.assertRaises(ValueError):
            approved_jobs(missing, 123, 1, COMMIT)
        duplicate = copy.deepcopy(jobs())
        duplicate["jobs"][0]["name"] = duplicate["jobs"][1]["name"]
        with self.assertRaises(ValueError):
            approved_jobs(duplicate, 123, 1, COMMIT)


if __name__ == "__main__":
    unittest.main()
