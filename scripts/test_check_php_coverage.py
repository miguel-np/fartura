import tempfile
import unittest
from pathlib import Path

from check_php_coverage import verify


class CoverageGateTest(unittest.TestCase):
    def test_exact_floor_measured_baseline_and_below_floor(self):
        with tempfile.TemporaryDirectory() as directory:
            report = Path(directory) / 'coverage.xml'
            for covered, total, passes in [
                (850, 1000, True),
                (4905, 5749, True),
                (849, 1000, False),
                (84999, 100000, False),
                (3619, 5028, False),
                (0, 0, False),
                (1001, 1000, False),
            ]:
                report.write_text(f'<coverage><project><metrics statements="{total}" coveredstatements="{covered}"/></project></coverage>')
                with self.subTest(covered=covered, total=total):
                    if passes:
                        self.assertEqual(verify(report), (covered, total))
                    else:
                        with self.assertRaises(ValueError):
                            verify(report)

    def test_missing_ambiguous_or_malformed_metrics_fail(self):
        with tempfile.TemporaryDirectory() as directory:
            report = Path(directory) / 'coverage.xml'
            for content in ['<coverage/>', '<coverage><project><metrics/><metrics/></project></coverage>', '<other/>']:
                report.write_text(content)
                with self.subTest(content=content), self.assertRaises(ValueError):
                    verify(report)


if __name__ == '__main__':
    unittest.main()
