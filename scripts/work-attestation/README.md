<!--
SPDX-FileCopyrightText: 2026 SecPal Contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Isolated Android Work API qualification

Run on 840G11 in the existing Linux Android qualification environment. Use the
authorized physical Android device, JDK 21, Node 26, Android SDK Build Tools
36.0.0, PHP 8.4 with PostgreSQL and sodium, Composer, and the disposable
PostgreSQL 18.6 fixture. The device must be independently qualified for the
Android Work profile. The existing runner verifies package isolation and
selects exactly one authorized device. The API independently checks locked
verified boot, Google-rooted attestation, package, signer and hardware key.

Use the reviewed, signed API PR #3206 commit selected for this run. Check out
the exact Android qualification commit
`dd90ab159ee52a08fd683f1304593de9a371ef96`. Build the Work application from
protected Android `8bcfcfc5577ed623969264bad6d97ea82e23eeed` and use the
instrumentation overlay from the qualification commit. The maintained
attestation verifier source is `621149c4ebaeeea844d6f43098687c73c4d370a3`.

## Preparation without the device

Use private disk directories. Keep the approved API and Android checkouts clean.
The following build uses the same Gradle assembly and isolated debug signing
as the protected [Android qualification runner][android-qualification].
Set `API`, `ANDROID` and `API_SHA` to the exact local checkouts and reviewed API
revision. Set `JAVA_HOME` and `ANDROID_SDK_ROOT` to the existing toolchain.

```bash
set -euo pipefail
umask 077
trial="$(mktemp -d "${TMPDIR:-/var/tmp}/secpal-work-api.XXXXXXXX")"
export TMPDIR="$trial"
work_sha=8bcfcfc5577ed623969264bad6d97ea82e23eeed
harness_sha=dd90ab159ee52a08fd683f1304593de9a371ef96
verifier_sha=621149c4ebaeeea844d6f43098687c73c4d370a3

test "$(git -C "$API" rev-parse HEAD)" = "$API_SHA"
test "$(git -C "$ANDROID" rev-parse HEAD)" = "$harness_sha"
test "$(gh api "repos/SecPal/api/commits/$API_SHA" --jq .commit.verification.verified)" = true
for sha in "$work_sha" "$harness_sha"; do
  test "$(gh api "repos/SecPal/android/commits/$sha" --jq .commit.verification.verified)" = true
done
bash "$API/scripts/work-attestation/build.bash" "$trial/verifier"
export WORK_ENDPOINT_ANDROID_VERIFIER="$trial/verifier/bin/keyattestation"

mkdir "$trial/work" "$trial/prepared"
git -C "$ANDROID" archive "$work_sha" | tar -xf - -C "$trial/work"
git -C "$ANDROID" archive "$harness_sha" -- android/work/src/androidTest |
  tar -xf - -C "$trial/work"
(
  unset SECPAL_WORK_KEYSTORE_PATH SECPAL_WORK_KEYSTORE_PASSWORD SECPAL_WORK_KEY_ALIAS SECPAL_WORK_KEY_PASSWORD
  unset SECPAL_USER_KEYSTORE_PATH SECPAL_USER_KEYSTORE_PASSWORD SECPAL_USER_KEY_ALIAS SECPAL_USER_KEY_PASSWORD
  unset SECPAL_DPC_KEYSTORE_PATH SECPAL_DPC_KEYSTORE_PASSWORD SECPAL_DPC_KEY_ALIAS SECPAL_DPC_KEY_PASSWORD
  unset SECPAL_DPC_CERT_SHA256
  cd "$trial/work"
  cat >> android/work/build.gradle <<'GRADLE'

android.defaultConfig.testInstrumentationRunner = 'androidx.test.runner.AndroidJUnitRunner'
dependencies {
    androidTestImplementation "androidx.test.ext:junit:$androidxJunitVersion"
    androidTestImplementation 'androidx.test:runner:1.6.1'
}
GRADLE
  npm ci --no-audit --no-fund
  ./android/gradlew --no-daemon --max-workers=2 -p android :work:assembleDebug :work:assembleDebugAndroidTest
  cp android/work/build/outputs/apk/debug/work-debug.apk "$trial/prepared/"
  cp android/work/build/outputs/apk/androidTest/debug/work-debug-androidTest.apk "$trial/prepared/"
)
python3 - "$trial/prepared" "$work_sha" "$harness_sha" "$verifier_sha" <<'PY'
import hashlib
import json
from pathlib import Path
import sys

directory = Path(sys.argv[1])
receipt = dict(zip(("work_source", "qualification_source", "attestation_verifier_source"), sys.argv[2:]))
for field, filename in (
    ("work_apk_sha256", "work-debug.apk"),
    ("instrumentation_apk_sha256", "work-debug-androidTest.apk"),
):
    with (directory / filename).open("rb") as artifact:
        receipt[field] = hashlib.file_digest(artifact, "sha256").hexdigest()
(directory / "build.json").write_text(json.dumps(receipt) + "\n", encoding="utf-8")
PY
python3 "$ANDROID/scripts/work-qualification/qualify.py" --inspect-apks \
  --prepared "$trial/prepared" --build-tools "$ANDROID_SDK_ROOT/build-tools/36.0.0"
```

In the API checkout, use the existing isolated API integration setup with
fresh APP_KEY, Tenant KEK, and Global Identity test root. Set `APP_ENV=testing`,
`DB_CONNECTION=pgsql`, `DB_DATABASE=secpal_work_qualification`, and an HTTPS
`APP_URL` for the isolated authority. Use the database-backed cache and session
stores and the array mail transport. Expose PostgreSQL only on the workstation
loopback or the private container network. Keep the API route listener closed.
Before connecting the device, install Composer dependencies, apply the
migrations, bootstrap the exact synthetic root version, and seed only
`test@example.com` with a fresh private password. The driver requires exactly
one Tenant and one verified synthetic User in that named database.

```bash
cd "$API"
composer install --no-interaction --prefer-dist
php artisan migrate --force --no-interaction
php artisan identity:bootstrap "$LAB_ROOT_ID" 1 --force
php artisan identity:seed-preview < "$LAB_PASSWORD_FILE"
```

## Physical proof and cleanup

Connect and authorize the device over USB. Run the driver from the prepared API
environment. It reuses the accepted instrumentation and package cleanup
implementation. The API issues both challenges, verifies the hardware
attestation, registers the key, admits the exact scoped operation after
approval, and denies wrong scope, replay and post-revocation access.

```bash
python3 "$API/scripts/work-attestation/qualify-local.py" \
  --api-revision "$API_SHA" --android "$ANDROID" --prepared "$trial/prepared" \
  --adb "$ANDROID_SDK_ROOT/platform-tools/adb" \
  --build-tools "$ANDROID_SDK_ROOT/build-tools/36.0.0" > "$trial/receipt.json"
```

Return the bounded receipt with the exact source revisions, APK digests,
signer, model, proof outcome and verified device cleanup to PR #3206. Keep the
APK pair in private custody through acceptance. The driver keeps the
attestation, challenges, bearer and signature out of the receipt. After
acceptance, remove the disposable PostgreSQL state, synthetic keys, isolated
signing material, APKs and runtime files. Keep only the accepted evidence.

[android-qualification]: https://github.com/SecPal/android/blob/dd90ab159ee52a08fd683f1304593de9a371ef96/scripts/work-qualification/run.bash
