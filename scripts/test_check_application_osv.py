import unittest
from check_application_osv import inventory, check


def locks():
    composer = {"packages": [{"name": "vendor/dep", "version": "v1.0.0"}],
                "packages-dev": [{"name": "vendor/dev", "version": "2.0.0"}]}
    npm = {"lockfileVersion": 3, "packages": {"": {}, "node_modules/@scope/dep": {"version": "1.0.0"},
           "node_modules/wrapper/node_modules/@scope/dep": {"version": "1.0.0"}}}
    return composer, npm


class ApplicationOsvTest(unittest.TestCase):
    def test_exact_lock_versions_and_deduplication(self):
        packages = inventory(*locks())
        self.assertEqual(len(packages), 3)
        self.assertEqual(packages[("npm", "@scope/dep", "1.0.0")], {"node-locked"})
        result = check(packages, lambda queries: {"results": [{} for _ in queries]})
        self.assertEqual(result["packageVersions"], 3)
        self.assertEqual(result["findings"], [])

    def test_positive_and_incomplete_query(self):
        packages = inventory(*locks())
        result = check(packages, lambda queries: {"results": [{"vulns": [{"id": "GHSA-example"}]} for _ in queries]})
        self.assertEqual(len(result["findings"]), 3)
        for response in ({}, {"results": []}, {"results": [{"next_page_token": "next"}, {}, {}]}):
            with self.assertRaises(ValueError):
                check(packages, lambda _: response)

    def test_missing_or_local_lock_entries_fail_closed(self):
        c, n = locks()
        c["packages"][0]["version"] = "file:private"
        with self.assertRaises(ValueError):
            inventory(c, n)
        c, n = locks()
        n["packages"]["node_modules/local"] = {"link": True}
        with self.assertRaises(ValueError):
            inventory(c, n)
        c, n = locks()
        c["packages-dev"] = []
        with self.assertRaises(ValueError):
            inventory(c, n)


if __name__ == "__main__":
    unittest.main()
