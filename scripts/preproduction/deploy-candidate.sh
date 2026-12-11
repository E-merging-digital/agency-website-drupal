#!/usr/bin/env bash
set -Eeuo pipefail
umask 027

EXPECTED_SHA="${1:-}"
EXPECTED_ARTIFACT_SHA256="${2:-}"
REQUEST_DIR="${3:-}"
PROJECT_ROOT="/var/www/agency-preprod"
RELEASES_DIR="$PROJECT_ROOT/releases"
SHARED_DIR="$PROJECT_ROOT/shared"
CURRENT_LINK="$PROJECT_ROOT/current"
RUNTIME_ENV="$SHARED_DIR/settings/runtime.env"
SETTINGS_FILE="$SHARED_DIR/settings/settings.php"
SETTINGS_TMP="${SETTINGS_FILE}.tmp.$$"
DB_NAME="agency_preprod"
DB_USER="agency_preprod"
PREPROD_HOSTNAME="preprod.emergingdigital.be"
BACKUPS_DIR="$SHARED_DIR/backups"
ARTIFACTS_DIR="$SHARED_DIR/artifacts"
TIMESTAMP="$(date -u '+%Y%m%d%H%M%S')"
NEW_RELEASE="$RELEASES_DIR/${TIMESTAMP}-${EXPECTED_SHA:0:12}"
PAYLOAD="$REQUEST_DIR/agency-release-candidate.tar.gz"
CHECKSUM="$REQUEST_DIR/agency-release-candidate.tar.gz.sha256"
METADATA="$REQUEST_DIR/candidate.json"
EVIDENCE="$REQUEST_DIR/deployment-evidence.env"
ACTIVE_RELEASE=""
MAINTENANCE_ENABLED=0
SWITCH_COMPLETED=0

log() {
  printf '[preprod-deploy] %s\n' "$1"
}

fail() {
  printf '[preprod-deploy] ERROR: %s\n' "$1" >&2
  exit 1
}

fail_trap() {
  local exit_code="$?"
  local line_no="${1:-unknown}"

  if (( BASH_SUBSHELL > 0 )); then
    trap - ERR
    return "$exit_code"
  fi

  trap - ERR
  set +e
  log "Deployment failed at line ${line_no} (exit ${exit_code})."
  rm -f "$SETTINGS_TMP" || true

  if [[ "$MAINTENANCE_ENABLED" -eq 1 ]]; then
    recovery_release="$ACTIVE_RELEASE"
    if [[ "$SWITCH_COMPLETED" -eq 1 && -x "$CURRENT_LINK/vendor/bin/drush" ]]; then
      recovery_release="$CURRENT_LINK"
    fi
    if [[ -n "$recovery_release" && -x "$recovery_release/vendor/bin/drush" ]]; then
      (
        cd "$recovery_release"
        vendor/bin/drush state:set system.maintenance_mode 0 --input-format=integer
      ) || true
    fi
  fi

  if [[ "$SWITCH_COMPLETED" -eq 0 && -d "$NEW_RELEASE" ]]; then
    rm -rf "$NEW_RELEASE" || true
  fi

  exit "$exit_code"
}

reconcile_settings() {
  local settings_template="$NEW_RELEASE/scripts/preproduction/settings.php.template"
  local trusted_host_regex="${PREPROD_HOSTNAME//./\\.}"

  [[ -f "$settings_template" ]] || fail "Candidate PREPROD settings template is missing."
  [[ -n "${DB_PASSWORD:-}" ]] || fail "DB_PASSWORD is missing from runtime.env."
  [[ -n "${HASH_SALT:-}" ]] || fail "HASH_SALT is missing from runtime.env."

  rm -f "$SETTINGS_TMP"
  sed \
    -e "s|@@DB_NAME@@|$DB_NAME|g" \
    -e "s|@@DB_USER@@|$DB_USER|g" \
    -e "s|@@DB_PASSWORD@@|$DB_PASSWORD|g" \
    -e "s|@@HASH_SALT@@|$HASH_SALT|g" \
    -e "s|@@PROJECT_ROOT@@|$PROJECT_ROOT|g" \
    -e "s|@@TRUSTED_HOST_REGEX@@|$trusted_host_regex|g" \
    "$settings_template" > "$SETTINGS_TMP"
  chgrp www-data "$SETTINGS_TMP"
  chmod 640 "$SETTINGS_TMP"
  mv -f "$SETTINGS_TMP" "$SETTINGS_FILE"
  log "Shared PREPROD settings converged from the exact candidate template."
}

# Recovery evidence is local to the existing detached worker and its lock.
# No SQL contents or credentials are returned to GitHub.
receipt_field() {
  local key="$1" file="$2"
  [[ -f "$file" && ! -L "$file" ]] || return 1
  awk -v key="$key" '
    index($0, key "=") == 1 { value=substr($0, length(key)+2); count++ }
    END { if (count != 1 || value == "") exit 1; print value }
  ' "$file"
}

valid_release() {
  local release="$1" name
  name="$(basename "$release")"
  [[ "$release" == "$RELEASES_DIR/$name" &&
    "$name" =~ ^[0-9]{14}-[0-9a-f]{12}$ &&
    -d "$release" && ! -L "$release" &&
    -x "$release/vendor/bin/drush" ]]
}

verify_backup() {
  local stem="$1" file
  local -a backups=()
  [[ "$stem" =~ ^db-[0-9]{14}-[0-9a-f]{12}\.sql$ ]] ||
    fail "Invalid recovery backup identity."
  for file in "$BACKUPS_DIR/$stem.gz" "$BACKUPS_DIR/$stem.gz.gz"; do
    if [[ -e "$file" || -L "$file" ]]; then
      backups+=("$file")
    fi
  done
  [[ "${#backups[@]}" -eq 1 ]] || fail "Recovery backup missing or ambiguous."
  file="${backups[0]}"
  [[ -f "$file" && ! -L "$file" && -s "$file" ]] ||
    fail "Recovery backup is not a nonempty regular file."
  gzip -t -- "$file" || fail "Recovery backup gzip integrity failed."
}

verify_terminal_receipt() {
  local job="$1" sha="$2" outcome="$3" request_id artifact
  request_id="$(basename "$job")"
  [[ "$job" == "$SHARED_DIR/deploy-jobs/$request_id" &&
    "$request_id" =~ ^run-[0-9]+-[0-9]+-[0-9a-f]{40}$ &&
    "$request_id" == *"-$sha" && -d "$job" && ! -L "$job" ]] ||
    fail "Invalid previous deployment request identity."
  artifact="$(receipt_field expected_artifact_sha256 "$job/request.env")" ||
    fail "Previous deployment request metadata unavailable."
  [[ "$artifact" =~ ^[0-9a-f]{64}$ &&
    "$(receipt_field request_id "$job/request.env")" == "$request_id" &&
    "$(receipt_field expected_sha "$job/request.env")" == "$sha" &&
    "$(receipt_field request_id "$job/result.env")" == "$request_id" &&
    "$(receipt_field expected_sha "$job/result.env")" == "$sha" &&
    "$(receipt_field expected_artifact_sha256 "$job/result.env")" == "$artifact" &&
    "$(receipt_field outcome "$job/result.env")" == "$outcome" ]] ||
    fail "Previous deployment terminal receipt mismatch."
  if [[ "$outcome" == SUCCESS ]]; then
    [[ "$(receipt_field exit_code "$job/result.env")" == 0 &&
      "$(receipt_field candidate_sha "$job/deployment-evidence.env")" == "$sha" &&
      "$(receipt_field artifact_sha256 "$job/deployment-evidence.env")" == "$artifact" ]] ||
      fail "Previous successful deployment evidence mismatch."
  fi
}

verify_recovery_boundary() {
  local active_name prefix job sha outcome previous stem record started finished
  local -a matches=()
  valid_release "$ACTIVE_RELEASE" || fail "Active PREPROD release identity invalid."
  active_name="$(basename "$ACTIVE_RELEASE")"
  prefix="${active_name#*-}"
  for job in "$SHARED_DIR"/deploy-jobs/run-*-"$prefix"*; do
    [[ -d "$job" && ! -L "$job" ]] || continue
    for record in "$job/deployment-evidence.env" "$job/recovery-boundary.env"; do
      if [[ "$(receipt_field release_path "$record" || true)" == "$ACTIVE_RELEASE" ]]; then
        matches+=("$job")
        break
      fi
    done
  done
  [[ "${#matches[@]}" -le 1 ]] || fail "Ambiguous active deployment receipts."
  if [[ "${#matches[@]}" -eq 1 ]]; then
    job="${matches[0]}"
    sha="${job##*-}"
    outcome="$(receipt_field outcome "$job/result.env")" ||
      fail "Active deployment has no terminal receipt."
    case "$outcome" in
      SUCCESS)
        verify_terminal_receipt "$job" "$sha" SUCCESS
        [[ "$(receipt_field release_path "$job/deployment-evidence.env")" == "$ACTIVE_RELEASE" ]] ||
          fail "Successful deployment release mismatch."
        log "PREPROD_RECOVERY_BOUNDARY=NOT_REQUIRED_SUCCESSFUL_BASELINE"
        return
        ;;
      FAILURE)
        verify_terminal_receipt "$job" "$sha" FAILURE
        record="$job/recovery-boundary.env"
        [[ "$(receipt_field release_path "$record")" == "$ACTIVE_RELEASE" &&
          "$(receipt_field candidate_sha "$record")" == "$sha" ]] ||
          fail "Failed deployment recovery identity mismatch."
        previous="$(receipt_field previous_release "$record")" ||
          fail "Previous release evidence missing."
        stem="$(receipt_field backup_stem "$record")" ||
          fail "Previous backup evidence missing."
        ;;
      *) fail "Active deployment outcome does not permit forward recovery." ;;
    esac
  elif [[ "$prefix" == '5e7450662911' ]]; then
    # One exact pre-receipt incident: #1496, terminal run 48800956235.
    # No generic timestamp-only recovery of historical failures is permitted.
    job="$SHARED_DIR/deploy-jobs/run-48800956235-1-5e745066291140f096dce40209cef5d5f548428d"
    verify_terminal_receipt "$job" '5e745066291140f096dce40209cef5d5f548428d' FAILURE
    [[ -f "$job/output.log" && ! -L "$job/output.log" ]] ||
      fail "Historical failure evidence unavailable."
    grep -Fxq '[preprod-deploy] Create pre-deploy database backup.' "$job/output.log" &&
      grep -Fxq '[preprod-deploy] Switch current to the verified candidate release.' "$job/output.log" &&
      grep -Fxq '[preprod-deploy] Deployment failed at line 196 (exit 1).' "$job/output.log" ||
      fail "Historical failure phase differs from #1496."
    started="$(date -u -d "$(receipt_field launched_at "$job/request.env")" '+%Y%m%d%H%M%S')" ||
      fail "Historical launch timestamp unavailable."
    finished="$(date -u -d "$(receipt_field finished_at "$job/result.env")" '+%Y%m%d%H%M%S')" ||
      fail "Historical finish timestamp unavailable."
    [[ "${active_name:0:14}" > "$started" || "${active_name:0:14}" == "$started" ]] &&
      [[ "${active_name:0:14}" < "$finished" || "${active_name:0:14}" == "$finished" ]] ||
      fail "Historical active release timestamp mismatch."
    job="$SHARED_DIR/deploy-jobs/run-48679450065-1-a5efe46f6b3d33191d74f56cb82beb83d87a109d"
    verify_terminal_receipt "$job" 'a5efe46f6b3d33191d74f56cb82beb83d87a109d' SUCCESS
    previous="$(receipt_field release_path "$job/deployment-evidence.env")" ||
      fail "Historical previous release evidence missing."
    [[ "$previous" == *-a5efe46f6b3d ]] ||
      fail "Historical previous release SHA mismatch."
    stem="db-$active_name.sql"
  else
    fail "No matching terminal deployment evidence for active release."
  fi
  valid_release "$previous" && [[ "$(basename "$previous")" < "$active_name" ]] ||
    fail "Previous release unavailable or not older than active release."
  [[ "$stem" == "db-$active_name.sql" ]] || fail "Recovery backup identity mismatch."
  verify_backup "$stem"
  log "PREPROD_RECOVERY_BOUNDARY=PASS_GZIP_INTEGRITY"
  log "PREPROD_RECOVERY_RESTORE_TEST=NOT_PERFORMED"
}

# Functions can be sourced by the existing isolated contract test only.
if [[ "${BASH_SOURCE[0]}" != "$0" ]]; then
  return 0
fi

trap 'fail_trap $LINENO' ERR

[[ "$EXPECTED_SHA" =~ ^[0-9a-f]{40}$ ]] || fail "Expected SHA is invalid."
[[ "$EXPECTED_ARTIFACT_SHA256" =~ ^[0-9a-f]{64}$ ]] || fail "Artifact digest is invalid."
[[ -d "$REQUEST_DIR" && ! -L "$REQUEST_DIR" ]] || fail "Request directory is invalid."
[[ -f "$PAYLOAD" && -f "$CHECKSUM" && -f "$METADATA" ]] || fail "Candidate files are incomplete."
[[ -f "$SETTINGS_FILE" && -f "$RUNTIME_ENV" ]] || fail "PREPROD bootstrap is incomplete."
command -v jq >/dev/null 2>&1 || fail "jq is required."
command -v sha256sum >/dev/null 2>&1 || fail "sha256sum is required."

unset OPENAI_API_KEY || true
unset EMERGING_DIGITAL_SMTP_HOST || true
unset EMERGING_DIGITAL_SMTP_USER || true
unset EMERGING_DIGITAL_SMTP_PASSWORD || true
unset EMERGING_DIGITAL_SMTP_FROM || true

candidate_sha="$(jq -r '.candidate_sha' "$METADATA")"
artifact_sha="$(jq -r '.artifact_sha256' "$METADATA")"
composer_lock_sha="$(jq -r '.composer_lock_sha256' "$METADATA")"
source_branch="$(jq -r '.source_branch' "$METADATA")"
[[ "$candidate_sha" == "$EXPECTED_SHA" ]] || fail "candidate.json SHA mismatch."
[[ "$artifact_sha" == "$EXPECTED_ARTIFACT_SHA256" ]] || fail "candidate.json artifact digest mismatch."
[[ "$source_branch" == release/* ]] || fail "Candidate did not originate from release/*."
[[ "$composer_lock_sha" =~ ^[0-9a-f]{64}$ ]] || fail "Composer lock digest is invalid."
actual_artifact_sha="$(sha256sum "$PAYLOAD" | awk '{print $1}')"
[[ "$actual_artifact_sha" == "$EXPECTED_ARTIFACT_SHA256" ]] || fail "Payload digest mismatch."
(
  cd "$REQUEST_DIR"
  sha256sum -c "$(basename "$CHECKSUM")"
)

# The launcher owns the same nonblocking flock throughout verification and activation.
[[ "$(readlink "/proc/$$/fd/9" 2>/dev/null)" == "$SHARED_DIR/deploy.lock" ]] &&
  flock -n 9 || fail "PREPROD deployment lock is not held by the worker."
log "PREPROD_DEPLOY_LOCK=PASS"
if [[ -L "$CURRENT_LINK" ]]; then
  ACTIVE_RELEASE="$(readlink -f "$CURRENT_LINK")"
  verify_recovery_boundary
  (
    cd "$ACTIVE_RELEASE"
    vendor/bin/drush status --field=bootstrap 2>/dev/null | grep -q 'Successful'
  ) || fail "Active PREPROD Drupal bootstrap failed; recovery required."
elif [[ -e "$CURRENT_LINK" ]]; then
  fail "PREPROD current is not the expected release symlink."
fi

archive_dir="$ARTIFACTS_DIR/$EXPECTED_SHA/$EXPECTED_ARTIFACT_SHA256"
install -d -m 750 "$archive_dir"
for candidate_file in "$PAYLOAD" "$CHECKSUM" "$METADATA"; do
  archive_file="$archive_dir/$(basename "$candidate_file")"
  if [[ -e "$archive_file" ]]; then
    cmp -s "$candidate_file" "$archive_file" || fail "Archived immutable candidate differs."
  else
    install -m 640 "$candidate_file" "$archive_file"
  fi
done

[[ ! -e "$NEW_RELEASE" ]] || fail "Release directory already exists."
install -d -m 750 "$NEW_RELEASE"
tar -xzf "$PAYLOAD" -C "$NEW_RELEASE"
[[ -x "$NEW_RELEASE/vendor/bin/drush" ]] || fail "Candidate does not contain Drush."
[[ -f "$NEW_RELEASE/web/index.php" ]] || fail "Candidate does not contain web/index.php."
[[ ! -e "$NEW_RELEASE/web/sites/default/settings.php" ]] || fail "Candidate contains environment settings."

rm -rf "$NEW_RELEASE/web/sites/default/files"
ln -s "$SHARED_DIR/files" "$NEW_RELEASE/web/sites/default/files"
ln -s "$SETTINGS_FILE" "$NEW_RELEASE/web/sites/default/settings.php"
chgrp -R www-data "$NEW_RELEASE"
chmod -R g+rX,o-rwx "$NEW_RELEASE"

if [[ -n "$ACTIVE_RELEASE" ]]; then
  backup_stem="db-${TIMESTAMP}-${EXPECTED_SHA:0:12}.sql"
  backup="$BACKUPS_DIR/$backup_stem"
  [[ ! -e "$backup.gz" && ! -L "$backup.gz" &&
    ! -e "$backup.gz.gz" && ! -L "$backup.gz.gz" ]] ||
    fail "Fresh backup target already exists."
  log "Create pre-deploy database backup."
  (
    cd "$ACTIVE_RELEASE"
    vendor/bin/drush sql:dump --gzip --result-file="$backup"
  )
  verify_backup "$backup_stem"
  log "PREPROD_FRESH_BACKUP=PASS_GZIP_INTEGRITY"
  # Write the exact recovery boundary before any Drupal state mutation.
  {
    printf 'candidate_sha=%s\n' "$EXPECTED_SHA"
    printf 'release_path=%s\n' "$NEW_RELEASE"
    printf 'previous_release=%s\n' "$ACTIVE_RELEASE"
    printf 'backup_stem=%s\n' "$backup_stem"
  } > "$REQUEST_DIR/recovery-boundary.env"

  log "Enable maintenance mode on the active release."
  (
    cd "$ACTIVE_RELEASE"
    vendor/bin/drush state:set system.maintenance_mode 1 --input-format=integer
  )
  MAINTENANCE_ENABLED=1
fi

# shellcheck disable=SC1090
source "$RUNTIME_ENV"
reconcile_settings

if ! (
  cd "$NEW_RELEASE"
  vendor/bin/drush status --field=bootstrap 2>/dev/null | grep -q 'Successful'
); then
  if [[ -n "$ACTIVE_RELEASE" ]]; then
    log "Existing PREPROD database did not bootstrap; refusing site installation."
    false # Existing ERR trap clears maintenance mode and preserves the recovery boundary.
  fi
  [[ -n "${DRUPAL_ADMIN_PASSWORD:-}" ]] || fail "Initial Drupal admin password is unavailable."
  log "Initialize the independent PREPROD database from committed configuration."
  (
    cd "$NEW_RELEASE"
    vendor/bin/drush site:install --existing-config \
      --account-name=preprod-admin \
      --account-pass="$DRUPAL_ADMIN_PASSWORD" \
      -y
  )
fi

log "Switch current to the verified candidate release."
ln -sfn "$NEW_RELEASE" "$CURRENT_LINK"
SWITCH_COMPLETED=1
[[ "$(readlink -f "$CURRENT_LINK")" == "$(readlink -f "$NEW_RELEASE")" ]] || fail "current symlink did not switch."

"$CURRENT_LINK/vendor/bin/drush" updb -y
"$CURRENT_LINK/vendor/bin/drush" cim -y
SPECIAL_LANGUAGE_RECONCILER="$CURRENT_LINK/scripts/runner/reconcile-config-language-special-entities-1318.php"
[[ -f "$SPECIAL_LANGUAGE_RECONCILER" ]] || fail "Special-language reconcile helper is missing from current release."
AGENCY_CONFIG_LANGUAGE_SPECIAL_RECONCILE=1 \
  "$CURRENT_LINK/vendor/bin/drush" php:script "$SPECIAL_LANGUAGE_RECONCILER" >/dev/null
config_language_special_reconcile='PASS'
preprod_split="$CURRENT_LINK/config/splits/preproduction"
[[ -d "$preprod_split" ]] || fail "PREPROD config split directory is missing."
"$CURRENT_LINK/vendor/bin/drush" config:import --source="$preprod_split" --partial -y

log "Validate governed content catalog."
"$CURRENT_LINK/vendor/bin/drush" emerging:governed-content:validate
log "Preview governed content synchronization."
"$CURRENT_LINK/vendor/bin/drush" emerging:governed-content --all --dry-run
log "Apply governed content synchronization."
"$CURRENT_LINK/vendor/bin/drush" emerging:governed-content --all
governed_content='PASS'

"$CURRENT_LINK/vendor/bin/drush" cr
if [[ "$MAINTENANCE_ENABLED" -eq 1 ]]; then
  "$CURRENT_LINK/vendor/bin/drush" state:set system.maintenance_mode 0 --input-format=integer
  MAINTENANCE_ENABLED=0
fi

{
  printf 'schema_version=1\n'
  printf 'candidate_sha=%s\n' "$EXPECTED_SHA"
  printf 'artifact_sha256=%s\n' "$EXPECTED_ARTIFACT_SHA256"
  printf 'composer_lock_sha256=%s\n' "$composer_lock_sha"
  printf 'source_branch=%s\n' "$source_branch"
  printf 'release_path=%s\n' "$NEW_RELEASE"
  printf 'artifact_archive=%s\n' "$archive_dir"
  printf 'governed_content=%s\n' "$governed_content"
  if [[ -n "$ACTIVE_RELEASE" ]]; then
    printf 'previous_release=%s\n' "$ACTIVE_RELEASE"
    printf 'fresh_backup_integrity=PASS_GZIP_INTEGRITY\n'
  fi
  printf 'config_language_special_reconcile=%s\n' "$config_language_special_reconcile"
  printf 'deployed_at=%s\n' "$(date -u '+%Y-%m-%dT%H:%M:%SZ')"
} > "$EVIDENCE"
chmod 640 "$EVIDENCE"

release_retention='PASS'
mapfile -t releases < <(find "$RELEASES_DIR" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | sort -r)
if (( ${#releases[@]} > 3 )); then
  for release in "${releases[@]:3}"; do
    release_path="$RELEASES_DIR/$release"
    if [[ "$(readlink -f "$CURRENT_LINK")" != "$(readlink -f "$release_path")" ]]; then
      if ! rm -rf "$release_path"; then
        release_retention='WARNING'
        log "Warning: unable to prune stale release $release; active candidate remains valid."
      fi
    fi
  done
fi

backup_retention='PASS'
mapfile -t backups < <(
  find "$BACKUPS_DIR" -maxdepth 1 -type f \
    \( -name 'db-*.sql.gz' -o -name 'db-*.sql.gz.gz' \) \
    -printf '%f\n' | sort -r
)
if (( ${#backups[@]} > 10 )); then
  for backup in "${backups[@]:10}"; do
    if ! rm -f "$BACKUPS_DIR/$backup"; then
      backup_retention='WARNING'
      log "Warning: unable to prune stale database backup $backup."
    fi
  done
fi

{
  printf 'release_retention=%s\n' "$release_retention"
  printf 'backup_retention=%s\n' "$backup_retention"
} >> "$EVIDENCE"

log "Candidate deployed without rebuild: $EXPECTED_SHA / $EXPECTED_ARTIFACT_SHA256."
