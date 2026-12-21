"""One-time setup for local spreadsheet and OCR readers. No runtime CDN use."""
import argparse
import hashlib
import io
from pathlib import Path
import tarfile
import urllib.request

PACKAGES = {
    "tesseract.js/-/tesseract.js-6.0.1.tgz": (
        "4a208f2560a527ea9fc339ba2fdf125c13bca6638c194a149379601a1418d0ed",
        {"dist/tesseract.esm.min.js": "ocr.js", "dist/worker.min.js": "worker.js",
         "LICENSE.md": "ocr-license.txt", "dist/tesseract.min.js.LICENSE.txt": "ocr-notices.txt",
         "dist/worker.min.js.LICENSE.txt": "worker-notices.txt"}),
    "tesseract.js-core/-/tesseract.js-core-6.1.2.tgz": (
        "1b5863e7d912de9fc639222a38ede7876b2344565f8ad8d9527b242b0d793e24",
        {"tesseract-core-lstm.wasm.js": "core.js", "LICENSE": "core-license.txt"}),
    "@tesseract.js-data/deu/-/deu-1.0.0.tgz": (
        "929782d1d505ae09a568c41f2ea73182e84bb323205340abd72654584cd27b2c",
        {"4.0.0_best_int/deu.traineddata.gz": "deu.traineddata.gz"}),
    "@e965/xlsx/-/xlsx-0.20.3.tgz": (
        "f93cd23533d5356f34d4b24ea48431f8cf8945d1ae1bd2045ab5d92163c82bb2",
        {"xlsx.mjs": "xlsx.mjs", "LICENSE": "sheet-license.txt"}),
}


def install(target):
    target.mkdir(parents=True, exist_ok=True)
    for package, (digest, files) in PACKAGES.items():
        with urllib.request.urlopen("https://registry.npmjs.org/" + package, timeout=60) as response:
            data = response.read(32 * 1024 * 1024)
        if hashlib.sha256(data).hexdigest() != digest:
            raise ValueError("Package checksum mismatch: " + package)
        with tarfile.open(fileobj=io.BytesIO(data)) as archive:
            for source, output in files.items():
                content = archive.extractfile("package/" + source).read()
                (target / output).write_bytes(content)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--target", type=Path, default=Path(__file__).resolve().parents[1] / "public/vendor/statements")
    install(parser.parse_args().target)
