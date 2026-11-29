# Design: [#37] 後台導向與列印版面修正

| 版本 | 狀態 | 建立／更新日期 | 變更摘要 |
| --- | --- | --- | --- |
| v0.1 | 設計待審查 | 2026-11-29 | 依 Reviewer 的 HTTP／Chrome 驗收缺口建立 A–C 修正設計、精確修改路徑與測試計畫；尚未實作或審查 |
| v0.2 | 設計審查通過 | 2026-11-29 | Hermes（Claude，唯讀審查）完成 v0.1 的 Spec、Code、Security 設計審查，三階段皆通過 |
| v0.3 | 實作完成，待實作審查 | 2026-11-29 | 完成 A–C 產品與測試修改；指定語法檢查及五組隔離測試通過，尚未執行實作審查 |
| v1.0 | 實作審查通過 | 2026-11-29 | Hermes（Claude，唯讀審查）完成 Spec、Code、Security 實作審查，三階段皆通過；補齊修正前基準、完整回歸、Reviewer 獨立 Chrome 列印檢查及 Apache smoke 驗證證據 |

## 範圍與資料流

需求來源為同目錄 [`planning.md`](./planning.md)、開發者於 2026-11-29 核准的 A–C 指示，以及 [#13] [`planning.md`](../%5B%2313%5D_ledger-statistics/planning.md) 第 29 行與 AC3。設計沿用原生 PHP、相對 HTTP Location、階層式樣式表（CSS）列印媒體、現有 Python 隔離 fixture 與 Chrome DevTools 協定（CDP）；缺口可在既有共用函數、頁面標記、列印選取器及測試內修正，不需新路由、資料表、套件或部署方式。現況行號以 2026-11-29、commit `d5c01ce` 讀取的檔案為準，實作時以指定語句與區塊定位。

### A：依實際入口產生登入頁相對路徑

六個後台入口均由 `requireAdmin()` 依序呼叫 `requireLogin()` 與 `requireSessionFresh()`。需要導向登入頁時，不再把 `./login.php` 寫死在五個分支，而是將固定頁名 `login.php` 交給 `appRootPath()`，再由既有 `redirect()` 發出 HTTP 302 並離開程式。

```mermaid
flowchart TD
    request["根目錄或 admin/ PHP 請求"] --> auth["requireLogin()／requireSessionFresh()／requireAdmin()"]
    auth -->|"五個既有登入導向分支之一"| helper["appRootPath('login.php')"]
    helper --> script["realpath($_SERVER['SCRIPT_FILENAME'])"]
    script --> inside{"實際路徑位於 realpath(__DIR__ . '/admin') 內？"}
    inside -->|"是"| admin["回傳 ../login.php"]
    inside -->|"否或路徑無法解析"| root["回傳 ./login.php"]
    admin --> redirect["既有 redirect()：Location 302 後 exit"]
    root --> redirect
```

`appRootPath(string $page): string` 的契約如下：

- 只讀取伺服器設定的 `$_SERVER['SCRIPT_FILENAME']`，分別對入口檔與 `__DIR__ . '/admin'` 執行 `realpath()`；以 `str_starts_with()` 比對「後台實際目錄＋`DIRECTORY_SEPARATOR`」前綴，避免把同前綴的其他目錄誤判為後台。
- 入口位於後台實際目錄內時回傳 `'../' . $page`，否則回傳 `'./' . $page`。`SCRIPT_FILENAME` 缺漏或任一路徑無法解析時採根目錄 `./` 後備，維持既有根目錄行為，不轉向外部網址。
- `$page` 僅接受程式內固定頁名；本任務五個呼叫都傳入字串常數 `login.php`。不得改用 `PHP_SELF`、`REQUEST_URI`、查詢參數或表單輸入組成路徑，也不把此輔助函數當作通用網址清理器。
- `redirect()` 第 47 行已保留 `../` 前綴，因此不修改它。五個分支只改 Location 的產生方式，原有 Session 銷毀、Cookie 清除、角色刷新、資料庫查詢與 `exit` 行為不變。

五處對應關係固定如下，不新增其他導向：

| 現況位置 | 觸發條件 | 修正後的後台 Location | 根目錄 Location |
| --- | --- | --- | --- |
| `functions.php:69`，`requireLogin()` | Session 無 `user_id` | `../login.php` | `./login.php` |
| `functions.php:108`，`requireSessionFresh()` | 距 `last_activity` 超過 1800 秒，銷毀 Session 後導向 | `../login.php` | `./login.php` |
| `functions.php:124`，`requireSessionFresh()` | Session 對應使用者已不存在，銷毀 Session 後導向 | `../login.php` | `./login.php` |
| `functions.php:140`，`requireSessionFresh()` | 密碼在 `authed_at` 後變更，銷毀 Session 後導向 | `../login.php` | `./login.php` |
| `functions.php:166`，`requireAdmin()` | 已登入但最新站台角色不是 `admin`；保留 Session 與登入頁目的地 | `../login.php` | `./login.php` |

### B：以完整區塊及控制欄為單位修正列印

現行主分錄表的「留言」欄只含 `.comment-toggle`，「操作」欄只含確認、爭議、編輯、作廢、列印傳票等控制或無權限時的替代符號；兩欄都不是帳務資料欄。設計在兩欄的表頭與每列儲存格加上 `print-control`，一次隱藏整欄，避免 [#36] 只隱藏按鈕後仍留下空白欄。類別預算表的外層已命名為 `.category-budget-status`，直接作為隱藏邊界，不誤傷主分錄表。

```mermaid
flowchart LR
    markup["ledger.php 現有 SSR HTML"] --> classes["兩個頁首操作 div 加 page-actions\n留言／操作 th 與 td 加 print-control"]
    classes --> inline["ledger.php 內嵌 @media print"]
    classes --> shared["assets/style.css @media print"]
    inline --> hidden["display: none !important\npage-actions、budget-box、category-stats\ncategory-budget-status、print-control"]
    shared --> hidden
    hidden --> kept["保留 h1／sub、plates\n主分錄 table-wrap 與資料欄"]
```

兩個列印區塊都在現有 `display: none !important` 選取器群加入 `.page-actions`、`.budget-box`、`.category-stats`、`.category-budget-status`、`.print-control`。`.page-actions` 同時標記頁首八個操作連結所在 `div` 與匯出月份選擇器所在 `div`，其行內 flex 樣式保留給一般螢幕；列印規則以 `!important` 覆蓋。`.plates` 與完整主分錄 `.table-wrap` 不得加入隱藏群；「確認狀態」等資料欄保留，巢狀於已隱藏統計區塊的其他 `.table-wrap` 則隨父層隱藏。

### 身分驗證、權限與傳輸

- A 不改變匿名、閒置逾時、使用者不存在、密碼變更或非管理員的放行條件；`requireAdmin()` 對已登入非管理員仍導向登入頁，不改成 403。後台授權與 `ledger_access` 無關聯變更。
- 路徑判斷只使用伺服器入口檔與固定目錄的 canonical path（規範路徑），不接收使用者網址，因此不新增開放導向或標頭注入輸入。五個 Location 都仍是應用程式內相對路徑。
- B 只改 HTML 類別與列印 CSS，沒有資料寫入、權限繞過、內容轉義或外部接收者變更。全案沿用既有 HTTPS、Session Cookie 與同源設定，不新增傳輸通道。
- 測試只使用隔離 PHP 網站、暫存 SQLite、測試 Session 與本機 Chrome；不讀取正式 `.env` 憑證，也不呼叫外部服務。

## 程式修改路徑

下表是實作階段的完整範圍；本設計階段不執行這些修改。

| 項目 | 精確檔案 | 預定修改 |
| --- | --- | --- |
| A | `functions.php` | 在 `redirect()` 後、登入檢查函數前新增 `appRootPath(string $page): string`，依上述 `SCRIPT_FILENAME`＋雙方 `realpath()`＋目錄邊界契約回傳前綴。僅將第 69、108、124、140、166 行的 `redirect('./login.php');` 改為 `redirect(appRootPath('login.php'));`；不得改 `redirect()` 或其他頁面導向。 |
| B | `ledger.php` | 在第 670、686 行兩個只有行內樣式的頁首 `div` 加 `class="page-actions"`。在主分錄表第 1076、1077 行的「留言」與「操作」`th`，以及第 1129、1134 行對應的每列 `td`，於現有 `ctr` 外加上 `print-control`。第 1020 行外層沿用既有 `category-budget-status`，不另造包裝。 |
| B | `ledger.php` | 只改第 595–608 行內嵌 `@media print` 的隱藏選取器群，加入 `.page-actions`、`.budget-box`、`.category-stats`、`.category-budget-status`、`.print-control`。保留既有 `.plates, .table-wrap { page-break-inside: avoid; }`，不得把完整主分錄 `.table-wrap` 加入隱藏群。 |
| B | `assets/style.css` | 在第 281–299 行共用 `@media print` 的隱藏選取器群加入相同五個選取器；不改其他報表列印區塊、一般螢幕樣式或分頁規則。 |
| C | `tests/test_admin_redirects.py` | 新增後台導向回歸測試。沿用 `tests/test_inventory_gap_fixes.py` 的 `AccountingTest` setUp／cleanup 與複製六個 `admin/` 頁模式，另建無 Cookie 的匿名 opener；以 `urljoin(實際請求 URL, Location)` 解析，不只比對狀態或子字串。覆蓋 A2–A4 與下述閒置 Session 情境。 |
| C | `tests/apache_smoke.py` | 將第 223 行 `viewer('admin/users.php')[0] in (302,403)` 改為要求 302、精確檢查 `../login.php`，用已匯入的 `urljoin()` 相對 `base + 'admin/users.php'` 解析並要求等於 `base + 'login.php'`；再由新的匿名 client GET `login.php`，要求 200 及登入表單，取代可能通過 404 的舊斷言。 |
| C | `tests/browser_ui.cjs` | 在現有帳本相關 Chrome 檢查中加入 `/ledger.php?ledger_id=1` 列印案例。先確認種子區塊在螢幕媒體確實存在，再以 CDP `Emulation.setEmulatedMedia {media:'print'}` 實際計算可見性；依 B2 斷言控制全數不可見、必要內容可見，並在 `finally` 以 `{media:''}` 重設，避免污染後續既有 AI 與刪除檢查。 |
| C | `tests/run_browser_ui.py` | 保留第 17 行既有重複記錄與第 18–28 行本月／前月比較資料。另將帳本 1 的 `monthly_budget_cents` 設為正整數分，並為既有本月分錄類別 `QA Comparison Browser` 新增啟用中的 `categories` 與 `category_budgets` fixture，使預設本月帳本頁同時出現 `.budget-box`、`.category-stats`、`.category-budget-status` 及 `.recurring-card`；不得改產品資料庫。 |

## 非本期範圍（Out of Scope）

- 不改變 `requireAdmin()` 的非管理員處理、登入頁對已登入使用者的既有導向、角色矩陣、Session 效期或其他授權邏輯。
- 不調整 `login.php`、`redirect()`、其他 PHP 導向、其他頁面的列印樣式或一般螢幕版面。
- 不新增或修改資料表、正式資料、外部服務、Composer／Node 套件及部署設定；測試種子只存在於暫存 fixture。
- 本設計階段不修改上表產品或測試檔，不執行實作測試，也不更新 `Agents/` 或 `docs/PLANNING_INDEX.md`。

## 驗收與測試計畫

所有自動測試均在設計審查通過後的實作階段執行，並記錄修正前失敗、修正後通過的證據。下表是計畫，不是已完成的測試結果。

| 項目 | 前置條件與操作 | 可判定預期結果 | 驗證方法 |
| --- | --- | --- | --- |
| A–1 | 對六個後台頁分別以無 Cookie client 發出匿名 GET，再相對各請求 URL 解析 Location 並 GET 目標。 | 每頁第一回應都是 302 且 raw Location 精確為 `../login.php`；解析結果為 fixture 根目錄 `/login.php`。第二回應為 200，含 `action="./login.php"`、`username` 與 `password` 欄位，沒有進入 `/admin/login.php` 或 404。 | `tests/test_admin_redirects.py` 以六頁 subTest 逐一執行完整兩段 HTTP 請求。 |
| A–2 | 在隔離資料庫把目前 fixture 使用者的 `users.role` 改為 `member`，沿用其已登入 Session 逐頁 GET 六個後台入口。 | `requireSessionFresh()` 刷新角色後，每頁均由 `requireAdmin()` 回應 302 `../login.php`，且解析到根目錄 `/login.php`；不改成 403 或其他目的地。 | 同一測試檔逐頁核對 raw 與 resolved Location。已登入 client 若直接 GET `login.php`，既有行為會再導向儀表板；登入表單存在性另以匿名 client 驗證，不藉修改登入語意迎合測試。 |
| A–3 | 以匿名 client GET `/dashboard.php`，解析並追蹤 Location。 | raw Location 精確為 `./login.php`，解析為根目錄 `/login.php`，後續 200 回應含登入表單，證明根頁前綴未回歸。 | 同一測試檔執行兩段 HTTP 請求。 |
| A–4 | 在後台已登入 Session 的隔離 `sessions/sess_<id>` 中，把唯一 `last_activity` 整數設為目前時間減 1801 秒，再 GET `/admin/users.php` 並追蹤。 | 閒置分支銷毀 Session 後回應 302 `../login.php`，解析為根目錄 `/login.php`，後續匿名 GET 為 200 登入表單。 | 沿用 `test_session_idle_timeout.py` 只操作隔離 fixture 的方式；直接改測試 Session 以避免睡眠等待。斷言 Session 檔與取代次數均為一，不修改工作樹 `functions.php`。 |
| A–5 | Apache fixture 中，以已登入 viewer GET `admin/users.php`；解析 Location 後，以新的匿名 client GET 對應的根目錄 `login.php`。 | 後台回應不再是未追蹤的任意 302／403，而是 302 `../login.php`；目標最終為 200 登入表單而非 `/admin/login.php` 404。 | 執行更新後 `tests/apache_smoke.py`。使用匿名 client 是因 `login.php:13–16` 對已登入者既定導向儀表板，本項只驗證後台 Location 的目標正確，不改該行為。 |
| B–1 | `run_browser_ui.py` 建立本月預算、本月支出、對應類別預算及重複記錄；Chrome 開啟 `/ledger.php?ledger_id=1`，先在一般媒體確認指定區塊與主分錄列存在，再模擬 `print`。 | `.sheet` 內可見互動選取器 `a.btn, button, select, input:not([type="hidden"]), form` 的結果為空；兩個 `.page-actions`、`.budget-box`、`.category-stats`、`.category-budget-status`、`.recurring-card` 均不可見。 | `tests/browser_ui.cjs` 以 `getClientRects()` 結合 computed style 判斷實際可見性，並在切換前先斷言這些 fixture 區塊存在，避免空選取器造成假通過。 |
| B–2 | 承接 B–1 的列印媒體，定位 `h1`、`.sub`、`.plates`，以及內含 `.vno` 的主分錄 `.table-wrap`。 | 四者均可見；主分錄資料列仍在，「留言」與「操作」的 `th`／`td` 因 `print-control` 不可見，其他資料欄未被整表隱藏。 | 同一 Chrome 案例讀取實際版面可見性，不以 CSS 類別字串存在代替 AC3。 |
| B–3 | B–1／B–2 無論成功或拋出斷言，離開案例後繼續既有瀏覽器測試。 | CDP 媒體覆寫重設為空值；後續測試不受 `print` 狀態污染。 | 以 `try/finally` 呼叫 `Emulation.setEmulatedMedia {media:''}`，並在重設後確認頁首操作區恢復可見。 |

### 測試隔離與判定補充

- `test_admin_redirects.py` 的匿名 client 使用獨立 `CookieJar` 與 `NoRedirect`，才能保留第一段 302 供檢查；resolved URL 必須由 `urljoin()` 產生，不以字串包含 `login.php` 判定。非管理員測試只修改暫存 SQLite，每次測試由 fixture 重建。
- 閒置測試直接寫入暫存 Session 檔，不讀寫正式 Session；先由 CookieJar 取得 `cookies_accounting` 測試 Session ID，再確認檔名與唯一 `last_activity|i:<秒>;` 片段。此舉只製造既有逾時條件，不新增產品故障旗標。
- Chrome 測試的主分錄表用「含有 `.vno` 的列向上找最近 `.table-wrap`」定位，避免誤取類別統計回退表或類別預算表。列印斷言需實際命中已種子的本月資料，不能只驗證 `@media print` 文字。

## 實作紀錄

### 實際變更

| 檔案 | 變更 |
| --- | --- |
| `functions.php` | 新增 `appRootPath()`，以入口實際目錄與固定後台目錄判斷相對前綴；指定五處登入導向改用此函數，其餘導向不變。 |
| `ledger.php` | 兩個頁首操作區加入 `page-actions`；主分錄「留言」與「操作」表頭及資料儲存格加入 `print-control`；內嵌列印規則加入五個指定隱藏選取器。 |
| `assets/style.css` | 共用列印規則加入相同五個隱藏選取器，保留 `.plates` 與主分錄 `.table-wrap`。 |
| `tests/test_admin_redirects.py` | 新增匿名六頁、非管理員六頁、根目錄導向及後台閒置 Session 的 Location 解析與登入表單追蹤測試。 |
| `tests/apache_smoke.py` | viewer 後台檢查改為精確核對 302、`../login.php`、根目錄解析結果及匿名登入表單。 |
| `tests/browser_ui.cjs` | 新增本月帳本列印媒體案例，實際檢查互動控制隱藏、指定區塊隱藏、必要內容保留，並於 `finally` 重設媒體及確認操作區恢復。 |
| `tests/run_browser_ui.py` | 保留既有種子，新增本月總預算、啟用類別及類別預算，讓列印案例涵蓋所有指定區塊。 |
| `docs/[#37]_admin-redirect-and-print-layout/Design.md` | 補上設計審查、版本與實作驗證紀錄。 |

### 已執行驗證

在專案根目錄執行：

```bash
C:/Users/jake4/php84/php.exe -l functions.php && C:/Users/jake4/php84/php.exe -l ledger.php
python -m py_compile tests/apache_smoke.py && node --check tests/browser_ui.cjs
mkdir -p C:/Users/jake4/AppData/Local/hermes/cache/scratch/ca_tmp && cd tests && export PHP_BIN=C:/Users/jake4/php84/php.exe HERMES_TEST_TMP=C:/Users/jake4/AppData/Local/hermes/cache/scratch/ca_tmp PYTHONDONTWRITEBYTECODE=1 && python test_admin_redirects.py && python test_session_idle_timeout.py && python test_session_reset.py && python test_inventory_gap_fixes.py && python run_browser_ui.py
```

| 驗證 | 實際結果 |
| --- | --- |
| PHP 語法檢查 | `functions.php`、`ledger.php` 均顯示 `No syntax errors detected`。 |
| Python／JavaScript 語法檢查 | `py_compile` 與 `node --check` 皆以狀態碼 0 完成，無錯誤輸出。 |
| `test_admin_redirects.py` | `Ran 4 tests in 8.164s`，`OK`。 |
| `test_session_idle_timeout.py` | `Ran 1 test in 5.995s`，`OK`。 |
| `test_session_reset.py` | `Ran 1 test in 4.231s`，`OK`。 |
| `test_inventory_gap_fixes.py` | `Ran 7 tests in 12.162s`，`OK`。 |
| `run_browser_ui.py` | 貨幣、時區、重複記錄、刪除取消、比較圖及 AI 既有檢查皆通過；新增輸出 `Chrome OK: print media hides controls and preserves ledger data`，最後 SQLite 確認人工儲存且原分錄未刪除。 |
| `git diff --check` | 無空白錯誤；Git 僅提示部分檔案後續可能由 LF 轉為 CRLF。 |

後續已由 Reviewer 補齊完整回歸、獨立 Chrome 列印檢查及兩個 PHP／Apache 版本的 smoke 驗證，結果見「實作審查」的「驗證證據」。

## 設計審查

| 階段 | 審查者／方法與範圍 | 發現與修正 | 結論 |
| --- | --- | --- | --- |
| Spec（設計，2026-11-29） | Hermes（Claude，唯讀審查）；v0.1 A–C 與 Planning 對照 | A 五處導向對應正確；B 以 [#13] AC3 為準，保留 `h1`、`.sub`、`.plates` 與主分錄表 | 通過 |
| Code（設計，2026-11-29） | Hermes（Claude，唯讀審查）；v0.1 修改路徑與 `ledger.php` 對照 | 行號與類別已對照 `ledger.php`；「留言」與「操作」兩欄只含控制項 | 通過 |
| Security（設計，2026-11-29） | Hermes（Claude，唯讀審查）；v0.1 路徑判斷與導向邊界 | `appRootPath()` 只使用伺服器 `SCRIPT_FILENAME` 與 `realpath()`，採固定頁名，無開放導向 | 通過 |

## 實作審查

| 階段 | 審查者／方法與範圍 | 發現與修正 | 結論 |
| --- | --- | --- | --- |
| Spec（實作，2026-11-29） | Hermes（Claude，唯讀審查）；A 五處登入導向與 B 列印版面對照 Planning／Design／實作 | A 五處登入導向皆經 `appRootPath()`；B 依 [#13] AC3，列印只保留標題、合計牌與主分錄資料欄 | 通過 |
| Code（實作，2026-11-29） | Hermes（Claude，唯讀審查）；`appRootPath()`、兩處列印規則及媒體重設 | `appRootPath()` 以 `realpath()` 與目錄邊界判斷，失敗時回退 `./`；列印兩處規則一致，列印媒體重設於 `finally` | 通過 |
| Security（實作，2026-11-29） | Hermes（Claude，唯讀審查）；導向輸入與授權條件 | 未使用 `REQUEST_URI`／`PHP_SELF` 或使用者輸入，無開放導向；授權條件未變 | 通過 |

### 驗證證據

以下區分修正前基準與修正後結果；Reviewer 的瀏覽器檢查為獨立唯讀驗證。

| 項目 | 證據與結果 |
| --- | --- |
| 修正前基準：後台導向 | `test_admin_redirects.py` 共 13 項 failure，涵蓋六個後台頁的匿名與非管理員案例，以及閒置逾時案例；根目錄導向案例在基準亦通過。 |
| 修正前基準：列印 | `browser_ui.cjs` 列印案例在基準失敗。 |
| 修正後：PHP 語法 | 所有 PHP 檔 `php -l` 通過。 |
| 修正後：Python 回歸 | 35 個 Python 測試檔全部通過。 |
| 修正後：Node | 7/7 通過。 |
| 修正後：Chrome UI | 8 項通過。 |
| Reviewer 獨立 Chrome 列印檢查 | 在 `print` 媒體下，`.sheet` 內可見控制項為 0。 |
| Apache smoke | `php:8.4-apache` 與 `php:8.1-apache` 各 9 步 OK；後台拒絕已追蹤至根目錄登入頁 200。 |
| `.htaccess` 探針 | `RESULT OK`。 |
