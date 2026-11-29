# Design: [#38] 收據上傳與 AI 解析 HTTP 回歸測試

| 版本 | 狀態 | 建立／更新日期 | 變更摘要 |
| --- | --- | --- | --- |
| v0.1 | 設計待審查 | 2026-11-29 | 依 [#12]、[#14] 原始驗收與現行契約建立 R1–R6、P1–P8 HTTP 回歸測試設計；尚未實作、執行測試或進行設計審查 |
| v0.2 | 設計審查通過 | 2026-11-29 | Hermes（Claude，唯讀審查）完成 Spec、Code、Security 三階段設計審查，皆通過；補充 PHP 上傳上限對 R3 的環境限制 |
| v0.3 | 實作完成，待實作審查 | 2026-11-29 | 新增兩個指定測試檔；收據 5 個測試全通過，AI 執行 2 個測試並略過 P8，無產品缺陷或預期失敗案例 |
| v1.0 | 實作審查通過 | 2026-11-29 | Hermes（Claude，唯讀審查）完成 Spec、Code、Security 三階段實作審查，皆通過；補記突變測試、全量 Python 測試與未驗證限制 |
| v1.1 | 部署文件補充 | 2026-11-29 | README.md 與 docs/FINAL_NOTES.md 補上 fileinfo 與 upload_max_filesize≥5M／post_max_size≥8M 部署前提（依 Reviewer 驗收發現） |

## 範圍與資料流

需求來源為同目錄 [`planning.md`](./planning.md)、開發者於 2026-11-29 提供的 [#38] 指示，以及 [#12] [`planning.md`](../%5B%2312%5D_receipt-upload/planning.md) 與 [#14] [`planning.md`](../%5B%2314%5D_ai-text-entry/planning.md)。本任務只新增測試，不改變產品行為；R6 的編輯替換依 [#12] Description 第 5 行「新增或編輯記錄」納入，其他案例不延伸成新產品驗收。

現況行號以 2026-11-29、commit `1fd9ae8` 的靜態閱讀為準。`docs/PLANNING_INDEX.md:33` 記載 [#12] 無專用自動化測試；`tests/apache_smoke.py:139-160` 雖已涵蓋 Apache 下的有效上傳與讀取，但未形成指定錯誤、IDOR 與替換案例的專用測試。`tests/browser_ui.cjs:61` 以前端 fixture 取代 `./ai_parse.php` 的成功回應，因此不能證明實際 HTTP 端點的登入、CSRF、輸入或空金鑰行為。本設計階段未執行新測試，以下預期不是通過結果。

### 設計方案與測試資料流

採用 Python 標準程式庫與既有 `test_print_and_comments.AccountingTest` fixture，理由是專案已有隔離網站、暫存 SQLite、測試 Session 及本機 PHP 啟動流程，不需新增套件或連接外部服務。新增小型原始位元組請求輔助函式，補足既有 `AccountingTest.request()` 只回傳解碼文字、只送 URL 編碼表單的限制；收據必須比對二進位內容，AI 則必須送 JSON 與自訂標頭。

```mermaid
flowchart LR
    tests["兩個新 Python 測試檔"] --> client["本機 HTTP client\n停用自動 redirect"]
    client -->|"multipart/form-data：receipt"| entry["add_entry.php／edit_entry.php"]
    client -->|"JSON：text＋X-CSRF-Token"| ai["ai_parse.php"]
    entry --> upload["隔離 private_data/uploads"]
    entry --> db["隔離 SQLite：entries"]
    upload --> read["view_receipt.php"]
    db --> read
    db --> ledger["ledger.php 縮圖連結"]
    ai --> key{"GEMINI_API_KEY 為空"}
    key -->|"是：既定錯誤路徑"| json["JSON 錯誤回應\n不呼叫 Gemini"]
    tests --> assert["核對 HTTP 狀態、標頭、位元組、HTML\n以及隔離 SQLite／檔案副作用"]
    read --> assert
    ledger --> assert
    json --> assert
```

AI 案例必須遵守現行檢查順序，尤其不能假設速率限制早於空金鑰檢查：

```mermaid
flowchart TD
    request["ai_parse.php 請求"] --> login["requireLogin()"]
    login -->|"匿名"| redirect["302 ./login.php"]
    login -->|"已登入"| csrf["檢查 X-CSRF-Token"]
    csrf -->|"缺漏或錯誤"| forbidden["403，ok=false"]
    csrf -->|"有效"| method["只接受 POST"]
    method -->|"GET"| not_allowed["405，ok=false"]
    method -->|"POST"| input["檢查空文字與 500 字上限"]
    input -->|"空或過長"| bad_request["400，ok=false"]
    input -->|"有效文字"| api_key{"GEMINI_API_KEY 是否為空"}
    api_key -->|"是"| key_error["500：尚未設定金鑰\n在此 exit"]
    api_key -->|"否"| rate["每使用者每分鐘 20 次速率限制"]
    rate -->|"已達 20 次"| limited["429，ok=false"]
```

### 已核對的現行契約

| 範圍 | 程式證據與現行契約 | 對測試設計的約束 |
| --- | --- | --- |
| 新增收據表單 | `add_entry.php:288-289` 為 multipart POST 與 CSRF 欄位；`add_entry.php:381-383` 定義選填 `receipt` 檔案欄位及 JPEG／PNG／WebP、5MB 提示。 | R1 先 GET 表單確認 `enctype`、`type=file`、`name=receipt`、`accept` 與「選填」，再以相同欄位名送出，不自造 API。 |
| 新增收據寫入 | `add_entry.php:147-160` 呼叫上傳處理，失敗時設定「收據上傳失敗：僅允許 JPEG / PNG / WebP，且檔案大小不得超過 5MB。」；`add_entry.php:162-199` 只有未失敗才 INSERT `entries` 並導向成功頁。 | R1 預期 302 與一筆新分錄；R2、R3 預期 200 表單及上述完整錯誤文字，並核對 entries 與 uploads 均無新增副作用。 |
| 內容型別、大小與檔名 | `functions.php:839-914` 為 `handleReceiptUpload()`；大小在 `functions.php:859-860` 限制 `5 * 1024 * 1024` 位元組，實際內容在 `functions.php:863-885` 以 finfo 判定並映射副檔名，檔名在 `functions.php:893-913` 以 `bin2hex(random_bytes(16))` 產生，回傳 `private_data/uploads/<檔名>`。 | R2 的 `.png` 原檔名不能讓文字內容通過；R3 在記憶體建立超過 5MiB 位元組；R1、R6 以完整正則核對 32 個小寫十六進位字元與 MIME 對應副檔名，而非只檢查副檔名。 |
| 編輯替換 | `edit_entry.php:131-147` 處理可更換收據，成功時改用新路徑；`edit_entry.php:149-194` 更新同一筆分錄並導向成功頁；表單欄位在 `edit_entry.php:359-361`。 | [#12] 原始 Description 明確包含編輯，故 R6 為必要案例；沿用相同 `receipt` multipart 契約，核對同一 entry ID 的路徑改變與新位元組，不新增另一筆分錄。 |
| 帳本縮圖 | `ledger.php:1104-1108` 在有 `receipt_path` 時輸出 `.receipt-thumb`，連結與圖片均使用 `view_receipt.php?id=<entry>&mode=inline`。 | R1 必須從實際帳本 HTML 取出目標分錄連結，HTML unescape 後應為 `./view_receipt.php?id=<id>&mode=inline`，不能只搜尋通用「收據」文字。 |
| 受保護讀取 | `view_receipt.php:9-10` 先要求登入；無效 entry ID 在 `view_receipt.php:17-21` 回 400，模式在 `view_receipt.php:24-28` 限為 inline／download；`view_receipt.php:30-46` 以 entries JOIN ledger_access 查詢，查無列一律在 `view_receipt.php:43-45` 回 403；空收據在 `view_receipt.php:48-51` 回 404，無效路徑在 `view_receipt.php:54-57` 回 403，實體檔不存在在 `view_receipt.php:69-71` 回 404。 | R4 的「無 ledger_access」預期明確為 **403**，不是 404；匿名則在進入查詢前 302。R1／R6 只對已授權使用者預期 200。其餘狀態碼是已核對契約，本任務不另新增未指定的案例。 |
| 圖片回應 | `view_receipt.php:74-91` 重新判定圖片 MIME；`view_receipt.php:112-120` 設定 Content-Type、Content-Disposition 並輸出檔案。 | inline 應為 `image/png` 且位元組完全相同；download 應為 `attachment; filename="receipt-<id>.png"`。不得只核對狀態碼。 |
| multipart 測試方法 | `tests/apache_smoke.py:75-79` 的 `posted_file()` 以隨機 boundary 組合文字欄位與檔案位元組；`tests/apache_smoke.py:139-160` 展示實際上傳、縮圖與下載檢查。 | 新測試沿用此 boundary 組法，在本地輔助函式保留原始 bytes；不透過 URL 編碼模擬檔案。 |
| 私密目錄直接存取 | `private_data/.htaccess:1-9` 對整個私密目錄設定 `Require all denied`；`tests/apache_smoke.py:90-96` 在 Apache fixture 複製規則，`tests/apache_smoke.py:115-124` 對私密路徑提出 403 探針。 | R5 屬 Apache 驗收層；PHP 內建伺服器不套用 `.htaccess`，新測試不把其靜態檔行為當成有效或無效證據，也不宣稱本設計階段已執行直接網址探針。 |
| AI 登入與 CSRF | `ai_parse.php:9-10` 先 `requireLogin()`；`ai_parse.php:12-17` 檢查 `X-CSRF-Token` 並回 403 JSON；JSON Content-Type 標頭到 `ai_parse.php:19` 才設定。 | P1 匿名 POST 應為 302 `./login.php`，不是 CSRF 403。P2 只斷言 403 與 JSON 內容；因標頭設定在 CSRF 之後，不對 P2 額外要求 application/json，避免加入本次未指定的標頭驗收。 |
| AI 方法與輸入 | `ai_parse.php:21-26` 非 POST 回 405；`ai_parse.php:28-34` 讀取 JSON `text`；`ai_parse.php:36-45` 對空文字及超過 500 字分別回 400 與固定錯誤。 | P3 必須附有效 CSRF token 才能到達 405；P4 使用空字串，P5 使用 501 個 Unicode 字元，並以 `json.loads()` 精確比對 `ok=false` 與錯誤文字。 |
| AI 空金鑰與速率限制 | 空金鑰在 `ai_parse.php:48-54` 回 500 並離開；速率限制到 `ai_parse.php:56-85` 才執行，20 次後於 `ai_parse.php:76-79` 回 429。fixture 在 `tests/test_print_and_comments.py:51` 寫入空金鑰，並於 `tests/test_print_and_comments.py:57` 移除外部環境金鑰。 | P6 可到達 500 且保證不進入 Gemini；P8 在相同 fixture **不可測 429**，因空金鑰永遠先返回。P8 應明確略過並記錄原因，不得以連送 21 次 500 冒充速率限制通過。 |
| AI 不直接新增分錄 | `ai_parse.php:81-84` 的 INSERT 目標是 `api_rate_limits`；Gemini 呼叫與解析位於 `ai_parse.php:87-211`，沒有 entries 寫入路徑。 | P7 不能只依賴靜態閱讀，必須在同一測試方法中記錄 P1–P6 前後的 entries 總筆數並要求完全相等；這對應 [#14] AC3「使用者確認並點擊儲存」前不得自動寫入。 |

### 測試隔離與共用輔助設計

- 兩個測試檔均沿用 `tests/test_transfer_pair.py:12-17` 與 `tests/test_inventory_gap_fixes.py:30-41` 的模式：每個測試方法呼叫 `Fixture.setUpClass()`，並以 `self.addCleanup(Fixture.doClassCleanups)` 清理。測試根目錄由 `Fixture.db.parent.parent` 取得，SQLite 只能透過 `Fixture.connect()` 操作。
- 新原始請求輔助函式以 `urllib.request.Request` 指定方法、bytes body、Content-Type 與選用標頭，捕捉 `HTTPError` 作為回應，統一回傳 `(status, headers, body_bytes)`。已登入請求使用 `Fixture.opener`；匿名請求另建無 Cookie 的 opener，並沿用 `f.NoRedirect` 保留 302。
- `test_receipt_upload.py` 的 multipart 輔助函式沿用 `tests/apache_smoke.py:75-79` 的隨機 boundary 與 CRLF 組合。兩組有效且不同的 1×1 PNG bytes 作為 `PNG_A`、`PNG_B`；R3 以 `PNG_A` 加記憶體填充使總長大於 `5 * 1024 * 1024`，不寫入工作樹暫存圖。
- 新增表單欄位固定使用合法 TWD 支出資料：`type=expense`、`currency=TWD`、`exchange_rate=1.0000`、合法日期、`category_preset=__custom__`、自訂類別、案例專用 note 及 `Fixture.csrf`。R1／R4／R6 以 note 反查唯一 entry ID，避免硬編碼自增 ID。
- R2／R3 在請求前後分別快照 `SELECT COUNT(*) FROM entries` 與 uploads 目錄的檔名集合；目錄尚未建立時視為空集合。兩者都必須完全不變，不能只用「沒有成功 redirect」推定無副作用。
- R4 先由目前使用者完成有效上傳，再在隔離資料庫移除該使用者對帳本 1 的 `ledger_access` 列；同一登入 Session 因此成為「已登入但無此帳本存取列」的案例。匿名案例使用全新 opener，並以 `urljoin()` 驗證 Location 解析到 fixture 根目錄登入頁。
- `test_ai_parse_api.py` 將 P1–P7 放在同一測試方法、以 subTest 區分情境，避免依賴 unittest 方法名排序或跨方法共享筆數快照。P8 使用明確的 `unittest.skip` 理由呈現環境限制，不執行外部呼叫。

### 身分驗證、權限與傳輸

- 測試沿用既有 Session 登入與 CSRF，不建立繞過登入的產品旗標。只有匿名 client 不含 Session；其餘請求使用 fixture 登入後的 Cookie 與 token。
- 收據讀取權限仍以 `ledger_access` 為唯一帳本授權依據；站台 admin 沒有存取列時同樣應為 403。R4 只改隔離資料庫的存取列，不改權限程式。
- 正式環境的 HTTPS、Secure Cookie 與同源政策不變。既有 fixture 僅在暫存複製的 `config.php` 將 Cookie Secure 設定調整給 `127.0.0.1` HTTP 使用；測試不得連向非本機位址。
- `.env` 只在暫存網站建立且 `GEMINI_API_KEY` 為空，不讀取正式金鑰。P6 在 `ai_parse.php:53` 離開，故沒有 Gemini 網路副作用；P8 不為了到達速率限制而填入真實金鑰。
- 本任務不新增效能、併發、資料保留或可用性門檻；測試 timeout 僅屬測試工具的防呆，不是產品服務等級承諾。

## 修改路徑

下表為設計審查通過後的完整實作範圍；本設計階段不執行這些修改。

| 精確檔案 | 預定修改 |
| --- | --- |
| `tests/test_receipt_upload.py` | 新增隔離 HTTP 回歸測試與本地 bytes／multipart 輔助函式，實作 R1、R2、R3、R4、R6；R5 只保留 Apache／`.htaccess` 環境說明，不在 PHP 內建伺服器建立誤導性斷言。不得修改產品或共用 fixture。 |
| `tests/test_ai_parse_api.py` | 新增隔離 JSON HTTP 回歸測試與本地 bytes 請求輔助函式；以單一順序案例實作 P1–P7，P8 以 `unittest.skip` 明確記錄空金鑰時不可到達速率限制。不得設定真實金鑰或呼叫 Gemini。 |

不修改 `add_entry.php`、`edit_entry.php`、`functions.php`、`view_receipt.php`、`ai_parse.php`、`tests/apache_smoke.py`、`tests/test_print_and_comments.py`、`.htaccess`、`Agents/` 或 `docs/PLANNING_INDEX.md`。

## 非本期範圍（Out of Scope）

- 不修改產品程式、資料庫 schema、正式資料、部署設定或其他既有測試，也不新增 Composer、Node 或 Python 套件。
- 不執行 live Gemini 呼叫，不驗證真實 Gemini 的結構化解析、網路失敗、Markdown 清理或實際回傳欄位；這些在空金鑰限制下仍不可驗證。
- 不把 P8 的 429 列為已驗證，也不為此加入外部 Gemini 測試替身或非空金鑰流程。
- 若測試發現缺陷，不在 [#38] 修復；只保留預期失敗、證據與待確認的後續任務。
- 本設計階段不建立上述兩個測試檔、不執行實作測試，也不更新索引或專案知識文件。

## 驗收與測試計畫

下表為實作階段的精確斷言計畫，不是已完成的測試結果。

審查者註記：「本機 PHP 與官方 Apache 映像預設 upload_max_filesize=2M、post_max_size=8M；R3 的拒絕在預設設定下由 PHP 上傳上限（UPLOAD_ERR_INI_SIZE）觸發，應用程式 5MiB 分支未被單獨驗證。2–5MB 合法圖片是否可上傳取決於部署 php 設定（見 [#12] Design 第 115 行）。」

| 案例 | 前置條件與操作 | 可判定預期結果與精確斷言 | 驗證方法／限制 |
| --- | --- | --- | --- |
| R1：有效 PNG 與受保護讀取 | GET `add_entry.php?ledger_id=1` 後，以 `original-r1.png`、`image/png`、`PNG_A` 及合法欄位 multipart POST；以案例 note 查 entry ID 與 `receipt_path`，再 GET 帳本月頁、inline 與 `mode=download`。 | GET 表單 200，form 為 multipart，檔案 input 的 `name=receipt`、`type=file`、accept 為三種既有圖片 MIME，對應 label 含「選填」。POST 302 且 Location 含 `success=1`；目標 note 恰有一列。路徑完整匹配 `private_data/uploads/[0-9a-f]{32}\.png`，不含 `original-r1.png`，fixture 實體檔存在且 bytes 等於 `PNG_A`。帳本頁 200，目標 `.receipt-thumb` 的 unescape href 等於 `./view_receipt.php?id=<id>&mode=inline`。inline 為 200、Content-Type `image/png`、Content-Disposition `inline; filename="receipt-<id>.png"`、bytes 等於 `PNG_A`；download 為 200、Content-Disposition `attachment; filename="receipt-<id>.png"`。 | `test_receipt_upload.py` 同時核對 HTTP、SQLite 與實體檔，對應 [#12] AC1–AC3 與 SEC-02。 |
| R2：偽裝 PNG 的非圖片 | 記錄 entries 筆數與 uploads 檔名集合；將純文字 bytes 以 `fake.png`、`image/png` 上傳，其他分錄欄位合法。 | 回應 200，HTML 含完整訊息「收據上傳失敗：僅允許 JPEG / PNG / WebP，且檔案大小不得超過 5MB。」；不含成功 redirect。entries 筆數與 uploads 檔名集合均與請求前完全相同，案例 note 查無資料。 | finfo 依實際內容拒絕，不能信任副檔名或 multipart Content-Type；對應 [#12] AC2、AC4。 |
| R3：超過 5MB | 以 `PNG_A` 加記憶體填充產生總長大於 `5 * 1024 * 1024` 的 bytes，以 `too-large.png` 上傳；前後快照方式同 R2。 | 回應 200 且顯示與 R2 相同的完整格式／大小錯誤；entries 筆數、uploads 檔名集合完全不變，案例 note 查無資料。 | 不在工作樹建立大型圖檔；本項判定外部拒絕結果，不把 PHP 自身上傳限額與應用程式 5MiB 分支分別列為新驗收。對應 [#12] SEC-02 與 AC4。 |
| R4：IDOR 與匿名存取 | 先上傳 `PNG_A` 並取得 entry ID；移除目前使用者在帳本 1 的 `ledger_access` 後 GET inline。另以無 Cookie client 對相同網址 GET。 | 無存取列的已登入請求為 **403**，body 為「無權存取此收據。」且不等於、也不包含 `PNG_A`。匿名請求為 302，raw Location 為 `./login.php`，`urljoin()` 解析為 fixture `/login.php`；回應不含圖片 bytes。追蹤目標的匿名 GET 為 200 登入表單。 | 403 依 `view_receipt.php:43-45`，不採用 403／404 二選一的模糊斷言；對應 [#12] AC3 未授權者不得存取。 |
| R5：私密目錄直接網址 | Apache 部署對 `private_data/uploads/<實際檔名>` 提出直接 GET；PHP 內建伺服器不執行此斷言。 | Apache 應依 `private_data/.htaccess` 回 403，不能回傳圖片 bytes。既有 `tests/apache_smoke.py` 的私密路徑探針與 `.htaccess` 規則承擔此部署層檢查；本任務不新增內建伺服器結果，也不預填本次 Apache 已通過。 | 對應 [#12] SEC-02 第 1 項。R5 是環境歸屬說明，不修改 `tests/apache_smoke.py`。 |
| R6：編輯替換收據 | 先以 `PNG_A` 新增一筆，保存 entry ID、舊路徑與 entries 筆數；再以不同有效 `PNG_B` multipart POST 相同 entry 的 `edit_entry.php?ledger_id=1&id=<id>`，最後 GET inline。 | 編輯 POST 302 且 Location 含 `success=1`；entries 筆數不變，同一 entry ID 的新路徑完整匹配 `private_data/uploads/[0-9a-f]{32}\.png` 且不等於舊路徑，新實體檔 bytes 等於 `PNG_B`。inline 為 200、`image/png` 且回應 bytes 等於 `PNG_B`，不是 `PNG_A`。 | [#12] Description 第 5 行明確包含「新增或編輯記錄」，故納入；對應同一筆記錄可更換收據，不另造新增分錄。 |
| P1：匿名 AI POST | 無 Cookie client 對 `ai_parse.php` POST 合法 JSON `{"text":"今天中午吃麵 120 元"}`。 | 回應 302，raw Location 為 `./login.php`，不是 403／400 JSON；body 不得是 `ok=true` 的 JSON，entries 快照不因本請求改變。 | 證明 `requireLogin()` 在 CSRF 與 JSON 處理之前執行。 |
| P2：缺漏／錯誤 CSRF | 已登入 client 分別以無 `X-CSRF-Token`、固定錯誤 token 送出相同有效 JSON。 | 兩個 subTest 都為 403；`json.loads(body)` 精確等於 `{"ok": false, "error": "CSRF 驗證失敗，請重新操作。"}`。 | 不額外斷言 P2 的 Content-Type，因 `ai_parse.php:19` 尚未執行；本次指定的是 403 JSON 內容。 |
| P3：GET 方法拒絕 | 已登入 client 以有效 `X-CSRF-Token` 發出 GET。 | 回應 405，Content-Type 為 `application/json`、charset `utf-8`；JSON 精確為 `{"ok": false, "error": "僅接受 POST 請求。"}`。 | 有效 token 是必要前置，避免在 CSRF 階段提前結束。 |
| P4：空文字 | 已登入、有效 token，POST JSON `{"text":""}`。 | 回應 400，JSON 精確為 `{"ok": false, "error": "請輸入要記帳的內容。"}`。 | 對應既有友善錯誤處理，不新增其他空白字元案例。 |
| P5：501 字元 | 已登入、有效 token，POST JSON，text 為 501 個「帳」字。 | 回應 400，JSON 精確為 `{"ok": false, "error": "內容過長，請縮短至 500 字以內。"}`。 | 以 Unicode 字元數驗證 `mb_strlen()` 的 500 字上限，不以 UTF-8 bytes 長度代替。 |
| P6：有效文字但無 API 金鑰 | fixture `.env` 保持 `GEMINI_API_KEY=`，已登入、有效 token，POST 非空且不超過 500 字的 JSON。 | 回應 500；Content-Type 為 `application/json`、charset `utf-8`；JSON 精確為 `{"ok": false, "error": "系統尚未設定 Gemini API 金鑰，請洽管理員。"}`。沒有 live Gemini 呼叫。 | 對應 [#14] AC4 的 API Key 未設定錯誤提示；不驗證真實 Gemini 成功解析。 |
| P7：不得直接新增分錄 | 在 P1 前記錄 `SELECT COUNT(*) FROM entries`，依序完成 P1–P6 全部請求後再次查詢。 | 後值與前值完全相等；不得只檢查某一個預設 entry 或只依賴 `ai_parse.php` 沒有 INSERT 字串。 | 與 P1–P6 同一測試方法執行，對應 [#14] AC3「使用者確認並點擊儲存」前不得自動寫入。 |
| P8：每分鐘第 21 次呼叫 | 在現有 fixture，空金鑰檢查於 `ai_parse.php:49-54` 先返回，速率限制於 `ai_parse.php:56-85` 尚未執行。 | **不可在無金鑰且不呼叫外部服務的條件下驗證 429。** 測試以 `unittest.skip` 顯示此前提與行號，不發出 21 次請求、不產生通過紀錄。只有在未來另有可安全到達速率限制的測試條件時，才可驗證第 21 次為 429 且錯誤為「呼叫過於頻繁，請稍後再試。」。 | 這是環境限制，不是產品缺陷，也不是速率限制已驗收；live Gemini 與非空金鑰流程均超出本期。 |

### 執行方式與缺陷處理

設計審查通過並完成兩個測試檔後，才在專案根目錄以實際 PHP 8.1+ 執行：

```bash
cd tests
export PHP_BIN=/path/to/php
python test_receipt_upload.py
python test_ai_parse_api.py
```

執行紀錄應保存各測試檔的測試數、略過數、結果與環境限制；P8 的 skip 不得計為 429 驗證通過，R5 也不得在沒有 Apache 實測時填寫通過。正式金鑰、正式資料庫與外部網路均不得用於補足這兩項限制。

本設計階段未執行測試，**目前沒有已確認應預期失敗的案例**。實作後若可重現結果證明既有產品缺陷，須先在本文件將對應案例標為「預期失敗」，記錄實際狀態、回應、資料副作用與程式行號，並在下方列為待確認後續任務；不得修改斷言迎合缺陷，也不得於 [#38] 修產品程式。

**待確認缺陷／後續任務**

- 無；最終實測未發現產品缺陷，未使用 `unittest.expectedFailure`，亦未修改任何產品程式。

## 設計審查

Hermes（Claude）於 2026-11-29 對 v0.1 完成獨立第三方唯讀審查，範圍為 Planning、Design、引用之原始驗收與現行 PHP／測試程式；三階段皆通過，未要求修正。

| 階段 | 審查者／方法與範圍 | 發現與修正 | 結論 |
| --- | --- | --- | --- |
| Spec | Hermes（Claude，唯讀審查）；並排核對 [#12]、[#14] 原始 Planning 與 v0.1 案例 | R1–R6／P1–P8 皆對應既有驗收；R6 依 [#12] Description「新增或編輯」納入，無新增產品需求 | 通過 |
| Code | Hermes（Claude，唯讀審查）；核對現行 PHP 與既有 fixture／測試輔助模式 | 行號、狀態碼 403、Content-Disposition 格式、ai_parse 檢查順序已對照原始碼，設計可實作 | 通過 |
| Security | Hermes（Claude，唯讀審查）；核對隔離資料、金鑰、外部副作用與權限邊界 | 僅使用隔離 fixture 與空金鑰，無外部呼叫，不放寬權限；R5、P8 環境限制已明列 | 通過 |

## 實作紀錄

實作日期為 2026-11-29，僅新增 `tests/test_receipt_upload.py` 與 `tests/test_ai_parse_api.py`，並更新本文件。未修改產品程式、共用 fixture、`tests/apache_smoke.py`、`.htaccess` 或其他既有測試。

- 收據測試以五個測試方法涵蓋 R1、R2、R3、R4、R6；R5 只有 Apache／`.htaccess` 環境歸屬註解，沒有新增內建伺服器斷言。
- AI 測試以單一順序測試方法及 subTest 執行 P1–P7，P2 分為缺漏與錯誤 token 兩個 subTest；P8 使用 `unittest.skip`，理由明確記載空金鑰會先回 500，不可冒充 429 驗證。
- 兩個測試檔均沿用 `AccountingTest` 的暫存網站、SQLite、Session 與空 `GEMINI_API_KEY`，只連接 `127.0.0.1`，沒有外部 Gemini 呼叫或正式資料存取。
- 指定 PHP 8.4.27 的主機 `php.ini` 未載入 `fileinfo`，首次有效圖片案例因此回到既有上傳錯誤表單。以 `php -d extension=fileinfo` 確認該安裝內建擴充可用且測試 PNG 判定為 `image/png` 後，收據測試僅在暫存伺服器啟動期間以臨時 `PHP_INI_SCAN_DIR` 載入 `extension=fileinfo`，結束啟動即還原環境變數；未修改主機 `php.ini`。這是應用程式必要擴充的測試環境設定，不是產品缺陷，未改變任何斷言。

執行環境為 Windows、Python 標準程式庫、`C:/Users/jake4/php84/php.exe`（PHP 8.4.27）。依開發者指定命令執行：

```bash
mkdir -p C:/Users/jake4/AppData/Local/hermes/cache/scratch/ca_tmp && cd tests && export PHP_BIN=C:/Users/jake4/php84/php.exe HERMES_TEST_TMP=C:/Users/jake4/AppData/Local/hermes/cache/scratch/ca_tmp PYTHONDONTWRITEBYTECODE=1 && python test_receipt_upload.py -v && python test_ai_parse_api.py -v
```

| 測試檔 | 實際結果 | 案例與限制 |
| --- | --- | --- |
| `tests/test_receipt_upload.py -v` | `Ran 5 tests in 9.256s`；`OK`；5 通過、0 失敗、0 略過 | R1、R2、R3、R4、R6 皆通過。R5 未執行 Apache 探針，不列通過；R3 僅驗證外部拒絕結果，未單獨驗證應用程式 5MiB 分支。 |
| `tests/test_ai_parse_api.py -v` | `Ran 2 tests in 1.867s`；`OK (skipped=1)`；1 通過、1 略過 | P1–P7 在同一測試方法內全部通過，entries 總筆數不變；P8 因空金鑰下速率限制不可達而略過，未驗證 429。 |

合計執行 7 個 unittest 測試方法，6 通過、1 略過、0 失敗；P1–P7 的 subTest 不改變 unittest 方法計數。

## 實作審查

Hermes（Claude）於 2026-11-29 對實際差異、兩個測試檔及驗證證據完成獨立第三方唯讀審查，三階段皆通過。

| 階段 | 審查者／方法與範圍 | 發現 | 結論 |
| --- | --- | --- | --- |
| Spec | Hermes（Claude，唯讀審查）；比對 Planning、Design、實際測試與執行結果 | R1–R4、R6、P1–P7 依設計實作；R5 僅保留環境歸屬說明，P8 以 skip 記錄限制，均未冒充通過 | 通過 |
| Code | Hermes（Claude，唯讀審查）；核對實際差異、測試斷言與上下游路徑 | 只新增 `tests/test_receipt_upload.py` 與 `tests/test_ai_parse_api.py` 兩個測試檔，未修改產品程式與共用 fixture | 通過 |
| Security | Hermes（Claude，唯讀審查）；核對隔離資料、金鑰、外部副作用與權限邊界 | 僅使用隔離 fixture 與空金鑰，無外部呼叫 | 通過 |

### 驗證證據

- **修正前基準**：本任務為測試專用任務，無修正前基準。
- **突變測試**：Hermes 以突變測試驗證斷言有效，所有變異僅套用於拋棄式副本，未修改工作樹產品程式：
  - 移除 `view_receipt.php` 權限檢查 → R4 失敗。
  - 改為僅憑副檔名接受上傳 → R2 失敗。
  - 略過 `ai_parse.php` 的 CSRF 檢查 → P2 失敗。
  - 令 `ai_parse.php` 自動寫入 `entries` → P7 失敗。
- **實跑結果**：
  - `tests/test_receipt_upload.py`：5 通過。
  - `tests/test_ai_parse_api.py`：1 通過、1 略過（P8）。
  - 全部 37 個 Python 測試檔通過。
- **未驗證**：live Gemini、429 速率限制、Apache 下 2–5MB 合法圖片；合法圖片能否上傳取決於部署的 `upload_max_filesize`。
