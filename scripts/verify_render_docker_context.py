#!/usr/bin/env python3
"""Guard the Render Docker Blueprint's repository-root build context.

This is a static, read-only check. It never invokes Docker, contacts Render, or
reads secret values. It validates the Blueprint settings, the COPY inputs, and
that the root .dockerignore leaves a substantive context available.
"""
from __future__ import annotations

import fnmatch
import glob
import shlex
import subprocess
import sys
from pathlib import Path, PurePosixPath

try:
    import yaml
except ImportError as exc:  # pragma: no cover - exercised by CI setup
    raise SystemExit("PyYAML is required: python -m pip install PyYAML") from exc

ROOT = Path(__file__).resolve().parents[1]
DOCKERFILE = ROOT / "VAYUMA_8" / "Dockerfile"
ROOT_IGNORE = ROOT / ".dockerignore"


def die(message: str) -> None:
    raise SystemExit(f"Render Docker context check failed: {message}")


def read_dockerignore(path: Path) -> list[tuple[bool, str]]:
    rules: list[tuple[bool, str]] = []
    if not path.is_file():
        return rules
    for raw in path.read_text(encoding="utf-8").splitlines():
        line = raw.strip()
        if not line or line.startswith("#"):
            continue
        include = line.startswith("!")
        if include:
            line = line[1:].strip()
        # Docker trims surrounding whitespace and ignores the historical '.' rule.
        pattern = line.strip("/")
        if pattern and pattern != ".":
            rules.append((include, pattern))
    return rules


def path_matches(pattern: str, rel_path: str) -> bool:
    """Match an ignore pattern against a path or one of its directory parents."""
    path = PurePosixPath(rel_path)
    parts = path.parts
    candidates = ["/".join(parts[:i]) for i in range(1, len(parts) + 1)]
    if "/" not in pattern:
        return any(fnmatch.fnmatchcase(part, pattern) for part in parts)
    return any(fnmatch.fnmatchcase(candidate, pattern) for candidate in candidates)


def ignored(rel_path: str, rules: list[tuple[bool, str]]) -> bool:
    state = False
    for include, pattern in rules:
        if path_matches(pattern, rel_path):
            state = not include
    return state


def git_tracked_files() -> list[str]:
    try:
        output = subprocess.check_output(
            ["git", "ls-files", "-z"], cwd=ROOT, stderr=subprocess.PIPE
        )
    except (OSError, subprocess.CalledProcessError) as exc:
        die(f"cannot enumerate tracked context files with git ls-files: {exc}")
    return [entry.decode("utf-8", "surrogateescape") for entry in output.split(b"\0") if entry]


def docker_copy_sources() -> list[str]:
    if not DOCKERFILE.is_file():
        die(f"Dockerfile does not exist: {DOCKERFILE.relative_to(ROOT)}")
    # Dockerfile COPY instructions in this repository use one-line shell form.
    # Join escaped newlines so a future multi-line COPY is still parsed as one.
    source = DOCKERFILE.read_text(encoding="utf-8").replace("\\\n", " ")
    copies: list[str] = []
    for line_no, line in enumerate(source.splitlines(), 1):
        stripped = line.strip()
        if not stripped or stripped.startswith("#"):
            continue
        try:
            tokens = shlex.split(stripped, comments=True, posix=True)
        except ValueError as exc:
            die(f"cannot parse Dockerfile line {line_no}: {exc}")
        if not tokens or tokens[0].upper() != "COPY":
            continue
        args = tokens[1:]
        while args and args[0].startswith("--"):
            args.pop(0)
        if len(args) < 2:
            die(f"malformed COPY on Dockerfile line {line_no}")
        # The final token is the destination; all preceding tokens are sources.
        copies.extend(args[:-1])
    if not copies:
        die("no COPY instructions found in the configured Dockerfile")
    return copies


def main() -> None:
    if not ROOT_IGNORE.is_file():
        die("repository-root .dockerignore is missing")
    try:
        blueprint = yaml.safe_load((ROOT / "render.yaml").read_text(encoding="utf-8"))
    except Exception as exc:  # includes YAML parser errors
        die(f"render.yaml is invalid YAML: {exc}")
    services = blueprint.get("services") if isinstance(blueprint, dict) else None
    if not isinstance(services, list):
        die("render.yaml must declare a services list")
    staging = [s for s in services if isinstance(s, dict) and s.get("name") == "vayuma-staging"]
    if len(staging) != 1:
        die("expected exactly one vayuma-staging service in render.yaml")
    service = staging[0]
    expected = {
        "type": "web",
        "runtime": "docker",
        "dockerfilePath": "./VAYUMA_8/Dockerfile",
        "dockerContext": ".",
    }
    for key, value in expected.items():
        if service.get(key) != value:
            die(f"vayuma-staging {key} must be {value!r}, got {service.get(key)!r}")
    # rootDir must stay omitted. Render resolves dockerfilePath and dockerContext
    # relative to rootDir, and both are written repository-root-relative here.
    # The live deploy that ran with `rootDir: .` reached Docker with an empty
    # build context (transferring context: 2B), so all COPY sources were missing.
    if "rootDir" in service:
        die(
            "vayuma-staging must omit rootDir; the live deploy with "
            "rootDir: '.' received an empty build context (transferring context: 2B)"
        )

    # Production is intentionally not declared by the checked-in staging-only
    # Blueprint; don't infer the protected Render service's settings from it.
    if any(isinstance(s, dict) and s.get("name") != "vayuma-staging" for s in services):
        print("Note: additional Blueprint services are present; each needs independent context validation.")

    tracked = git_tracked_files()
    dockerfile_specific_ignore = DOCKERFILE.with_name(DOCKERFILE.name + ".dockerignore")
    if dockerfile_specific_ignore.exists():
        die("unexpected Dockerfile-specific ignore file makes context filtering ambiguous")
    # With rootDir omitted and dockerContext '.', the root ignore file is the
    # effective one. VAYUMA_8/.dockerignore is retained for other local contexts
    # but must not decide what the repository-root production build receives.
    rules = read_dockerignore(ROOT_IGNORE)
    nested_ignore = ROOT / "VAYUMA_8" / ".dockerignore"
    # Security exclusions are deliberate and must not be removed to inflate context.
    ignore_text = ROOT_IGNORE.read_text(encoding="utf-8")
    for required_exclusion in ("**/.env", "VAYUMA_8/vayuma/uploads", "VAYUMA_8/vayuma/backups"):
        if required_exclusion not in ignore_text:
            die(f"security/data exclusion was removed from .dockerignore: {required_exclusion}")

    required_paths = (
        "VAYUMA_8/vayuma",
        "scripts/community_seed_pipeline",
        "VAYUMA_8/ops/php-production.ini",
    )
    required_copy_inputs = (
        "VAYUMA_8/ops/php-production.ini",
        "scripts/community_seed_pipeline/refresh_feed.py",
        "scripts/community_seed_pipeline/sources.json",
        "scripts/community_seed_pipeline/fixtures/community_feed_fixture.jsonl",
        "scripts/community_seed_pipeline/verify_packaged_artifacts.py",
    )
    tracked_set = set(tracked)
    for required in required_paths:
        prefix = required.rstrip("/") + "/"
        if required not in tracked_set and not any(p.startswith(prefix) for p in tracked):
            die(f"required repository path is not tracked: {required}")
        existing = ROOT / required
        if not existing.exists():
            die(f"required repository path is missing from checkout: {required}")
        if ignored(required.rstrip("/"), rules):
            die(f"required Docker build path is excluded by root .dockerignore: {required}")

    for required in required_copy_inputs:
        if required not in tracked_set or not (ROOT / required).is_file():
            die(f"required Docker build input is missing or untracked: {required}")
        if ignored(required, rules):
            die(f"required Docker build input is excluded by root .dockerignore: {required}")

    copies = docker_copy_sources()
    normalized_copies: list[str] = []
    for source in copies:
        # Docker COPY sources are relative to the context, never to Dockerfile location.
        if source.startswith("/") or ".." in PurePosixPath(source).parts:
            die(f"COPY source must remain inside repository-root context: {source}")
        normalized_copies.append(source.rstrip("/"))
        matches = glob.glob(str(ROOT / source), recursive=True)
        if not matches:
            die(f"COPY source does not exist from repository root: {source}")
        visible_files = 0
        for match in matches:
            path = Path(match)
            rel = path.relative_to(ROOT).as_posix()
            if not ignored(rel, rules):
                if path.is_file():
                    visible_files += 1
                elif path.is_dir():
                    visible_files += sum(
                        1 for item in path.rglob("*")
                        if item.is_file() and not ignored(item.relative_to(ROOT).as_posix(), rules)
                    )
        if visible_files == 0:
            die(f"COPY source has no files available after root .dockerignore: {source}")

    for required in required_paths:
        if not any(
            source == "." or required == source or required.startswith(source.rstrip("/") + "/")
            for source in normalized_copies
        ):
            die(f"required path is not supplied by any Dockerfile COPY: {required}")

    available = sum(1 for item in tracked if not ignored(item, rules) and (ROOT / item).is_file())
    if available < 100:
        die(f"root context unexpectedly small: only {available} tracked files remain available")
    nested_ignore_status = "present but not applicable at repository-root context" if nested_ignore.is_file() else "absent"

    print("Render Docker context verification passed")
    print("  service: vayuma-staging (Blueprint only)")
    print("  rootDir: omitted (repository root)")
    print("  dockerfilePath: ./VAYUMA_8/Dockerfile")
    print("  dockerContext: .")
    print(f"  COPY sources: {len(copies)} checked; available tracked files: {available}")
    print(f"  root .dockerignore: {len(rules)} exclusion/include rules; security exclusions retained")
    print(f"  VAYUMA_8/.dockerignore: {nested_ignore_status}")


if __name__ == "__main__":
    main()
