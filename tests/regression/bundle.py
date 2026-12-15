#!/usr/bin/env python3
"""Build the regression harness bundle for upload to the test site.

Usage: python3 tests/regression/bundle.py [out_dir]

Writes dlmr-harness.zip and dlmr-harness.zip.b64 (single line) to out_dir
(default: tests/regression/results/). Upload the .b64 text with MCP Toolkit
node-content-save (content_encoding=base64) to
wp-content/uploads/dlmr-harness.zip, then run the "unpack" snippet in README.md,
which moves it to /tmp/dlm-regression/harness/ and deletes the public copy.
"""
import base64
import hashlib
import os
import sys
import zipfile

HERE = os.path.dirname(os.path.abspath(__file__))
INCLUDE = ["run.php", "intended-differences.json", "lib", "scenarios", "fixtures"]


def main():
    out_dir = sys.argv[1] if len(sys.argv) > 1 else os.path.join(HERE, "results")
    os.makedirs(out_dir, exist_ok=True)
    zip_path = os.path.join(out_dir, "dlmr-harness.zip")
    with zipfile.ZipFile(zip_path, "w", zipfile.ZIP_DEFLATED) as z:
        for item in INCLUDE:
            full = os.path.join(HERE, item)
            if os.path.isfile(full):
                z.write(full, item)
                continue
            for root, _, files in os.walk(full):
                for name in sorted(files):
                    if name.startswith("."):
                        continue
                    path = os.path.join(root, name)
                    z.write(path, os.path.relpath(path, HERE))
    data = open(zip_path, "rb").read()
    with open(zip_path + ".b64", "w") as f:
        f.write(base64.b64encode(data).decode())
    print(f"{zip_path}  {len(data)} bytes  sha256={hashlib.sha256(data).hexdigest()}")


if __name__ == "__main__":
    main()
