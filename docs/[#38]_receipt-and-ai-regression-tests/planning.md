本文件為規劃文件，不完全是實作依據。

# [#38] 收據上傳與 AI 解析 HTTP 回歸測試

## Description

依開發者「繼續把能做的驗收與修改做一做」指示，補齊 `docs/PLANNING_INDEX.md` 盤點的兩項驗收缺口：[#12] 無專用自動化測試，以及 [#14] 目前只有瀏覽器端 stub（測試替身）驗證。新增超文字傳輸協定（HTTP）回歸測試，只驗證 `docs/[#12]_receipt-upload/planning.md`、`docs/[#14]_ai-text-entry/planning.md` 已記載的驗收條件及本次指定的既有程式契約，不新增產品需求。

本任務只新增 `tests/test_receipt_upload.py` 與 `tests/test_ai_parse_api.py` 的設計與後續實作，產品程式修改不屬於本任務。測試須沿用現有 Python 隔離測試夾具（fixture），使用暫存網站、SQLite 資料庫、Session、上傳目錄與空 `GEMINI_API_KEY`，不得連接正式帳號、正式資料或外部 Gemini 服務。

收據測試資料流為：以 multipart/form-data 提交 `receipt` 檔案，經既有登入、帳本權限、跨站請求偽造（CSRF）防護、檔案內容型別（MIME Type）與大小檢查後，核對隔離資料庫的 `entries.receipt_path` 及實體檔案，再透過帳本頁與 `view_receipt.php` 驗證受保護讀取、未授權拒絕及編輯替換。

AI 測試資料流為：對 `ai_parse.php` 送出 JSON 文字與 `X-CSRF-Token`，依既有順序核對登入、CSRF、請求方法、空文字、長度與空 API 金鑰錯誤，並核對所有呼叫均未新增 `entries`。隔離 fixture 的 `GEMINI_API_KEY` 為空，因此不會執行外部 Gemini 呼叫；即時 Gemini 解析結果仍無法驗證。

本設計階段只產出本 Planning 與同目錄 `Design.md`，不修改測試或產品程式。

## User Story

- 身為開發者，我希望以實際 HTTP 請求驗證收據上傳與 AI 解析既有驗收條件，以便持續發現回歸，而不只依賴瀏覽器端測試替身或人工操作。
- 身為開發者，我希望測試只操作隔離資料且不修改產品程式，以便安全辨識既有缺陷並交由後續任務處理。

## To Reproduce

本項目非錯誤（bug）類需求，不適用重現步驟。

## Expected behavior

- `tests/test_receipt_upload.py` 沿用 `tests/test_transfer_pair.py`、`tests/test_inventory_gap_fixes.py` 的隔離 fixture 模式，以及 `tests/apache_smoke.py` 的 multipart 組合方式，覆蓋 R1–R6。
- R1 驗證選填收據欄位、有效 PNG 上傳、亂數檔名、私密檔案與資料庫路徑、帳本縮圖連結、inline 原圖位元組與圖片 Content-Type，以及 download 的 attachment 標頭。
- R2、R3 分別驗證偽裝成 PNG 的文字檔及超過 5MB 檔案被拒絕，顯示既有錯誤訊息，且不新增分錄或收據檔案。
- R4 驗證無 `ledger_access` 的登入使用者取得收據時，依程式契約回應 403，匿名使用者則導向登入頁，兩者都不得取得圖片位元組。
- R5 的私密目錄直接網址封鎖只在 Apache 與 `.htaccess` 生效時具有意義；由既有 `tests/apache_smoke.py` 私密檔案探針及 `.htaccess` 規則承擔，不以 PHP 內建伺服器結果冒充 Apache 驗收。
- R6 依 [#12] Description 的「新增或編輯記錄」範圍，驗證 `edit_entry.php` 更換收據後使用新路徑，受保護讀取回傳新圖片位元組。
- `tests/test_ai_parse_api.py` 覆蓋 P1–P8：匿名導向登入、CSRF 403 JSON、非 POST 405、空文字與 501 字元 400、空 API 金鑰 500 JSON，以及所有已執行呼叫前後 `entries` 筆數不變。
- P8 須依 `ai_parse.php` 實際順序設計；空 API 金鑰檢查若先於速率限制返回，現有 fixture 不得假稱第 21 次呼叫已驗證 429，應明確標示無金鑰時不可測。
- 若測試證實既有產品缺陷，對應測試須在 Design 標為預期失敗，缺陷與重現證據列為待確認的後續任務；不得在本任務修改產品程式或放寬斷言掩蓋缺陷。

## Acceptance Criteria

- [ ] **範圍**：只新增兩個指定 Python HTTP 回歸測試檔；測試內容對應 [#12]、[#14] 原始 Planning 與本次指定契約，不修改產品程式。
- [ ] **R1**：有效 PNG 新增後只有一筆目標分錄，`receipt_path` 指向 fixture 的 `private_data/uploads/`，檔名為 32 個小寫十六進位字元加對應副檔名且不沿用原檔名；實體位元組正確，帳本有該分錄的縮圖連結，inline 回應 200、圖片 Content-Type 與相同位元組，download 回應 attachment。
- [ ] **R2／R3**：非圖片內容即使命名為 `.png`，以及超過 5MB 的檔案，都顯示既有格式／大小錯誤訊息；目標分錄未新增，上傳目錄檔案集合不變。
- [ ] **R4**：無帳本存取列的登入使用者 GET `view_receipt.php` 得到 403，匿名 GET 得到登入頁 302；回應均不包含收據圖片位元組。
- [ ] **R5**：文件明確區分 Apache `.htaccess` 私密目錄防護與 PHP 內建伺服器能力，不把內建伺服器可直接讀取靜態檔的行為判定為產品回歸。
- [ ] **R6**：編輯既有分錄並上傳不同有效圖片後，同一分錄改用新的隨機收據路徑，`view_receipt.php` 回傳新圖片位元組。
- [ ] **P1–P3**：匿名 POST 在 JSON 處理前導向登入；已登入但缺少或提供錯誤 `X-CSRF-Token` 時回應 403 且 `ok=false`；有效 token 的 GET 回應 405。
- [ ] **P4–P6**：空文字回應 400「請輸入要記帳的內容。」；501 字元回應 400；有效文字在空 API 金鑰下回應 500「系統尚未設定 Gemini API 金鑰，請洽管理員。」且 Content-Type 為 application/json。
- [ ] **P7／P8**：P1–P6 所有已執行呼叫後 `entries` 總筆數與呼叫前相同；P8 明確記錄空金鑰時速率限制不可達，不以略過或 500 回應冒充 429 驗證通過。
- [ ] **隔離與缺陷處理**：測試只使用本機暫存資源與空 API 金鑰，不呼叫 live Gemini；發現真缺陷時保留可判定失敗並列後續待確認事項，不在 [#38] 修產品程式。
- [ ] **設計階段交付**：只建立本目錄的 `planning.md` 與 `Design.md`，Design 含 v0.1 版本表、Mermaid、精確修改路徑、測試計畫及空白設計審查表，狀態為「設計待審查」，未預填測試或審查通過結果。

## Additional context

- 原始驗收來源為 `docs/[#12]_receipt-upload/planning.md` 第 19–32 行及 `docs/[#14]_ai-text-entry/planning.md` 第 19–31 行；R6 另依 [#12] Description 第 5 行明確包含編輯記錄。
- `tests/browser_ui.cjs` 的 Gemini 回應為前端 stub，不能取代 `ai_parse.php` 的實際 HTTP 契約測試。
- 即時 Gemini 解析、網路失敗與 Gemini 回傳 JSON 的實際內容，在沒有 API 金鑰且不呼叫外部服務的限制下仍不可驗證。
- 實作前仍須完成獨立第三方 Spec、Code、Security 設計審查。

**待確認**

- 無；R5 與 P8 為本次已指明的環境限制。若後續測試證實產品缺陷，再依實證新增待確認的後續任務，不在本設計階段預測缺陷。

**非本期範圍**

- 不修改任何 PHP、JavaScript、CSS、資料庫 schema、Apache 設定或其他產品程式。
- 不設定真實 Gemini API 金鑰，不呼叫 live Gemini，也不驗證即時 Gemini 解析結果。
- 本設計階段不新增測試程式，不執行實作驗收，不更新 `Agents/`、`docs/PLANNING_INDEX.md` 或其他文件。
