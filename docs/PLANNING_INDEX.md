# 專案規劃文件索引

> 列出所有功能規劃文件，對應狀態與位置。依「開發流程」：Planning → Design（合併 Implementation）→ 三階段審查 → 實作 → 三階段審查 → 更新 Design.md。
>
> 狀態依 2026-11-29 全面盤點（對照各任務 planning.md 驗收條件、程式碼與測試）更新。

## 任務編號規範

> **新任務請以流水號創建資料，如：`[#1]增加某個功能`**

- 所有新功能、Bug 修復、技術債務任務皆需在 Planning.md、Design.md、審查報告、Git commit 等文件中標註任務編號
- 流水號依專案全局遞增，不重置
- 任務編號格式：`[#<數字>]`，例如 `[#1]`、`[#2]`、`[#15]`
- 資料夾命名：`[#n]_feature-name`（kebab-case）

---

## 規劃文件狀態總覽

| 編號 | 功能名稱 | 資料夾 | Planning | Design | 審查狀態 | 實作狀態 | 備註 |
|------|----------|--------|----------|--------|----------|----------|------|
| **[#1]** | **重複記錄/固定開銷** | `[#1]_recurring-entries/` | ✅ | ✅ | REVIEW_REPORT_PART4.md | ✅ **已完成** | 缺口由 [#36] 修正 |
| **[#2]** | **類別管理** | `[#2]_category-management/` | ✅ | ✅ | Design 內審查 | ✅ **已完成** | admin/category_management.php |
| **[#3]** | **轉帳記錄** | `[#3]_transfer-entry/` | ✅ | ✅ | 僅設計階段 Spec 通過，無實作審查 | ✅ **已完成** | |
| **[#4]** | **登入異常通知** | `[#4]_login-anomaly-notice/` | ✅ | ✅ | REVIEW.md | ✅ **已完成** | 缺口由 [#36] 修正 |
| **[#5]** | **預算警示** | `[#5]_budget-alerts/` | ✅ | ✅ | Design §6 | ✅ **已完成** | |
| **[#6]** | **資安修復** | `[#6]_security-fix/` | ✅ | ✅ | SECURITY_REVIEW*.md | ✅ **已完成** | FIND-010~019 |
| **[#7]** | **匯入 CSV 明細** | `[#7]_csv-import/` | ✅ | ✅ | REVIEW_REPORT_RECHECK.md | ✅ **已完成** | 9 欄匯出格式往返已於 [#34] 修正 |
| **[#8]** | **PDF 匯出月結單** | `[#8]_pdf-export/` | ✅ | ✅ | 有 | ✅ **已完成** | 缺口由 [#36] 修正 |
| **[#9]** | **Excel 匯出** | `[#9]_excel-export/` | ✅ | ✅ | review-report.md | ✅ **已完成** | 以 CSV（UTF-8 BOM、公式注入防護）實作 |
| **[#10]** | **年/季報表** | `[#10]_yearly-quarterly-report/` | ✅ | ✅ | FINAL_REVIEW_REPORT.md | ✅ **已完成** | 缺口由 [#36] 修正 |
| **[#11]** | **跨帳本彙總** | `[#11]_cross-ledger-summary/` | ✅ | ✅ | Design 內審查 | ✅ **已完成** | dashboard.php |
| **[#12]** | **收據上傳/OCR** | `[#12]_receipt-upload/` | ✅ | ✅ | REVIEW_REPORT_RECHECK.md | ✅ **已完成** | 專用 HTTP 測試由 [#38] 補齊 |
| **[#13]** | **帳本統計圖表** | `[#13]_ledger-statistics/` | ✅ | ✅ | 僅設計階段 | ✅ **已完成** | 缺口由 [#36]、[#37] 修正 |
| **[#14]** | **AI 文字記帳** | `[#14]_ai-text-entry/` | ✅ | ✅ | 僅設計階段 | ✅ **已完成** | 端點 HTTP 測試由 [#38] 補齊；live Gemini 未驗證 |
| **[#15]** | **快速輸入輔助** | `[#15]_quick-entry-assist/` | ✅ | ✅ | 僅規劃階段 | ✅ **已完成** | 缺口由 [#36] 修正 |
| **[#16]** | **全文搜尋** | `[#16]_full-text-search/` | ✅ | ✅ | 有 | ✅ **已完成** | search.php |
| **[#17]** | **行事曆視圖** | `[#17]_calendar-view/` | ✅ | ✅ | 設計／實作三階段通過 | ✅ **已完成** | calendar.php |
| **[#18]** | **比較報表** | `[#18]_comparison-report/` | ✅ | ✅ | 設計／實作審查（Design 內） | ✅ **已完成** | comparison_report.php；差額已於 [#34] 修正 |
| **[#19]** | **分類預算** | `[#19]_category-budget/` | ✅ | ✅ | 設計／實作審查（Design 內） | ✅ **已完成** | category_budget.php |
| **[#20]** | **記帳確認回饋** | `[#20]_entry-acknowledgement/` | ✅ | ✅ | 設計／實作三階段通過 | ✅ **已完成** | entry_ack.php |
| **[#21]** | **家庭備忘錄** | `[#21]_family-notes/` | ✅ | ✅ | 設計／實作審查通過 | ✅ **已完成** | entry_comment.php |
| **[#22]** | **轉帳對帳** | `[#22]_transfer-reconciliation/` | ✅ | ✅ | 無正式審查紀錄 | ✅ **已完成** | transfer_pair.php |
| **[#23]** | **匯出更多格式** | `[#23]_export-more-formats/` | ✅ | ✅ | 有 | ✅ **已完成** | 缺口由 [#36] 修正 |
| **[#24]** | **多幣別** | `[#24]_multi-currency/` | ✅ | ✅ | 設計／實作審查（Design 內） | ✅ **已完成** | multi_currency.php 經 [#28] 改為轉址 |
| **[#25]** | **帳本側欄類別預算連結** | `[#25]_ledger-sidebar-link/` | ✅ | ✅ | 無 Review.md | ✅ **已完成** | |
| **[#26]** | **類別預算唯一索引** | `[#26]_category-budget-unique-index/` | ✅ | ✅ | security-review.md | ✅ **已完成** | |
| **[#27]** | **類別預算開放 member／viewer 檢視** | `[#27]_member-viewer-category-budget-view/` | ✅ | ✅ | 無 Review.md | ✅ **已完成** | |
| **[#28]** | **合併新增記錄頁** | `[#28]_merge-entry-pages/` | ✅ | ✅ | Spec_Review_v0.3_Report.md | ✅ **已完成** | multi_currency.php 保留為 302 轉址 |
| **[#29]** | **重複記錄不支援多幣別** | `[#29]_recurring-no-multi-currency/` | ✅ | ✅ | 無 Review.md | ✅ **已完成** | 缺口由 [#36] 修正 |
| **[#30]** | **互動功能回歸** | `[#30]_interactive-regressions/` | ✅ | ✅ | 無 Review.md | ✅ **已完成** | |
| **[#31]** | **缺少 SQLite 驅動診斷** | `[#31]_missing-sqlite-driver/` | ✅ | ✅ | Review.md 三階段通過 | ✅ **已完成** | |
| **[#32]** | **帳本預算提醒** | `[#32]_ledger-budget-notices/` | ✅ | ✅ | Review.md 三階段通過 | ✅ **已完成** | |
| **[#33]** | **單日篩選不改本月預算** | `[#33]_monthly-budget-date-filter/` | ✅ | ✅ | Review.md 三階段通過 | ✅ **已完成** | |
| **[#34]** | **全專案審查** | `[#34]_full-project-review/` | ✅ | ✅ | 設計階段：事後補記（未於實作前審查）<br/>實作階段：Spec ✅ / Code ✅ / Security ✅ | ✅ **已完成** | `7cdcfb1`、`7d48cf0`；Hermes 獨立唯讀審查 |
| **[#35]** | **登入來源 is_first_seen 修正** | （無資料夾，記錄於 [#4] Design.md） | ❌ | ❌ | 無 | ✅ **已完成** | `9f6bbd8` |
| **[#36]** | **盤點缺口修正** | `[#36]_inventory-gap-fixes/` | ✅ | ✅ | 設計階段：Spec ✅ / Code ✅ / Security ✅（v0.2 複審通過）<br/>實作階段：Spec ✅ / Code ✅ / Security ✅ | ✅ **已完成** | |
| **[#37]** | **後台導向與列印版面修正** | `[#37]_admin-redirect-and-print-layout/` | ✅ | ✅ | 設計階段：Spec ✅ / Code ✅ / Security ✅<br/>實作階段：Spec ✅ / Code ✅ / Security ✅ | ✅ **已完成** | 後台頁登入導向 404 修正；[#13] 列印版面依 AC3 補齊 |
| **[#38]** | **收據與 AI 解析回歸測試** | `[#38]_receipt-and-ai-regression-tests/` | ✅ | ✅ | 設計階段：Spec ✅ / Code ✅ / Security ✅<br/>實作階段：Spec ✅ / Code ✅ / Security ✅ | ✅ **已完成** | 僅新增測試；P8 速率限制需金鑰，未驗證 |
| **[#39]** | **cPanel 部署後瀏覽器實測** | `[#39]_cpanel-browser-acceptance/` | ✅ | ⏳ | 設計 v0.2 待 Codex 審查 | ❌ 尚未開始 | 待開發者部署 |
| **[#40]** | **手機版顯示分錄表格隱藏欄位** | `[#40]_mobile-entry-table-columns/` | ✅ | ✅ | 設計階段：Spec ✅ / Code ✅ / Security ✅<br/>實作階段：Spec ✅ / Code ✅ / Security ✅ | ✅ **已完成** | 未部署；部署前補 `php -l` 與手機版目視 |

---

## 狀態圖例

| 符號 | 含義 |
|------|------|
| ✅ | 已完成 / 已實作 |
| ⏳ | 進行中 / 待執行 / 部分實作 |
| ❌ | 尚未開始 / 缺失 |

---

## 實作完成度分組

### ✅ 已完成（39 項）
- [#1] 重複記錄/固定開銷
- [#2] 類別管理
- [#3] 轉帳記錄
- [#4] 登入異常通知
- [#5] 預算警示
- [#6] 資安修復
- [#7] 匯入 CSV 明細
- [#8] PDF 匯出月結單
- [#9] Excel 匯出
- [#10] 年/季報表
- [#11] 跨帳本彙總
- [#12] 收據上傳/OCR
- [#13] 帳本統計圖表
- [#14] AI 文字記帳
- [#15] 快速輸入輔助
- [#16] 全文搜尋
- [#17] 行事曆視圖
- [#18] 比較報表
- [#19] 分類預算
- [#20] 記帳確認回饋
- [#21] 家庭備忘錄
- [#22] 轉帳對帳
- [#23] 匯出更多格式
- [#24] 多幣別
- [#25] 帳本側欄類別預算連結
- [#26] 類別預算唯一索引
- [#27] 類別預算開放 member／viewer 檢視
- [#28] 合併新增記錄頁
- [#29] 重複記錄不支援多幣別
- [#30] 互動功能回歸
- [#31] 缺少 SQLite 驅動診斷
- [#32] 帳本預算提醒
- [#33] 單日篩選不改本月預算
- [#34] 全專案審查
- [#35] 登入來源 is_first_seen 修正
- [#36] 盤點缺口修正
- [#37] 後台導向與列印版面修正
- [#38] 收據與 AI 解析回歸測試
- [#40] 手機版顯示分錄表格隱藏欄位（備註、幣別、原幣金額、匯率）

---

## 開發流程檢查清單（每個功能）

### 設計階段
- [ ] Planning.md 完成並鎖定需求
- [ ] Design.md 完成（含 Mermaid 圖表、程式修改路徑、驗收條件）
- [ ] **Spec 審查** - 獨立第三方審查需求完整性、規格一致性
- [ ] **Code 審查（設計階段）** - 獨立第三方審查設計可行性、資料庫變更、API 設計
- [ ] **Security 審查（設計階段）** - 獨立第三方審查威脅模型、權限邊界、資料流

### 實作階段
- [ ] 依 Design.md 程式修改路徑實作
- [ ] 所有 SQL 使用 PDO 預備陳述式
- [ ] 所有金額整數分、所有輸出 `h()` 轉義、所有 POST 有 CSRF
- [ ] 關鍵操作 `logAudit()`、權限檢查 `ledger_access`

### 實作後審查
- [ ] **Spec 審查** - 實作是否符合 Planning/Design
- [ ] **Code 審查** - 程式碼品質、命名、錯誤處理、效能
- [ ] **Security 審查** - SQLi、XSS、CSRF、IDOR、權限繞過

---

## 優先級建議（待實作項目）

### P0（核心缺口，建議優先）
1. **[#16] 全文搜尋** (`[#16]_full-text-search/`) — 使用者高頻需求，Planning 完整，Design 已完成，需通過審查
2. **[#8] PDF 匯出月結單** (`[#8]_pdf-export/`) — 實際部署需求，檔案存在但功能未完整
3. **[#9] Excel 匯出** (`[#9]_excel-export/`) — 實際部署需求

### P1（重要增強）
4. **[#17] 行事曆視圖** (`[#17]_calendar-view/`) — 長輩友善、視覺化需求
5. **[#18] 比較報表** (`[#18]_comparison-report/`) — 跨月/跨帳本分析
6. **[#19] 分類預算** (`[#19]_category-budget/`) — 資料品質，已有 Design.md

### P2（進階功能）
7. **[#12] 收據 OCR** (`[#12]_receipt-upload/`) — AI 整合，部分實作
8. **[#14] AI 語音記帳** (`[#14]_ai-voice-entry/`) — 語音輸入
9. **[#24] 多幣別** (`[#24]_multi-currency/`) — 匯率、換算邏輯

### P3（特定場景）
10. **[#21] 家庭備忘錄** (`[#21]_family-notes/`) — 輕量便利貼
11. **[#22] 轉帳對帳** (`[#22]_transfer-reconciliation/`) — 進階帳務
12. **[#23] 匯出更多格式** (`[#23]_export-more-formats/`) — 多格式匯出

---

## 目錄結構規範

```
docs/
├── PLANNING_INDEX.md          # 本檔案
├── DESIGN.md                  # 設計系統主文件
├── PRODUCT.md                 # 產品規格
├── FINAL_NOTES.md             # 部署與最終說明
├── historical/                # 歷史任務交付說明（歸檔）
│   ├── NOTES.md
│   ├── TASK3_NOTES.md
│   └── TASK5_NOTES.md
├── [#1]_recurring-entries/    # 各功能資料夾（[#n]_kebab-case）
│   ├── planning.md
│   ├── Design.md
│   └── REVIEW_REPORT_PART4.md
├── [#2]_category-management/
│   ├── planning.md
│   └── Design.md
...
├── [#24]_multi-currency/
│   ├── planning.md
│   └── Design.md
```

> **命名慣例**：功能資料夾使用 `[#n]_kebab-case`（如 `[#1]_recurring-entries`、`[#16]_full-text-search`），不再使用 `features/` 子資料夾。

---

## 相關文件

- [AGENTS.md](../AGENTS.md) — 通用開發規則、流程規範
- [Agents/service-architecture.md](../Agents/service-architecture.md) — 服務架構、頁面對應
- [Agents/system-architecture.md](../Agents/system-architecture.md) — 系統架構、非功能性需求
- [Agents/business-logic.md](../Agents/business-logic.md) — 業務規則、狀態機
- [Agents/user-permissions.md](../Agents/user-permissions.md) — 權限矩陣、IDOR 防護
- [Agents/design-system.md](../Agents/design-system.md) — 設計系統速查