import unittest
from check_go_osv import check, inventory


def report(*records):
    return {"SchemaVersion": 2, "Results": [dict(Type="gobinary", Target=f"tool{i}", Packages=packages)
                                           for i, packages in enumerate(records)]}


class GoOsvTest(unittest.TestCase):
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
