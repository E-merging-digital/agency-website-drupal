#!/usr/bin/env python3
"""Synthetic source-only regression for #1540; never touches Drupal hosts."""
import argparse
import base64
import copy
import hashlib
import json
import runpy
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
NATIVE = runpy.run_path(str(ROOT / "runner/editorial-native-image-manifest.py"))
PROMOTION = runpy.run_path(str(ROOT / "runner/validate-editorial-promotion-approval.py"))
ISSUE = 1542
MAIN = "a" * 40
WEBP = base64.b64decode("UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoCAAIAAUAmJaQAA3AA/v0n4AA=")
NODE_UUID = "12345678-1234-4234-8234-123456789abc"
FILE_UUID = "abcdefab-1234-4234-8234-abcdefabcdef"
Q = chr(96)


def bot(ident, heading, fields):
    return {
        "id": ident, "user": {"login": "github-actions[bot]"},
        "body": heading + "\n\n" + "\n".join(f"{key}: {Q}{val}{Q}" for key, val in fields.items()),
        "created_at": "2026-11-12T00:00:00Z",
        "updated_at": "2026-11-12T00:00:00Z",
    }


class NativeImageManifestTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.base = Path(self.temp.name)
        self.asset = self.base / "asset.webp"
        self.asset.write_bytes(WEBP)
        self.payload = {
            "schema_version": 1, "issue_number": ISSUE, "bundle": "article",
            "published": True, "category": {"tid": 2, "name": "Blog"},
            "fr": {"title": "FR", "short_description": "Résumé", "body_html": "<p>Bonjour</p>"},
            "en": {"title": "EN", "short_description": "Summary", "body_html": "<p>Hello</p>"},
        }
        self.payload_sha = NATIVE["digest"](self.payload)
        self.manifest = {
            "schema_version": 1, "source": "DRUPAL_PREPROD_FILE_API",
            "issue_number": ISSUE, "candidate_id": f"agency-article-{ISSUE}",
            "candidate_revision": 100, "payload_sha256": self.payload_sha,
            "trusted_main": MAIN, "node_id": 46, "node_uuid": NODE_UUID,
            "node_revision_id": 52, "fid": 3, "file_uuid": FILE_UUID,
            "filename": "cover.webp", "asset_sha256": hashlib.sha256(WEBP).hexdigest(),
            "mime": "image/webp", "width": 2, "height": 2, "bytes": len(WEBP),
            "alt": {"fr": "Image du sujet", "en": "Topic illustration"},
        }
        self.manifest_path = self.base / "manifest.json"
        self.registry_path = self.base / "profiles.json"
        self.comments = []

    def tearDown(self):
        self.temp.cleanup()

    def snapshot(self, manifest=None, asset=None):
        return NATIVE["validate_snapshot"](
            manifest if manifest is not None else self.manifest,
            WEBP if asset is None else asset, ISSUE, 100, self.payload_sha, MAIN
        )

    def fixture_approval(self):
        manifest_sha, profile, profile_sha = self.snapshot()
        self.registry_path.write_bytes(NATIVE["canonical"]({
            "schema_version": 1, "profiles": {str(ISSUE): profile}
        }))
        self.manifest_path.write_bytes(NATIVE["canonical"](self.manifest))
        article = {
            "target": "PREPROD", "candidate_id": f"agency-article-{ISSUE}",
            "candidate_revision": 100, "payload_sha256": self.payload_sha,
            "trusted_main": MAIN, "run_id": 701, "node_id": 46, "prod_write": "NONE",
        }
        source = {
            "source": "DRUPAL_PREPROD_FILE_API",
            "issue_number": ISSUE, "candidate_id": f"agency-article-{ISSUE}",
            "candidate_revision": 100, "payload_sha256": self.payload_sha,
            "trusted_main": MAIN, "manifest_sha256": manifest_sha,
            "profile_sha256": profile_sha, "asset_sha256": self.manifest["asset_sha256"],
            "node_id": 46, "node_uuid": NODE_UUID, "revision_id": 52,
            "fid": 3, "file_uuid": FILE_UUID, "run_id": 702,
            "target": "PREPROD", "prod_write": "NONE", "route_outcome": "success",
        }
        approval_fields = {
            "CANDIDATE_ID": f"agency-article-{ISSUE}", "CANDIDATE_REVISION": 100,
            "ARTICLE_PAYLOAD_SHA256": self.payload_sha,
            "IMAGE_PROFILE_SHA256": profile_sha,
            "IMAGE_ASSET_SHA256": self.manifest["asset_sha256"],
            "IMAGE_MANIFEST_SHA256": manifest_sha,
            "PREPROD_NODE_ID": 46, "PREPROD_NODE_UUID": NODE_UUID,
            "PREPROD_ARTICLE_REVISION_AFTER_IMAGE": 52,
            "PREPROD_IMAGE_FID": 3, "PREPROD_IMAGE_FILE_UUID": FILE_UUID,
            "PREPROD_ARTICLE_APPLY": "701 / SUCCESS",
            "PREPROD_IMAGE_MANIFEST": "702 / SUCCESS",
            "HUMAN_REVIEW": "PASS", "CONTENT": "APPROVED",
            "IMAGE": "APPROVED", "ALT_FR_EN": "APPROVED",
            "IMAGE_SOURCE_POLICY": "APPROVED", "RESPONSIVE_RENDER": "APPROVED",
            "LISTING_DETAIL_RENDER": "APPROVED",
            "EXACT_CANDIDATE_PROMOTION_TO_PROD": "AUTHORIZED",
            "CONTENT_CHANGE_AFTER_APPROVAL": "INVALIDATES_APPROVAL",
            "IMAGE_CHANGE_AFTER_APPROVAL": "INVALIDATES_APPROVAL",
        }
        owner_approval = {
            "id": 130,
            "user": {"login": "E-merging-digital", "type": "User"},
            "author_association": "OWNER", "performed_via_github_app": None,
            "created_at": "2026-11-12T00:00:00Z",
            "updated_at": "2026-11-12T00:00:00Z",
            "body": f"## PROJECT LEAD — HUMAN APPROVAL / exact #{ISSUE} candidate approved for PROD promotion\n\n"
                    + "\n".join(f"{k} = {v}" for k, v in approval_fields.items())
                    + f"\n- FR: {Q}https://preprod.emergingdigital.be/fr/blog/test{Q}"
                    + f"\n- EN: {Q}https://preprod.emergingdigital.be/en/blog/test{Q}\n",
        }
        self.comments = [
            {"id": 100, "user": {"login": "E-merging-digital"},
             "body": "<!-- agency-editorial-payload:v1 -->\n" + json.dumps(self.payload)},
            bot(110, "### Agency editorial PREPROD candidate apply PASS", article),
            bot(120, "### Agency editorial native image manifest PASS", source),
            owner_approval,
            bot(140, "### Agency editorial dry-run PASS", {
                "candidate_kind": "article", "payload_sha256": self.payload_sha,
                "trusted_main": MAIN, "route_outcome": "success",
            }),
        ]
        self.args = argparse.Namespace(
            issue_number=ISSUE, candidate_revision="100",
            payload_sha256=self.payload_sha, trusted_main=MAIN,
            profile_registry=self.registry_path, asset_path=self.asset,
            native_manifest=self.manifest_path, native_preflight=False,
        )

    def validate(self):
        return PROMOTION["validate_article"](self.args, self.comments)

    def localized_fixture(self):
        import subprocess
        self.payload["schema_version"] = 2
        self.payload["nl"] = {"title": "NL", "short_description": "Samenvatting", "body_html": "<p>Hallo</p>"}
        self.payload_sha = NATIVE["digest"](self.payload)
        self.manifest["payload_sha256"] = self.payload_sha
        self.manifest["alt"]["nl"] = "Nederlandse afbeelding"
        self.fixture_approval()  # Start from the unchanged, historical V1 manifest.
        manifest = {key: value for key, value in self.manifest.items()
                    if key not in {"fid", "file_uuid", "filename", "asset_sha256", "mime", "width", "height", "bytes", "alt"}}
        manifest.update(schema_version=2, images={}, aliases={lang: "/blog/test" for lang in ("fr", "en", "nl")})
        for i, (lang, path) in enumerate(NATIVE["asset_paths"](self.asset).items()):
            # Real distinct, independently decodable WebP files.
            data = subprocess.check_output(["php", "-r",
                f'$i=imagecreatetruecolor(2,2);imagefill($i,0,0,imagecolorallocate($i,{i*100},0,0));imagewebp($i);'])
            path.write_bytes(data)
            manifest["images"][lang] = {
                "fid": 3 + i, "file_uuid": f"abcdefab-1234-4234-8234-abcdefabcde{i}",
                "uri": f"public://articles/cover-{lang}.webp", "filename": f"cover-{lang}.webp",
                "asset_sha256": hashlib.sha256(data).hexdigest(),
                "mime": "image/webp", "width": 2, "height": 2, "bytes": len(data),
                "alt": self.manifest["alt"][lang],
            }
        self.assertEqual(len({entry["asset_sha256"] for entry in manifest["images"].values()}), 3)
        manifest_sha, profile, profile_sha = NATIVE["validate_source"](
            manifest, self.asset, ISSUE, 100, self.payload_sha, MAIN)
        self.registry_path.write_bytes(NATIVE["canonical"]({"schema_version": 1, "profiles": {str(ISSUE): profile}}))
        self.manifest_path.write_bytes(NATIVE["canonical"](manifest))
        identity = NATIVE["localized_identity"](manifest)
        receipt = self.comments[2]
        heading = "### Agency editorial native image manifest PASS"
        fields = PROMOTION["backtick_fields"](receipt["body"], heading)
        primary = manifest["images"]["fr"]
        updates = {"manifest_sha256": manifest_sha, "profile_sha256": profile_sha,
                   "asset_sha256": primary["asset_sha256"], "fid": primary["fid"],
                   "file_uuid": primary["file_uuid"], **identity}
        fields.update(updates)
        self.comments[2] = bot(120, heading, fields)
        owner = self.comments[3]
        approval, urls = PROMOTION["approval_fields"](owner["body"], ISSUE)
        approval.update({
            "IMAGE_PROFILE_SHA256": profile_sha, "IMAGE_ASSET_SHA256": primary["asset_sha256"],
            "IMAGE_MANIFEST_SHA256": manifest_sha, "PREPROD_IMAGE_FID": primary["fid"],
            "PREPROD_IMAGE_FILE_UUID": primary["file_uuid"],
            "IMAGE_MANIFEST_SCHEMA": 2, "IMAGE_ASSET_SET_SHA256": identity["asset_set_sha256"],
            "ALT_FR_NL_EN": "APPROVED",
        })
        approval.pop("ALT_FR_EN")
        for lang in ("fr", "en", "nl"):
            for key in ("fid", "file_uuid", "asset_sha256"):
                approval[f"PREPROD_IMAGE_{key.upper()}_{lang.upper()}"] = identity[f"{key}_{lang}"]
        urls["NL"] = "https://preprod.emergingdigital.be/nl/blog/test"
        owner["body"] = owner["body"].splitlines()[0] + "\n\n" + "\n".join(
            f"{k} = {v}" for k, v in approval.items()) + "\n" + "\n".join(
            f"- {lang}: {Q}{url}{Q}" for lang, url in urls.items())
        return manifest, profile

    def test_localized_snapshot_exact_approval_and_transport(self):
        manifest, profile = self.localized_fixture()
        self.assertEqual(self.validate()["verdict"], "AUTHORIZED")
        self.assertEqual(self.validate()["manifest_schema"], 2)
        self.assertEqual(self.validate()["asset_set_sha256"], NATIVE["localized_identity"](manifest)["asset_set_sha256"])
        self.assertEqual(set(profile["localized_assets"]), {"fr", "en", "nl"})
        owner = self.comments[3]
        original = owner["body"]
        owner["body"] = "\n".join(line for line in original.splitlines() if not line.startswith("IMAGE_MANIFEST_SCHEMA"))
        with self.assertRaises(Exception):
            self.validate()
        owner["body"] = original.replace(manifest["images"]["nl"]["asset_sha256"], manifest["images"]["en"]["asset_sha256"])
        with self.assertRaises(Exception):
            self.validate()
        owner["body"] = original
        paths = NATIVE["asset_paths"](self.asset)
        paths["nl"].write_bytes(paths["en"].read_bytes())
        with self.assertRaises(Exception):
            self.validate()

    def test_localized_snapshot_rejects_missing_language_swapped_files_and_drift(self):
        manifest, _ = self.localized_fixture()
        for change in ("missing", "hash", "uri", "fid", "uuid", "alt", "revision", "alias"):
            bad = copy.deepcopy(manifest)
            if change == "missing":
                bad["images"].pop("nl")
            elif change == "hash":
                bad["images"]["nl"]["asset_sha256"] = "0"*64
            elif change == "uri":
                bad["images"]["nl"]["uri"] = "public://other/cover-nl.webp"
            elif change == "fid":
                bad["images"]["nl"]["fid"] = bad["images"]["en"]["fid"]
            elif change == "uuid":
                bad["images"]["nl"]["file_uuid"] = bad["images"]["en"]["file_uuid"]
            elif change == "alt":
                bad["images"]["nl"]["alt"] = "Changed but valid ALT"
            elif change == "alias":
                bad["aliases"]["nl"] = "/blog/changed"
            else:
                bad["node_revision_id"] += 1
            self.manifest_path.write_bytes(NATIVE["canonical"](bad))
            with self.subTest(change=change), self.assertRaises(Exception):
                self.validate()
        self.manifest_path.write_bytes(NATIVE["canonical"](manifest))
        paths = NATIVE["asset_paths"](self.asset)
        en, nl = paths["en"].read_bytes(), paths["nl"].read_bytes()
        paths["en"].write_bytes(nl)
        paths["nl"].write_bytes(en)
        with self.assertRaises(Exception):
            self.validate()

    def test_chronique_historical_receipt_is_exact_not_generic(self):
        sha = "8d8f9d84a2b9ad0f08736c3d304a4f5afd67b922708cb2f427a523a5bd5557c6"
        self.assertEqual(NATIVE["article_apply_main"](1607, 7429221166, sha, MAIN),
                         "7467d35993d4b7961b3b83eda480a35c063596b3")
        self.assertEqual(NATIVE["article_apply_main"](1607, 7429221167, sha, MAIN), MAIN)
        self.assertEqual(NATIVE["article_apply_main"](1608, 7429221166, sha, MAIN), MAIN)

    def test_happy_source_manifest_approval_and_exact_replay(self):
        self.fixture_approval()
        self.assertEqual(self.validate()["verdict"], "AUTHORIZED")
        self.assertEqual(self.validate()["verdict"], "AUTHORIZED")
        self.args.native_preflight = True
        self.comments.pop()  # preflight before PROD dry-run can still validate direct GO
        self.assertEqual(self.validate()["verdict"], "AUTHORIZED")

    def test_v2_owner_payload_three_languages_and_exact_human_go(self):
        self.payload["schema_version"] = 2
        self.payload["nl"] = {
            "title": "NL", "short_description": "Samenvatting",
            "body_html": "<p>Hallo</p>",
        }
        self.payload_sha = NATIVE["digest"](self.payload)
        self.manifest["payload_sha256"] = self.payload_sha
        self.manifest["alt"]["nl"] = "Nederlandse afbeelding"
        self.fixture_approval()
        owner = self.comments[3]
        owner["body"] = owner["body"].replace(
            "ALT_FR_EN = APPROVED", "ALT_FR_NL_EN = APPROVED"
        ) + f"- NL: {Q}https://preprod.emergingdigital.be/nl/blog/test{Q}\n"
        self.assertEqual(self.validate()["verdict"], "AUTHORIZED")
        self.assertIn("nl_url", self.validate())

        approved = owner["body"]
        owner["body"] = approved.replace(
            f"- NL: {Q}https://preprod.emergingdigital.be/nl/blog/test{Q}\n", ""
        )
        with self.assertRaises(Exception):
            self.validate()
        owner["body"] = approved.replace("ALT_FR_NL_EN = APPROVED", "ALT_FR_EN = APPROVED")
        with self.assertRaises(Exception):
            self.validate()

        owner["body"] = approved
        comment_path = self.base / "v2-comments.b64"
        comment_path.write_text("\n".join(
            base64.b64encode(json.dumps(c).encode("utf-8")).decode("ascii")
            for c in self.comments
        ), encoding="utf-8")
        self.assertEqual(NATIVE["owner_payload"](comment_path, ISSUE, MAIN)[2], self.payload_sha)
        broken = copy.deepcopy(self.comments)
        del broken[0]["body"]
        bad_path = self.base / "missing-v2-payload.b64"
        bad_path.write_text("\n".join(
            base64.b64encode(json.dumps(c).encode("utf-8")).decode("ascii")
            for c in broken
        ), encoding="utf-8")
        with self.assertRaises(Exception):
            NATIVE["owner_payload"](bad_path, ISSUE, MAIN)

    def test_v2_rejects_exact_fr_en_only_image_and_owner_go(self):
        # Even a correctly hashed FR/EN image/GO cannot authorize a V2 payload.
        self.payload["schema_version"] = 2
        self.payload["nl"] = {
            "title": "NL", "short_description": "Samenvatting",
            "body_html": "<p>Hallo</p>",
        }
        self.payload_sha = NATIVE["digest"](self.payload)
        self.manifest["payload_sha256"] = self.payload_sha
        self.fixture_approval()
        with self.assertRaises(PROMOTION["ApprovalError"]):
            self.validate()

    def test_new_article_snapshot_requires_nl_alt(self):
        issue = 1596
        self.manifest["issue_number"] = issue
        self.manifest["candidate_id"] = f"agency-article-{issue}"
        with self.assertRaises(NATIVE["NativeImageError"]):
            NATIVE["validate_snapshot"](
                self.manifest, WEBP, issue, 100, self.payload_sha, MAIN
            )

    def test_v2_manifest_requires_all_three_plain_text_alts(self):
        self.manifest["alt"]["nl"] = "Nederlandse afbeelding"
        self.snapshot()
        for invalid in ("", "<img>", "Spatie\nnieuw"):
            with self.subTest(value=invalid):
                bad = copy.deepcopy(self.manifest)
                bad["alt"]["nl"] = invalid
                with self.assertRaises(Exception):
                    self.snapshot(bad)

    def test_wrong_issue_uuid_fid_article_hash_and_image_hash(self):
        for key, replacement in (
            ("issue_number", 1543), ("node_uuid", "not-a-uuid"),
            ("file_uuid", "not-a-uuid"),
            ("payload_sha256", "b"*64), ("asset_sha256", "f"*64),
        ):
            with self.subTest(key=key):
                bad = copy.deepcopy(self.manifest)
                bad[key] = replacement
                with self.assertRaises(Exception):
                    self.snapshot(bad)

    def test_mime_size_alt_corruption_remote_source_and_path_refused(self):
        for key, replacement in (
            ("mime", "image/png"), ("bytes", 5000001),
            ("source", "https://untrusted.invalid/file.webp"),
            ("alt", {"fr": "", "en": "Valid"}),
        ):
            with self.subTest(key=key):
                bad = copy.deepcopy(self.manifest)
                bad[key] = replacement
                with self.assertRaises(Exception):
                    self.snapshot(bad)
        injected = copy.deepcopy(self.manifest)
        injected["path"] = "/tmp/attacker.webp"
        with self.assertRaises(Exception):
            self.snapshot(injected)
        fake = b"RIFF" + (12).to_bytes(4, "little") + b"WEBP" + b"abcdabcd"
        bad = copy.deepcopy(self.manifest)
        bad["bytes"] = len(fake)
        bad["asset_sha256"] = hashlib.sha256(fake).hexdigest()
        with self.assertRaises(Exception):
            self.snapshot(bad, fake)

    def test_image_modified_after_approval(self):
        self.fixture_approval()
        self.asset.write_bytes(WEBP[:-1] + b"x")
        with self.assertRaises(Exception):
            self.validate()

    def test_wrong_identity_and_old_new_content_approval(self):
        self.fixture_approval()
        for key, replacement in (
            ("PREPROD_NODE_ID", "99"),
            ("PREPROD_NODE_UUID", FILE_UUID),
            ("PREPROD_IMAGE_FID", "9"),
            ("ARTICLE_PAYLOAD_SHA256", "c"*64),
            ("IMAGE_MANIFEST_SHA256", "d"*64),
        ):
            with self.subTest(key=key):
                original = self.comments[3]["body"]
                self.comments[3]["body"] = original.replace(
                    next(line for line in original.splitlines() if line.startswith(key + " = ")),
                    key + " = " + replacement
                )
                with self.assertRaises(Exception):
                    self.validate()
                self.comments[3]["body"] = original

    def test_no_go_app_go_edited_go_and_prod_direct_refused(self):
        self.fixture_approval()
        old = self.comments[3]
        self.comments.remove(old)
        with self.assertRaises(Exception):
            self.validate()
        self.comments.insert(3, old)
        old["performed_via_github_app"] = {"id": 1}
        with self.assertRaises(Exception):
            self.validate()
        old["performed_via_github_app"] = None
        old["updated_at"] = "2026-11-12T00:00:01Z"
        with self.assertRaises(Exception):
            self.validate()

    def test_new_manifest_replay_after_owner_go_refused(self):
        self.fixture_approval()
        replay = copy.deepcopy(self.comments[2])
        replay["id"] = 150
        replay["body"] = replay["body"].replace("run_id: " + Q + "702" + Q,
                                                "run_id: " + Q + "703" + Q)
        self.comments.append(replay)
        with self.assertRaises(Exception):
            self.validate()

    def test_wrong_owner_payload_or_missing_candidate_apply(self):
        self.fixture_approval()
        b64 = self.base / "comments.b64"
        b64.write_text("\n".join(
            base64.b64encode(json.dumps(c).encode("utf-8")).decode("ascii")
            for c in self.comments
        ), encoding="utf-8")
        self.assertEqual(NATIVE["owner_payload"](b64, ISSUE, MAIN)[2], self.payload_sha)
        self.comments.pop(1)
        b64.write_text("\n".join(
            base64.b64encode(json.dumps(c).encode("utf-8")).decode("ascii")
            for c in self.comments
        ), encoding="utf-8")
        with self.assertRaises(Exception):
            NATIVE["owner_payload"](b64, ISSUE, MAIN)

    def test_historical_issue_not_admitted(self):
        with self.assertRaises(Exception):
            NATIVE["validate_snapshot"](self.manifest, WEBP, 1404, 100, self.payload_sha, MAIN)


    def test_native_reader_fail_closed_class_is_fixed_and_redacted(self):
        """Source-only PHP probe: known codes, unknown redacted, exit remains 1."""
        import shutil
        import subprocess

        php = shutil.which("php")
        self.assertIsNotNone(php)
        source = (ROOT / "runner/editorial-native-image-source.php").read_text(encoding="utf-8")
        initial_guard = "throw new RuntimeException('Invalid new-Article source identity.');"
        self.assertIn(initial_guard, source)
        cases = {
            "Invalid new-Article source identity.": "SOURCE_IDENTITY",
            "PREPROD Article issue/hash mapping is absent or stale.": "ARTICLE_MAPPING",
            "PREPROD Article text/category drifted from owner payload.": "ARTICLE_TEXT_DRIFT",
            "PREPROD Article FR_TITLE drift.": "ARTICLE_TEXT_DRIFT_FR_TITLE",
            "PREPROD Article FR_SHORT_DESCRIPTION drift.": "ARTICLE_TEXT_DRIFT_FR_SHORT_DESCRIPTION",
            "PREPROD Article FR_BODY_HTML drift.": "ARTICLE_TEXT_DRIFT_FR_BODY_HTML",
            "PREPROD Article FR_CATEGORY drift.": "ARTICLE_TEXT_DRIFT_FR_CATEGORY",
            "PREPROD Article EN_TITLE drift.": "ARTICLE_TEXT_DRIFT_EN_TITLE",
            "PREPROD Article EN_SHORT_DESCRIPTION drift.": "ARTICLE_TEXT_DRIFT_EN_SHORT_DESCRIPTION",
            "PREPROD Article EN_BODY_HTML drift.": "ARTICLE_TEXT_DRIFT_EN_BODY_HTML",
            "PREPROD Article EN_CATEGORY drift.": "ARTICLE_TEXT_DRIFT_EN_CATEGORY",
            "PREPROD image File ID must be identical in FR and EN.": "IMAGE_FID_MISMATCH",
            "PREPROD File entity is missing or temporary.": "FILE_ENTITY",
            "File URI must remain in Drupal articles storage.": "FILE_URI",
            "Both FR/EN ALT values must be bounded plain text.": "ALT_INVALID",
            "PREPROD WebP is not a valid bounded decoded image.": "WEBP_DECODE",
            "Could not stage verified private source bytes.": "PRIVATE_STAGING",
            "PREPROD source changed during snapshot.": "SOURCE_DRIFT",
            "PREPROD FR/EN WebP bytes differ.": "IMAGE_BYTES_MISMATCH",
            "PREPROD mapped Article is missing NL.": "ARTICLE_MAPPING_NL",
            "PREPROD Article NL_TITLE drift.": "ARTICLE_TEXT_DRIFT_NL_TITLE",
            "PREPROD Article NL_SHORT_DESCRIPTION drift.": "ARTICLE_TEXT_DRIFT_NL_SHORT_DESCRIPTION",
            "PREPROD Article NL_BODY_HTML drift.": "ARTICLE_TEXT_DRIFT_NL_BODY_HTML",
            "PREPROD Article NL_CATEGORY drift.": "ARTICLE_TEXT_DRIFT_NL_CATEGORY",
            "PREPROD NL image File ID is missing.": "IMAGE_FID_MISSING_NL",
            "PREPROD NL File entity is missing or temporary.": "FILE_ENTITY_NL",
            "NL File URI must remain in Drupal articles storage.": "FILE_URI_NL",
            "NL ALT must be bounded plain text.": "ALT_INVALID_NL",
            "PREPROD FR/NL WebP bytes or metadata differ.": "IMAGE_BYTES_OR_METADATA_MISMATCH_NL",
            "secret=/private/untrusted-exception": "UNKNOWN",
        }
        probe = self.base / "reader-failure-probe.php"
        for message, expected in cases.items():
            with self.subTest(expected=expected):
                # No Drupal host is accessed: the initial identity guard fails first.
                probe.write_text(
                    source.replace(initial_guard, f"throw new RuntimeException('{message}');", 1),
                    encoding="utf-8",
                )
                result = subprocess.run(
                    [php, str(probe)], env={}, capture_output=True, text=True,
                    check=False, timeout=10,
                )
                self.assertEqual(result.returncode, 1)
                self.assertEqual(result.stdout, "")
                self.assertEqual(
                    result.stderr,
                    "NATIVE_WEBP_SOURCE=FAIL_CLOSED\n"
                    f"NATIVE_WEBP_FAILURE_CLASS={expected}\n",
                )


    def test_native_article_drift_guard_order_is_identical_and_bounded(self):
        """Enforce FR then EN, and title/summary/body/category within each."""
        source = (ROOT / "runner/editorial-native-image-source.php").read_text(encoding="utf-8")
        start = source.index("  foreach (['fr' => $node, 'en' => $en] as $lang => $translation) {")
        end = source.index("  if ($isTrilingual) {", start)
        guard = source[start:end]
        comparisons = (
            "$translation->label() !== ($payload[$lang]['title'] ?? NULL)",
            "(string) $translation->get('field_short_description')->value !== ($payload[$lang]['short_description'] ?? NULL)",
            "!$sameBody((string) $translation->get('body')->value, (string) ($payload[$lang]['body_html'] ?? ''))",
            "(int) $translation->get('field_blog_category')->target_id !== (int) ($payload['category']['tid'] ?? 0)",
        )
        offsets = [guard.index(expression) for expression in comparisons]
        self.assertEqual(offsets, sorted(offsets))
        self.assertEqual(guard.count("throw new RuntimeException("), 4)
        self.assertEqual(guard.count("$lang === 'fr'"), 4)
        for code in ("TITLE", "SHORT_DESCRIPTION", "BODY_HTML", "CATEGORY"):
            self.assertIn(f"'PREPROD Article FR_{code} drift.'", guard)
            self.assertIn(f"'PREPROD Article EN_{code} drift.'", guard)


    def test_ckeditor_structural_equivalence_preserves_meaning(self):
        """Execute the actual PHP comparison with a tiny DOM-backed Html stub."""
        import shutil
        import subprocess
        php = shutil.which("php")
        self.assertIsNotNone(php)
        source = (ROOT / "runner/editorial-native-image-source.php").read_text(encoding="utf-8")
        body = source.split("  $sameBody = static function", 1)[1].split("  $mapping =", 1)[0]
        closure = "  $sameBody = static function" + body
        probe = self.base / "canonical-body.php"
        probe.write_text(
            "<?php\n"
            "namespace Drupal\\Component\\Utility { class Html { "
            "public static function load(string $html): \\DOMDocument { "
            "$d = new \\DOMDocument(); "
            "@$d->loadHTML('<!DOCTYPE html><html><body>' . $html . '</body></html>'); "
            "return $d; } } }\n"
            "namespace {\n" + closure +
            "$pair = json_decode(stream_get_contents(STDIN), TRUE, 4, JSON_THROW_ON_ERROR);"
            "echo $sameBody($pair[0], $pair[1]) ? 'EQUAL' : 'DIFFERENT';"
            "}\n", encoding="utf-8"
        )
        approved = '<h2>Essentiel</h2><ul><li>Bonjour <strong>monde</strong></li></ul><p><a href="/fr/contact">Lien</a></p>'
        ckeditor = ('<h2>Essentiel</h2>\r\n <ul>\r\n'
                    ' <li data-list-item-id="e012ab1">Bonjour <strong>monde</strong></li>\r\n'
                    ' </ul>\r\n <p><a href="/fr/contact">Lien</a></p>')
        cases = [
            (approved, approved, "EQUAL"),
            (ckeditor, approved, "EQUAL"),
            ("<p><strong>A</strong>\n<strong>B</strong></p>",
             "<p><strong>A</strong><strong>B</strong></p>", "DIFFERENT"),
            (ckeditor.replace("monde", "MONDE"), approved, "DIFFERENT"),
            (ckeditor.replace("/fr/contact", "https://evil.invalid"), approved, "DIFFERENT"),
            (ckeditor.replace("<strong>", "<em>").replace("</strong>", "</em>"), approved, "DIFFERENT"),
            (ckeditor.replace("<li ", '<li onclick="bad()" '), approved, "DIFFERENT"),
            (ckeditor.replace('<li data-list-item-id="e012ab1"', '<li data-list-item-id="bad value"'), approved, "DIFFERENT"),
            (ckeditor.replace('<h2>', '<script>alert(1)</script><h2>'), approved, "DIFFERENT"),
        ]
        for live, expected, result in cases:
            with self.subTest(expected=result, live=live[:65]):
                completed = subprocess.run([php, str(probe)], input=json.dumps([live, expected]),
                                           capture_output=True, text=True, timeout=10)
                self.assertEqual(completed.returncode, 0, completed.stderr)
                self.assertEqual(completed.stdout, result)

    def test_trilingual_reader_accepts_only_verified_identical_file_bytes(self):
        source = (ROOT / "runner/editorial-native-image-source.php").read_text(encoding="utf-8")
        self.assertNotIn("(int) $nlFid !== (int) $frFid", source)
        self.assertIn("$nlFile = $manager->getStorage('file')->load((int) $nlFid);", source)
        self.assertIn("$nlFile->isTemporary()", source)
        self.assertIn("$nlFilename !== $nlParts[1]", source)
        self.assertIn("str_starts_with($nlReal, rtrim($root, '/') . DIRECTORY_SEPARATOR)", source)
        self.assertIn("file_get_contents($nlUri, FALSE, NULL, 0, 5000001)", source)
        self.assertIn("$nlFile->getMimeType() !== 'image/webp'", source)
        self.assertIn("(int) $nlFile->getSize() !== strlen($nlBytes)", source)
        self.assertIn("hash_equals(hash('sha256', $bytes), hash('sha256', $nlBytes))", source)
        self.assertIn("hash_file('sha256', $nlUri)", source)
        self.assertIn("(int) $fresh->getTranslation('nl')->get('field_feature_image')->target_id !== (int) $nlFid", source)
        self.assertIn("'fid' => (int) $frFid", source)

    def test_nl_byte_validation_executes_against_synthetic_files(self):
        """Execute the actual bounded NL byte gate, without Drupal or remote access."""
        import shutil
        import subprocess
        php = shutil.which("php")
        self.assertIsNotNone(php)
        source = (ROOT / "runner/editorial-native-image-source.php").read_text(encoding="utf-8")
        start = source.index("  if ($isTrilingual) {\n    $nlBytes =")
        end = source.index("  $info = getimagesizefromstring($bytes);", start)
        probe = self.base / "nl-byte-probe.php"
        probe.write_text(
            "<?php\n"
            "$isTrilingual = true; $bytes = file_get_contents($argv[1]); "
            "$nlUri = $argv[2]; "
            "$nlFile = new class($argv[3], (int) $argv[4]) { "
            "public function __construct(private string $mime, private int $size) {} "
            "public function getMimeType(): string { return $this->mime; } "
            "public function getSize(): int { return $this->size; } }; "
            "try {\n" + source[start:end] +
            "echo 'PASS'; } catch (RuntimeException $e) { echo $e->getMessage(); exit(1); }\n",
            encoding="utf-8",
        )
        nl = self.base / "another-file.webp"
        cases = [
            (WEBP, "image/webp", len(WEBP), True),
            (WEBP[:-1] + bytes([WEBP[-1] ^ 1]), "image/webp", len(WEBP), False),
            (WEBP, "image/png", len(WEBP), False),
            (WEBP, "image/webp", len(WEBP) + 1, False),
            (b"", "image/webp", 0, False),
        ]
        for data, mime, size, accepted in cases:
            with self.subTest(mime=mime, size=size, accepted=accepted):
                nl.write_bytes(data)
                result = subprocess.run(
                    [php, str(probe), str(self.asset), str(nl), mime, str(size)],
                    capture_output=True, text=True, timeout=10,
                )
                self.assertEqual(result.returncode, 0 if accepted else 1, result.stderr)
                self.assertEqual(result.stdout, "PASS" if accepted else "PREPROD FR/NL WebP bytes or metadata differ.")

    def test_two_file_refs_keep_manifest_identity_and_recheck(self):
        source = (ROOT / "runner/editorial-native-image-source.php").read_text(encoding="utf-8")
        self.assertIn("$enFile = $manager->getStorage('file')->load((int) $enFid);", source)
        self.assertIn("$enFile->isTemporary()", source)
        self.assertIn("$enReal", source)
        self.assertIn("hash_equals(hash('sha256', $bytes), hash('sha256', $enBytes))", source)
        self.assertIn("hash_file('sha256', $enUri)", source)
        self.assertIn("$enFile->getMimeType()", source)
        self.assertIn("$enFile->getSize()", source)
        self.assertIn("file_get_contents($enUri, FALSE, NULL, 0, 5000001)", source)
        self.assertIn("(int) $enFid", source)
        self.assertIn("'fid' => (int) $frFid", source)
        self.assertIn("'file_uuid' => $file->uuid()", source)
        self.assertIn("PREPROD FR/EN WebP bytes differ.", source)


if __name__ == "__main__":
    unittest.main()
