import unittest

from check_python_osv import inventory, lock_inventory
from check_application_osv import check


class PythonOsvTest(unittest.TestCase):
    def setUp(self):
        self.lock = lock_inventory("moto[server]==5.2.7 --hash=sha256:" + "a" * 64
                                   + "\nflask==3.1.3 --hash=sha256:" + "b" * 64)
        self.report = {"Results": [{"Type": "python-pkg", "Packages": [
            {"Name": "Moto", "Version": "5.2.7"}, {"Name": "Flask", "Version": "3.1.3"}
        ]}]}

    def test_exact_package_versions_and_pypi_advisories(self):
        packages = inventory(self.report, self.lock)
        result = check(packages, lambda queries: {"results": [
            {"vulns": [{"id": "test-advisory"}]} if q["package"]["name"] == "flask" else {}
            for q in queries]})
        self.assertEqual(2, result["packageVersions"])
        self.assertEqual("PyPI", result["findings"][0]["ecosystem"])
        self.assertEqual("flask", result["findings"][0]["name"])

    def test_missing_extra_or_changed_inventory_is_rejected(self):
        for packages in ([], [{"Name": "Moto", "Version": "5.2.7"}],
                         [{"Name": "Moto", "Version": "5.2.7"}, {"Name": "Flask", "Version": "3.1.2"}],
                         self.report["Results"][0]["Packages"] + [{"Name": "pip", "Version": "26.0"}]):
            with self.subTest(packages=packages), self.assertRaises(ValueError):
                inventory({"Results": [{"Type": "python-pkg", "Packages": packages}]}, self.lock)

    def test_unpinned_lock_is_rejected(self):
        with self.assertRaises(ValueError):
            lock_inventory("moto==5.2.7")


if __name__ == "__main__":
    unittest.main()
