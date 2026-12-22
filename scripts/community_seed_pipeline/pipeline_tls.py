"""TLS trust policy for the Community feed pipeline (verification is never weakened).

Why this module exists
----------------------
Some publishers serve an incomplete TLS chain (leaf only, intermediate CA
missing). Python's default ``urllib`` context then fails the handshake with
``[SSL: CERTIFICATE_VERIFY_FAILED] certificate verify failed: unable to get
local issuer certificate``, which is what the Community Feed Refresh workflow
reported for ``safic_strathmore_news`` (canary runs 50538558031 / 50538860317).

The tempting shortcut — switching hostname checking and certificate
verification off — is refused here on purpose: an unverified HTTPS fetch lets
any network position impersonate a publisher, and this pipeline writes content
that the public Community feed renders. ``ssl_verify`` values that mean "don't verify"
(``none``, ``insecure``, ``off``, ``false``, ``skip``, ``no-verify``) raise
:class:`TlsPolicyError` and the source fails closed instead.

Supported, strictly-verified controls (all optional, all per source)
-------------------------------------------------------------------
* ``ssl_ca_bundle`` — path (relative to the directory holding ``sources.json``)
  of a PEM file with the **missing intermediate/root** certificate. Adding the
  missing link to the trust store lets the chain build again while hostname
  checking and signature validation stay on. This is the correct remedy for the
  observed failure. Absolute paths and any path outside the manifest directory
  are refused, so a manifest cannot point the pipeline at an arbitrary host file.
* ``ssl_verify: "strict"`` — the only accepted policy value; it is also the
  default when the key is absent. Stating it explicitly documents intent.

Trust material selection (highest priority first)
------------------------------------------------
1. ``VAYUMA_FEED_CA_BUNDLE`` — explicit operator-supplied CA bundle file.
2. ``certifi`` — the portable CA bundle shipped by ``requirements.txt``, so the
   pipeline trusts the same root set as the rest of the Python tooling instead
   of whatever the host image happens to carry.
3. The system default store — last resort, still verified.

Every context additionally enforces TLS 1.2+ and is reported per source in the
health report (``tls`` block: ``trust``, ``extra_bundles``, ``verify``) so an
operator can see from the admin screen *which* roots a fetch actually used.
"""
from __future__ import annotations

import os
import ssl
from pathlib import Path
from typing import Any

CA_BUNDLE_ENV = "VAYUMA_FEED_CA_BUNDLE"
SUPPORTED_VERIFY_POLICIES = ("strict",)
INSECURE_VERIFY_WORDS = ("none", "insecure", "no-verify", "no_verify", "off", "false", "skip", "disable", "disabled")
SSL_VERIFY_FAILURE_MARKERS = (
    "CERTIFICATE_VERIFY_FAILED",
    "unable to get local issuer certificate",
    "certificate has expired",
    "hostname mismatch",
    "no appropriate certificate",
)


class TlsPolicyError(ValueError):
    """A manifest asked for something this pipeline refuses to do."""


# Verified contexts are safe to share across connections; keying on the exact
# trust inputs keeps a per-source ssl_ca_bundle from leaking into other sources.
_CONTEXT_CACHE: dict[tuple, tuple[ssl.SSLContext, dict[str, Any]]] = {}


def certifi_ca_bundle() -> str | None:
    """Path of the ``certifi`` CA bundle, or None when certifi is unavailable."""
    try:
        import certifi  # noqa: PLC0415 - optional dependency, probed on purpose
    except ImportError:
        return None
    try:
        path = str(certifi.where() or "")
    except Exception:
        return None
    return path if path and Path(path).is_file() else None


def trusted_ca_bundle() -> tuple[str | None, str]:
    """Return ``(cafile, origin)`` for the root store the pipeline should use."""
    override = os.environ.get(CA_BUNDLE_ENV, "").strip()
    if override:
        path = Path(override).expanduser()
        if not path.is_file():
            raise TlsPolicyError(f"{CA_BUNDLE_ENV} points at a missing file: {override}")
        return str(path), "env"
    bundle = certifi_ca_bundle()
    if bundle:
        return bundle, "certifi"
    return None, "system"


def _bundle_names(value: Any) -> list[str]:
    if value in (None, "", []):
        return []
    values = value if isinstance(value, (list, tuple)) else [value]
    names: list[str] = []
    for item in values:
        name = str(item or "").strip()
        if name and name not in names:
            names.append(name)
    return names


def resolve_bundle_files(source: dict[str, Any], config_dir: str | Path | None) -> list[Path]:
    """Resolve ``ssl_ca_bundle`` entries, refusing anything outside the manifest dir."""
    names = _bundle_names(source.get("ssl_ca_bundle"))
    if not names:
        return []
    root = Path(config_dir).resolve() if config_dir else Path.cwd().resolve()
    resolved: list[Path] = []
    for name in names:
        candidate = Path(name)
        if candidate.is_absolute() or ".." in candidate.parts:
            raise TlsPolicyError(
                f"ssl_ca_bundle must be a file inside the manifest directory (refused {name!r})"
            )
        try:
            path = (root / candidate).resolve()
            path.relative_to(root)
        except ValueError as exc:
            raise TlsPolicyError(f"ssl_ca_bundle escapes the manifest directory: {name!r}") from exc
        if not path.is_file():
            raise TlsPolicyError(
                f"ssl_ca_bundle not found: {path.relative_to(root)} "
                "(ship the missing intermediate certificate with the pipeline)"
            )
        if path not in resolved:
            resolved.append(path)
    return resolved


def validate_source_tls_keys(source: dict[str, Any]) -> None:
    """Fail closed on manifest TLS configuration errors (called per source)."""
    if "ssl_verify" in source:
        policy = str(source.get("ssl_verify") or "").strip().lower()
        if policy in INSECURE_VERIFY_WORDS:
            raise TlsPolicyError(
                f"ssl_verify={policy!r} is refused: certificate verification can never be "
                "disabled. Complete the chain with ssl_ca_bundle instead."
            )
        if policy not in SUPPORTED_VERIFY_POLICIES:
            raise TlsPolicyError(
                f"unsupported ssl_verify policy {policy!r} "
                f"(supported: {', '.join(SUPPORTED_VERIFY_POLICIES)})"
            )
    severity = str(source.get("failure_severity") or "blocking").strip().lower()
    if severity not in ("blocking", "degrade"):
        raise TlsPolicyError(f"unsupported failure_severity {severity!r} (supported: blocking, degrade)")


def build_client_context(source: dict[str, Any],
                         config_dir: str | Path | None = None) -> tuple[ssl.SSLContext, dict[str, Any]]:
    """Return a verified client context plus a serialisable description of it.

    Contexts are cached per distinct trust configuration (CA bundle + extra
    PEM files), because loading a ~150-certificate bundle for every attempt of
    every source is measurable on a 15-minute scheduler and an SSLContext is
    safe to share across connections.
    """
    validate_source_tls_keys(source)
    bundles = resolve_bundle_files(source, config_dir)
    cafile, origin = trusted_ca_bundle()
    cache_key = (cafile, origin, tuple(str(path) for path in bundles))
    cached = _CONTEXT_CACHE.get(cache_key)
    if cached is not None:
        return cached
    context = ssl.create_default_context(cafile=cafile) if cafile else ssl.create_default_context()
    # Belt and braces: create_default_context already sets these, but the
    # health report must never describe a context that was silently relaxed.
    context.check_hostname = True
    context.verify_mode = ssl.CERT_REQUIRED
    try:
        context.minimum_version = ssl.TLSVersion.TLSv1_2
    except (AttributeError, ValueError):  # pragma: no cover - very old OpenSSL
        pass
    loaded: list[str] = []
    for path in bundles:
        context.load_verify_locations(cafile=str(path))
        loaded.append(path.name)
    description = {
        "verify": "strict",
        "trust": origin,
        "cafile_provided": bool(cafile),
        "extra_bundles": loaded,
        "tls_min": "TLSv1.2",
    }
    _CONTEXT_CACHE[cache_key] = (context, description)
    return context, description



def policy_summary() -> dict[str, Any]:
    """Serialisable statement of the trust policy for health reports.

    Reported per run so an operator can see *which* root store a fetch used
    (certifi, an explicit override, or the system fallback) without reading
    code. This function never changes behaviour.
    """
    try:
        _cafile, origin = trusted_ca_bundle()
    except TlsPolicyError as exc:
        return {"verification": "strict", "trust": "invalid", "note": str(exc)}
    return {"verification": "strict", "trust": origin, "ca_bundle_env": CA_BUNDLE_ENV}


def is_ssl_verification_error(text: str) -> bool:
    lowered = (text or "").casefold()
    return any(marker.casefold() in lowered for marker in SSL_VERIFY_FAILURE_MARKERS)


def ssl_remediation_hint(source: dict[str, Any]) -> str:
    """Operator-readable next step for a source that failed certificate verification."""
    bundles = _bundle_names(source.get("ssl_ca_bundle"))
    if bundles:
        return ("certificate verification still failed with the shipped ssl_ca_bundle — re-export the "
                "issuer chain from the publisher and commit it, or accept a degraded run")
    return ("the publisher is serving an incomplete chain: export its missing intermediate certificate "
            "(openssl s_client -showcerts) and set ssl_ca_bundle for this source — never disable verification")
