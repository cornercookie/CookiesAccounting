本文件為規劃文件，不完全是實作依據。

# [#37] 後台導向與列印版面修正

## Description

依 Reviewer 在 [#36] 後進行的瀏覽器與超文字傳輸協定（HTTP）驗收，修正下列已核准項目：

- **A／後台登入導向**：六個 `admin/` 頁面在登入檢查、Session 新鮮度檢查或管理員檢查失敗時，目前導向相對於後台目錄的 `./login.php`，形成不存在的 `/admin/login.php`。須讓後台頁面導向 `../login.php`，根目錄頁面仍導向 `./login.php`，且不改變既有權限判斷與目的地頁面。
- **B／[#13] 列印版面**：補齊 `ledger.php` 的列印樣式，只保留頁面標題與副標、合計牌及主分錄表資料；隱藏頁首操作區、預算與類別統計區塊，以及分錄表內的操作控制。
- **C／回歸驗收**：新增後台導向 HTTP 測試、補強 Apache smoke 的 Location 追蹤，並以 Chrome 列印媒體模擬實際檢查可見性，避免只檢查狀態碼或樣式類別清單而漏掉錯誤。

本階段只產出本 Planning 與同目錄 `Design.md`，不修改產品程式或測試。

## User Story

- 身為訪客或一般登入成員，我希望後台權限檢查把我導向實際存在的登入頁，以便看到正確回應而非 HTTP 404。
- 身為帳本使用者，我希望列印帳本頁時只保留標題、合計牌與分錄資料，以便用紙本核對帳務。
- 身為開發者，我希望 HTTP 與瀏覽器測試追蹤實際導向及列印可見性，以便防止同類缺口再次漏驗。

## To Reproduce

1. **A／匿名訪客**：在 [#36] 後的現行版本，以未登入狀態對 `/admin/users.php` 發出 GET。Reviewer 實測回應為 HTTP 302，`Location: ./login.php`；相對請求網址解析後為 `/admin/login.php`，再 GET 該位置得到 HTTP 404。
2. **A／一般登入成員**：以已登入但非站台管理員的成員重複前述請求，仍得到相同的錯誤相對 Location，最終為 `/admin/login.php` HTTP 404。
3. **A／共同原因**：`admin/users.php`、`admin/ledgers.php`、`admin/audit_log.php`、`admin/category_management.php`、`admin/archived_ledgers.php`、`admin/orphaned_ledgers.php` 都載入 `../functions.php` 並呼叫 `requireAdmin()`；共用的五個登入導向都固定使用 `./login.php`。`tests/apache_smoke.py` 目前只接受後台請求回應狀態為 302 或 403，沒有追蹤 Location，因此未發現 404。
4. **B／列印媒體**：在含預算、類別統計、類別預算及分錄記錄的帳本頁，以 Chrome 將媒體模擬為 `print`。現行列印畫面仍可見頁首八個操作連結與匯出月份選擇器、`.budget-box`、`.category-stats`、`.category-budget-status`，以及每列的「留言」切換按鈕與「操作」欄內的「列印傳票」連結；[#36] 只檢查類別清單，未實際依 [#13] AC3 驗證列印版面。

## Expected behavior

- **A／路徑判斷**：在 `functions.php` 新增小型 `appRootPath(string $page): string` 輔助函數，以伺服器設定的 `$_SERVER['SCRIPT_FILENAME']` 經 `realpath()` 後是否位於 `__DIR__ . '/admin'` 內判斷目前入口；後台入口回傳 `'../' . $page`，其他入口回傳 `'./' . $page`。不得使用 `PHP_SELF`、`REQUEST_URI` 或其他使用者輸入導出路徑。
- **A／五個導向**：只將 `requireLogin()` 的未登入分支，以及 `requireSessionFresh()` 的閒置逾時、使用者不存在、密碼在 Session 建立後變更三個分支，和 `requireAdmin()` 的已登入非管理員分支，共五處登入導向改用此輔助函數。後台回應 `Location: ../login.php`，根目錄回應 `Location: ./login.php`；Session 銷毀、角色刷新及非管理員仍導向登入頁的語意不變。
- **B／標記與樣式**：將 `ledger.php` 頁首第二、第三個操作 `div` 加上 `page-actions` 類別；在 `ledger.php` 內嵌 `@media print` 與 `assets/style.css` 的 `@media print` 同步隱藏 `.page-actions`、`.budget-box`、`.category-stats`、`.category-budget-status` 及分錄表控制儲存格。主分錄表的「留言」與「操作」欄只含控制項，須同時隱藏其 `th` 與每列 `td`，而非只留下空白欄。
- **B／保留內容**：列印時保留 `h1`、`.sub`、`.plates`、主分錄 `.table-wrap` 與其資料欄；不得隱藏完整 `.plates` 或主分錄 `.table-wrap`，一般螢幕版面不變。
- **C／HTTP 測試**：新增 `tests/test_admin_redirects.py`，沿用 `tests/test_inventory_gap_fixes.py` 複製六個後台頁至隔離 fixture 的模式；逐頁驗證匿名與已登入非管理員的 302 Location 解析結果、匿名 GET 登入頁的 200 表單回應、根目錄匿名請求，以及後台頁面的閒置逾時導向。
- **C／Apache 與瀏覽器測試**：`tests/apache_smoke.py` 的 viewer 後台檢查須解析並追蹤 Location，確認可到 200 登入頁而非 404；`tests/browser_ui.cjs` 須在 `/ledger.php?ledger_id=1` 使用 `Emulation.setEmulatedMedia` 切換為 `print`，以實際可見性斷言互動控制及指定區塊隱藏、必要內容保留，完成後重設媒體。`tests/run_browser_ui.py` 須補足會顯示預算框、類別統計、類別預算及重複記錄卡的隔離種子資料。

## Acceptance Criteria

- [ ] **A1**：`appRootPath()` 只依伺服器設定的 `SCRIPT_FILENAME` 與固定後台目錄判斷相對前綴；指定的五處登入導向全部使用它，其他導向與 `requireAdmin()` 語意不變。
- [ ] **A2**：匿名 GET 六個後台頁面皆回應 HTTP 302，Location 為 `../login.php`，相對各請求網址解析到應用程式根目錄 `/login.php`；再 GET 該位置皆為 HTTP 200，且含帳號與密碼欄位的登入表單，不再是 `/admin/login.php` 404。
- [ ] **A3**：已登入非管理員請求六個後台頁面皆解析到同一根目錄登入頁；匿名 GET `/dashboard.php` 的 Location 仍為 `./login.php` 並解析到 `/login.php`；將後台請求 Session 的 `last_activity` 設為逾時後，導向也解析到 `/login.php`。
- [ ] **A4**：`tests/apache_smoke.py` 不再只檢查 viewer 後台回應狀態，而是核對並追蹤實際 Location，最終驗證 200 登入表單而非 404。
- [ ] **B1**：兩個頁首操作 `div` 均有 `page-actions`；`ledger.php` 與 `assets/style.css` 兩個列印區塊都隱藏 `.page-actions`、`.budget-box`、`.category-stats`、`.category-budget-status` 及「留言」與「操作」欄的 `th`／`td`。
- [ ] **B2**：Chrome 在 `/ledger.php?ledger_id=1` 模擬列印媒體後，`.sheet` 內沒有可見的 `a.btn`、`button`、`select`、非隱藏 `input` 或 `form`；`.page-actions`、`.budget-box`、`.category-stats`、`.category-budget-status` 與重複記錄卡不可見，`h1`、`.sub`、`.plates` 與主分錄 `.table-wrap` 可見，且測試後重設媒體。
- [ ] **C**：上述測試使用隔離網站、暫存資料庫與測試 Session，不連接正式帳號或外部服務；本設計階段不預先填寫任何測試通過結果。

## Additional context

- [#13] `docs/[#13]_ledger-statistics/planning.md` 的 Expected behavior 第 29 行與 AC3 是列印版面的原始驗收依據；本任務補齊 [#36] 未完成的實際瀏覽器驗收。
- `redirect()` 現已接受 `../` 前綴，因此 A 不需修改共用導向函數。
- 設計須明確記錄修改路徑、測試資料與 Location 解析方式，實作前仍須完成獨立第三方 Spec、Code、Security 設計審查。

**待確認**

- 無；A–C 均為開發者已核准需求。

**非本期範圍**

- 不改變 `requireAdmin()` 對已登入非管理員的處理語意，不改成 403、權限頁或其他目的地。
- 不調整其他頁面的列印樣式，不新增列印功能或改變一般螢幕版面。
- 本設計階段不修改 PHP、CSS、JavaScript、測試、專案知識文件或索引，也不執行實作驗收。
