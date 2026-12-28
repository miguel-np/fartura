from copy import deepcopy
import unittest
from check_compose_ports import verify


class ComposePortPolicyTest(unittest.TestCase):
    def test_isolated_ci_and_production_ports(self):
        production = {'services': {'web': {'ports': [{'target': 80, 'published': '80'}, {'target': 443, 'published': '443'}]}, 'database': {}, 'redis': {}}}
        ci = deepcopy(production)
        for port in ci['services']['web']['ports']:
            port.pop('published')
            port['host_ip'] = '127.0.0.1'
        verify(production, 'production')
        verify(ci, 'ci')
        with self.assertRaises(ValueError):
            verify(production, 'ci')
        with self.assertRaises(ValueError):
            verify(ci, 'production')
        ci['services']['database']['ports'] = [{'target': 5432, 'published': '5432'}]
        with self.assertRaises(ValueError):
            verify(ci, 'ci')


if __name__ == '__main__':
    unittest.main()
