# [#39] Design v0.2 設計審查（Spec／Code／Security）

你是獨立的唯讀審查者。**全程只讀，不得修改 repo 任何檔案**；只可讀檔、`git log`／`git show`／`rg`。不要執行 PHP、測試或任何網路請求。

## 背景

專案：全家人記帳系統（純 PHP 8.1+、SQLite、cPanel 部署）。先讀 `AGENTS.md` 與 `Agents/`（尤其 `user-permissions.md`、`business-logic.md`）。
本任務 [#39] 是**驗收任務**：開發者部署到 cPanel 後，由 Hermes（AI 代理）用瀏覽器工具在正式主機上逐項實測所有功能並截圖，產出 `Results.md`。不修改產品程式；發現缺陷只記錄、另開任務。Design 作者是 Hermes（Claude），你是與作者不同模型家族的審查者。

## 審查對象

- `docs/[#39]_cpanel-browser-acceptance/Design.md` v0.2（依據同資料夾 `planning.md`，其中「範圍（已確認）」與 Acceptance Criteria 五項是唯一需求來源）
- 允許讀取：`AGENTS.md`、`Agents/`、`docs/[#1]_*/planning.md` 至 `docs/[#38]_*/planning.md`、`docs/PLANNING_INDEX.md`、Design 引用的程式檔（例如 `admin/users.php`、`admin/category_management.php`、`delete_entry.php`、`ai_parse.php`、`functions.php`、`config.php`、`ledgers.php`、`admin/ledgers.php`）與 `tests/`
- 不提供、也不要尋找：`.env`、資料庫、帳密、正式主機網址

## Spec 階段：只審需求覆蓋

1. Design 的 R1–R5 是否逐條對應 planning.md 的五項 AC，且沒有新增 planning 沒有的需求？
2. 「所有功能」= [#1]–[#38] 全部 + 登入、帳本、權限、後台。逐一核對 D／B／F／G 組是否涵蓋每個任務 planning.md 的驗收條件；列出**漏掉的驗收條件**（附任務編號與 planning 行號）。
3. 標為「本機涵蓋」「不適用」「無法驗證」「部分驗證」的項目，理由是否成立（真的無法在正式主機以瀏覽器觀察）？有沒有其實可以在瀏覽器測卻被排除的？
4. 判定值、證據格式、缺陷記錄格式是否足以滿足 AC2、AC5。

## Code 階段：只審可執行性與正確性

5. 每個測試案例的步驟與預期，是否與實際程式行為一致？用程式 `path:line` 核對，例如：系統角色只有 `admin`／`member`、帳本角色授予方式、`delete_entry.php` 刪收據檔、`delete_user` 行為、`ai_parse.php` 檢查順序與 20 次／分鐘限制、閒置逾時 1800 秒、`logout.php` GET／POST、`?msg=` 簽章、各頁權限拒絕方式（403／導向）。
6. 案例之間的順序依賴（例如 F5 預算門檻需要精確金額、F16 需要超過 50 筆資料、F11 封存 B 帳本影響 F22 配對、G2 速率限制會讓同一分鐘內的 G1／G3 失敗）是否會互相干擾？需要排序或另建資料的地方請指出。
7. 以瀏覽器工具可行嗎？例如以 CDP 讀回應標頭與 Cookie 旗標、在頁面內以 `fetch` 連續呼叫 `ai_parse.php` 21 次、以本機瀏覽器取得不同出口 IP、模擬 390px 寬度。

## Security 階段：只審實測本身的風險

8. 資料隔離：會不會因任何案例改到真實家庭帳本或全站資料？特別檢查分類合併（`admin/category_management.php:162` 以名稱更新所有帳本）、新增／停用分類、重設密碼／改角色、匯入 CSV、刪除使用者。Design 的防線（「ZZ39-」前綴、只對 `t39_*` 帳號）是否足夠？
9. 機密：密碼經 `browser_vault` 遮罩輸入、截圖與 `Results.md` 不得含密碼、Cookie 值、CSRF token、`GEMINI_API_KEY`；有沒有案例的證據會不小心帶出這些（例如截下回應標頭、`.env.example`、`error.log`、D4 若 `.env` 真的被下載）？
10. 實測流量本身的風險：Gemini 呼叫次數與費用、速率限制、錯誤密碼登入是否會觸發鎖定、在正式主機上試探 `/.env` 等。
11. 實測管理員帳號與 `audit_log` 殘留是否有需要額外提醒開發者的風險。

## 規則與輸出格式

- 每條發現須有證據：Design.md 行號，加上 planning 或程式 `path:line`；無法核對者標「推測」。
- 嚴重度：阻擋（不修正就無法達成 AC 或會造成資料／機密風險）／重要／次要。給具體修法。
- 輸出三個獨立段落：`## Spec`、`## Code`、`## Security`。每段一個 markdown 表：`# | 嚴重度 | 位置 | 問題 | 證據 | 建議`，編號分別用 SC1…、CC1…、SE1…；表後一行 `結論：通過` 或 `結論：有條件通過` 或 `結論：不通過`。
- 全部用台灣繁體中文。
