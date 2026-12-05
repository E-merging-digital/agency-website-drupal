#!/usr/bin/env python3
"""Validate exact PREPROD-first evidence before governed PROD promotion."""

from __future__ import annotations

import argparse
import base64
import hashlib
import json
import re
import runpy
from pathlib import Path
from typing import Any

OWNER = "E-merging-digital"
BOT = "github-actions[bot]"
PREPROD_PREFIX = "https://preprod.emergingdigital.be/"
SERVICE_ISSUE = 1117
SERVICE_CANDIDATE_ID = "agency-service-1117"
SERVICE_FR_URL = "https://preprod.emergingdigital.be/fr/audit-site-web"
SERVICE_EN_URL = "https://preprod.emergingdigital.be/en/website-audit"


class ApprovalError(RuntimeError):
    """Raised when the promotion authority is incomplete or stale."""


def load_comments(path: Path) -> list[dict[str, Any]]:
    comments: list[dict[str, Any]] = []
    for raw_line in path.read_text(encoding="utf-8").splitlines():
        if not raw_line.strip():
            continue
        decoded = base64.b64decode(raw_line).decode("utf-8")
        comment = json.loads(decoded)
        if not isinstance(comment, dict):
            raise ApprovalError("Editorial comment evidence must decode to objects.")
        comments.append(comment)
    return comments


def canonical_profile(
    registry_path: Path,
    issue_number: int,
    payload_sha256: str,
    asset_path: Path,
) -> tuple[dict[str, Any], str, str]:
    registry = json.loads(registry_path.read_text(encoding="utf-8"))
    if not isinstance(registry, dict) or set(registry) != {"schema_version", "profiles"}:
        raise ApprovalError("Feature-image profile registry has an invalid closed schema.")
    if registry.get("schema_version") != 1 or not isinstance(registry.get("profiles"), dict):
        raise ApprovalError("Feature-image profile registry v1 is required.")
    profile = registry["profiles"].get(str(issue_number))
    if not isinstance(profile, dict):
        raise ApprovalError("Article promotion requires an exact repository-owned image profile.")
    expected = {
        "issue_number",
        "bundle",
        "article_payload_sha256",
        "field_name",
        "asset",
        "alt",
    }
    localized = "localized_assets" in profile
    if localized:
        if issue_number < 1542:
            raise ApprovalError("Localized profile requires the native Article route.")
        expected.add("localized_assets")
    if set(profile) != expected:
        raise ApprovalError("Feature-image profile keys are not exact.")
    if profile.get("issue_number") != issue_number:
        raise ApprovalError("Feature-image profile issue_number mismatch.")
    if profile.get("bundle") != "article" or profile.get("field_name") != "field_feature_image":
        raise ApprovalError("Feature-image profile is outside the Article contract.")
    if profile.get("article_payload_sha256") != payload_sha256:
        raise ApprovalError("Feature-image profile is stale for the current Article payload.")

    asset = profile.get("asset")
    alt = profile.get("alt")
    if not isinstance(asset, dict) or not isinstance(alt, dict):
        raise ApprovalError("Feature-image asset/ALT profile is invalid.")
    expected_asset = {"path", "filename", "sha256", "mime", "width", "height", "max_bytes"}
    if set(asset) != expected_asset or set(alt) not in ({"fr", "en"}, {"fr", "en", "nl"}):
        raise ApprovalError("Feature-image asset/ALT keys are not exact.")
    if issue_number >= 1595 and set(alt) != {"fr", "en", "nl"}:
        raise ApprovalError("New Article image profile requires FR/NL/EN ALT.")
    expected_mime = "image/jpeg" if issue_number == 1491 else "image/webp" if issue_number == 1404 or issue_number >= 1542 else "image/png"
    if asset.get("mime") != expected_mime:
        raise ApprovalError(f"Feature-image promotion requires {expected_mime} for issue #{issue_number}.")
    if issue_number == 1404 and (
        asset.get("path") != "assets/editorial/issue-1404-mcp-permissions-editorial-v1.webp"
        or asset.get("filename") != "agency-mcp-permissions-editorial-v1.webp"
        or asset.get("sha256") != "0c504f2f72d1fa9cb6569c404fd9d0ae0853d3cfdc49ae422076b19c3bcd24c6"
        or asset.get("width") != 1672
        or asset.get("height") != 941
        or asset.get("max_bytes") != 55408
        or profile.get("article_payload_sha256") != "dfeba8f86b6a51f02b7ba2d914aa3e94bdb4245e8f48785c34016421689eac07"
    ):
        raise ApprovalError("Issue #1404 requires the exact owner-approved WebP and Article payload.")
    if issue_number >= 1542 and (
        asset.get("path") != f"assets/editorial/native-preprod-{issue_number}.webp"
        or not re.fullmatch(r"agency-native-[0-9a-f]{16}\.webp", str(asset.get("filename")))
        or str(asset.get("filename")) != f"agency-native-{str(asset.get('sha256', ''))[:16]}.webp"
        or not isinstance(asset.get("width"), int) or asset["width"] <= 0 or asset["width"] > 2400
        or not isinstance(asset.get("height"), int) or asset["height"] <= 0 or asset["height"] > 1600
        or not isinstance(asset.get("max_bytes"), int) or asset["max_bytes"] <= 0 or asset["max_bytes"] > 5000000
    ):
        raise ApprovalError("Future Article must use an exact bounded PREPROD-native WebP profile.")
    if issue_number == 1404 and alt != {
        "fr": "Une application métier communique avec un agent IA à travers une passerelle qui limite les autorisations accordées.",
        "en": "A business application connects to an AI agent through a gateway that limits the permissions granted.",
    }:
        raise ApprovalError("Issue #1404 requires the exact reviewed FR/EN ALT values.")
    if not all(isinstance(alt.get(lang), str) and alt[lang].strip() for lang in alt):
        raise ApprovalError("Localized ALT values are mandatory.")
    if not asset_path.is_file():
        raise ApprovalError("Approved feature-image asset is missing.")
    asset_sha = hashlib.sha256(asset_path.read_bytes()).hexdigest()
    if asset_sha != asset.get("sha256"):
        raise ApprovalError("Approved feature-image asset hash mismatch.")

    if localized:
        checker = runpy.run_path(str(Path(__file__).with_name("editorial-native-image-manifest.py")))
        assets = profile["localized_assets"]
        if (not isinstance(assets, dict) or set(assets) != {"fr", "en", "nl"}
                or assets["fr"] != asset or set(alt) != set(assets)):
            raise ApprovalError("Localized asset/profile language mismatch.")
        for lang, path in checker["asset_paths"](asset_path).items():
            entry = assets[lang]
            if (not isinstance(entry, dict) or set(entry) != expected_asset
                    or not path.is_file() or path.stat().st_size > 5_000_000
                    or hashlib.sha256(path.read_bytes()).hexdigest() != entry["sha256"]):
                raise ApprovalError("Localized asset bytes do not match the profile.")
    canonical = json.dumps(
        profile,
        ensure_ascii=False,
        sort_keys=True,
        separators=(",", ":"),
    ) + "\n"
    profile_sha = hashlib.sha256(canonical.encode("utf-8")).hexdigest()
    return profile, profile_sha, asset_sha


def backtick_fields(body: str, heading: str) -> dict[str, str] | None:
    lines = body.splitlines()
    if not lines or lines[0] != heading:
        return None
    fields: dict[str, str] = {}
    for line in lines[1:]:
        match = re.fullmatch(r"([a-z][a-z0-9_]*): `([^`\r\n]+)`", line)
        if match is None:
            continue
        key, value = match.groups()
        if key in fields:
            raise ApprovalError(f"Duplicate receipt field: {key}.")
        fields[key] = value
    return fields


def approval_fields(body: str, issue_number: int) -> tuple[dict[str, str], dict[str, str]] | None:
    heading = (
        "## PROJECT LEAD — HUMAN APPROVAL / exact "
        f"#{issue_number} candidate approved for PROD promotion"
    )
    lines = body.splitlines()
    if not lines or lines[0] != heading:
        return None

    fields: dict[str, str] = {}
    urls: dict[str, str] = {}
    for line in lines[1:]:
        match = re.fullmatch(r"([A-Z][A-Z0-9_]*) = ([^\r\n]+)", line)
        if match is not None:
            key, value = match.groups()
            if key in fields:
                raise ApprovalError(f"Duplicate human approval field: {key}.")
            fields[key] = value.strip()
            continue
        url_match = re.fullmatch(r"- (FR|EN|NL): `(https://preprod\.emergingdigital\.be/[^`\s]+)`", line)
        if url_match is not None:
            lang, url = url_match.groups()
            if lang in urls:
                raise ApprovalError(f"Duplicate approved rendered URL: {lang}.")
            urls[lang] = url
    return fields, urls


def matching_bot_receipt(
    comments: list[dict[str, Any]],
    heading: str,
    expected: dict[str, str],
    after_comment_id: int | None = None,
) -> dict[str, Any]:
    matches: list[dict[str, Any]] = []
    for comment in comments:
        if comment.get("user", {}).get("login") != BOT:
            continue
        comment_id = int(comment.get("id") or 0)
        if after_comment_id is not None and comment_id <= after_comment_id:
            continue
        fields = backtick_fields(str(comment.get("body") or ""), heading)
        if fields is None:
            continue
        if all(fields.get(key) == value for key, value in expected.items()):
            matches.append(comment)
    if len(matches) != 1:
        causal = " after the exact approval" if after_comment_id is not None else ""
        raise ApprovalError(
            f"Expected exactly one bot receipt '{heading}' for the exact candidate{causal}; found {len(matches)}."
        )
    return matches[0]


def direct_owner_approval(
    comments: list[dict[str, Any]],
    issue_number: int,
) -> tuple[dict[str, Any], dict[str, str], dict[str, str]]:
    human_matches: list[tuple[dict[str, Any], dict[str, str], dict[str, str]]] = []
    for comment in comments:
        user = comment.get("user", {})
        if user.get("login") != OWNER or user.get("type") != "User":
            continue
        if comment.get("author_association") != "OWNER":
            continue
        if comment.get("performed_via_github_app") is not None:
            continue
        parsed = approval_fields(str(comment.get("body") or ""), issue_number)
        if parsed is None:
            continue
        fields, urls = parsed
        human_matches.append((comment, fields, urls))
    if not human_matches:
        raise ApprovalError("No exact direct owner-authored Project Lead approval was found.")
    # Historical approvals remain auditable; only the latest direct owner
    # approval can authorize the current evidence and must pass every gate.
    return max(human_matches, key=lambda match: int(match[0].get("id") or 0))


def exact_service_owner_approval(
    comments: list[dict[str, Any]],
    issue_number: int,
    expected: dict[str, str],
    after_comment_id: int | None = None,
) -> tuple[dict[str, Any], dict[str, str]]:
    matches: list[tuple[dict[str, Any], dict[str, str]]] = []
    for comment in comments:
        user = comment.get("user", {})
        if user.get("login") != OWNER or user.get("type") != "User":
            continue
        if comment.get("author_association") != "OWNER":
            continue
        if comment.get("performed_via_github_app") is not None:
            continue
        comment_id = int(comment.get("id") or 0)
        if after_comment_id is not None and comment_id <= after_comment_id:
            continue
        parsed = approval_fields(str(comment.get("body") or ""), issue_number)
        if parsed is None:
            continue
        fields, _urls = parsed
        if all(fields.get(key) == value for key, value in expected.items()):
            matches.append((comment, fields))
    if len(matches) != 1:
        causal = " after the exact PREPROD evidence" if after_comment_id is not None else ""
        raise ApprovalError(
            "Expected exactly one direct owner-authored Project Lead approval "
            f"for the current exact Service candidate/main{causal}; found {len(matches)}."
        )
    return matches[0]


def validate_native_article(
    args: argparse.Namespace,
    comments: list[dict[str, Any]],
    profile: dict[str, Any],
    profile_sha: str,
    asset_sha: str,
) -> dict[str, Any]:
    """For new issues only: existing owner approval plus pinned File API snapshot."""
    if args.issue_number < 1542 or args.native_manifest is None or args.asset_path is None:
        raise ApprovalError("Native image mode is not allowed for historical issues.")
    manifest = json.loads(args.native_manifest.read_text(encoding="utf-8"))
    # Reuse exactly the same snapshot checker as the PREPROD capture job.
    checker = runpy.run_path(str(Path(__file__).with_name("editorial-native-image-manifest.py")))
    manifest_sha, derived_profile, derived_profile_sha = checker["validate_source"](
        manifest, args.asset_path, args.issue_number,
        int(args.candidate_revision), args.payload_sha256, args.trusted_main
    )
    if derived_profile != profile or derived_profile_sha != profile_sha:
        raise ApprovalError("The native WebP profile was not derived from the trusted source.")

    # The immutable owner payload, not the image profile, defines V1 vs V2.
    marker = "<!-- agency-editorial-payload:v1 -->"
    candidates = [
        c for c in comments
        if c.get("id") == int(args.candidate_revision)
        and c.get("user", {}).get("login") == OWNER
        and str(c.get("body") or "").startswith(marker)
    ]
    if len(candidates) != 1:
        raise ApprovalError("Exact owner Article payload comment is missing.")
    try:
        candidate = json.loads(candidates[0]["body"][len(marker):].strip())
    except (ValueError, TypeError) as exc:
        raise ApprovalError("Exact owner Article payload is invalid.") from exc
    if (not isinstance(candidate, dict)
            or type(candidate.get("schema_version")) is not int
            or candidate["schema_version"] not in (1, 2)
            or candidate.get("issue_number") != args.issue_number
            or checker["digest"](candidate) != args.payload_sha256):
        raise ApprovalError("Owner Article schema/hash does not match the image candidate.")
    trilingual = candidate["schema_version"] == 2
    if args.issue_number >= 1595 and not trilingual:
        raise ApprovalError("New Article requires the V2 trilingual owner payload.")
    required_alt = {"fr", "en", "nl"} if trilingual else {"fr", "en"}
    localized = manifest["schema_version"] == 2
    primary_image = manifest["images"]["fr"] if localized else manifest
    manifest_alt = {lang: image["alt"] for lang, image in manifest["images"].items()} if localized else manifest["alt"]
    if set(profile["alt"]) != required_alt or set(manifest_alt) != required_alt:
        raise ApprovalError("Article image ALT must match the immutable owner payload languages.")

    approval, fields, urls = direct_owner_approval(comments, args.issue_number)
    if approval.get("created_at") != approval.get("updated_at") or not approval.get("created_at"):
        raise ApprovalError("Native Article approval must be a new unedited direct OWNER comment.")
    exact = {
        "CANDIDATE_ID": f"agency-article-{args.issue_number}",
        "CANDIDATE_REVISION": args.candidate_revision,
        "ARTICLE_PAYLOAD_SHA256": args.payload_sha256,
        "IMAGE_PROFILE_SHA256": profile_sha,
        "IMAGE_ASSET_SHA256": asset_sha,
        "IMAGE_MANIFEST_SHA256": manifest_sha,
        "PREPROD_NODE_ID": str(manifest["node_id"]),
        "PREPROD_NODE_UUID": manifest["node_uuid"],
        "PREPROD_ARTICLE_REVISION_AFTER_IMAGE": str(manifest["node_revision_id"]),
        "PREPROD_IMAGE_FID": str(primary_image["fid"]),
        "PREPROD_IMAGE_FILE_UUID": primary_image["file_uuid"],
        "HUMAN_REVIEW": "PASS",
        "CONTENT": "APPROVED",
        "IMAGE": "APPROVED",
        "ALT_FR_NL_EN" if trilingual else "ALT_FR_EN": "APPROVED",
        "IMAGE_SOURCE_POLICY": "APPROVED",
        "RESPONSIVE_RENDER": "APPROVED",
        "LISTING_DETAIL_RENDER": "APPROVED",
        "EXACT_CANDIDATE_PROMOTION_TO_PROD": "AUTHORIZED",
        "CONTENT_CHANGE_AFTER_APPROVAL": "INVALIDATES_APPROVAL",
        "IMAGE_CHANGE_AFTER_APPROVAL": "INVALIDATES_APPROVAL",
    }
    if localized:
        image_identity = checker["localized_identity"](manifest)
        exact.update({"IMAGE_MANIFEST_SCHEMA": "2",
                      "IMAGE_ASSET_SET_SHA256": image_identity["asset_set_sha256"]})
        for lang in ("fr", "en", "nl"):
            for key in ("fid", "file_uuid", "asset_sha256"):
                exact[f"PREPROD_IMAGE_{key.upper()}_{lang.upper()}"] = str(image_identity[f"{key}_{lang}"])
    elif "IMAGE_MANIFEST_SCHEMA" in fields or "IMAGE_ASSET_SET_SHA256" in fields:
        raise ApprovalError("A localized approval cannot authorize a legacy mono-image manifest.")
    for key, value in exact.items():
        if fields.get(key) != str(value):
            raise ApprovalError(f"Native Article approval field {key} does not match.")
    expected_urls = {"FR", "EN", "NL"} if trilingual else {"FR", "EN"}
    if set(urls) != expected_urls or not all(url.startswith(PREPROD_PREFIX) for url in urls.values()):
        raise ApprovalError("Direct native Article approval must bind all required PREPROD URLs.")
    if localized and any(urls[lang.upper()] != image_identity[f"preprod_url_{lang}"]
                         for lang in ("fr", "en", "nl")):
        raise ApprovalError("Localized approval URLs must match the exact PREPROD aliases.")
    if trilingual and not urls["NL"].startswith(PREPROD_PREFIX + "nl/"):
        raise ApprovalError("NL owner approval URL must use the NL PREPROD route.")
    article_apply = re.fullmatch(r"([1-9][0-9]*) / SUCCESS", fields.get("PREPROD_ARTICLE_APPLY", ""))
    image_manifest_run = re.fullmatch(r"([1-9][0-9]*) / SUCCESS", fields.get("PREPROD_IMAGE_MANIFEST", ""))
    if article_apply is None or image_manifest_run is None:
        raise ApprovalError("Native Article PREPROD apply/manifest run identities are missing.")
    apply_main = checker["article_apply_main"](args.issue_number, int(args.candidate_revision),
                                             args.payload_sha256, args.trusted_main)
    article_receipt = matching_bot_receipt(comments,
        "### Agency editorial PREPROD candidate apply PASS", {
            "candidate_id": f"agency-article-{args.issue_number}",
            "candidate_revision": args.candidate_revision,
            "payload_sha256": args.payload_sha256,
            "trusted_main": apply_main,
            "target": "PREPROD",
            "node_id": str(manifest["node_id"]),
            "run_id": article_apply.group(1),
            "prod_write": "NONE",
        })
    if apply_main != args.trusted_main and (
        article_receipt.get("id") != 7429333142 or manifest["node_id"] != 52
        or article_apply.group(1) != "47461630821" or not localized
    ):
        raise ApprovalError("Exact historical Chronique apply receipt mismatch.")
    manifest_receipt = matching_bot_receipt(comments,
        "### Agency editorial native image manifest PASS", {
            "source": "DRUPAL_PREPROD_FILE_API",
            "issue_number": str(args.issue_number),
            "candidate_id": f"agency-article-{args.issue_number}",
            "candidate_revision": args.candidate_revision,
            "payload_sha256": args.payload_sha256,
            "trusted_main": args.trusted_main,
            "manifest_sha256": manifest_sha,
            "profile_sha256": profile_sha,
            "asset_sha256": asset_sha,
            "node_id": str(manifest["node_id"]),
            "node_uuid": manifest["node_uuid"],
            "revision_id": str(manifest["node_revision_id"]),
            "fid": str(primary_image["fid"]),
            "file_uuid": primary_image["file_uuid"],
            "run_id": image_manifest_run.group(1),
            "target": "PREPROD",
            "prod_write": "NONE",
            "route_outcome": "success",
            **{key: str(value) for key, value in checker["localized_identity"](manifest).items()},
        })
    # Replaying or superseding the manifest after the human GO requires a
    # new human approval, even when the image bytes happen to be identical.
    new_manifests = [
        c for c in comments
        if c.get("user", {}).get("login") == "github-actions[bot]"
        and str(c.get("body") or "").startswith("### Agency editorial native image manifest PASS\n")
    ]
    if not new_manifests or max(
        int(c.get("id") or 0) for c in new_manifests
    ) != int(manifest_receipt.get("id") or 0):
        raise ApprovalError("A newer native WebP manifest superseded the approved source.")
    approval_id = int(approval.get("id") or 0)
    if (int(article_receipt.get("id") or 0) <= int(args.candidate_revision)
            or int(manifest_receipt.get("id") or 0) <= int(article_receipt.get("id") or 0)
            or approval_id <= int(manifest_receipt.get("id") or 0)):
        raise ApprovalError("Native source or OWNER approval evidence is stale.")
    if not args.native_preflight:
        matching_bot_receipt(comments, "### Agency editorial dry-run PASS", {
            "candidate_kind": "article",
            "payload_sha256": args.payload_sha256,
            "trusted_main": args.trusted_main,
            "route_outcome": "success",
        }, after_comment_id=approval_id)
    return {
        "status": "PASS", "verdict": "AUTHORIZED",
        "candidate_id": f"agency-article-{args.issue_number}",
        "candidate_revision": int(args.candidate_revision),
        "payload_sha256": args.payload_sha256,
        "trusted_main": args.trusted_main,
        "approval_comment_id": approval_id,
        "profile_sha256": profile_sha,
        "asset_sha256": asset_sha,
        "asset_path": profile["asset"]["path"],
        "manifest_sha256": manifest_sha,
        "preprod_node_id": manifest["node_id"],
        "preprod_node_uuid": manifest["node_uuid"],
        "preprod_revision_id": manifest["node_revision_id"],
        "preprod_fid": primary_image["fid"],
        **checker["localized_identity"](manifest),
        "fr_url": urls["FR"], "en_url": urls["EN"],
        **({"nl_url": urls["NL"]} if trilingual else {}),
        "image_waiver": "UNSUPPORTED",
    }


def validate_article(args: argparse.Namespace, comments: list[dict[str, Any]]) -> dict[str, Any]:
    if not re.fullmatch(r"[1-9][0-9]*", args.candidate_revision):
        raise ApprovalError("Article candidate revision must be a positive comment id.")
    candidate_revision = int(args.candidate_revision)
    if args.profile_registry is None or args.asset_path is None:
        raise ApprovalError("Article promotion requires image profile and asset inputs.")

    profile, profile_sha, asset_sha = canonical_profile(
        args.profile_registry,
        args.issue_number,
        args.payload_sha256,
        args.asset_path,
    )
    if args.issue_number >= 1542:
        return validate_native_article(args, comments, profile, profile_sha, asset_sha)
    candidate_id = f"agency-article-{args.issue_number}"
    mcp = args.issue_number == 1404
    if mcp and (
        candidate_revision != 6110961556
        or args.payload_sha256 != "dfeba8f86b6a51f02b7ba2d914aa3e94bdb4245e8f48785c34016421689eac07"
    ):
        raise ApprovalError("Issue #1404 requires the exact historical owner Article candidate.")

    prod_dry_run = matching_bot_receipt(
        comments,
        "### Agency editorial dry-run PASS",
        {
            "payload_sha256": args.payload_sha256,
            "trusted_main": args.trusted_main,
            "route_outcome": "success",
        },
    )
    approval, fields, urls = direct_owner_approval(comments, args.issue_number)

    exact_values = {
        "CANDIDATE_ID": candidate_id,
        "CANDIDATE_REVISION": str(candidate_revision),
        "ARTICLE_PAYLOAD_SHA256": args.payload_sha256,
        "IMAGE_PROFILE_SHA256": profile_sha,
        "IMAGE_ASSET_SHA256": asset_sha,
        "HUMAN_REVIEW": "PASS",
        "CONTENT": "APPROVED",
        "IMAGE": "APPROVED",
        "ALT_FR_EN": "APPROVED",
        "IMAGE_SOURCE_POLICY": "APPROVED",
        "RESPONSIVE_RENDER": "APPROVED",
        "LISTING_DETAIL_RENDER": "APPROVED",
        "EXACT_CANDIDATE_PROMOTION_TO_PROD": "AUTHORIZED",
        "CONTENT_CHANGE_AFTER_APPROVAL": "INVALIDATES_APPROVAL",
        "IMAGE_CHANGE_AFTER_APPROVAL": "INVALIDATES_APPROVAL",
    }
    for key, expected in exact_values.items():
        if fields.get(key) != expected:
            raise ApprovalError(f"Human approval field {key} does not match the exact candidate.")
    if set(urls) != {"FR", "EN"} or not all(url.startswith(PREPROD_PREFIX) for url in urls.values()):
        raise ApprovalError("Human approval must bind exact FR and EN PREPROD rendered URLs.")

    article_apply = re.fullmatch(r"([1-9][0-9]*) / SUCCESS", fields.get("PREPROD_ARTICLE_APPLY", ""))
    preprod_node = re.fullmatch(r"([1-9][0-9]*)", fields.get("PREPROD_NODE_ID", ""))
    article_revision = re.fullmatch(
        r"([1-9][0-9]*)",
        fields.get("PREPROD_ARTICLE_REVISION_AFTER_IMAGE", ""),
    )
    image_apply = re.fullmatch(r"([1-9][0-9]*) / SUCCESS", fields.get("PREPROD_IMAGE_APPLY", ""))
    image_post = re.fullmatch(
        r"([1-9][0-9]*) / SUCCESS / IDEMPOTENT",
        fields.get("PREPROD_IMAGE_POST_APPLY_DRY_RUN", ""),
    )
    if None in (article_apply, preprod_node, article_revision, image_apply) or (not mcp and image_post is None):
        raise ApprovalError("Human approval PREPROD execution fields are incomplete or malformed.")

    article_run = article_apply.group(1)
    node_id = preprod_node.group(1)
    revision_id = article_revision.group(1)
    image_run = image_apply.group(1)
    if mcp and (article_run, node_id, revision_id, image_run) != ("38154962644", "42", "65", "42911099314"):
        raise ApprovalError("Issue #1404 PREPROD Article/image evidence does not match the exact owner receipts.")
    image_post_run = image_post.group(1) if image_post is not None else None

    preprod_article = matching_bot_receipt(
        comments,
        "### Agency editorial PREPROD candidate apply PASS",
        {
            "target": "PREPROD",
            "candidate_id": candidate_id,
            "candidate_revision": str(candidate_revision),
            "payload_sha256": args.payload_sha256,
            "trusted_main": "14cbc02945c37a72732b2b7a05b16593f79848e6" if mcp else args.trusted_main,
            "run_id": article_run,
            "node_id": node_id,
            "prod_write": "NONE",
        },
    )
    preprod_image = matching_bot_receipt(
        comments,
        "### Agency editorial image apply PASS",
        {
            "profile_sha256": profile_sha,
            "asset_sha256": asset_sha,
            "trusted_main": "30cb29b7c4666da92fe1315be9a2bf0b30e828a2" if mcp else args.trusted_main,
            "target": "PREPROD",
            "run_id": image_run,
            "route_outcome": "success",
            "node_id": node_id,
            "revision_id": revision_id,
            "prod_write": "NONE",
            **({"verdict": "REPAIRED", "fid": "12", "uri": "public://articles/agency-mcp-permissions-editorial-v1.webp"} if mcp else {}),
        },
    )
    # The #1404 image apply receipt itself proves the exact post-state.
    preprod_image_post = None
    if not mcp:
        preprod_image_post = matching_bot_receipt(
            comments,
            "### Agency editorial image dry-run PASS",
            {
                "profile_sha256": profile_sha,
                "asset_sha256": asset_sha,
                "trusted_main": args.trusted_main,
                "target": "PREPROD",
                "run_id": image_post_run,
                "route_outcome": "success",
                "verdict": "IDEMPOTENT",
                "node_id": node_id,
                "revision_id": revision_id,
                "prod_write": "NONE",
            },
        )

    if mcp and (int(preprod_article.get("id") or 0) != 6111077035
                or int(preprod_image.get("id") or 0) != 6780534837):
        raise ApprovalError("Issue #1404 must match the exact historical PREPROD bot receipts.")
    approval_id = int(approval.get("id") or 0)
    evidence_ids = [
        candidate_revision,
        int(preprod_article.get("id") or 0),
        int(preprod_image.get("id") or 0),
    ]
    if preprod_image_post is not None:
        evidence_ids.append(int(preprod_image_post.get("id") or 0))
    if approval_id <= max(evidence_ids):
        raise ApprovalError("Project Lead approval is stale or predates exact PREPROD evidence.")
    prod_dry_run_id = int(prod_dry_run.get("id") or 0)
    if prod_dry_run_id <= approval_id:
        raise ApprovalError("Fresh PROD dry-run must occur after exact human approval.")

    return {
        "status": "PASS",
        "verdict": "AUTHORIZED",
        "candidate_id": candidate_id,
        "candidate_revision": candidate_revision,
        "payload_sha256": args.payload_sha256,
        "trusted_main": args.trusted_main,
        "approval_comment_id": approval_id,
        "profile_sha256": profile_sha,
        "asset_sha256": asset_sha,
        "asset_path": profile["asset"]["path"],
        "preprod_node_id": int(node_id),
        "preprod_revision_id": int(revision_id),
        "fr_url": urls["FR"],
        "en_url": urls["EN"],
        "image_waiver": "UNSUPPORTED",
    }


def validate_service(args: argparse.Namespace, comments: list[dict[str, Any]]) -> dict[str, Any]:
    if args.issue_number != SERVICE_ISSUE:
        raise ApprovalError("Service PROD V1 supports only issue #1117.")
    if not re.fullmatch(r"[0-9a-f]{40}", args.candidate_revision):
        raise ApprovalError("Service candidate revision must be an exact Git blob SHA.")

    preprod_apply = matching_bot_receipt(
        comments,
        "### Agency editorial PREPROD candidate apply PASS",
        {
            "target": "PREPROD",
            "candidate_id": SERVICE_CANDIDATE_ID,
            "candidate_revision": args.candidate_revision,
            "payload_sha256": args.payload_sha256,
            "trusted_main": args.trusted_main,
            "node_id": "41",
            "revision_id": "48",
            "prod_write": "NONE",
        },
    )

    exact_values = {
        "CANDIDATE_ID": SERVICE_CANDIDATE_ID,
        "CANDIDATE_REVISION": args.candidate_revision,
        "PAYLOAD_SHA256": args.payload_sha256,
        "TRUSTED_MAIN": args.trusted_main,
        "PREPROD_NODE_ID": "41",
        "PREPROD_REVISION_ID": "48",
        "FR_PREPROD_URL": SERVICE_FR_URL,
        "EN_PREPROD_URL": SERVICE_EN_URL,
        "HUMAN_REVIEW": "PASS",
        "CONTENT": "APPROVED",
        "EXACT_CANDIDATE_PROMOTION_TO_PROD": "AUTHORIZED",
        "CONTENT_CHANGE_AFTER_APPROVAL": "INVALIDATES_APPROVAL",
    }
    preprod_evidence_id = int(preprod_apply.get("id") or 0)
    approval, fields = exact_service_owner_approval(
        comments,
        args.issue_number,
        exact_values,
        after_comment_id=preprod_evidence_id,
    )

    approval_id = int(approval.get("id") or 0)
    if approval_id <= preprod_evidence_id:
        raise ApprovalError("Project Lead approval is stale or predates exact PREPROD evidence.")

    prod_dry_run = matching_bot_receipt(
        comments,
        "### Agency editorial dry-run PASS",
        {
            "candidate_kind": "service",
            "candidate_id": SERVICE_CANDIDATE_ID,
            "candidate_revision": args.candidate_revision,
            "payload_sha256": args.payload_sha256,
            "trusted_main": args.trusted_main,
            "route_outcome": "success",
        },
        after_comment_id=approval_id,
    )
    prod_dry_run_id = int(prod_dry_run.get("id") or 0)

    return {
        "status": "PASS",
        "verdict": "AUTHORIZED",
        "candidate_id": SERVICE_CANDIDATE_ID,
        "candidate_revision": args.candidate_revision,
        "payload_sha256": args.payload_sha256,
        "trusted_main": args.trusted_main,
        "approval_comment_id": approval_id,
        "prod_dry_run_comment_id": prod_dry_run_id,
        "preprod_node_id": 41,
        "preprod_revision_id": 48,
        "fr_url": SERVICE_FR_URL,
        "en_url": SERVICE_EN_URL,
        "image_waiver": "NOT_REQUIRED",
    }


def validate(args: argparse.Namespace) -> dict[str, Any]:
    if not re.fullmatch(r"[0-9a-f]{64}", args.payload_sha256):
        raise ApprovalError("payload_sha256 must be lowercase SHA-256.")
    if not re.fullmatch(r"[0-9a-f]{40}", args.trusted_main):
        raise ApprovalError("trusted_main must be lowercase Git SHA-1.")
    if args.issue_number <= 0:
        raise ApprovalError("Issue number must be positive.")

    comments = load_comments(args.comments_b64)
    if args.candidate_kind == "service":
        return validate_service(args, comments)
    return validate_article(args, comments)


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--comments-b64", type=Path, required=True)
    parser.add_argument("--issue-number", type=int, required=True)
    parser.add_argument("--candidate-kind", choices=("article", "service"), default="article")
    parser.add_argument("--candidate-revision", required=True)
    parser.add_argument("--payload-sha256", required=True)
    parser.add_argument("--trusted-main", required=True)
    parser.add_argument("--profile-registry", type=Path)
    parser.add_argument("--asset-path", type=Path)
    parser.add_argument("--native-manifest", type=Path)
    parser.add_argument("--native-preflight", action="store_true")
    parser.add_argument("--output", type=Path, required=True)
    args = parser.parse_args()

    try:
        result = validate(args)
    except (ApprovalError, ValueError, KeyError, json.JSONDecodeError) as exc:
        print(f"EDITORIAL_PROMOTION_REFUSED={exc}")
        return 1

    args.output.write_text(
        json.dumps(result, sort_keys=True, indent=2) + "\n",
        encoding="utf-8",
    )
    print("EDITORIAL_PROMOTION_AUTHORIZED=YES")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
