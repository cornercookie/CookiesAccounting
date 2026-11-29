# Design: [#36] 盤點缺口修正

| 版本 | 狀態 | 建立／更新日期 | 變更摘要 |
| --- | --- | --- | --- |
| v0.1 | 設計待審查 | 2026-11-29 | 依 2026-11-29 盤點建立 A–H 修正設計、修改路徑與驗收計畫；尚未實作或審查 |
| v0.2 | v0.2 設計待複審 | 2026-11-29 | 依設計審查修正 viewer 權限、移除非必要無記錄判斷、修正章節層級 |
| v0.3 | 實作完成，待實作審查 | 2026-11-29 | 完成 A–H 實作、文件同步與指定回歸驗證；實作階段 Spec／Code／Security 待審查 |
| v1.0 | 實作審查通過 | 2026-11-29 | Hermes 獨立實作審查 Spec／Code／Security 全數通過；補記修正前後測試及 Reviewer 實跑驗證證據 |

## 範圍與資料流

需求來源為同目錄 [`planning.md`](./planning.md) 與開發者於 2026-11-29 核准的 A–H 指示。設計沿用原生 PHP、PHP 資料物件（PDO）、SQLite、階層式樣式表（CSS）及共用 JavaScript，理由是缺口皆可在現有頁面與文件內修正，不需新路由、資料表、套件或部署方式。

設計階段 Spec、Code、Security 三階段獨立審查通過後，已依下列路徑完成 A–H；實作階段三階段審查亦全數通過。

### A：重複記錄授權流程

站台管理員管理旗標 `$canSiteAdminManage = ($user['role'] === 'admin' && $accessRole !== 'viewer');` 代表目前登入者的站台角色為 `admin`，且目標帳本角色（`$accessRole`）不是 `viewer`。兩種角色分開判斷，帳本 viewer 維持唯讀。既有不安全直接物件參照（IDOR）防護仍先要求目前使用者具有目標帳本的 `ledger_access` 列。

```mermaid
flowchart TD
    login["requireLogin()"] --> fresh["requireSessionFresh() 以 users.role 刷新 Session"]
    fresh --> current["currentUser() 取得站台角色"]
    current --> access{"既有 ledger_access 檢查"}
    access -->|"無存取列"| denied["導回 ledgers.php?error=1"]
    access -->|"有存取列"| flag["設定 canSiteAdminManage：站台 admin 且帳本角色非 viewer"]
    flag --> action{"重複記錄操作"}
    action -->|"建立"| create{"帳本 owner 或 canSiteAdminManage？"}
    action -->|"編輯／停用"| manage{"通過既有 viewer 檢查，且為建立者、帳本 owner 或 canSiteAdminManage？"}
    create -->|"是"| allowed["執行既有驗證、寫入與稽核流程"]
    create -->|"否"| rejected["維持既有拒絕回應"]
    manage -->|"是"| allowed
    manage -->|"否"| rejected
```

建立、編輯、停用及畫面顯示的站台管理員例外統一使用 `$canSiteAdminManage`，並保留帳本 owner／建立者的既有條件。既有跨站請求偽造（CSRF）驗證、輸入驗證、稽核寫入、編輯／停用的 viewer 前置拒絕及 `generate_recurring` 權限不變；站台管理員沒有 `ledger_access` 時不得繞過開頭檢查，在目標帳本為 viewer 時不得建立或管理重複記錄。

### B：年／季報表局部失敗流程

年度與季度頁面先沿用共用查詢取得明細及月份彙總，再單獨捕捉類別佔比查詢的 `PDOException`。錯誤只影響類別區塊，不清空已計算的整數分總計。

```mermaid
flowchart LR
    shared["共用明細與月份彙總查詢"] -->|"成功"| totals["計算收入、支出、轉帳與結餘總計"]
    totals --> category["try：類別佔比 prepare、execute、fetchAll"]
    category -->|"成功"| stats["建立 categoryStats 並顯示類別表"]
    category -->|"PDOException"| fallback["logError、categoryStats 空陣列、categoryError=true"]
    fallback --> notice["類別區塊顯示：類別佔比暫時無法載入。"]
    totals --> render["照常輸出月份表與總計列"]
    stats --> render
    notice --> render
```

若共用查詢本身失敗，仍沿用 `fetchEntriesWithStats()` 的既有錯誤頁行為；本項不把該既有流程改成部分成功。前端只顯示固定友善文字，PDO 錯誤訊息僅寫入 `private_data/error.log`。

### 身分驗證、權限與傳輸

- A 沿用 `requireLogin()`、`requireSessionFresh()`、`currentUser()` 與 `ledger_access`；`requireSessionFresh()` 每次從資料庫刷新 Session 的站台角色，因此 `$canSiteAdminManage` 的站台角色條件不依賴登入後可能過期的角色副本。此旗標另要求 `$accessRole !== 'viewer'`，站台管理員在目標帳本為 viewer 時仍唯讀。
- D 的六頁仍由 `requireAdmin()` 保護，新增按鈕不改變後台授權。A 的 POST 仍驗證 CSRF，所有既有輸出轉義與 PDO 具名佔位符不變。
- B–D 不新增外部請求；E–H 為文件調整。全案沿用既有 HTTPS 與 Session Cookie 設定，不新增傳輸通道或外部資料接收者。

## 程式修改路徑

下表是實作階段的完整範圍；行號以 2026-11-29 讀取的現況為定位參考，實作時以指定語句及區塊為準。

| 項目 | 精確檔案 | 預定修改 |
| --- | --- | --- |
| A | `ledger.php` | 在 `$accessRole = $ledger['role'];` 後、第一個 POST handler 前新增 `$canSiteAdminManage = ($user['role'] === 'admin' && $accessRole !== 'viewer');`。建立檢查改為 `$accessRole !== 'owner' && !$canSiteAdminManage`；他人記錄編輯／停用檢查改為 `!$isOwner && $accessRole !== 'owner' && !$canSiteAdminManage`；建立表單改為 `$accessRole === 'owner' || $canSiteAdminManage`；操作按鈕改為 `$isRecurringOwner || $accessRole === 'owner' || $canSiteAdminManage`。五處統一使用此旗標。列表角色集合刪除 `$accessRole === 'admin'`，保留 owner／member／viewer。帳本存取防護不變。 |
| B | `yearly_report.php` | 在 `$categoryStats = []` 附近初始化 `$categoryError = false`。以 `try` 包住第 108–134 行的類別查詢與結果轉換；`catch (PDOException $e)` 內執行 `logError('yearly_category_stats failed: ' . $e->getMessage())`、`$categoryStats = []`、`$categoryError = true`。類別表 tbody 先判斷 `$categoryError`，成立時輸出 `<tr><td colspan="3">類別佔比暫時無法載入。</td></tr>`，再沿用空資料與正常資料分支。正常無記錄文案、月份表及 tfoot 總計邏輯不改。 |
| B | `quarterly_report.php` | 採與年度相同結構包住第 124–150 行；日誌前綴使用 `quarterly_category_stats failed: `，在季度類別表 tbody 顯示同一友善提示。其餘季度總計與表格不改。 |
| C | `ledger.php` | 只改第 594–604 行內嵌 `@media print`：在現有 `display: none !important` 選取器群加入 `.recurring-card`、`details.unpaired-transfers`、`.budget-banner`、`.comment-toggle`、`.comment-row`、`.comment-section`、`.comment-form`、`.table-wrap form[action="./entry_ack.php"]`。保留 `.plates, .table-wrap { page-break-inside: avoid; }`，不得把完整 `.table-wrap` 加入隱藏群。 |
| C | `assets/style.css` | 在第 281–296 行共用 `@media print` 的隱藏選取器群加入與上列相同的八個選取器；只改 CSS，不隱藏合計牌或完整分錄表。留言實際類別為 `.comment-row`、`.comment-section`、`.comment-form`；確認表單沒有專用 class，故以動作位址選取 `./entry_ack.php`。 |
| D | `admin/users.php` | 在第 211–214 行 `.side-foot` 的 `.who` 與登出連結之間，加入 `<button type="button" class="font-size-toggle" id="fontSizeToggle" title="切換大字模式">大字 A</button>`。保留現有第 329 行 `../assets/app.js?v=30`。 |
| D | `admin/ledgers.php` | 在 `.side-foot` 相同位置加入同一按鈕；保留現有 `../assets/app.js?v=30`。 |
| D | `admin/audit_log.php` | 在第 109–112 行相同位置加入同一按鈕；此頁目前未載入共用腳本，須在 `</body>` 前加入與其他後台頁一致的 `<script src="../assets/app.js?v=30"></script>`。 |
| D | `admin/category_management.php` | 在 `.side-foot` 相同位置加入同一按鈕；保留現有 `../assets/app.js?v=30`。 |
| D | `admin/archived_ledgers.php` | 在 `.side-foot` 相同位置加入同一按鈕；保留現有 `../assets/app.js?v=30`。 |
| D | `admin/orphaned_ledgers.php` | 在 `.side-foot` 相同位置加入同一按鈕；保留現有 `../assets/app.js?v=30`。`assets/app.js` 本身不改，繼續由 `initFontSizeToggle` 讀寫 `font_size` Cookie。 |
| E | `docs/[#4]_login-anomaly-notice/Design.md` | 將需求摘要、設計概述第 4 點、登入異常判定時序圖、`login.php` 修改路徑及「新來源提醒／已使用來源不提醒」驗收文字，統一改為「同一使用者從未見過的 IP＋User-Agent 配對才是新來源」。補上理由「家庭共用同一公網 IP，只看 IP 無法辨識新裝置」。同 IP 不同 User-Agent 應觸發提醒；相同配對再次登入不提醒。移除「User-Agent 僅供參考、不參與判定」及「User-Agent 變更不觸發」等相反文字；時序圖中重複且僅比 IP 的分支一併改為配對語意。僅改文件，`login.php` 不變。 |
| F | `docs/[#8]_pdf-export/planning.md` | 在 Acceptance Criteria 加註「2026-11-29 [#36] 範圍調整（開發者核准）：接受 HTML 列印（瀏覽器可另存 PDF），不產生伺服器 PDF 檔；PDF 產生失敗提示不適用。」AC1、AC12、AC13 原行以 `~~ ~~` 保留，分別補上：提供 HTML 列印月結單並沿用 `export_pdf.php`；PDF 產生失敗提示不適用；HTML 列印檢視成功後寫入稽核紀錄，動作代碼 `statement_print_view`，detail 為含 `ledger_id`、`start_date`、`end_date` 的 JSON。不得靜默刪除原文。 |
| F | `docs/[#23]_export-more-formats/planning.md` | 在業務驗收條件加入同日的「[#36] 範圍調整（開發者核准）」註記，說明單筆傳票接受 HTML 列印（瀏覽器可另存 PDF），PDF 產生失敗提示不適用。將原「`export_pdf.php` 支援 `?entry=X`……輸出單頁 PDF」整行以刪除線保留，新增 HTML 列印版本，保留原要求欄位與 `h()` 轉義，並註明現行稽核動作代碼 `voucher_print_view`，detail 為含 `ledger_id`、`entry_id` 的 JSON。 |
| G | `docs/[#24]_multi-currency/Design.md` | 在「非本期範圍」清單新增一項：`重複記錄僅支援台幣（TWD），不支援外幣；見 [#29]`。不修改多幣別程式或其他驗收項目。 |
| H | `docs/PLANNING_INDEX.md` | 僅在實作及驗證完成後，將 [#1]、[#4]、[#8]、[#10]、[#13]、[#15]、[#23]、[#29] 的實作狀態改為 `✅ **已完成**`，備註改為 `缺口由 [#36] 修正`；新增 [#36] 列，資料夾為 `[#36]_inventory-gap-fixes/`，審查與實作欄位依實際證據填寫。設計階段不先改索引，不預先宣稱完成。 |
| 測試 | `tests/test_inventory_gap_fixes.py` | 實作階段新增單一回歸測試檔，沿用 `tests/test_transfer_pair.py` 的 fixture 模式，以 `test_print_and_comments.AccountingTest` 建立隔離 PHP 網站、暫存 SQLite 與 HTTP Session，覆蓋下列 A–D 測試；不加入正式程式故障旗標。 |

F 的稽核代碼有程式證據：月結單在 `pdf_export_html_fallback.php:64` 使用 `statement_print_view`；單筆傳票在 `export_pdf.php:45` 使用 `voucher_print_view`，隨後才載入 `voucher_print_fallback.php` 產生 HTML。

## 非本期範圍（Out of Scope）

- 不新增或修改資料表、欄位、路由、外部服務、Composer 套件及 JavaScript 功能。
- 不調整一般分錄、每月預算、`generate_recurring` 或後台管理權限；A 僅修正指定重複記錄分支。
- E 不改登入程式；F 不恢復伺服器 PDF 產生，也不新增 PDF 失敗處理。
- 本設計階段不執行上表任何程式、測試、既有文件或索引修改。

## 驗收與測試計畫

所有自動測試均在實作階段執行，並記錄修正前失敗、修正後通過的證據。下表是計畫，不是已完成的測試結果。

| 項目 | 前置條件與操作 | 可判定預期結果 | 驗證方法 |
| --- | --- | --- | --- |
| A–1 | 建立他人擁有的重複記錄；站台管理員在目標帳本為 member。以其 Session 及有效 CSRF 分別 POST `edit_recurring`、`toggle_recurring`。 | 兩次均導向成功；資料庫內容反映編輯，且 `is_active=0`；沿用既有稽核記錄。 | `tests/test_inventory_gap_fixes.py` 以 fixture 建立使用者、帳本存取列及重複記錄，檢查 302 Location 與資料庫。 |
| A–2 | 一般站台使用者為同一帳本 member，但非重複記錄建立者；提交相同兩種 POST。 | 均為錯誤導向，名稱等欄位及 `is_active` 不被改變。 | 同一測試檔以另一組重複記錄執行，避免前一測試已停用的資料掩蓋拒絕結果。 |
| A–3 | 站台管理員沒有目標帳本 `ledger_access`；直接 POST 目標帳本的重複記錄操作。 | 既有開頭防護導向 `ledgers.php?error=1`，重複記錄不變；不得因站台角色繞過。 | 從不需目標帳本權限的已登入頁取得有效 CSRF，再直接請求並核對 Location 與資料庫。 |
| A–4 | 站台管理員在目標帳本為 viewer；以其 Session 及有效 CSRF 分別 POST `create_recurring`，並對他人建立的重複記錄 POST `edit_recurring`、`toggle_recurring`。 | 三次操作均被拒絕；無新增重複記錄，他人記錄欄位及 `is_active` 不變，資料庫維持操作前狀態。 | 同一測試檔建立 viewer 存取列與他人擁有的重複記錄，核對錯誤導向及操作前後資料庫快照。 |
| B | 只在隔離 fixture 的兩個報表 PHP 複本中，把類別查詢的來源資料表改成不存在的名稱，分別 GET 年度及季度報表。 | 兩頁均為 HTTP 200；月份表、`年度總計`／`季度總計` 與預期總額仍在；類別區塊顯示「類別佔比暫時無法載入。」，不顯示 PDO 錯誤；日誌分別含兩個指定前綴。 | 執行下述「B 的實際故障注入」，同時讀取 HTML、tfoot 及隔離 `error.log`。不得只 grep try/catch。 |
| C | 讀取 `ledger.php` 內嵌列印區塊及 `assets/style.css` 共用列印區塊。 | 兩區塊的隱藏群均含指定八個選取器；`.plates` 與獨立 `.table-wrap` 不在隱藏群，合計牌及分錄表保留。 | CSS grep／選取器群解析。`.table-wrap form[action="./entry_ack.php"]` 只隱藏確認表單，不得誤判為隱藏完整表格。此測試是靜態樣式契約檢查，不宣稱已做瀏覽器視覺分頁驗證。 |
| D | 以管理員登入隔離網站，逐頁 GET 六個指定後台頁面。 | 六頁均為 HTTP 200，HTML 各含一個 `id="fontSizeToggle"`，且含 `../assets/app.js`；按鈕位於 `.who` 與登出連結之間。 | `tests/test_inventory_gap_fixes.py` 逐頁檢查回應 HTML；`admin/audit_log.php` 同時驗證新增腳本載入。 |
| E | 檢查 [#4] Design 的摘要、流程圖、修改路徑及驗收文字。 | 全部採 IP＋User-Agent 配對；無「UA 不參與判定」或「同 IP 不同 UA 不提醒」殘留；無登入程式差異。 | 文件審查與定向文字搜尋；本設計階段未執行。 |
| F | 檢查 [#8] AC1／AC12／AC13 與 [#23] 單筆傳票驗收行。 | 原文有刪除線，存在 2026-11-29 核准註記及 HTML 列印新文字；兩個稽核代碼精確為 `statement_print_view`、`voucher_print_view`。 | 文件審查與定向文字搜尋；不修改匯出程式。 |
| G | 檢查 [#24] Design 非本期範圍。 | 只新增指定台幣限制項目並連回 [#29]。 | 文件審查。 |
| H | A–G 實作、測試與必要審查完成後檢查索引。 | 八個指定列狀態及備註符合要求，並新增 [#36] 列；無預先填寫的完成狀態。 | 實作後文件核對，非本設計階段工作。 |

### B 的實際故障注入與限制

採用隔離原始碼複本的單點故障注入，讓完整 HTTP 請求實際進入 PDO 例外分支；不修改工作樹或正式站，也不加入環境旗標：

1. `AccountingTest` 已把根目錄 PHP 複製到暫存網站。測試在該暫存網站的 `yearly_report.php`、`quarterly_report.php` 複本中，各自斷言 `FROM entries e` 恰好出現一次，再將這一次替換為 `FROM entries_category_fault e`。此字串只位於頁面自己的類別查詢；共用 `functions.php` 的明細及月份彙總查詢不變。
2. 暫存資料庫不建立 `entries_category_fault`，因此類別查詢在 `prepare` 階段實際拋出 `PDOException`。共用查詢仍讀取正常 `entries` fixture，先完成總計，新增 catch 再處理類別失敗。
3. 年度請求使用 `year=2025`，季度請求使用 `year=2025&quarter=1`。兩者都應回應 HTTP 200，tfoot 總計依既有 fixture 為收入 `1.00`、支出 `325.00`、轉帳 `0.00`、結餘 `-324.00`；類別區塊顯示指定提示，且頁面不得洩漏 `entries_category_fault` 或 PDO 錯誤文字。
4. 讀取暫存 `private_data/error.log`，分別確認 `yearly_category_stats failed:`、`quarterly_category_stats failed:`。測試結束由暫存 fixture 一併清除複本與資料庫。

**限制**：這是 prepare 階段「資料表不存在」的合成故障，直接驗證新增 catch、友善提示與其餘頁面渲染，不代表所有 execute、磁碟或鎖定失敗都已逐一模擬。測試複本與正式程式唯一的預期差異是類別查詢的資料表名稱；授權、總計、catch 及 HTML 邏輯必須保持與實作版本相同，替換次數不是一時應立即停止測試，避免誤改其他查詢。

## 設計審查

| 階段 | 審查者／方法與範圍 | 發現與修正 | 結論 |
| --- | --- | --- | --- |
| Spec（v0.1） | Hermes（Claude，唯讀審查）；並排核對 Planning A–H、本 Design、驗收與範圍 | 發現 3（格式）：`planning.md` 的 `### User Story` 不符合固定章節同層級要求；v0.2 已改為 `## User Story`。 | 需修正，已於 v0.2 修正 |
| Code（v0.1） | Hermes（Claude，唯讀審查）；檢查指定 PHP／CSS／JS 路徑、角色判斷、錯誤邊界及故障注入可執行性 | 發現 2（範圍）：年度與季度列的外層無記錄判斷變更非必要，且會改變無記錄路徑；v0.2 已移除，僅保留 try／catch、`$categoryError` 旗標及類別表友善提示。 | 需修正，已於 v0.2 修正 |
| Security（v0.1） | Hermes（Claude，唯讀審查）；檢查 IDOR、CSRF、站台／帳本角色邊界、錯誤訊息與敏感資料輸出 | 發現 1（viewer 可建立）：建立路徑沒有 viewer 前置檢查，v0.1 的站台管理員判斷會允許具帳本 viewer 存取的站台管理員建立重複記錄；v0.2 五處改用 `$canSiteAdminManage`，並新增 A–4 拒絕與資料庫不變測試。 | 需修正，已於 v0.2 修正 |
| Spec（v0.2） | 2026-11-29；Hermes（Claude，唯讀審查）；v0.2 設計複審 | 核對 Planning A–H、v0.2 修正與驗收範圍，確認前一輪規格發現已關閉。 | 複審通過 |
| Code（v0.2） | 2026-11-29；Hermes（Claude，唯讀審查）；v0.2 設計複審 | 核對 `$accessRole` 指派後的旗標位置、B 外層無記錄判斷不變、C 雙處選取器及 D 共用腳本路徑，確認可實作。 | 複審通過 |
| Security（v0.2） | 2026-11-29；Hermes（Claude，唯讀審查）；v0.2 設計複審 | 核對站台 admin 與帳本 owner／member／viewer 邊界、無存取列拒絕、CSRF 不變及 PDO 錯誤不外洩。 | 複審通過 |

## 實作紀錄

### 實際變更檔案

- `ledger.php`：完成 A 的 `$canSiteAdminManage` 五處授權／顯示判斷及列表角色修正，並完成 C 的內嵌列印選取器。
- `yearly_report.php`、`quarterly_report.php`：完成 B 的類別查詢 `PDOException` 隔離、指定日誌與友善提示；外層 `empty($monthlyStats)` 判斷未改。
- `assets/style.css`：完成 C 的共用列印選取器；`.plates` 與完整 `.table-wrap` 未加入隱藏群。
- `admin/users.php`、`admin/ledgers.php`、`admin/audit_log.php`、`admin/category_management.php`、`admin/archived_ledgers.php`、`admin/orphaned_ledgers.php`：完成 D 的字級按鈕；`admin/audit_log.php` 另補 `../assets/app.js?v=30`。
- `tests/test_inventory_gap_fixes.py`：新增 A–1～A–4、B 實際故障注入、C 選取器解析及 D 六頁 HTTP 回歸測試。
- `docs/[#4]_login-anomaly-notice/Design.md`：完成 E 的 IP＋User-Agent 配對文件同步，未修改登入程式。
- `docs/[#8]_pdf-export/planning.md`、`docs/[#23]_export-more-formats/planning.md`：完成 F 的原文刪除線、2026-11-29 核准註記、HTML 列印與現行稽核代碼同步。
- `docs/[#24]_multi-currency/Design.md`：完成 G 的非本期範圍台幣限制。
- `docs/PLANNING_INDEX.md`：完成 H 的八列狀態、[#36] 列及 36 項已完成分組。
- `docs/[#36]_inventory-gap-fixes/Design.md`：新增 v0.3、設計複審紀錄與本實作紀錄。

### 驗證指令與結果

```bash
for f in ledger.php yearly_report.php quarterly_report.php admin/users.php admin/ledgers.php admin/audit_log.php admin/category_management.php admin/archived_ledgers.php admin/orphaned_ledgers.php; do C:/Users/jake4/php84/php.exe -l $f; done
mkdir -p C:/Users/jake4/AppData/Local/hermes/cache/scratch/ca_tmp && cd tests && export PHP_BIN=C:/Users/jake4/php84/php.exe HERMES_TEST_TMP=C:/Users/jake4/AppData/Local/hermes/cache/scratch/ca_tmp PYTHONDONTWRITEBYTECODE=1 && python test_inventory_gap_fixes.py && python test_recurring_generation.py && python test_recurring_cycle.py && python test_report_periods.py && python test_permission_boundaries.py && python test_print_and_comments.py
```

2026-11-29 於本機隔離 fixture 執行上述指令：9 個 PHP 檔皆回報 `No syntax errors detected`；六個測試檔分別通過 7、1、1、1、5、7 項，合計 22 項，全部 `OK`。B 測試由 fixture 資料動態決定年度、季度及總計，只修改暫存報表複本，測試後還原。

## 實作審查

| 階段 | 審查者／方法與範圍 | 審查結果 | 結論 |
| --- | --- | --- | --- |
| Spec | 2026-11-29；Hermes（Claude，唯讀審查）；逐項核對 Planning、v0.2 Design、實際差異與驗證證據 | A–H 均符合 v0.2；[#4] 時序圖移除的是重複區塊，提醒步驟保留。 | 通過 |
| Code | 2026-11-29；Hermes（Claude，唯讀審查）；核對實際差異、上下游路徑與測試有效性 | `$canSiteAdminManage` 定義於 `ledger.php` 的 `$accessRole` 指派之後；B 只包 `try`／`catch`，未改無記錄路徑；C 兩處列印規則一致；D 六頁各一顆按鈕，`audit_log.php` 補載 `app.js`。 | 通過 |
| Security | 2026-11-29；Hermes（Claude，唯讀審查）；核對授權拒絕路徑、錯誤處理與資訊揭露 | viewer 身分的站台管理員仍被拒；無 `ledger_access` 者仍被拒；錯誤訊息只寫 `error.log`，頁面僅顯示固定提示。 | 通過 |

### 驗證證據

新測試 `tests/test_inventory_gap_fixes.py` 在修正前基準的 A–1、B、C、D 失敗（10 項 `failure`），A–2～A–4 在基準亦通過（屬防止權限過度放寬的負向測試）；修正後 7 項通過。Reviewer 實跑：所有 PHP 檔 `php -l` 通過；34 個 Python 測試檔全部通過；Node 7/7；Chrome UI 7 項；`php:8.4-apache` 與 `php:8.1-apache` Apache smoke 各 9 步 `OK`，`.htaccess` 探針 `RESULT OK`。

## 實作與交付狀態

- 目前狀態為 **v1.0 實作審查通過**；A–H 已實作並完成指定 lint 與回歸測試，Hermes（Claude，唯讀審查）的實作階段 Spec／Code／Security 三階段均通過，未部署或真人驗收。
- v0.2 設計階段 Spec／Code／Security 複審通過，審查者為 Hermes（Claude，唯讀審查）；設計審查與實作審查分列，未將測試通過視為實作審查通過。
- H 已在 A–G 完成且指定驗證通過後更新 `docs/PLANNING_INDEX.md`；[#36] 實作狀態為完成，實作階段 Spec／Code／Security 審查皆通過。
