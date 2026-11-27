# Deploy cms-api trên Vibe Host — checklist lỗi Health 403

## Lỗi `Unable to open primary script: /app/index.php (Permission denied)`

**Không phải** API key. Stack Nixpacks mặc định của Vibe đang build PHP với quyền file sai.

### Cách xử lý (đã có trong repo)

Repo dùng **`Dockerfile`** (nginx + php-fpm, listen **:3000**, `client_max_body_size 32m`, chmod/chown `/app`).

1. **Thư mục lưu trữ riêng** = `/data/cms-queue` (đã có là đúng; **không** thêm `/app/...`)
2. Env `CMS_HOST_STORAGE=/data/cms-queue`
3. Bấm **Triển khai lại** — Vibe phải build bằng Dockerfile (không còn Nixpacks PHP cũ)
4. Health `GET /` → 200; `?action=ping` xem:
   - `features.upload_chunk: true`
   - `storage_ephemeral: false` nếu mount OK

### Không cần lo nginx 1MB nữa

Dockerfile đã `client_max_body_size 32m`; CMS local vẫn có `upload_chunk` dự phòng.
