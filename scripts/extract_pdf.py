import json
import os
import shutil
import subprocess
import sys
import tempfile
import warnings

warnings.filterwarnings("ignore")

try:
    import pymupdf as fitz
except Exception:
    import fitz  # type: ignore


def find_tesseract() -> str | None:
    for cand in [
        shutil.which("tesseract"),
        r"C:\Program Files\Tesseract-OCR\tesseract.exe",
        r"C:\Program Files (x86)\Tesseract-OCR\tesseract.exe",
    ]:
        if cand and os.path.isfile(cand):
            return cand
    return None


def tesseract_has_lang(tess: str, lang: str) -> bool:
    try:
        p = subprocess.run(
            [tess, "--list-langs"],
            capture_output=True,
            text=True,
            timeout=8,
            encoding="utf-8",
            errors="ignore",
        )
        return lang in (p.stdout + "\n" + p.stderr).splitlines()
    except Exception:
        return False


def ocr_image_winrt(img_path: str) -> str:
    ps_script = os.path.join(os.path.dirname(os.path.abspath(__file__)), "winrt_ocr.ps1")
    if not os.path.isfile(ps_script):
        return ""
    texts = []
    for lang in ("ar-SA", "en-US"):
        try:
            p = subprocess.run(
                ["powershell", "-NoProfile", "-ExecutionPolicy", "Bypass", "-File", ps_script, "-ImagePath", img_path, "-Lang", lang],
                capture_output=True,
                text=True,
                timeout=20,
                encoding="utf-8",
                errors="ignore",
            )
            t = (p.stdout or "").strip()
            if t:
                texts.append(t)
                if lang == "ar-SA" and len(t) > 25:
                    break
        except Exception:
            continue
    return "\n".join(texts).strip()


def ocr_image(img_path: str) -> tuple[str, str]:
    tess = find_tesseract()
    if tess:
        lang = "ara+eng" if tesseract_has_lang(tess, "ara") else "eng"
        try:
            p = subprocess.run(
                [tess, img_path, "stdout", "-l", lang, "--psm", "6"],
                capture_output=True,
                text=True,
                timeout=25,
                encoding="utf-8",
                errors="ignore",
            )
            txt = (p.stdout or "").strip()
            if txt and (lang == "ara+eng" or len(txt) >= 15):
                # If Tesseract only had English, also try WinRT Arabic to capture Arabic labels
                if lang == "eng":
                    ar_txt = ocr_image_winrt(img_path)
                    if ar_txt:
                        return (ar_txt + "\n" + txt).strip(), "winrt-ar+tesseract"
                return txt, f"tesseract-{lang}"
        except Exception:
            pass

    winrt_txt = ocr_image_winrt(img_path)
    if winrt_txt:
        return winrt_txt, "winrt-ocr"

    return "", "none"


def main() -> None:
    if len(sys.argv) < 2:
        print(json.dumps({"ok": False, "error": "missing file path"}))
        return

    file_path = sys.argv[1]
    ext = os.path.splitext(file_path)[1].lower()

    # Direct image OCR mode (PNG/JPG/JPEG/WEBP)
    if ext in (".png", ".jpg", ".jpeg", ".webp", ".bmp", ".tif", ".tiff"):
        txt, eng = ocr_image(file_path)
        print(
            json.dumps(
                {
                    "ok": True,
                    "pages": 1,
                    "vector_pages": 0,
                    "scanned_pages": 1,
                    "ocr_pages": 1 if txt else 0,
                    "ocr_engine": eng,
                    "title": os.path.basename(file_path),
                    "text": txt,
                },
                ensure_ascii=False,
            )
        )
        return

    try:
        doc = fitz.open(file_path)
        meta = doc.metadata or {}
        pages_text = []
        scanned_pages = 0
        vector_pages = 0
        ocr_pages = 0
        used_ocr_engine = ""
        max_ocr_pages = 6

        for idx, page in enumerate(doc):
            txt = (page.get_text("text") or "").strip()
            if txt:
                vector_pages += 1
                pages_text.append(f"--- PAGE {idx + 1} ---\n{txt}")
            else:
                scanned_pages += 1
                if ocr_pages < max_ocr_pages:
                    tmp_png = None
                    try:
                        pix = page.get_pixmap(dpi=200)
                        fd, tmp_png = tempfile.mkstemp(suffix=".png", prefix="mipro_ocr_")
                        os.close(fd)
                        pix.save(tmp_png)
                        o_txt, o_eng = ocr_image(tmp_png)
                        if o_txt:
                            ocr_pages += 1
                            used_ocr_engine = o_eng
                            pages_text.append(f"--- PAGE {idx + 1} (OCR:{o_eng}) ---\n{o_txt}")
                    except Exception:
                        pass
                    finally:
                        if tmp_png and os.path.isfile(tmp_png):
                            try:
                                os.remove(tmp_png)
                            except Exception:
                                pass

        title = (meta.get("title") or "").strip()
        full_text = "\n\n".join(pages_text)
        if title:
            full_text = f"PDF_TITLE: {title}\n" + full_text

        print(
            json.dumps(
                {
                    "ok": True,
                    "pages": len(doc),
                    "vector_pages": vector_pages,
                    "scanned_pages": scanned_pages,
                    "ocr_pages": ocr_pages,
                    "ocr_engine": used_ocr_engine or ("pymupdf" if vector_pages > 0 else "none"),
                    "title": title,
                    "text": full_text,
                },
                ensure_ascii=False,
            )
        )
    except Exception as exc:
        print(json.dumps({"ok": False, "error": str(exc)}, ensure_ascii=False))


if __name__ == "__main__":
    main()
