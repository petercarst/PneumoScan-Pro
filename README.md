# PneumoScan Pro — Project Context

## What This Is
A chest X-ray pneumonia detection web app. PHP backend + Python/FastAPI ML inference + MySQL database. XAMPP local dev environment.

## Stack
- **Frontend**: `index.html` — single-page app, vanilla JS, dark navy/teal theme
- **Backend**: PHP 8+ with PDO (MySQL), served via XAMPP at `localhost/pneumoniaProject`
- **ML API**: Python FastAPI at `http://127.0.0.1:8000/predict` — loads `pneumonia_model.keras` directly at startup, calls the model in-process (no TF Serving dependency)
- **Database**: MySQL 8, database name `pneumoscan_db`, user `root`, no password
- **Model**: DenseNet121 (transfer learning), binary NORMAL/PNEUMONIA, 224x224 RGB input
  - Head: GAP -> Dense(128) -> Dropout(0.2) -> Dense(1, sigmoid)
  - Preprocessing: `tf.keras.applications.densenet.preprocess_input`
  - Saves to: `models/pneumonia/pneumonia_model.keras` + `models/pneumonia/1/` (unused TF Serving SavedModel export, kept for reference)
  - Threshold: `THRESHOLD=0.35` in `api/tf_api.py` — update after each retrain from notebook output
- **Explainability**: Grad-CAM heatmap generated every prediction via a two-stage model split (DenseNet121 feature extractor + reconstructed classifier head, called in sequence inside one `tf.GradientTape` — splicing a nested submodel's output directly into a new graph is unreliable under Keras 3). Overlaid on the original X-ray, saved next to it in `uploads/scans/`, path stored in `ai_results.heatmap_path`.
- **AI-written findings** (optional): if `api/.env` has a `DEEPSEEK_API_KEY`, the "X-RAY ANALYSIS" findings/next-steps text is generated per-case by DeepSeek from the CNN's own output (diagnosis/severity/confidence/Grad-CAM zone) instead of two hardcoded strings. DeepSeek is text-only and never sees the image — it phrases the CNN's existing call, it doesn't re-diagnose. Falls back to the original hardcoded text if no key is set or the call fails.

## Key Files
| File | Purpose |
|------|---------|
| `config.php` | DB credentials, AI endpoint, `runAI()`, `auth()`, `perms()`, `can()`, `need()`, `audit()`, fallback sim |
| `schema.sql` | Full DB schema — 14 tables, 6 views, RBAC seed data |
| `api/tf_api.py` | FastAPI service — loads Keras model at startup, direct inference + Grad-CAM + optional DeepSeek findings |
| `api/.env` | Local secrets (`DEEPSEEK_API_KEY`) — gitignored, never commit |
| `api/auth.php` | Login: auto-creates demo users, stores sessions in `user_sessions`, returns JWT-like token |
| `api/patients.php` | Patient CRUD (GET/POST/PUT/DELETE) |
| `api/scans.php` | X-ray upload, saves file, calls `runAI()`, inserts `ai_results` record |
| `api/results.php` | AI result GET/PATCH (review/override) |
| `api/treatments.php` | Treatment CRUD (GET/POST/PATCH) |
| `api/referrals.php` | Referral CRUD (GET/POST/PATCH) |
| `api/reports.php` | Report CRUD (GET/POST/DELETE) — no PDF generation yet |
| `api/analytics.php` | Aggregated stats: totals, monthly trend, severity dist, pathogens |
| `api/audit_log.php` | Read-only audit trail (admin only) |
| `pneumonia.ipynb` | Model training notebook (DenseNet121, 30 epochs) |
| `models/pneumonia/` | Keras model artifacts |
| `dataset/` | Training data — 6800 train / 1700 val / 30 test chest X-rays |

## RBAC
Four roles: `admin`, `radiologist`, `doctor`, `nurse`. 31 permissions across modules (patients, scans, results, reports, referrals, treatments, users, analytics, system). Every PHP API endpoint calls `can()` before acting. User-level permission overrides with expiration are supported.

## PHP API Pattern
Every PHP file in `api/` follows this pattern:
1. Include `../config.php` for DB + session
2. Check `can($pdo, $userId, 'permission.name')` — return 403 if denied
3. Route on `$_SERVER['REQUEST_METHOD']`
4. Return JSON, HTTP status codes for errors

## AI Integration Flow
```
index.html → api/scans.php (PHP cURL) → api/tf_api.py :8000 → Keras model (direct, in-process)
```
- `config.php` `runAI($imagePath, $scanUid)` posts multipart image to FastAPI
- FastAPI validates it's plausibly a chest X-ray (`validate_xray()`, 6 pixel-statistics checks — tuned against this repo's own `dataset/` to avoid false-rejecting real severe-consolidation cases), then runs one `GradientTape`-recorded forward pass that yields both the prediction and the Grad-CAM heatmap
- Preprocessing: resize 224×224, `densenet.preprocess_input`
- Returns `{class, score, conf, severity, diagnosis, type, pathogen, findings, next_steps, raw_prob, uncertain, heatmap_base64}`
- `runAI()` decodes `heatmap_base64`, saves it as `<scan_uid>_heatmap.jpg` next to the original scan, returns `heatmap_path`
- If FastAPI is down, `config.php` has a simulation fallback (no heatmap, `heatmap_path` is null)

## Local Dev Setup
- XAMPP: Apache + MySQL running, project at `c:\xampp\htdocs\pneumoniaProject`
- Import `schema.sql` into MySQL before first run
- Start ML API: `cd api && uvicorn tf_api:app --host 0.0.0.0 --port 8000`
- No TF Serving required — FastAPI loads the Keras model directly
- Optional: create `api/.env` with `DEEPSEEK_API_KEY=...` for AI-written findings text (feature works without it)
- Uploads go to `/uploads/scans/` (max 50 MB)
- Session timeout: 8 hours

## Database Views (analytics)
`severity_summary`, `monthly_cases`, `pathogen_frequency`, `patient_scan_summary` — used by `api/analytics.php`

## Do Not
- Do not change IMAGE_SIZE from 224 without retraining the model
- Do not add `training=True` when calling the model in `tf_api.py` — BatchNormalization must use running statistics, not batch statistics
- Do not add password to DB config without updating `schema.sql` seed and all `config.php` references
