import unittest
from check_go_osv import RETRY_ID, TRACE_MODULE, blocking_findings, check, inventory


def report(*records):
    return {"SchemaVersion": 2, "Results": [dict(Type="gobinary", Target=f"tool{i}", Packages=packages)
                                           for i, packages in enumerate(records)]}


def historical_record():
    return {"id": RETRY_ID, "aliases": ["CVE-2026-162186"], "affected": [{
        "package": {"name": TRACE_MODULE, "ecosystem": "Go"},
        "ranges": [{"type": "ECOSYSTEM", "events": [{"introduced": "1.0.0-RC1"}]}],
        "database_specific": {"last_known_affected_version_range": "< 1.3.0"},
    }]}


class GoOsvTest(unittest.TestCase):
    def test_only_confirmed_historical_parent_is_out_of_range(self):
        parent = {"module": TRACE_MODULE, "version": "v1.48.0", "advisory": RETRY_ID, "targets": ["caddy"]}
        blocked = [{**parent, "version": "v1.2.0"}, {**parent, "version": "v1.49.0"},
                   {**parent, "advisory": "GO-other"}, {**parent, "module": TRACE_MODULE + "/otlptracegrpc"}]
        result = {"findings": [parent, *blocked]}
        self.assertEqual(blocking_findings(result, lambda _: historical_record()), blocked)
        self.assertEqual(result["findings"], [parent, *blocked])
        self.assertEqual(result["outOfRange"][0]["targets"], ["caddy"])

    def test_conflicting_or_missing_range_evidence_blocks(self):
        finding = {"module": TRACE_MODULE, "version": "v1.48.0", "advisory": RETRY_ID}
        for change in ({"database_specific": {}}, {"versions": ["1.48.0"]}, {"ranges": []},
                       {"database_specific": {"last_known_affected_version_range": "< 1.49.0"}}):
            record = historical_record()
            record["affected"][0].update(change)
            for pair in ((record, historical_record()), (historical_record(), record)):
                responses = iter(pair)
                self.assertEqual(blocking_findings({"findings": [finding]}, lambda _: next(responses)), [finding])
        record = historical_record()
        record["affected"] *= 2
        self.assertEqual(blocking_findings({"findings": [finding]}, lambda _: record), [finding])
        with self.assertRaises(OSError):
            blocking_findings({"findings": [finding]}, lambda _: self.unavailable())

    @staticmethod
    def unavailable():
        raise OSError("unavailable")

    def test_select_and_dedupe_actual_go_modules(self):
        package = {"Name": "github.com/example/tool", "Version": "v1.0.0+dirty"}
        linked = inventory(report([package], [package]), True)
        self.assertEqual(linked, {("github.com/example/tool", "v1.0.0"): {"tool0", "tool1"}})
        result = check(linked, lambda queries: {"results": [{} for _ in queries]})
        self.assertEqual(result["moduleVersions"], 1)
        self.assertEqual(result["findings"], [])

    def test_known_association_and_counts(self):
        linked = {("dep", "v1.0.0"): {"tool"}}
        result = check(linked, lambda _: {"results": [{"vulns": [{"id": "GO-2026-6888"}]}]})
        self.assertEqual(result["findings"], [{"module": "dep", "version": "v1.0.0", "targets": ["tool"], "advisory": "GO-2026-6888"}])

    def test_invalid_missing_incomplete_results_fail_closed(self):
        for data in ({"SchemaVersion": 2, "Results": []}, report([]), report([{"Name": "bad", "Version": ""}])):
            with self.assertRaises(ValueError):
                inventory(data, True)
        linked = {("dep", "v1"): {"tool"}}
        for response in ({}, {"results": []}, {"results": [{"next_page_token": "next"}]},
                         {"results": [{"error": "lookup failed"}]}, {"results": [{"vulns": None}]}):
            with self.subTest(response=response), self.assertRaises(ValueError):
                check(linked, lambda _: response)

    def test_all_batches_are_checked_without_losing_associations(self):
        linked = {(f"dep{i:03}", "v1.0.0"): {"tool"} for i in range(101)}
        batches = []

        def fetch(queries):
            batches.append(len(queries))
            return {"results": [{"vulns": [{"id": "GO-last"}]} if query["package"]["name"] == "dep100" else {}
                                for query in queries]}

        result = check(linked, fetch)
        self.assertEqual(batches, [100, 1])
        self.assertEqual(result["moduleVersions"], 101)
        self.assertEqual(result["findings"], [{"module": "dep100", "version": "v1.0.0", "targets": ["tool"], "advisory": "GO-last"}])

    def test_non_go_reports_do_not_query_the_api(self):
        linked = inventory({"SchemaVersion": 2, "Results": [{"Type": "alpine"}]}, False)
        result = check(linked, lambda _: self.fail("No network call expected"))
        self.assertEqual(result["moduleVersions"], 0)


if __name__ == "__main__":
    unittest.main()
