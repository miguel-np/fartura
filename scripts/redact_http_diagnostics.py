"""Remove temporary credentials before publishing synthetic HTTP diagnostic logs."""
import re
import sys
from urllib.parse import unquote

TOKEN_PATH = re.compile(
    r'(/(?:recuperar-contrasena|verificar-email|gl/recuperar-contrasinal|gl/verificar-correo)/)'
    r'([^/?#\s"<>\\]+)'
)
TOKEN = re.compile(r"[a-f0-9]{64}\Z")
REDACTED = "[redacted]"


def redact_line(line: str) -> str:
    credentials = {match.group(2) for match in TOKEN_PATH.finditer(unquote(line))
                   if TOKEN.fullmatch(match.group(2))}
    line = TOKEN_PATH.sub(lambda match: match.group(1) + REDACTED, line)
    for credential in credentials:
        pattern = "".join(f"(?:{char}|%{ord(char):02X})" for char in credential)
        line = re.sub(pattern, REDACTED, line, flags=re.IGNORECASE)
    return line


def main() -> None:
    sys.stdin.reconfigure(errors="replace")
    for line in sys.stdin:
        sys.stdout.write(redact_line(line))


if __name__ == "__main__":
    main()
