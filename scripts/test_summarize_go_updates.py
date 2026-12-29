import json
import tempfile
import unittest
from pathlib import Path
from summarize_go_updates import LOCKS, modules, report


def stream(*data):
    return "\n".join(json.dumps(item) for item in data)


class GoInventoryTest(unittest.TestCase):
    def test_inventory_and_update(self):
        with tempfile.TemporaryDirectory() as temp:
            directory = Path(temp)
            for name in LOCKS:
                (directory / f"{name}.json").write_text(stream(
                    {"Path": "main", "Main": True},
                    {"Path": "dep", "Version": "v1.0.0", "Update": {"Version": "v1.1.0"}},
                    {"Path": "other", "Version": "v1.0.0"}))
            result, graph = report(directory)
            self.assertEqual(set(result), set(LOCKS))
            self.assertEqual(result["actionlint"]["modules"], 2)
            self.assertEqual(result["actionlint"]["review"][0]["available"], "v1.1.0")
            self.assertEqual(graph[("dep", "v1.0.0")], set(LOCKS))

    def test_reject_incomplete_or_duplicate_inventory(self):
        root = {"Path": "main", "Main": True}
        dep = {"Path": "dep", "Version": "v1.0.0"}
        for data in (stream(root), stream(dep), stream(root, dep, dep), stream(root, {"Path": "bad"}),
                     stream(root, dep | {"Error": {"Err": "resolver error"}}), "{broken"):
            with self.subTest(data=data), self.assertRaises((ValueError, KeyError)):
                modules(data)


if __name__ == "__main__":
    unittest.main()
