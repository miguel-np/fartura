"""Export only synthetic, anonymously rendered pages for the static Sites demo."""

import argparse
import hashlib
from html import escape
from html.parser import HTMLParser
import json
import os
from pathlib import Path
import re
from urllib.parse import unquote, urlsplit
from urllib.request import HTTPRedirectHandler, ProxyHandler, Request, build_opener


class PreviewError(RuntimeError):
    pass


TOKEN = re.compile(r"[a-f0-9]{64}", re.IGNORECASE)
FIXTURE_EMAIL = re.compile(r"[\w.+-]+@example\.test", re.IGNORECASE)
SENSITIVE_ATTR = re.compile(r"(?:csrf|token|secret|password|credential|session)", re.IGNORECASE)
ASSET_PREFIXES = ("/styles/", "/js/", "/assets/")
PUBLISHER = "00000000-0000-7000-8000-000000000042"


def local_url(value, origin, *, asset=False):
    if value.startswith("#") and not asset:
        return value
    decoded = unquote(value)
    parsed = urlsplit(decoded)
    if parsed.scheme or parsed.netloc:
        if f"{parsed.scheme}://{parsed.netloc}" != origin:
            raise PreviewError("Unexpected external URL in preview")
        value = value[len(origin):]
        parsed = urlsplit(unquote(value))
    if not value.startswith("/") or value.startswith("//") or urlsplit(decoded).path.startswith("//") or "\\" in decoded:
        raise PreviewError("Unexpected non-local URL in preview")
    if any(part in (".", "..") for part in parsed.path.split("/")) or TOKEN.search(decoded):
        raise PreviewError("Unsafe path or temporary credential in preview")
    if asset and (not parsed.path.startswith(ASSET_PREFIXES) or parsed.query or parsed.fragment):
        raise PreviewError("Unexpected asset path in preview")
    return value


class PublicPreviewParser(HTMLParser):
    def __init__(self, origin):
        super().__init__(convert_charrefs=False)
        self.origin = origin
        self.output = []
        self.assets = set()
        self.form = None
        self.skip_script = False

    def handle_decl(self, decl):
        if decl.lower() == "doctype html":
            self.output.append("<!doctype html>")

    def handle_starttag(self, tag, pairs):
        self._start(tag, pairs, False)

    def handle_startendtag(self, tag, pairs):
        self._start(tag, pairs, True)

    def _start(self, tag, pairs, self_closing):
        if self.skip_script:
            return
        attrs = dict(pairs)
        if tag in ("iframe", "object", "embed", "base") or (tag == "meta" and "http-equiv" in attrs):
            raise PreviewError("Unexpected active content in public preview")
        if tag == "script":
            src = attrs.get("src")
            if src == "/js/product-analytics.js" or attrs.get("type") == "application/ld+json":
                self.skip_script = not self_closing
                return
            if not src:
                raise PreviewError("Unexpected inline script in preview")
        if tag == "meta":
            if attrs.get("name", "").lower() == "robots":
                attrs["content"] = "noindex,nofollow"
            elif attrs.get("property", "").startswith("og:") or attrs.get("name", "").startswith("twitter:") or SENSITIVE_ATTR.search(attrs.get("name", "")):
                return
        if tag == "link" and attrs.get("rel", "").lower() in ("canonical", "alternate", "prev", "next"):
            return
        if tag == "input" and attrs.get("type", "").lower() == "hidden":
            return

        if tag == "form":
            if self.form is not None:
                raise PreviewError("Nested form in preview")
            self.form = attrs.get("method", "get").lower()
            if self.form == "post":
                tag = "div"
                attrs.pop("method", None)
                attrs.pop("action", None)
                attrs.update({"role": "form", "data-demo-inert": "true"})
            elif self.form != "get":
                raise PreviewError("Unexpected form method in preview")
        if self.form == "post" and tag in ("input", "select", "textarea", "button"):
            attrs.pop("name", None)
            attrs.pop("value", None)
            attrs.pop("form", None)
            if tag == "input" and attrs.get("type", "").lower() == "password":
                attrs["autocomplete"] = "off"
                attrs["readonly"] = None
            if tag == "button":
                attrs["type"] = "button"

        safe = {}
        for name, value in attrs.items():
            if name.startswith(("on", "data-analytics-")) or name in ("formaction", "formmethod"):
                continue
            if name.startswith("data-") and SENSITIVE_ATTR.search(name):
                continue
            if name in ("src", "poster", "href", "action", "data-share-url", "data-recipe-url-template", "data-autocomplete-url"):
                if not value:
                    raise PreviewError("Empty navigation or asset URL in preview")
                asset = name in ("src", "poster") or (name == "href" and tag == "link")
                value = local_url(value, self.origin, asset=asset)
                if asset:
                    self.assets.add(value)
            if name == "srcset":
                # Demo fixtures deliberately contain no private or remote cover variants.
                raise PreviewError("Unexpected srcset in public preview fixture")
            if name == "style" and value and "url(" in value.lower():
                raise PreviewError("Unexpected inline asset in preview")
            safe[name] = value
        rendered = "".join(f' {name}' if value is None else f' {name}="{escape(value, quote=True)}"' for name, value in safe.items())
        self.output.append(f"<{tag}{rendered}{' /' if self_closing else ''}>")

    def handle_endtag(self, tag):
        if self.skip_script:
            if tag == "script":
                self.skip_script = False
            return
        if tag == "form":
            if self.form is None:
                raise PreviewError("Unexpected form end in preview")
            if self.form == "post":
                tag = "div"
            self.form = None
        self.output.append(f"</{tag}>")

    def handle_data(self, data):
        if not self.skip_script:
            self.output.append(data.replace(self.origin, ""))

    def handle_entityref(self, name):
        if not self.skip_script:
            self.output.append(f"&{name};")

    def handle_charref(self, name):
        if not self.skip_script:
            self.output.append(f"&#{name};")


def sanitize_html(html, origin, private_values):
    parser = PublicPreviewParser(origin)
    parser.feed(html)
    parser.close()
    if parser.form is not None or parser.skip_script:
        raise PreviewError("Incomplete HTML in preview")
    result = "".join(parser.output)
    if TOKEN.search(result):
        raise PreviewError("Temporary credential pattern detected in public preview")
    if FIXTURE_EMAIL.search(result):
        raise PreviewError("Fixture email detected in public preview")
    if any(value and value in result for value in private_values):
        raise PreviewError("Configured private value detected in public preview")
    if origin in result:
        raise PreviewError("Unrewritten internal origin in public preview")
    return result, parser.assets


class NavigationParser(HTMLParser):
    def __init__(self):
        super().__init__()
        self.destinations = set()
        self.ids = set()

    def handle_starttag(self, tag, pairs):
        attrs = dict(pairs)
        if "id" in attrs:
            self.ids.add(attrs["id"])
        if tag == "a" and attrs.get("href"):
            self.destinations.add(attrs["href"])
        if tag == "form" and attrs.get("action"):
            self.destinations.add(attrs["action"])


def validate_navigation(html, route_paths, protected):
    parser = NavigationParser()
    parser.feed(html)
    for destination in parser.destinations:
        path = urlsplit(destination).path
        if not path:
            fragment = urlsplit(destination).fragment
            if fragment and fragment not in parser.ids:
                raise PreviewError("Missing local anchor in preview")
        elif path not in route_paths and path not in protected:
            raise PreviewError("Unmapped navigation destination in preview")
    return sorted(parser.destinations)


LEGACY_IMAGE = 'url("https://images.unsplash.com/photo-1547592180-85f173990554?auto=format&fit=crop&w=1200&q=78")'
CSS_URL = re.compile(r"url\(\s*['\"]?([^)'\"]+)", re.IGNORECASE)


def preview_asset(path, data, pages):
    if not path.endswith(".css"):
        return data, False
    css = data.decode("utf-8")
    removed_legacy_image = False
    if path == "/styles/premium.css" and LEGACY_IMAGE in css:
        if any(b"discovery-actions" in page[3] for page in pages):
            raise PreviewError("A captured page requires the legacy remote image")
        css = css.replace(LEGACY_IMAGE, "linear-gradient(transparent, transparent)")
        removed_legacy_image = True
    # Require explicit handling for new stylesheet dependencies instead of silently publishing remote requests.
    if re.search(r"@import\b", css, re.IGNORECASE):
        raise PreviewError("Unexpected stylesheet import in preview")
    for match in CSS_URL.finditer(css):
        local = match.group(1).strip()
        if not local.startswith("#"):
            raise PreviewError("Unexpected stylesheet asset dependency in preview")
    return css.encode(), removed_legacy_image


class LocalOnlyRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        raise PreviewError("Unexpected redirect while exporting a public route")


def preview_routes():
    routes = []
    for locale, search, recipe, login, register, recovery, verification in (
        ("es", "buscar", "recetas/tortilla-e2e", "acceder", "registro", "/recuperar-contrasena", "/verificar-email"),
        ("gl", "procurar", "receitas/tortilla-e2e?content_locale=es", "entrar", "rexistro", "/gl/recuperar-contrasinal", "/gl/verificar-correo"),
    ):
        for name, path in (
            ("home", f"/{locale}"),
            ("explore", f"/{locale}/{search}"),
            ("search", f"/{locale}/{search}?q=patata"),
            ("empty", f"/{locale}/{search}?q=zz-no-match"),
            ("recipe", f"/{locale}/{recipe}"),
            ("author", f"/{locale}/autores/{PUBLISHER}"),
            ("login", f"/{locale}/{login}"),
            ("register", f"/{locale}/{register}"),
            ("recovery", recovery),
            ("verification", verification),
        ):
            routes.append((f"{locale}-{name}", path, locale))
    return routes


def export(origin, revision, output, asset_root):
    if os.environ.get("APP_ENV") != "test" or not re.fullmatch(r"http://127\.0\.0\.1:[0-9]{1,5}", origin):
        raise PreviewError("Public preview export requires the isolated test server")
    if not re.fullmatch(r"[a-f0-9]{40}", revision):
        raise PreviewError("Full source commit is required")
    if output.exists():
        raise PreviewError("Preview export directory must not already exist")
    private_values = [value for key, value in os.environ.items()
                      if value and len(value) >= 8 and
                      (key == "APP_SECRET" or key.endswith(("_PASSWORD", "_EMAIL", "_TOKEN", "_SECRET", "_SECRET_ACCESS_KEY", "_API_KEY", "_AUTH")))]
    private_values.extend(code for code in os.environ.get("E2E_ADMIN_RECOVERY_CODES", "").split(",") if code)
    opener = build_opener(ProxyHandler({}), LocalOnlyRedirect())
    pages = []
    assets = set()
    routes = preview_routes()
    route_paths = {urlsplit(path).path for _, path, _ in routes}
    protected = {f"/{locale}/{route}": f"/{locale}/{login}" for locale, login, extra in (("es", "acceder", "colecciones"), ("gl", "entrar", "coleccions")) for route in ("favoritos", "perfil", extra)}
    navigation = {}
    for name, path, locale in routes:
        response = opener.open(Request(origin + path, headers={"Accept": "text/html"}), timeout=15)
        with response:
            if response.status != 200 or response.headers.get_content_type() != "text/html":
                raise PreviewError("Unexpected response from public fixture")
            html = response.read(2_000_001)
        if len(html) > 2_000_000:
            raise PreviewError("Public preview page exceeds size limit")
        try:
            sanitized, resources = sanitize_html(html.decode("utf-8"), origin, private_values)
        except PreviewError as exc:
            raise PreviewError(f"{name}: {exc}") from None
        if f'<html lang="{locale}">' not in sanitized or 'id="main-content"' not in sanitized:
            raise PreviewError("Unexpected public page locale or shell")
        navigation[name] = validate_navigation(sanitized, route_paths, protected)
        pages.append((name, path, locale, sanitized.encode()))
        assets.update(resources)
    # Copy only the referenced local static files; no env, database or media storage.
    resource_files = []
    omitted = []
    root = asset_root.resolve()
    for path in sorted(assets):
        resolved = (root / path.lstrip("/")).resolve()
        if not resolved.is_relative_to(root) or not resolved.is_file():
            raise PreviewError("Missing or unsafe public asset")
        data = resolved.read_bytes()
        if len(data) > 5_000_000:
            raise PreviewError("Public asset exceeds size limit")
        data, removed_legacy_image = preview_asset(path, data, pages)
        if removed_legacy_image:
            omitted.append("Unused legacy discovery-actions remote background; omitted from static assets.")
        resource_files.append((path, data))
    output.mkdir(parents=False)
    (output / "pages").mkdir()
    manifest = {"schema": 1, "revision": revision, "mode": "synthetic-public-ssr", "pages": [], "assets": [], "protected_routes": protected, "omitted_assets": omitted}
    for name, path, locale, data in pages:
        filename = f"pages/{name}.html"
        (output / filename).write_bytes(data)
        manifest["pages"].append({"name": name, "route": path, "locale": locale, "file": filename, "sha256": hashlib.sha256(data).hexdigest(), "links": navigation[name]})
    for path, data in resource_files:
        filename = "public" + path
        target = output / filename
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_bytes(data)
        manifest["assets"].append({"url": path, "file": filename, "sha256": hashlib.sha256(data).hexdigest()})
    (output / "manifest.json").write_text(json.dumps(manifest, indent=2) + "\n")
    print(f"Preview export: {len(pages)} public pages, {len(resource_files)} local assets.")


if __name__ == "__main__":
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument("--origin", required=True)
    cli.add_argument("--revision", required=True)
    cli.add_argument("--output", type=Path, required=True)
    cli.add_argument("--public-dir", type=Path, default=Path("public"))
    args = cli.parse_args()
    export(args.origin, args.revision, args.output, args.public_dir)
