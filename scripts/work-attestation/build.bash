#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 SecPal Contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

set -euo pipefail
umask 077

output="${1:?Supply an absent absolute output directory}"
if [[ "$output" != /* || -e "$output" || -L "$output" ]]; then
  printf 'The Work attestation output must be an absent absolute path.\n' >&2
  exit 2
fi

script="$(dirname "$(realpath "${BASH_SOURCE[0]}")")"
scratch="$(mktemp -d "${TMPDIR:-/var/tmp}/secpal-work-attestation.XXXXXXXX")"
trap 'rm -r -- "$scratch"' EXIT

# The Android Work qualification used this verifier source and wrapper.
verifier=621149c4ebaeeea844d6f43098687c73c4d370a3
git -C "$scratch" init --quiet
git -C "$scratch" fetch --quiet --depth=1 https://github.com/android/keyattestation.git "$verifier"
test "$(git -C "$scratch" rev-parse FETCH_HEAD)" = "$verifier"
git -C "$scratch" checkout --quiet --detach FETCH_HEAD

printf '\ndistributionSha256Sum=5b9c5eb3f9fc2c94abaea57d90bd78747ca117ddbbf96c859d3741181a12bf2a\n' \
  >> "$scratch/gradle/wrapper/gradle-wrapper.properties"
cp "$script/Verify.kt" "$scratch/src/main/kotlin/"
cat >> "$scratch/build.gradle.kts" <<'GRADLE'

apply(plugin = "application")
extensions.configure<JavaApplication> {
    mainClass.set("app.secpal.workattestation.VerifyKt")
}
GRADLE

(cd "$scratch" && ./gradlew --no-daemon --max-workers=2 test installDist)
mv -T -- "$scratch/build/install/keyattestation" "$output"
