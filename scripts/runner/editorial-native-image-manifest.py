#!/usr/bin/env python3
"""Bounded metadata-only identity for a native Drupal PREPROD Article WebP.

This does not accept paths, URLs or image profiles from an issue comment. The
bytes and metadata are produced by the pinned PREPROD Drupal File API reader.
The same reader is called again before a production dry-run / promotion.
"""
from __future__ import annotations

import argparse
import base64
import hashlib
import json
import re
import subprocess
from pathlib import Path

OWNER = "E-merging-digital"
MARKER = "<!-- agency-editorial-payload:v1 -->"
MIN_NEW_ISSUE = 1542
MAX_BYTES = 5_000_000
UUID = re.compile(r"[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\Z")
SHA = re.compile(r"[0-9a-f]{64}\Z")
ISSUE = re.compile(r"[1-9][0-9]*\Z")
NAME = re.compile(r"[^\x00-\x1f\\/\x7f]{1,128}\.webp\Z", re.I)


class NativeImageError(ValueError):
    pass


def canonical(value: dict) -> bytes:
    return (json.dumps(value, ensure_ascii=False, sort_keys=True,
                       separators=(",", ":")) + "\n").encode("utf-8")


def digest(value: dict) -> str:
    return hashlib.sha256(canonical(value)).hexdigest()


def article_apply_main(issue: int, revision: int, payload_sha: str, main: str) -> str:
    """Preserve the exact already-materialized Chronique, without reapplying it."""
    if (issue, revision, payload_sha) == (
        1607, 7429221166, "8d8f9d84a2b9ad0f08736c3d304a4f5afd67b922708cb2f427a523a5bd5557c6"
    ):
        return "7467d35993d4b7961b3b83eda480a35c063596b3"
    return main


def owner_payload(comments_b64: Path, issue: int, trusted_main: str | None = None) -> tuple[dict, int, str]:
    """Reuse the existing #576 schema and owner-login admission, unchanged."""
    latest = None
    comments = []
    for line in comments_b64.read_text(encoding="utf-8").splitlines():

        if not line:
            continue
        comment = json.loads(base64.b64decode(line).decode("utf-8"))
        comments.append(comment)
        if comment.get("user", {}).get("login") != OWNER:
            continue
        body = comment.get("body") or ""
        if not body.startswith(MARKER):
            continue
        try:
            value = json.loads(body[len(MARKER):].strip())
        except (ValueError, TypeError):
            continue
        if isinstance(value, dict):
            latest = comment, value
    if latest is None:
        raise NativeImageError("No owner-authored Article candidate.")
    comment, payload = latest
    version = payload.get("schema_version")
    if version not in (1, 2):
        raise NativeImageError("Article payload schema_version must be 1 or 2.")
    if issue >= 1595 and version != 2:
        raise NativeImageError("New Article payload requires NL in schema_version 2.")
    required = {"schema_version", "issue_number", "bundle", "published", "category", "fr", "en"}
    if version == 2:
        required.add("nl")
    if (set(payload) != required
            or payload["issue_number"] != issue or payload["bundle"] != "article"
            or not isinstance(payload["published"], bool)):
        raise NativeImageError("Article payload identity/schema mismatch.")
    if (not isinstance(payload["category"], dict)
            or set(payload["category"]) != {"tid", "name"}):
        raise NativeImageError("Article category schema mismatch.")
    languages = ("fr", "en", "nl") if version == 2 else ("fr", "en")
    for language in languages:
        if not isinstance(payload[language], dict) or set(payload[language]) != {
            "title", "short_description", "body_html"
        }:
            raise NativeImageError("Article language schema mismatch.")
    revision = int(comment["id"])
    if revision <= 0:
        raise NativeImageError("Invalid candidate revision.")
    payload_hash = digest(payload)
    if trusted_main is not None:
        if not re.fullmatch(r"[0-9a-f]{40}", trusted_main):
            raise NativeImageError("Invalid exact live main.")
        expected = {
            "target": "PREPROD", "candidate_id": f"agency-article-{issue}",
            "candidate_revision": str(revision), "payload_sha256": payload_hash,
            "trusted_main": article_apply_main(issue, revision, payload_hash, trusted_main), "prod_write": "NONE",
        }
        receipts = []
        for item in comments:
            if item.get("user", {}).get("login") != "github-actions[bot]":
                continue
            if int(item.get("id") or 0) <= revision:
                continue
            lines = (item.get("body") or "").splitlines()
            if not lines or lines[0] != "### Agency editorial PREPROD candidate apply PASS":
                continue
            fields = {}
            for line in lines[1:]:
                if ": " in line:
                    name, val = line.split(": ", 1)
                    if val.startswith("`") and val.endswith("`"):
                        if name in fields:
                            raise NativeImageError("Duplicate PREPROD receipt field.")
                        fields[name] = val[1:-1]
            if (all(fields.get(key) == val for key, val in expected.items())
                    and ISSUE.fullmatch(fields.get("node_id", ""))):
                if expected["trusted_main"] != trusted_main and (
                    item.get("id") != 7429333142 or fields.get("node_id") != "52"
                    or fields.get("run_id") != "47461630821"
                ):
                    continue
                receipts.append(item)
        if not receipts:
            raise NativeImageError("Exact PREPROD Article apply receipt missing.")
    return payload, revision, payload_hash


def plain_alt(value: object) -> bool:
    if not isinstance(value, str) or not (1 <= len(value.strip()) <= 300):
        return False
    return value == value.strip() and not any(ord(c) < 32 or ord(c) == 127 for c in value) and "<" not in value and ">" not in value


def validate_snapshot(manifest: dict, asset: bytes, issue: int, revision: int,
                      payload_sha: str, main: str) -> tuple[str, dict, str]:
    """Validate exact live File API snapshot; build an ephemeral #584 profile."""
    if issue < MIN_NEW_ISSUE or not ISSUE.fullmatch(str(issue)):
        raise NativeImageError("Only future new Article issues are eligible.")
    if not SHA.fullmatch(payload_sha) or not re.fullmatch(r"[0-9a-f]{40}", main):
        raise NativeImageError("Invalid source identity.")
    fields = {
        "schema_version", "source", "issue_number", "candidate_id",
        "candidate_revision", "payload_sha256", "trusted_main", "node_id",
        "node_uuid", "node_revision_id", "fid", "file_uuid",
        "filename", "asset_sha256", "mime", "width", "height", "bytes", "alt"
    }
    if not isinstance(manifest, dict) or set(manifest) != fields:
        raise NativeImageError("Invalid closed native image manifest.")
    if (manifest["schema_version"] != 1 or manifest["source"] != "DRUPAL_PREPROD_FILE_API"
            or manifest["issue_number"] != issue
            or manifest["candidate_id"] != f"agency-article-{issue}"
            or manifest["candidate_revision"] != revision
            or manifest["payload_sha256"] != payload_sha
            or manifest["trusted_main"] != main):
        raise NativeImageError("Manifest candidate/main mismatch.")
    if any(not isinstance(manifest[key], int) or isinstance(manifest[key], bool)
           or manifest[key] <= 0 for key in ("node_id", "node_revision_id", "fid", "width", "height", "bytes")):
        raise NativeImageError("Manifest node/File identity is invalid.")
    if (not UUID.fullmatch(str(manifest["node_uuid"]))
            or not UUID.fullmatch(str(manifest["file_uuid"]))):
        raise NativeImageError("Manifest UUIDs are invalid.")
    if (not NAME.fullmatch(str(manifest["filename"])) or
            manifest["mime"] != "image/webp" or
            manifest["width"] > 2400 or manifest["height"] > 1600 or
            manifest["bytes"] > MAX_BYTES or len(asset) != manifest["bytes"]):
        raise NativeImageError("WebP MIME, filename, size or dimensions not allowed.")
    expected_alts = {"fr", "en", "nl"} if issue >= 1595 else {"fr", "en"}
    if (not isinstance(manifest["alt"], dict)
            or (set(manifest["alt"]) != expected_alts if issue >= 1595
                else set(manifest["alt"]) not in ({"fr", "en"}, {"fr", "en", "nl"}))):
        raise NativeImageError("Editorial ALT language identity missing.")
    if not all(plain_alt(manifest["alt"][lang]) for lang in manifest["alt"]):
        raise NativeImageError("Editorial ALT must be bounded plain text.")
    if (not SHA.fullmatch(str(manifest["asset_sha256"])) or
            not hashlib.sha256(asset).hexdigest() == manifest["asset_sha256"]):
        raise NativeImageError("Image bytes are stale or untrusted.")
    # Independent container check; the remote File API reader additionally
    # decodes the image with GD. This is deliberately not a remote file path.
    if len(asset) < 16 or asset[:4] != b"RIFF" or asset[8:12] != b"WEBP" or int.from_bytes(asset[4:8], "little") + 8 != len(asset):
        raise NativeImageError("WebP container is malformed.")
    # Do not accept a merely plausible RIFF header: decode actual bytes with
    # the existing PHP GD raster engine on the trusted Actions runner.
    php_code = (
        '$bytes=stream_get_contents(STDIN);'
        '$image=@imagecreatefromstring($bytes);'
        'if (!$image instanceof GdImage) { exit(2); }'
        'echo imagesx($image),"x",imagesy($image);'
    )
    try:
        decoded = subprocess.run(
            ["php", "-r", php_code], input=asset, capture_output=True,
            timeout=10, check=False
        )
    except (OSError, subprocess.TimeoutExpired) as exc:
        raise NativeImageError("The required WebP decoder is unavailable.") from exc
    if decoded.returncode != 0 or decoded.stdout.decode("ascii", "replace").strip() != (
        f"{manifest['width']}x{manifest['height']}"
    ):
        raise NativeImageError("WebP bytes could not be decoded to the proven dimensions.")
    profile = {
        "issue_number": issue,
        "bundle": "article",
        "article_payload_sha256": payload_sha,
        "field_name": "field_feature_image",
        "asset": {
            "path": f"assets/editorial/native-preprod-{issue}.webp",
            "filename": f"agency-native-{manifest['asset_sha256'][:16]}.webp",
            "sha256": manifest["asset_sha256"],
            "mime": "image/webp",
            "width": manifest["width"],
            "height": manifest["height"],
            "max_bytes": manifest["bytes"]
        },
        "alt": manifest["alt"],
    }
    return digest(manifest), profile, digest(profile)



def asset_paths(primary: Path) -> dict[str, Path]:
    """Fixed private transport names; never accept paths from manifest/issue text."""
    if primary.suffix != ".webp":
        raise NativeImageError("Localized transport requires WebP files.")
    return {lang: primary if lang == "fr" else primary.with_name(primary.stem + "-" + lang + ".webp")
            for lang in ("fr", "en", "nl")}


def validate_localized_snapshot(manifest: dict, primary: Path, issue: int, revision: int,
                                payload_sha: str, main: str) -> tuple[str, dict, str]:
    fields = {"schema_version", "source", "issue_number", "candidate_id",
              "candidate_revision", "payload_sha256", "trusted_main", "node_id",
              "node_uuid", "node_revision_id", "images", "aliases"}
    languages = {"fr", "en", "nl"}
    if (set(manifest) != fields or type(manifest["schema_version"]) is not int
            or manifest["schema_version"] != 2 or not isinstance(manifest["images"], dict)
            or set(manifest["images"]) != languages):
        raise NativeImageError("Invalid closed localized manifest.")
    aliases = manifest["aliases"]
    if (not isinstance(aliases, dict) or set(aliases) != languages
            or any(not isinstance(alias, str) or not re.fullmatch(r"/[A-Za-z0-9/_%.~\\-]{1,250}", alias)
                   or "//" in alias or any(part in (".", "..") for part in alias.split("/"))
                   or alias == f"/node/{manifest['node_id']}" for alias in aliases.values())):
        raise NativeImageError("Localized source aliases are not exact bounded paths.")
    images = manifest["images"]
    image_fields = {"fid", "file_uuid", "uri", "filename", "asset_sha256",
                    "mime", "width", "height", "bytes", "alt"}
    if any(not isinstance(image, dict) or set(image) != image_fields for image in images.values()):
        raise NativeImageError("Invalid localized File identity.")
    alts = {lang: image["alt"] for lang, image in images.items()}
    assets = {}
    paths = asset_paths(primary)
    for lang, image in images.items():
        if image["uri"] != "public://articles/" + str(image["filename"]):
            raise NativeImageError("Localized File URI is outside the bounded articles directory.")
        # Reuse the full original decoder/metadata verifier for each language.
        single = {key: value for key, value in manifest.items() if key not in {"images", "aliases"}}
        single.update({key: value for key, value in image.items() if key not in {"uri", "alt"}})
        single.update(schema_version=1, alt=alts)
        if not paths[lang].is_file() or paths[lang].stat().st_size > MAX_BYTES:
            raise NativeImageError("Localized source file missing or oversized.")
        _, profile, _ = validate_snapshot(single, paths[lang].read_bytes(), issue, revision, payload_sha, main)
        assets[lang] = profile["asset"]
        if lang != "fr":
            assets[lang]["path"] = f"assets/editorial/native-preprod-{issue}-{lang}.webp"
    hashes = {lang: asset["sha256"] for lang, asset in assets.items()}
    if len(set(hashes.values())) < 2:
        raise NativeImageError("Localized manifest requires distinct image bytes.")
    # A single FID or File UUID/URI cannot simultaneously identify different bytes.
    for key in ("fid", "file_uuid", "uri"):
        seen = {}
        for image in images.values():
            old = seen.setdefault(image[key], image["asset_sha256"])
            if old != image["asset_sha256"]:
                raise NativeImageError("Conflicting localized File identities.")
    if issue == 1607 and (manifest["node_id"] != 52 or len(set(hashes.values())) != 3):
        raise NativeImageError("Chronique requires its exact node and three distinct images.")
    profile["asset"] = assets["fr"]  # existing primary transport input, never a fallback
    profile["localized_assets"] = assets
    return digest(manifest), profile, digest(profile)


def validate_source(manifest: dict, primary: Path, issue: int, revision: int,
                    payload_sha: str, main: str) -> tuple[str, dict, str]:
    if manifest.get("schema_version") == 2:
        return validate_localized_snapshot(manifest, primary, issue, revision, payload_sha, main)
    if issue == 1607:
        raise NativeImageError("Chronique requires the localized manifest contract.")
    return validate_snapshot(manifest, primary.read_bytes(), issue, revision, payload_sha, main)


def localized_identity(manifest: dict) -> dict:
    if manifest.get("schema_version") != 2:
        return {}
    images = manifest["images"]
    return {
        "manifest_schema": 2,
        **{f"preprod_url_{lang}": f"https://preprod.emergingdigital.be/{lang}{alias}"
           for lang, alias in manifest["aliases"].items()},
        "asset_set_sha256": digest({lang: image["asset_sha256"] for lang, image in images.items()}),
        **{f"{key}_{lang}": image[key] for lang, image in images.items()
           for key in ("fid", "file_uuid", "asset_sha256")},
    }

def main() -> int:
    p = argparse.ArgumentParser()
    p.add_argument("--issue", type=int, required=True)
    p.add_argument("--payload-comments", type=Path)
    p.add_argument("--payload-output", type=Path)
    p.add_argument("--manifest", type=Path)
    p.add_argument("--asset", type=Path)
    p.add_argument("--profile-output", type=Path)
    p.add_argument("--identity-output", type=Path)
    p.add_argument("--candidate-revision", type=int)
    p.add_argument("--payload-sha256")
    p.add_argument("--trusted-main")
    args = p.parse_args()
    try:
        if args.issue < MIN_NEW_ISSUE:
            raise NativeImageError("Historical issues must use their immutable repository-owned profile.")
        if args.payload_comments:
            if not args.payload_output:
                raise NativeImageError("Payload output is missing.")
            payload, revision, sha = owner_payload(args.payload_comments, args.issue, args.trusted_main)
            args.payload_output.write_bytes(canonical(payload))
            print(json.dumps({"candidate_revision": revision, "payload_sha256": sha}))
        else:
            if not all((args.manifest, args.asset, args.profile_output, args.identity_output,
                        args.candidate_revision, args.payload_sha256, args.trusted_main)):
                raise NativeImageError("Incomplete source inspection inputs.")
            manifest = json.loads(args.manifest.read_text(encoding="utf-8"))
            manifest_sha, profile, profile_sha = validate_source(
                manifest, args.asset, args.issue, args.candidate_revision,
                args.payload_sha256, args.trusted_main)
            args.profile_output.write_bytes(canonical({"schema_version": 1, "profiles": {str(args.issue): profile}}))
            primary_image = manifest["images"]["fr"] if manifest["schema_version"] == 2 else manifest
            args.identity_output.write_bytes(canonical({
                "manifest_sha256": manifest_sha, "profile_sha256": profile_sha,
                "asset_sha256": profile["asset"]["sha256"],
                "node_id": manifest["node_id"], "node_uuid": manifest["node_uuid"],
                "revision_id": manifest["node_revision_id"],
                "fid": primary_image["fid"], "file_uuid": primary_image["file_uuid"],
                **localized_identity(manifest),
                "candidate_revision": manifest["candidate_revision"],
                "payload_sha256": manifest["payload_sha256"],
                "trusted_main": manifest["trusted_main"]
            }))
            print("NATIVE_IMAGE_SNAPSHOT=PASS")
    except (NativeImageError, ValueError, KeyError, TypeError, OSError) as exc:
        print(f"NATIVE_IMAGE_SNAPSHOT=FAIL_CLOSED: {exc}")
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
