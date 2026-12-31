import unittest
from public_preview_export import sanitize_html, validate_navigation, preview_asset, PreviewError, LEGACY_IMAGE


class PublicPreviewSanitizerTest(unittest.TestCase):
    def test_strips_credentials_and_tracking_preserves_public_layout(self):
        html = """<!doctype html><html lang="es"><head><meta name="robots" content="index,follow">
        <link rel="canonical" href="http://127.0.0.1:8000/es/acceder">
        <script src="/js/product-analytics.js" defer></script>
        <script type="application/ld+json">{"url":"http://127.0.0.1:8000/es"}</script>
        <link rel="stylesheet" href="/styles/auth.css"></head><body>
        <main id="main-content"><h1>Acceder</h1>
        <form class="auth-form" method="post" action="/es/acceder">
          <input type="hidden" name="_token" value="never-publish-token">
          <input id="email" name="_username" value="sample@example.test">
          <input id="password" name="_password" type="password" value="secret-password">
          <button type="submit">Acceder</button>
        </form><form method="get" action="/es/buscar"><input type="search" name="q" value="patata">
        <button type="submit">Buscar</button></form>
        <a href="http://127.0.0.1:8000/es" data-analytics-event="opened">Inicio</a>
        </main></body></html>"""
        result, assets = sanitize_html(html, "http://127.0.0.1:8000", ("secret-password",))
        self.assertIn('lang="es"', result)
        self.assertIn('class="auth-form"', result)
        self.assertIn('data-demo-inert="true"', result)
        self.assertIn('<button type="button">Acceder</button>', result)
        self.assertIn('name="q" value="patata"', result)
        self.assertIn('href="/es"', result)
        self.assertIn('content="noindex,nofollow"', result)
        self.assertEqual(assets, {"/styles/auth.css"})
        for forbidden in ("never-publish-token", "secret-password", "sample@example.test", "product-analytics", "application/ld+json", "data-analytics", "127.0.0.1", 'name="_password"', 'action="/es/acceder"'):
            self.assertNotIn(forbidden, result)

    def test_fails_closed_for_unexpected_external_asset_or_token_link(self):
        for markup in (
            '<img src="https://outside.invalid/image.jpg">',
            '<a href="/verificar-email/' + 'a' * 64 + '">Verify</a>',
            '<script>fetch("https://outside.invalid/")</script>',
            '<p>private-credential</p>',
            '<iframe src="/es"></iframe>',
            '<meta http-equiv="refresh" content="0; URL=https://outside.invalid/">',
        ):
            with self.subTest(markup=markup[:20]), self.assertRaises(PreviewError):
                sanitize_html(f'<html lang="es"><head></head><body><main>{markup}</main></body></html>', "http://127.0.0.1:8000", ("private-credential",))

    def test_rejects_nonlocal_or_traversing_public_asset(self):
        for path in ("/styles/../private", "/styles/%2e%2e/private", "//other.invalid/styles/app.css"):
            with self.subTest(path=path), self.assertRaises(PreviewError):
                sanitize_html(f'<html lang="es"><head><link rel="stylesheet" href="{path}"></head><body><main>Demo</main></body></html>', "http://127.0.0.1:8000", ())


    def test_navigation_contract_rejects_missing_pages_and_anchors(self):
        html = '<main id="main-content"><a href="#main-content">Skip</a><a href="/es/perfil">Perfil</a><a href="/es/buscar?q=patata">Buscar</a></main>'
        self.assertEqual(validate_navigation(html, {"/es/buscar"}, {"/es/perfil": "/es/acceder"}), ["#main-content", "/es/buscar?q=patata", "/es/perfil"])
        for markup in ('<a href="#missing">Broken</a>', '<a href="/unmapped">Broken</a>'):
            with self.assertRaises(PreviewError):
                validate_navigation(markup, {"/es/buscar"}, {})

    def test_unused_legacy_background_is_omitted_but_new_dependencies_fail(self):
        css = ('.discovery-actions::after { background:' + LEGACY_IMAGE + ' center/cover; }').encode()
        clean, omitted = preview_asset("/styles/premium.css", css, [("home", "/es", "es", b"<main>Demo</main>")])
        self.assertTrue(omitted)
        self.assertNotIn(b"https://", clean)
        with self.assertRaises(PreviewError):
            preview_asset("/styles/premium.css", css, [("home", "/es", "es", b'<div class="discovery-actions">Demo</div>')])
        with self.assertRaises(PreviewError):
            preview_asset("/styles/app.css", b'body{background:url("https://outside.invalid/image.jpg")}', [])
        with self.assertRaises(PreviewError):
            preview_asset("/styles/app.css", b'@import "https://outside.invalid/style.css";', [])
