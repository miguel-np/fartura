import copy
import unittest

from check_runtime_images import verify


class RuntimeImagePolicyTest(unittest.TestCase):
    def setUp(self):
        self.images = ("app:sha", "caddy:fixed", "postgres:fixed", "redis:fixed", "aws:fixed")
        app, caddy, postgres, redis, aws = self.images
        self.config = {"services": {
            name: {"image": image, "pull_policy": "never"}
            for name, image in (("app", app), ("worker", app), ("web", caddy),
                                ("database", postgres), ("redis", redis), ("backup-cli", aws))
        }}

    def test_exact_images_and_no_pull(self):
        verify(self.config, *self.images)

    def test_rejects_each_unapproved_image_and_pull_policy(self):
        for name in self.config["services"]:
            for key, value in (("image", "legacy:latest"), ("pull_policy", "always")):
                with self.subTest(name=name, key=key):
                    altered = copy.deepcopy(self.config)
                    altered["services"][name][key] = value
                    with self.assertRaises(ValueError):
                        verify(altered, *self.images)

    def test_rejects_missing_or_extra_services(self):
        for name in self.config["services"]:
            altered = copy.deepcopy(self.config)
            del altered["services"][name]
            with self.assertRaises(ValueError):
                verify(altered, *self.images)
        self.config["services"]["extra"] = {}
        with self.assertRaises(ValueError):
            verify(self.config, *self.images)
