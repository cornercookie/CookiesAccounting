# Design: [#39] 部署到 cPanel 後以瀏覽器實測所有功能

| 版本 | 狀態 | 建立／更新日期 | 變更摘要 |
| --- | --- | --- | --- |
| v0.1 | 設計待審查 | 2026-11-29 | Hermes（Claude）依 [`planning.md`](./planning.md) 已確認的五項範圍，建立正式主機實測流程、測試帳號與資料隔離規則、[#1]–[#38] 測試案例清單、證據與清理方式；設計待確認事項 Q1–Q3 尚未定案 |
| v0.2 | 設計待審查 | 2026-11-29 | 開發者確認 Q1–Q3：測後由開發者自行清理；開發者建立一個實測專用管理員帳號，其餘測試帳號由 Hermes 建立（密碼經 `browser_vault` 遮罩輸入）；設計審查交 Codex CLI 唯讀執行。修正系統角色名稱為 `member`、分類合併前的確認方式 |

## 範圍與資料流

需求來源為同目錄 [`planning.md`](./planning.md)（Description「範圍（已確認）」與 Acceptance Criteria 五項）。本任務是驗收任務，不修改產品程式；「實作」即依本文件在正式主機上執行實測並產出 `Results.md`。實測發現的缺陷只記錄，不在本任務修正，修正另開新任務編號。

| 需求 | Planning 原文對應 | 本設計落點 |
| --- | --- | --- |
| R1 | AC1：已部署、`.env` 已設 `GEMINI_API_KEY`、可由瀏覽器開啟 | 階段 0 前置條件、D 組部署檢查 |
| R2 | AC2：Hermes 以瀏覽器工具實測 [#1]–[#38] 與基本功能，每項記錄結果與截圖 | 階段 2 測試案例清單、證據格式 |
| R3 | AC3：只用測試帳號與測試帳本，不改真實家庭帳本，測後清除 | 測試帳號與資料隔離、全站副作用管制、階段 4 測試資料清單（清除由開發者執行，見 Q1） |
| R4 | AC4：Gemini 實測解析與 429 | G 組 |
| R5 | AC5：問題逐項記錄並附重現步驟 | 缺陷記錄格式 |

```mermaid
flowchart TD
    p0["階段 0 前置：開發者部署、設定 .env、建立實測管理員並存入 browser_vault、提供網址"] --> p1["階段 1 唯讀部署檢查：HTTPS、標頭、Cookie、私密路徑、已移除檔案"]
    p1 --> gate{"D 組有阻擋級失敗？"}
    gate -->|"是（例如 .env 可被下載）"| stop["停止實測，回報開發者"]
    gate -->|"否"| p2a["階段 2a Hermes 以實測管理員建立 t39 測試帳號，t39_owner 建立測試帳本並授權"]
    p2a --> p2b["階段 2b 依角色逐項實測 B、F、G 組並截圖"]
    p2b --> idle["平行：閒置 31 分鐘逾時案例"]
    p2b --> p3["階段 3 寫 Results.md：逐項通過／失敗／不適用與證據"]
    idle --> p3
    p3 --> p4["階段 4 交付測試資料清單，由開發者自行清理"]
    p4 --> done["回報開發者，失敗項另開任務"]
```

## 測試環境與操作方式

- **瀏覽器**：Hermes 的 `browser_exec`。每個角色使用獨立的具名 Session（`t39-admin`、`t39-owner`、`t39-member`、`t39-viewer`、`t39-outsider`），互不共用 Cookie，以便同時觀察多角色與 Session 失效。[#4] 新 IP 案例另用 `local=true` 的本機瀏覽器（出口 IP 與雲端瀏覽器不同）。
- **手機版面**：以 390×844 視窗重測 F17 行事曆與新增記錄頁的觸控目標（≥44px）。
- **標頭與 Cookie**：在瀏覽器內以 CDP `Network` 事件或 `fetch()` 讀回應標頭；Cookie 旗標以 `Network.getCookies` 讀取，不在畫面或報告列出 Cookie 值。
- **帳密**：一律經 `browser_vault` 處理，不在對話、提示檔、截圖或 `Results.md` 出現密碼。
  - 實測管理員：開發者建立後，於 Hermes 首次登入時以 `browser_vault save_login` 的遮罩提示輸入並儲存，之後以 `fill` 登入。
  - `t39_*` 帳號：Hermes 以實測管理員開啟 `admin/users.php` 新增使用者表單，填入帳號名稱與角色；密碼欄由 `browser_vault save_login`（標籤為帳號名稱）讓開發者在遮罩提示輸入，儲存並填入後由 Hermes 送出。密碼須符合 `validatePasswordStrength()`（[#6] FIND-018）。
  - B3 改密碼案例的新密碼同樣以 `save_login` 遮罩輸入。

## 測試帳號與資料隔離

| 測試身分 | 系統角色 | 測試帳本 A 角色 | 測試帳本 B 角色 | 用途 |
| --- | --- | --- | --- | --- |
| 實測管理員（開發者建立，帳號名稱由開發者提供） | admin | 不加入 | 不加入 | 後台頁、建立 `t39_*` 帳號、重設密碼、改角色 |
| `t39_owner` | member | owner | owner | 帳本設定、預算、類別預算、重複記錄、轉帳配對 |
| `t39_member` | member | member | — | member 權限邊界、FIND-013 Session 失效 |
| `t39_viewer` | member | viewer | — | 唯讀邊界 |
| `t39_outsider` | member | — | — | IDOR：無任何 `ledger_access` |

- 系統角色只有 `admin` 與 `member`（`admin/users.php:44`）；owner／member／viewer 是帳本層級角色，由 `t39_owner` 建立帳本後經後台 `admin/ledgers.php` `add_access` 授予。
- 測試帳本命名為「[#39]測試帳本A」「[#39]測試帳本B」，由 `t39_owner` 以 `ledgers.php` 自行建立。
- 測試分類一律以「ZZ39-」開頭（例如「ZZ39-測試餐」「ZZ39-合併來源」）。
- 搜尋、報表、匯出只對測試帳本操作；`t39_*` 帳號沒有真實帳本權限，因此畫面與匯出只會出現測試資料。

### 全站副作用管制

以下動作會影響測試帳本以外的資料，實測時一律遵守限制：

| 動作 | 影響 | 限制 |
| --- | --- | --- |
| 分類合併（`admin/category_management.php` `merge_category`） | 以名稱對 **所有帳本** 的 `entries.category` 執行 `UPDATE`（`admin/category_management.php:162`） | 來源與目標都只用本次新增的「ZZ39-」分類；合併前先在分類管理頁確認沒有任何既有分類與來源、目標同名。搜尋受 `ledger_access` 限制，管理員與測試帳號都看不到真實帳本，無法逐筆確認真實記錄，因此以前綴不可能與真實分類重名作為防線 |
| 新增／停用分類 | `categories` 為全站共用 | 只新增「ZZ39-」分類，測後停用 |
| 重設密碼、改角色、刪除使用者 | 影響目標帳號 | 只對 `t39_*` 帳號 |
| 登入、搜尋、列印、匯出 | 寫入 `audit_log`，`audit_log` 只增不刪 | 接受為殘留，報告中說明 |
| Gemini 呼叫 | 消耗 API 配額與費用 | G 組約 22 次呼叫（2 次解析＋20 次填滿速率限制，第 21 次預期 429） |
| 速率限制 | `api_rate_limits` 以使用者為鍵，只影響 `t39_owner` 一分鐘 | 無 |

## 測試案例清單

判定值：`通過`、`失敗`、`不適用`（須寫原因）、`無法驗證`（須寫限制）。每個案例都要附截圖或擷取的回應內容。標示「本機涵蓋」者表示該驗收條件是程式或資料庫層，瀏覽器無法觀察，改引用既有自動化測試名稱，不在正式主機重做。

### D：部署檢查（唯讀，階段 1）

| ID | 對應 | 步驟 | 預期 |
| --- | --- | --- | --- |
| D1 | R1 | 以 `https://` 開啟登入頁；另以 `http://` 開啟 | HTTPS 200；HTTP 導向 HTTPS 或無法使用（記錄實際行為） |
| D2 | [#6] FIND-010 | 登入後讀 Session Cookie 旗標 | `Secure`、`HttpOnly` |
| D3 | [#6] FIND-011／012／015 | 讀任一 HTML 頁回應標頭 | 含 `Content-Security-Policy`、`X-Frame-Options: DENY` 或 `frame-ancestors 'none'`、`Referrer-Policy: strict-origin-when-cross-origin` |
| D4 | 部署安全 | GET `/.env`、`/private_data/`、`/private_data/*.db`、`/private_data/error.log` | 403 或 404，內容不外洩 |
| D5 | [#12] AC2、[#38] R5 | 取得 F12 上傳後的 `receipt_path` 檔名，直接 GET `/private_data/uploads/<檔名>` | 403 或 404 |
| D6 | [#34] AC1 | GET `/fix_db.php`、`/temp_check.txt`、`/lib/tcpdf/` | 404 |
| D7 | [#28] | GET `/multi_currency.php` | 302 至 `add_entry.php`（或 410） |
| D8 | [#37] A2 | 匿名 GET 六個 `admin/*.php` | 最終落在根目錄 `login.php` 200，不是 404 |

### B：基本功能

| ID | 對應 | 步驟 | 預期 |
| --- | --- | --- | --- |
| B1 | 登入 | 錯誤密碼登入；正確密碼登入 | 錯誤時顯示訊息不登入；正確時進入儀表板 |
| B2 | [#34] AC5 | GET `logout.php`；按確認登出 | GET 只顯示確認頁；POST 後登出，返回需重新登入 |
| B3 | [#6] FIND-018 | `t39_member` 於 `change_password.php` 改成 9 字元密碼；再改成合格密碼 | 弱密碼被拒並顯示原因；合格密碼成功（新密碼存入 vault） |
| B4 | 帳本 | `t39_owner` 建立、封存、還原「[#39]測試帳本B」 | 各動作成功；封存後不在帳本列表，`archived_ledgers.php` 可還原 |
| B5 | 權限 | `t39_outsider` 以網址直接開 A 帳本的 `ledger.php`、`edit_entry.php`、`export_csv.php`、`export_pdf.php`、`calendar.php`、`category_budget.php` | 一律拒絕，不顯示任何 A 帳本資料 |
| B6 | 後台 | 管理員開六個後台頁；`t39_member` 開同六頁 | 管理員可用；非管理員被導回登入頁 |
| B7 | [#6] FIND-013 | `t39_member` 保持登入；管理員重設其密碼；member 重新整理並送出新增記錄 | member 被要求重新登入，記錄未新增；改角色案例同樣執行 |
| B8 | [#6] FIND-016 | `t39_viewer` 登入後閒置 31 分鐘再開 `dashboard.php` | 導向登入頁 |

### F：功能 [#1]–[#38]

| ID | 對應任務與驗收 | 角色 | 步驟摘要 | 預期摘要 |
| --- | --- | --- | --- | --- |
| F1 | [#1] AC1–5、[#29]、[#34] AC6、[#36] A | owner／member／viewer | owner 建立重複記錄（金額 0 與負數先試）、編輯、停用；按「立即記一筆」兩次；member、viewer 嘗試編輯與產生 | 0／負數被拒；列表顯示下次日期；產生的分錄為 TWD、匯率 1.0000；第二次提示「本月已產生過此重複記錄。」；member 不可改他人、viewer 不可產生；儀表板提醒連到列表；重複記錄表單無幣別欄位 |
| F2 | [#2] AC1–6 | 管理員／owner | 新增「ZZ39-」分類（含 51 字元與重名）、編輯、停用、合併兩個 ZZ39 分類；owner 直接開分類管理網址 | 長度與重名被拒；合併後測試記錄類別更新、來源停用；owner 無權限；新增記錄下拉含八個靜態分類與自訂輸入 |
| F3 | [#3] AC4–12 | owner／viewer | 新增轉帳；檢視帳本、類型篩選、儀表板、CSV 匯出；作廢轉帳；viewer 嘗試新增 | 三種類型選項；轉帳不計收支、單獨合計、`.amt-neutral` 無正負號；篩選可單獨看轉帳；語音訊息為轉帳格式；作廢後消失；匯出類型為「轉帳」；viewer 被拒。AC1–3 遷移為本機涵蓋 |
| F4 | [#4] AC1–4 | owner | 雲端瀏覽器登入一次，再登入一次；改用本機瀏覽器登入 | 同 IP 不提醒；新 IP 顯示含 IP 與時間的繁中提醒；他人看不到。若兩個瀏覽器出口 IP 相同則記「無法驗證」。AC5 為本機涵蓋 |
| F5 | [#5] AC1–4、[#32]、[#33] | owner | 設月預算 100.00；依序新增支出至 79.99、80.00、100.00、150.00；切到單日篩選；改看上個月 | 79.99% 無完整提醒、80% 黃、100% 紅且達上限、150% 紅且超支、進度條最多 100%；同頁同帳本只一則；單日篩選仍顯示本月預算；歷史月份不顯示；未設預算時無預算區塊 |
| F6 | [#6] FIND-017／019 | — | 以 `.env.example` 檢視佔位符（唯讀）；比對 CSV 金額與畫面 | 佔位符與警告存在；CSV 金額與畫面一致。FIND-014 併入 G2 |
| F7 | [#7] AC1–11、[#34] AC3 | owner／outsider | 匯入含有效列與錯誤列的 CSV；匯入系統匯出的 9 欄 CSV；上傳 `.txt`；outsider 以網址匯入 | 錯誤列跳過並列原因、摘要正確；9 欄 CSV 可匯入不出現 500；非 .csv 被拒；outsider 被拒 |
| F8 | [#8] | owner／outsider | 帳本頁按「列印月結單」；選有記錄與無記錄期間；輸入非法日期；outsider 以網址開 | 含帳本名稱、期間、收入、支出、轉帳、結餘與明細；無記錄顯示「該期間無記錄」；非法參數顯示友善錯誤；outsider 被拒 |
| F9 | [#9]、[#23] | owner／outsider | 匯出 CSV 與 JSON；以 Excel 開 CSV；匯出含 `=1+1` 備註的記錄；單筆傳票列印 | CSV 有 BOM、中文欄名與指定順序，Excel 中文正常；公式被中和；JSON 為 `application/json; charset=utf-8`；傳票含指定欄位；outsider 被拒 |
| F10 | [#10] | owner | 年度報表選今年；季度報表選本季與無記錄季度 | 各月與總計正確、金額格式正確；無記錄顯示提示 |
| F11 | [#11] | owner／outsider | 儀表板看「全家本月收支總覽」；封存 B 後再看；outsider 看儀表板 | 只加總可存取且未封存帳本；outsider 無帳本時不顯示加總區塊 |
| F12 | [#12]、[#38] R1–R4、R6 | owner／outsider | 上傳約 1MB 與約 4MB 的有效 PNG；上傳改名為 .png 的文字檔；上傳超過 5MB；點縮圖放大；編輯時替換收據；outsider 開收據網址 | 兩種大小皆成功（驗證正式主機上傳上限 ≥5M）；假圖與超限顯示錯誤；縮圖可放大；替換後顯示新圖；outsider 403 |
| F13 | [#13]、[#37] B | owner | 儀表板成員記帳筆數；帳本頁類別圖表（有支出與無支出帳本）；以列印預覽檢視帳本頁 | 筆數與測試資料一致；SVG 圖表繁中標籤、無支出顯示提示；列印只剩標題、合計牌與分錄資料欄 |
| F14 | [#14] AC1、3、4 | owner | AI 入口存在；見 G 組 | 見 G1、G3 |
| F15 | [#15]、[#30] AC2 | owner | 「今天」「昨天」按鈕；字級切換後登出再登入；儲存記錄 | 日期為台北時區正確日期；字級保留；儲存後不因語音報錯中斷（實際聲音無法由工具聽取，記「部分驗證」） |
| F16 | [#16] | owner／outsider | 以關鍵字（含 `%`、`_`）、金額範圍、日期範圍搜尋；超過 50 筆分頁；輸入超出頁碼 | 結果只含授權帳本；萬用字元當字面；分頁 50 筆、頁碼自動修正；outsider 搜不到 A 帳本 |
| F17 | [#17]、[#34] AC4 | owner | 開行事曆、上月／下月、非法 `ym`；點日期；手機寬度 | 預設本月；每日加總正確；非法參數不出錯；手機可橫向捲動、觸控目標 ≥44px；帳本頁有行事曆連結 |
| F18 | [#18]、[#34] AC3 | owner | 比較報表兩種模式 | 差額與百分比正確（以測試資料手算核對）、SVG 並列、中文圖例 |
| F19 | [#19]、[#25]、[#26]、[#27]、[#34] AC4 | owner／member／viewer | owner 設 ZZ39 類別預算並達 80%、100%；重複建立同類別；member、viewer 開頁並嘗試 POST | 帳本與儀表板顯示警告；重複被拒；側欄連結只 owner 可見；member、viewer 只能檢視、POST 被拒。[#26] 併發為本機涵蓋 |
| F20 | [#20] | owner／member／viewer | 對分錄按確認、爭議；viewer 與非建立者嘗試 | 狀態標籤與確認者、時間正確；無權限者被拒 |
| F21 | [#21] | owner／member | 留言 200 字與 201 字；展開收合 | 201 字被拒；留言顯示且轉義（以 `<b>x</b>` 測試）；預設收合 |
| F22 | [#22] | owner | A 帳本轉出、B 帳本轉入（金額不同與相同各一組）後配對 | 未配對清單分組；配對後互指並顯示「已配對」；金額不同顯示差額 |
| F23 | [#24]、[#28] | owner | 新增 USD 記錄（含會產生 0.5 分的匯率）；切換幣別顯示匯率欄；匯出 | 台幣金額依四捨五入；原幣與台幣兩欄匯出；TWD 時隱藏匯率 |
| F24 | [#30] AC1、[#36] C／D | owner／管理員 | 操作所有確認對話框與按鈕；後台六頁字級切換 | 在 CSP 下皆可運作；後台字級切換可用並保留 |
| F25 | [#31]、[#36] B／E–H、[#38] 範圍 | — | 不在正式主機執行 | 不適用：需移除 PHP 擴充、故障注入或屬文件項目，本機自動化已涵蓋 |
| F26 | [#34] AC2 | owner／member | member 嘗試編輯、作廢 owner 建立的記錄；owner 作廢 member 的記錄 | member 被拒；owner 成功 |
| F27 | [#34] AC5 | owner | 帶偽造的 `?msg=` 開頁；封存與還原帳本後由管理員看稽核紀錄 | 偽造訊息不顯示；稽核有 `ledger_archive`、`ledger_restore` |

### G：Gemini AI 記帳

| ID | 對應 | 步驟 | 預期 |
| --- | --- | --- | --- |
| G1 | [#14] AC2、AC3 | `t39_owner` 輸入「昨天午餐 120 元」與「今天收到薪水 3 萬」 | 表單自動填入類型、金額、分類、日期、備註；未按儲存前測試帳本記錄數不變；按儲存後才新增 |
| G2 | [#6] FIND-014、[#38] P8 | 在一分鐘內由瀏覽器頁面內以有效 CSRF token 連續呼叫 `ai_parse.php` 21 次 | 第 1–20 次為 200（或 Gemini 錯誤 JSON），第 21 次 429 與錯誤訊息；一分鐘後恢復 |
| G3 | [#14] AC4 | 輸入無法解析的文字（例如「asdf」） | 顯示錯誤提示，不寫入 |

## 證據與結果記錄

- 截圖存放在 `docs/[#39]_cpanel-browser-acceptance/evidence/<ID>.png`；回應標頭等文字證據直接寫進 `Results.md`。
- 截圖與文字證據不得含密碼、Session Cookie 值、CSRF token 或 `GEMINI_API_KEY`；需要顯示時以「已遮蔽」代替。
- `Results.md` 每列欄位：`ID | 判定 | 實測時間 | 證據 | 備註`。
- 缺陷記錄格式：`編號 | 對應 ID | 嚴重度（阻擋／重要／次要）| 重現步驟 | 實際結果 | 預期結果 | 證據`。

## 清理

依 Q1，測後清理由開發者自行執行；Hermes 不作廢、不封存、不刪除任何資料作為清理。實測結束時 Hermes 在 `Results.md` 末尾附「測試資料清單」，供開發者清理時對照：

| 類別 | 清單內容 |
| --- | --- |
| 帳號 | 四個 `t39_*` 帳號與實測管理員帳號名稱 |
| 帳本 | 測試帳本名稱與 ID（含封存狀態） |
| 記錄 | 每個測試帳本新增的記錄筆數、含收據的記錄 ID |
| 分類 | 新增與合併過的「ZZ39-」分類 |
| 其他 | 類別預算、重複記錄、留言、轉帳配對的筆數 |
| 無法清除 | `audit_log` 只增不刪（AGENTS.md 硬性約束），實測產生的稽核紀錄會保留 |

參考：介面層可用的清理是作廢記錄（`delete_entry.php:90` 會一併刪收據檔）、封存帳本、刪除使用者（`admin/users.php` `delete_user` 會移除 `ledger_access` 並把其記錄標為作廢，但不刪收據檔）、停用分類；留言、類別預算、重複記錄、登入來源沒有介面刪除。

## 非本期範圍（Out of Scope）

- 修正實測發現的缺陷（另開任務）。
- 效能、壓力與併發測試。
- 需要修改主機設定或移除 PHP 擴充才能重現的案例（F25）。

## 設計待確認事項

| # | 事項 | 結論（已確認） |
| --- | --- | --- |
| Q1 | 測後清理方式 | 開發者自行清理；Hermes 交付測試資料清單 |
| Q2 | 測試帳號的建立與密碼 | 開發者建立一個實測專用管理員帳號；`t39_*` 帳號由 Hermes 以該管理員建立，密碼由開發者在 `browser_vault` 遮罩提示輸入 |
| Q3 | 設計審查者 | Codex CLI（GPT 系，與作者 Claude 不同模型家族），以 `--sandbox read-only` 唯讀執行 |

## 設計審查

- **審查者**：Codex CLI，模型 `gpt-6.1-sol`，`model_reasoning_effort=high`，`--sandbox read-only`。
- **指令**：在 repo 根目錄執行 `codex exec -m gpt-6.1-sol --sandbox read-only -c model_reasoning_effort=high --output-last-message "docs/[#39]_cpanel-browser-acceptance/review_result_design_v0.2.md" - < "docs/[#39]_cpanel-browser-acceptance/review_prompt_design_v0.2.md"`。
- **資料範圍**（開發者已授權）：`AGENTS.md`、`Agents/`、本資料夾的 `planning.md` 與 `Design.md`、各任務 `docs/[#n]_*/planning.md`、本文件引用的程式檔（唯讀）。不提供 `.env`、資料庫、帳密或正式主機網址。
- 三階段以同一份提示檔分別輸出 Spec、Code、Security 三個表格，各自判定。

| 階段 | 審查者 | 結論 | 日期 | 備註 |
| --- | --- | --- | --- | --- |
| Spec | | | | |
| Code | | | | |
| Security | | | | |
