"""Diagnostic artifact sanitization must retain useful log lines without temporary credentials."""
import json
import unittest

from redact_http_diagnostics import redact_line


class HttpLogRedactionTest(unittest.TestCase):
    def setUp(self):
        self.token = "ab" * 32

    def test_request_log_removes_token_from_url_and_earlier_context(self):
        record = {
            "message": f"Matched synthetic credential {self.token}",
            "context": {
                "route": "app_password_reset",
                "route_parameters": {"token": self.token},
                "request_uri": f"http://localhost/recuperar-contrasena/{self.token}",
                "method": "POST",
            },
            "extra": {"request_id": "fixture-request-id"},
        }
        result = redact_line(json.dumps(record) + "\n")
        self.assertNotIn(self.token, result)
        decoded = json.loads(result)
        self.assertEqual(decoded["context"]["route_parameters"]["token"], "[redacted]")
        self.assertEqual(decoded["context"]["request_uri"], "http://localhost/recuperar-contrasena/[redacted]")
        self.assertEqual(decoded["context"]["method"], "POST")
        self.assertEqual(decoded["extra"]["request_id"], "fixture-request-id")

    def test_php_server_and_galician_urls(self):
        for path in ("/recuperar-contrasena/", "/verificar-email/",
                     "/gl/recuperar-contrasinal/", "/gl/verificar-correo/"):
            with self.subTest(path=path):
                line = f"[date] 127.0.0.1: [410]: GET {path}{self.token}?a=1\n"
                self.assertEqual(redact_line(line), f"[date] 127.0.0.1: [410]: GET {path}[redacted]?a=1\n")

    def test_encoded_url_and_decoded_token(self):
        encoded = "".join(f"%{ord(char):02X}" for char in self.token)
        line = f"synthetic {self.token} /verificar-email/{encoded}"
        self.assertEqual(redact_line(line), "synthetic [redacted] /verificar-email/[redacted]")

    def test_encoded_prefix_and_mixed_encoded_token(self):
        encoded = "".join(f"%{ord(char):02X}" if i % 2 else char
                          for i, char in enumerate(self.token))
        line = f"synthetic {self.token} /%72ecuperar-contrasena/{encoded}"
        self.assertEqual(redact_line(line), "synthetic [redacted] /%72ecuperar-contrasena/[redacted]")

    def test_malformed_path_is_removed_without_global_short_replacement(self):
        line = "error: malformed a is invalid at /verificar-email/a"
        self.assertEqual(redact_line(line), "error: malformed a is invalid at /verificar-email/[redacted]")

    def test_ordinary_diagnostic_remains_unchanged(self):
        line = f"GET /es/buscar?q={self.token} status=200"
        self.assertEqual(redact_line(line), line)
