#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 SecPal Contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

"""Drive the accepted Android instrumentation against the isolated API authority."""

import argparse
import importlib.util
import json
import os
from pathlib import Path
import selectors
import signal
import subprocess
import sys


WORK_SHA = "8bcfcfc5577ed623969264bad6d97ea82e23eeed"
ANDROID_QUALIFICATION_SHA = "dd90ab159ee52a08fd683f1304593de9a371ef96"
ANDROID_VERIFIER_SHA = "621149c4ebaeeea844d6f43098687c73c4d370a3"
BUILD_FIELDS = {
    "work_source", "qualification_source", "attestation_verifier_source",
    "work_apk_sha256", "instrumentation_apk_sha256",
}
API_FAILURE_STAGES = frozenset({
    "failed-environment", "failed-fixture", "failed-enrollment",
    "failed-proof", "failed-revocation", "failed-cleanup",
})


class QualificationStageError(ValueError):
    """A closed diagnostic from the private API qualification exchange."""


def load_android_qualification(checkout):
    head = subprocess.check_output(
        ["git", "-C", checkout, "rev-parse", "HEAD"], text=True
    ).strip()
    changes = subprocess.check_output(
        ["git", "-C", checkout, "status", "--porcelain", "--",
         "scripts/work-qualification", "android/work/src/androidTest"], text=True
    )
    if head != ANDROID_QUALIFICATION_SHA or changes:
        raise ValueError("the exact protected Android qualification source is required")
    spec = importlib.util.spec_from_file_location(
        "qualified_android", checkout / "scripts/work-qualification/qualify.py"
    )
    module = importlib.util.module_from_spec(spec)
    sys.dont_write_bytecode = True
    spec.loader.exec_module(module)
    return module


def stage(process, expected, qualifier):
    with selectors.DefaultSelector() as selection:
        selection.register(process.stdout, selectors.EVENT_READ)
        if not selection.select(timeout=60):
            raise QualificationStageError(f"{expected}: timed out")
    line = process.stdout.readline(1024)
    if not line.endswith(b"\n"):
        raise QualificationStageError(f"{expected}: missing bounded response")
    result = qualifier.document(line)
    if isinstance(result, dict) and set(result) == {"stage"}:
        failure = result["stage"]
        if isinstance(failure, str) and failure in API_FAILURE_STAGES:
            raise QualificationStageError(failure)
    if not isinstance(result, dict) or result.get("stage") != expected:
        raise QualificationStageError(f"{expected}: unexpected stage")
    if expected in {"enroll", "prove"}:
        nonce = result.get("nonce")
        if set(result) != {"stage", "nonce"} or len(qualifier.decode(nonce, 32)) != 32:
            raise ValueError("the isolated API challenge is malformed")
        return nonce
    if set(result) != {"stage"}:
        raise ValueError("the isolated API returned unexpected qualification data")
    return None


def send(process, body):
    process.stdin.write(json.dumps(body, separators=(",", ":")).encode() + b"\n")
    process.stdin.flush()


def qualify(args, android):
    api_root = Path(__file__).resolve().parents[2]
    api_source = subprocess.check_output(
        ["git", "-C", api_root, "rev-parse", "HEAD"], text=True
    ).strip()
    changes = subprocess.check_output(
        ["git", "-C", api_root, "status", "--porcelain", "--untracked-files=all"],
        text=True,
    )
    if api_source != args.api_revision or changes:
        raise ValueError("the exact clean API candidate is required")
    scope, work, instrumentation, version, signer = android.inspect_prepared(args)
    if set(scope) != BUILD_FIELDS or (scope["work_source"], scope["qualification_source"]) != (
        WORK_SHA, ANDROID_QUALIFICATION_SHA
    ):
        raise ValueError("the APK source receipt does not match the protected revisions")
    if scope["attestation_verifier_source"] != ANDROID_VERIFIER_SHA:
        raise ValueError("the receipt does not identify the accepted Android verifier library")
    device = android.Device(args.adb)
    model, sdk = device.preflight()
    driver = Path(__file__).with_name("qualify-local.php")
    with subprocess.Popen(
        [args.php, driver, signer, str(version), model],
        stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
    ) as process:
        try:
            enrollment = stage(process, "enroll", android)
            with android.installed_trial(device, work, instrumentation, enrollment):
                send(process, device.instrument("enroll", enrollment))
                proof = stage(process, "prove", android)
                send(process, device.instrument("prove", enrollment, proof))
                stage(process, "physical-api-proof-verified", android)
                if process.wait(timeout=10) != 0:
                    raise ValueError("the isolated API did not finish cleanly")
        finally:
            if process.poll() is None:
                process.kill()
                process.wait(timeout=10)

    return {
        "result": "physical-api-proof-verified",
        "api_source": api_source,
        "android_api_level": sdk,
        "android_model": model,
        "android_version_code": version,
        "scope": scope,
        "signer_sha256": signer,
        "device_cleanup": "verified",
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--api-revision", required=True)
    parser.add_argument("--android", type=Path, required=True)
    parser.add_argument("--prepared", type=Path, required=True)
    parser.add_argument("--adb", type=Path, required=True)
    parser.add_argument("--build-tools", type=Path, required=True)
    parser.add_argument("--php", default="php")
    args = parser.parse_args()
    os.umask(0o077)
    try:
        android = load_android_qualification(args.android)
        for sig in (signal.SIGINT, signal.SIGTERM):
            signal.signal(sig, android.interrupt_trial)
        print(json.dumps(qualify(args, android), sort_keys=True))
    except QualificationStageError as error:
        parser.exit(1, f"Work endpoint API qualification stopped ({error}).\n")
    except Exception as error:
        parser.exit(1, f"Work endpoint API qualification stopped ({type(error).__name__}).\n")


if __name__ == "__main__":
    main()
