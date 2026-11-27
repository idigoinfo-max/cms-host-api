# Deploy cms-api trên Vibe Host — checklist lỗi Health 403

## Lỗi `Unable to open primary script: /app/index.php (Permission denied)`

**Không phải** API key. PHP-FPM không đọc được file trong `/app`.

### Kiểm tra Volume (hay gặp nhất)

Biến `CMS_HOST_STORAGE=/data/cms-queue` **chỉ đúng khi**:

1. Có **Volume / Ổ đĩa** gắn vào đúng path **`/data/cms-queue`**
2. **Không** mount volume vào `/app` (sẽ đè mã nguồn → Permission denied / mất `index.php`)

### Redeploy

1. Sửa mount (nếu sai) → Save  
2. **Redeploy** từ GitHub `main`  
3. Health `GET /` phải 200; `?action=ping` xem:
   - `features.upload_chunk: true`
   - `storage_ephemeral: false` (nếu mount OK)

### Không cần `client_max_body_size` ngay

CMS local đã chia ZIP bằng `upload_chunk` (mỗi phần &lt; 900KB).
