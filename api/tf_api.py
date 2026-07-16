import base64
import json
from io import BytesIO
from fastapi import FastAPI, File, UploadFile, HTTPException
import uvicorn
import cv2
import httpx
import numpy as np
from PIL import Image
from fastapi.middleware.cors import CORSMiddleware
import os
import tensorflow as tf

app = FastAPI(title="Pneumonia Detection API", version="4.0")

app.add_middleware(CORSMiddleware, allow_origins=["*"], allow_methods=["*"], allow_headers=["*"])

IMAGE_SIZE = 224
THRESHOLD  = 0.35   # Tuned threshold
GRADCAM_MAX_DIM = 600   # cap the longest edge of the heatmap overlay image

# ── DeepSeek (LLM-written findings) ────────────────────────────────────────────
#  Optional: if a key is configured, the hardcoded findings/next_steps text
#  below is replaced with a per-case narrative written from the CNN's own
#  output (diagnosis/severity/confidence/Grad-CAM zone) — DeepSeek never sees
#  the image itself (its API is text-only), so it elaborates the model's
#  existing call, it never re-diagnoses. Any failure here (no key, network,
#  bad response) silently falls back to the original hardcoded text.
def _load_env_file(path: str) -> dict:
    values = {}
    if os.path.exists(path):
        with open(path, "r", encoding="utf-8") as f:
            for line in f:
                line = line.strip()
                if not line or line.startswith("#") or "=" not in line:
                    continue
                k, v = line.split("=", 1)
                values[k.strip()] = v.strip()
    return values


_ENV = _load_env_file(os.path.join(os.path.dirname(os.path.abspath(__file__)), ".env"))
DEEPSEEK_API_KEY = os.getenv("DEEPSEEK_API_KEY") or _ENV.get("DEEPSEEK_API_KEY")
DEEPSEEK_API_URL = "https://api.deepseek.com/chat/completions"
if not DEEPSEEK_API_KEY:
    print("[DEEPSEEK] No API key configured (api/.env) — using hardcoded findings text.")

# ── Model ───────────────────────────────────────────────────────────────────────
#  Loaded once at startup and reused for every request (direct in-process
#  inference — no TF Serving dependency, matches README's documented design).
#  The same forward pass also feeds Grad-CAM, so prediction and heatmap can
#  never disagree with each other.
MODEL_PATH = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "models", "pneumonia", "pneumonia_model.keras")
MODEL = tf.keras.models.load_model(MODEL_PATH)


def build_gradcam_models(model: tf.keras.Model):
    """Splits the model into (feature_extractor, classifier_head) at the last
    4D conv-feature-map layer, so Grad-CAM works by calling the two pieces in
    sequence inside a GradientTape — splicing an intermediate output directly
    into a new functional graph is fragile across a nested submodel boundary
    (DenseNet121 is itself a nested Functional model) under Keras 3.

    Tries the known DenseNet121 backbone name first; falls back to scanning
    layers in order so a retrained model with a differently-named backbone
    still works without code changes.
    """
    try:
        base = model.get_layer("densenet121")
    except ValueError:
        base = None
        for layer in model.layers:
            shape = getattr(layer, "output_shape", None)
            if shape and len(shape) == 4:
                base = layer
                break
        if base is None:
            raise ValueError("No 4D conv layer found on this model — Grad-CAM cannot be computed.")

    head_input = tf.keras.Input(shape=base.output_shape[1:])
    x = head_input
    after_base = False
    for layer in model.layers:
        if layer is base:
            after_base = True
            continue
        if not after_base:
            continue
        x = layer(x)
    head_model = tf.keras.Model(head_input, x)
    return base, head_model


GRADCAM_BASE, GRADCAM_HEAD = build_gradcam_models(MODEL)

# ── Validation Thresholds ──────────────────────────────────────────────────────
#
#  WHY THESE NUMBERS:
#  The old check used std of 3 channel MEANS — that gives 0 for ANY greyscale
#  image (including B&W photos), because R_mean ≈ G_mean ≈ B_mean.
#  The fix uses per-pixel statistics instead.
#
#  Chest X-ray pixel fingerprint (PA/AP view):
#    pixel_sat  ≈  0 – 8     (near-greyscale, R≈G≈B per pixel)
#    variance   ≈  2000–6000  (high contrast: dark lungs vs bright bones)
#    dark_ratio ≈  20–60%    (lung fields appear very dark / black)
#    white_ratio≈  0 – 8%    (very few pure-white pixels)
#
#  B&W portrait photo:
#    pixel_sat  ≈  0          (also greyscale → old check FAILS here)
#    variance   ≈  200–900    (face mid-tones, little extreme contrast)
#    dark_ratio ≈  0 – 4%    (shadows only, no truly black lung fields)
#
#  Colour photo:
#    pixel_sat  ≈  30–120    (caught immediately by check 1)
#
#  Screenshot / document:
#    white_ratio≈  40–100%   (caught by check 4)
#    edge sharpness very high (caught by check 5)

MAX_PIXEL_SAT   = 12.0   # per-pixel colour spread — catches colour photos
MIN_BRIGHTNESS  = 10.0   # mean pixel — catches blank/black images
MAX_BRIGHTNESS  = 245.0  # mean pixel — catches overexposed/white images
MIN_VARIANCE    = 400.0  # greyscale variance — catches flat B&W portraits
                          # (lowered from 800: dense pneumonia consolidation reduces the
                          # contrast between lung and bone — a genuine severe case in this
                          # project's training set measured 544.2, below the old floor)
MIN_DARK_RATIO  = 0.0001 # fraction of pixels below 50 — catches near-blank/portrait images
                          # WHY SO LOW: severe pneumonia consolidation fills the lungs with
                          # fluid, making them appear WHITE/opaque rather than dark and
                          # air-filled — a real 800-image sample from this project's own
                          # training set included a genuine severe-pneumonia X-ray with a
                          # dark ratio of just 0.02%. A 5% floor was silently rejecting ~4%
                          # of real chest X-rays, disproportionately the most severe cases.
                          # This now only rejects images with essentially NO dark content at
                          # all; MIN_VARIANCE and MAX_WHITE_RATIO below remain the primary
                          # defense against B&W portraits and blank/overexposed images.
MAX_WHITE_RATIO = 0.35   # fraction of pixels above 240 — catches screenshots
MAX_ASPECT      = 3.2    # width/height — rejects extreme landscape images
                          # (raised from 2.5: some genuine dataset X-rays are cropped up to
                          # 3.03 — likely non-standard scan/crop practice, not a wrong upload)
MIN_ASPECT      = 0.30   # width/height — rejects extreme portrait/banner images
UNCERTAINTY_BAND= 0.08   # raw_prob distance from 0.5 → inject clinical warning


# ── X-Ray Validator ────────────────────────────────────────────────────────────

def validate_xray(pil_image: Image.Image) -> tuple:
    """
    Returns (is_valid: bool, reason: str).
    Runs 6 pixel-statistics checks BEFORE the image reaches DenseNet121.

    Check 1 — Per-pixel colour saturation
        For every pixel: compute max(R,G,B) - min(R,G,B).
        Average across all pixels = pixel_sat.
        X-ray:       pixel_sat ≈ 0–8   (R≈G≈B per pixel, near-greyscale)
        Colour photo:pixel_sat ≈ 30–120 (very different R,G,B per pixel)
        NOTE: Unlike the old check (which used std of 3 channel MEANS and
        gave 0 for ALL greyscale images), this is measured per pixel.

    Check 2 — Brightness range
        Mean pixel value must sit between 10 and 245.
        Rejects completely black (bad scan) or white (blank) images.

    Check 3 — Greyscale variance
        X-rays have strong contrast (dark lungs vs bright bones) → high variance.
        A B&W portrait with soft mid-tones has variance 200–900.
        Threshold 400 rejects most portraits while passing real X-rays, including
        dense-consolidation cases whose contrast is naturally lower (measured as
        low as 544 in this project's own training set).

    Check 4 — Dark pixel ratio
        Fraction of pixels with greyscale value < 50 (very dark / near-black).
        Healthy lung fields are usually very dark, but severe pneumonia
        consolidation fills the lungs with fluid and can push dark_ratio
        toward 0% — this check only rejects images with essentially NO
        dark content at all (a near-blank/high-key image). MIN_VARIANCE
        (check 3) and MAX_WHITE_RATIO (check 5) do the real work of
        catching B&W portraits and blank/overexposed photos.

    Check 5 — White pixel ratio
        Fraction of pixels above 240.
        Screenshots and documents are mostly white → white_ratio > 35%.
        X-rays rarely have > 8% pure-white pixels.

    Check 6 — Aspect ratio
        Chest X-rays are portrait or roughly square (aspect 0.7–1.3).
        Reject extreme landscape (panoramas) or extreme portrait (banners).
    """
    rgb  = np.array(pil_image.convert("RGB"), dtype=np.float32)  # (H, W, 3)
    grey = np.array(pil_image.convert("L"),   dtype=np.float32)  # (H, W)
    H, W = grey.shape

    # ── Check 1: Per-pixel colour saturation ──────────────────────────────────
    pixel_sat = float((rgb.max(axis=2) - rgb.min(axis=2)).mean())
    if pixel_sat > MAX_PIXEL_SAT:
        return False, (
            f"Image appears to be a colour photograph, not a chest X-ray "
            f"(per-pixel colour saturation: {pixel_sat:.1f}, max allowed: {MAX_PIXEL_SAT}). "
            f"Please upload a greyscale chest X-ray."
        )

    # ── Check 2: Brightness range ──────────────────────────────────────────────
    mean_brightness = float(grey.mean())
    if mean_brightness < MIN_BRIGHTNESS:
        return False, (
            f"Image is too dark or completely black "
            f"(mean brightness: {mean_brightness:.1f}). "
            f"Please upload a valid chest X-ray."
        )
    if mean_brightness > MAX_BRIGHTNESS:
        return False, (
            f"Image is completely white or overexposed "
            f"(mean brightness: {mean_brightness:.1f}). "
            f"Please upload a valid chest X-ray."
        )

    # ── Check 3: Greyscale variance ────────────────────────────────────────────
    variance = float(np.var(grey))
    if variance < MIN_VARIANCE:
        return False, (
            f"Image has insufficient contrast to be a chest X-ray "
            f"(variance: {variance:.1f}, minimum: {MIN_VARIANCE}). "
            f"Chest X-rays have strong contrast between lung fields and bones. "
            f"Please upload a proper chest X-ray."
        )

    # ── Check 4: Dark pixel ratio (KEY check for B&W photos) ──────────────────
    dark_ratio = float((grey < 50).mean())
    if dark_ratio < MIN_DARK_RATIO:
        return False, (
            f"Image does not have the dark lung field regions expected in a chest X-ray "
            f"(very dark pixels: {dark_ratio*100:.1f}%, minimum: {MIN_DARK_RATIO*100:.0f}%). "
            f"A chest X-ray should have significantly dark areas (lung fields). "
            f"Please upload a genuine chest X-ray image."
        )

    # ── Check 5: White pixel ratio (catches screenshots and documents) ─────────
    white_ratio = float((grey > 240).mean())
    if white_ratio > MAX_WHITE_RATIO:
        return False, (
            f"Image has too many white pixels ({white_ratio*100:.1f}%) — "
            f"this looks like a screenshot or document, not a chest X-ray. "
            f"Please upload a chest X-ray image."
        )

    # ── Check 6: Aspect ratio ──────────────────────────────────────────────────
    aspect = W / H
    if aspect > MAX_ASPECT or aspect < MIN_ASPECT:
        return False, (
            f"Image aspect ratio ({aspect:.2f}) is unusual for a chest X-ray. "
            f"Expected roughly square or portrait (0.3 – 2.5). "
            f"Please upload a standard chest X-ray."
        )

    return True, ""


# ── Image Preprocessing ────────────────────────────────────────────────────────

def preprocess_image(data: bytes) -> np.ndarray:
    image = Image.open(BytesIO(data)).convert("RGB")
    image = image.resize((IMAGE_SIZE, IMAGE_SIZE), Image.Resampling.LANCZOS)
    arr   = tf.keras.preprocessing.image.img_to_array(image)
    arr   = np.expand_dims(arr, axis=0)
    arr   = tf.keras.applications.densenet.preprocess_input(arr)
    return arr.astype(np.float32)


# ── Grad-CAM ───────────────────────────────────────────────────────────────────

def resize_keep_aspect(img: Image.Image, max_dim: int) -> Image.Image:
    w, h = img.size
    if max(w, h) <= max_dim:
        return img
    scale = max_dim / max(w, h)
    return img.resize((max(1, int(w * scale)), max(1, int(h * scale))), Image.Resampling.LANCZOS)


def render_gradcam_overlay(heatmap: np.ndarray, pil_image: Image.Image) -> str:
    """Colorizes a (small) Grad-CAM activation map and overlays it on the
    original X-ray, returning a base64-encoded JPEG string.
    """
    display_img = resize_keep_aspect(pil_image.convert("RGB"), GRADCAM_MAX_DIM)
    orig_arr = np.array(display_img)
    h, w = orig_arr.shape[:2]

    heatmap_resized = cv2.resize(heatmap, (w, h), interpolation=cv2.INTER_CUBIC)
    heatmap_resized = np.clip(heatmap_resized, 0, 1)
    heatmap_u8 = np.uint8(255 * heatmap_resized)
    colored_bgr = cv2.applyColorMap(heatmap_u8, cv2.COLORMAP_JET)
    colored_rgb = cv2.cvtColor(colored_bgr, cv2.COLOR_BGR2RGB)

    overlay = colored_rgb.astype(np.float32) * 0.40 + orig_arr.astype(np.float32) * 0.60
    overlay = np.clip(overlay, 0, 255).astype(np.uint8)

    buf = BytesIO()
    Image.fromarray(overlay).save(buf, format="JPEG", quality=88)
    return base64.b64encode(buf.getvalue()).decode("ascii")


def describe_gradcam_zone(heatmap: np.ndarray) -> str | None:
    """Coarse, hedged description of where the Grad-CAM heatmap peaks — a
    prompting hint for the findings generator, not a precise localization.
    """
    peak = float(heatmap.max())
    if peak <= 0:
        return None
    mean = float(heatmap.mean())
    if peak < mean * 2.5:
        return "diffuse, without a single dominant focus"

    ys, xs = np.where(heatmap == heatmap.max())
    y, x = int(ys[0]), int(xs[0])
    rows, cols = heatmap.shape
    vert = "upper" if y < rows / 3 else ("lower" if y > rows * 2 / 3 else "mid")

    # On a standard PA/AP chest film the image's left side is the patient's
    # RIGHT side (radiographic convention) — mirrored accordingly here.
    if x < cols / 3:
        return f"right {vert} lung zone"
    if x > cols * 2 / 3:
        return f"left {vert} lung zone"
    return f"central/perihilar {vert} zone"


async def generate_ai_findings(diagnosis, severity, p_type, pathogen, conf_pct, zone_hint, is_uncertain):
    """Asks DeepSeek to phrase the CNN's already-made call as clinical-style
    findings + next-step bullets. Returns (findings, next_steps) or None on
    any failure — callers must fall back to the hardcoded text on None.
    """
    if not DEEPSEEK_API_KEY:
        return None
    try:
        zone_line = f"Grad-CAM attention is concentrated in the {zone_hint}." if zone_hint else ""
        prompt = (
            "You are writing the findings section of an automated chest X-ray triage tool. "
            "A CNN classifier has already made this determination — do not change, second-guess, "
            "or contradict it, only phrase it in short clinical-style bullets:\n"
            f"Diagnosis: {diagnosis}\n"
            f"Pneumonia type: {p_type}\n"
            f"Suspected pathogen: {pathogen}\n"
            f"Severity: {severity}\n"
            f"Model confidence: {conf_pct}%\n"
            f"{zone_line}\n"
            + ("The model flagged this prediction as borderline/uncertain.\n" if is_uncertain else "")
            + "\nWrite 2-4 short radiological finding bullets (e.g. 'Consolidation pattern in the "
              "right lower zone') consistent with this exact diagnosis and severity, plus 1-3 short "
              "recommended next-step bullets appropriate for this severity. "
              'Respond ONLY as JSON: {"findings": ["..."], "next_steps": ["..."]}'
        )
        async with httpx.AsyncClient(timeout=12.0) as client:
            resp = await client.post(
                DEEPSEEK_API_URL,
                headers={"Authorization": f"Bearer {DEEPSEEK_API_KEY}"},
                json={
                    "model": "deepseek-chat",
                    "messages": [{"role": "user", "content": prompt}],
                    "response_format": {"type": "json_object"},
                    "temperature": 0.4,
                    "max_tokens": 300,
                },
            )
        if resp.status_code != 200:
            print(f"[DEEPSEEK ERROR] HTTP {resp.status_code}: {resp.text[:200]}")
            return None

        content = resp.json()["choices"][0]["message"]["content"]
        parsed = json.loads(content)
        findings = [str(f).strip() for f in parsed.get("findings", []) if str(f).strip()]
        next_steps = [str(s).strip() for s in parsed.get("next_steps", []) if str(s).strip()]
        if not findings or not next_steps:
            return None
        return findings, next_steps
    except Exception as e:
        print(f"[DEEPSEEK ERROR] {e}")
        return None


# ── Predict Endpoint ───────────────────────────────────────────────────────────

@app.post("/predict")
async def predict_pneumonia(file: UploadFile = File(...)):

    # Gate 1 — Must be an image MIME type
    if not file.content_type.startswith("image/"):
        raise HTTPException(
            status_code=400,
            detail="Uploaded file must be an image (JPEG or PNG). Non-image files are not accepted."
        )

    try:
        image_data = await file.read()

        # Gate 2 — File must not be corrupt or unreadable
        try:
            pil_image = Image.open(BytesIO(image_data))
            pil_image.verify()                            # raises on corrupt file
            pil_image = Image.open(BytesIO(image_data))  # re-open after verify()
        except Exception:
            raise HTTPException(
                status_code=400,
                detail="Image file is corrupt or cannot be read. Please upload a valid JPEG or PNG chest X-ray."
            )

        # Gate 3 — X-ray content validation (6 pixel-statistics checks)
        is_valid, reason = validate_xray(pil_image)
        if not is_valid:
            print(f"[REJECTED] {file.filename} | {reason}")
            raise HTTPException(status_code=422, detail=reason)

        # Gate 4 — Run the model directly (in-process, no TF Serving hop).
        # A single GradientTape-recorded forward pass yields both the
        # prediction and the conv features needed for Grad-CAM, so the two
        # can never disagree.
        img_batch = preprocess_image(image_data)
        img_tensor = tf.convert_to_tensor(img_batch)

        with tf.GradientTape() as tape:
            conv_output = GRADCAM_BASE(img_tensor, training=False)
            tape.watch(conv_output)
            predictions = GRADCAM_HEAD(conv_output, training=False)
            class_channel = predictions[:, 0]

        raw_prob = float(predictions.numpy()[0][0])
        print(f"[MODEL OUTPUT] file={file.filename} raw_prob={raw_prob:.6f}")

        # Best-effort Grad-CAM — a visualization failure must never break
        # the underlying diagnosis.
        heatmap_b64 = None
        zone_hint = None
        try:
            grads = tape.gradient(class_channel, conv_output)
            pooled_grads = tf.reduce_mean(grads, axis=(0, 1, 2))
            conv_output_0 = conv_output[0]
            heatmap = tf.reduce_sum(conv_output_0 * pooled_grads, axis=-1)
            heatmap = tf.maximum(heatmap, 0) / (tf.reduce_max(heatmap) + 1e-8)
            heatmap_arr = heatmap.numpy()
            heatmap_b64 = render_gradcam_overlay(heatmap_arr, pil_image)
            zone_hint = describe_gradcam_zone(heatmap_arr)
        except Exception as e:
            print(f"[GRADCAM ERROR] {e}")

        # Gate 5 — Uncertainty warning
        # raw_prob too close to 0.5 means the model is genuinely unsure.
        # We still return a result but prepend a clinical warning.
        is_uncertain = abs(raw_prob - 0.5) < UNCERTAINTY_BAND

        # ── Build response ─────────────────────────────────────────────────────
        if raw_prob < THRESHOLD:
            # ==================== NORMAL CASE ====================
            score    = round((1.0 - raw_prob) * 100, 2)
            findings = ["No consolidation or infiltrates detected",
                        "Lung fields appear clear bilaterally"]
            steps    = ["No immediate action required",
                        "Routine follow-up as clinically indicated"]

            llm_result = await generate_ai_findings(
                "Normal", "-", "None", "N/A", score, None, is_uncertain
            )
            if llm_result:
                findings, steps = llm_result

            if is_uncertain:
                findings.insert(0, "WARNING: Model confidence is borderline — manual radiologist review recommended.")
                steps.insert(0,    "Radiologist review required due to low model confidence.")
            return {
                "class":      "NORMAL",
                "score":      score,
                "conf":       round(1.0 - raw_prob, 4),
                "severity":   "-",
                "diagnosis":  "Normal",
                "type":       "None",
                "pathogen":   "N/A",
                "findings":   findings,
                "next_steps": steps,
                "raw_prob":   round(raw_prob, 6),
                "uncertain":  is_uncertain,
                "heatmap_base64": heatmap_b64,
            }
        else:
            # ==================== PNEUMONIA CASE ====================
            score = round(raw_prob * 100, 2)
            if raw_prob < 0.55:
                severity = "Mild"
                p_type   = "Viral"
                pathogen = "Influenza / RSV (suspected)"
            elif raw_prob < 0.80:
                severity = "Moderate"
                p_type   = "Viral"
                pathogen = "Influenza / RSV (suspected)"
            else:
                severity = "Severe"
                p_type   = "Bacterial"
                pathogen = "Streptococcus pneumoniae (suspected)"

            findings = ["Consolidation pattern detected",
                        "Increased opacity in lung fields"]
            steps    = ["Consult attending physician"]

            llm_result = await generate_ai_findings(
                "Pneumonia", severity, p_type, pathogen, score, zone_hint, is_uncertain
            )
            if llm_result:
                findings, steps = llm_result

            if is_uncertain:
                findings.insert(0, "WARNING: Model confidence is borderline — manual radiologist review recommended.")
                steps.insert(0,    "Radiologist review required due to low model confidence.")
            return {
                "class":      "PNEUMONIA",
                "score":      score,
                "conf":       round(raw_prob, 4),
                "severity":   severity,
                "diagnosis":  "Pneumonia",
                "type":       p_type,
                "pathogen":   pathogen,
                "findings":   findings,
                "next_steps": steps,
                "raw_prob":   round(raw_prob, 6),
                "uncertain":  is_uncertain,
                "heatmap_base64": heatmap_b64,
            }

    except HTTPException:
        raise
    except Exception as e:
        print(f"[ERROR] {str(e)}")
        raise HTTPException(500, str(e))


if __name__ == "__main__":
    uvicorn.run(app, host="0.0.0.0", port=8000)