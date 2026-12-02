<?php
// 全家人記帳系統 — 新增記錄（Task 2 / #28 合併 multi_currency.php）：針對特定帳本新增一筆收支記錄
declare(strict_types=1);

require_once __DIR__ . '/functions.php';

// 未登入不得存取內頁
requireLogin();

$user = currentUser();
$pdo  = getPdo();
$userId = (int) $user['id'];

// 解析 ledger_id（亦相容舊式 id 參數）
$ledgerIdRaw = $_GET['ledger_id'] ?? $_GET['id'] ?? null;
$ledgerId = filter_var($ledgerIdRaw, FILTER_VALIDATE_INT);
if ($ledgerId === false || $ledgerId === null) {
    redirect('./ledgers.php?error=1');
}

// 驗證帳本存取權限；寫入需為 owner 或 member（viewer 不可新增）
$stmt = $pdo->prepare('
    SELECT l.name, l.archived, la.role
    FROM ledgers l
    INNER JOIN ledger_access la ON la.ledger_id = l.id
    WHERE l.id = :ledger_id
      AND la.user_id = :user_id
    LIMIT 1
');
$stmt->execute([':ledger_id' => $ledgerId, ':user_id' => $userId]);
$ledger = $stmt->fetch();
if ($ledger === false) {
    redirect('./ledgers.php?error=1');
}
if ((int) ($ledger['archived'] ?? 0) === 1) {
    redirect('./ledgers.php?error=1&msg=' . urlencode('此帳本已封存，無法檢視或新增記錄。'));
}
$accessRole = $ledger['role'];
$canWrite = in_array($accessRole, ['owner', 'member'], true);

// 側欄「這本帳」：帳本編號、名稱與成員名單（含角色）
$memberStmt = $pdo->prepare('SELECT u.username, la.role FROM ledger_access la INNER JOIN users u ON u.id = la.user_id WHERE la.ledger_id = :ledger_id ORDER BY u.username');
$memberStmt->execute([':ledger_id' => $ledgerId]);
$members = $memberStmt->fetchAll();

// GET 參數處理：預選幣別、預填金額/匯率/日期/類型（T-01 / Security S-01, S-02）
// 陣列型參數（如 amount[]=x）以 inputString() 防禦，避免流入字串型別函數造成 TypeError
$initialCurrency = 'TWD';
$currencyParam = inputString($_GET, 'currency');
if ($currencyParam !== '' && isSupportedCurrency($currencyParam)) {
    $initialCurrency = $currencyParam;
}

// 表單預填變數（GET 參數經 h() 轉義後輸出，所有模式皆可預填）
$prefillAmount = '';
$prefillRate = '';
$prefillDate = '';
$prefillType = '';

$prefillAmount = isset($_GET['amount']) ? h(inputString($_GET, 'amount')) : '';
if (isset($_GET['rate'])) {
    $prefillRate = h(inputString($_GET, 'rate'));
} elseif (isset($_GET['exchange_rate'])) {
    $prefillRate = h(inputString($_GET, 'exchange_rate'));
}
$prefillDateRaw = inputString($_GET, 'entry_date');
$prefillTypeRaw = inputString($_GET, 'type');

// 入口參數驗證（後端契約）：非法日期、非法類型不予預填，落回預設值
if ($prefillDateRaw !== '' && !isValidDate($prefillDateRaw)) {
    $prefillDateRaw = '';
}
$prefillDate = $prefillDateRaw !== '' ? h($prefillDateRaw) : '';
if (!in_array($prefillTypeRaw, ['income', 'expense', 'transfer'], true)) {
    $prefillTypeRaw = '';
}
$prefillType = $prefillTypeRaw !== '' ? h($prefillTypeRaw) : '';

$todayDate = (new DateTimeImmutable('now', new DateTimeZone('Asia/Taipei')))->format('Y-m-d');
$entryDate = $prefillDate ?: $todayDate;
$category  = '';
$note      = '';
$type      = $prefillType ?: 'expense';
$currency  = $initialCurrency;
$exchangeRate = ($currency === 'TWD') ? '1.0000' : ($prefillRate ?: '1.0000');
$amount    = $prefillAmount;
$splitRows = [];
$suggestedTargets = getSuggestedSplitTargets($pdo, $ledgerId);
$error     = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!checkCsrf(inputString($_POST, 'csrf_token'))) {
        $error = '請求驗證失敗，請重新提交表單。';
    } elseif (!$canWrite) {
        $error = '您的身份為檢視者，無法新增記錄。';
    } else {
        $amount    = inputString($_POST, 'amount');
        $entryDate = inputString($_POST, 'entry_date');
        $categoryPreset = inputString($_POST, 'category_preset');
        if ($categoryPreset !== '' && $categoryPreset !== '__custom__') {
            $category = $categoryPreset;
        } else {
            $category = inputString($_POST, 'category');
        }
        $note      = inputString($_POST, 'note');
        $type      = $_POST['type'] ?? '';
        $currency  = inputString($_POST, 'currency', 'TWD');
        $exchangeRate = inputString($_POST, 'exchange_rate', '1.0000');
        $rawSplitTargets = $_POST['split_target'] ?? [];
        $rawSplitAmounts = $_POST['split_amount'] ?? [];

        // 先保留已填寫的分攤列，避免上方欄位驗證失敗時遺失使用者輸入
        $splitRows = parseAndValidateSplits($rawSplitTargets, $rawSplitAmounts, 0)['formRows'];

        // 後端二次驗證【後端必驗】
        if (!isSupportedCurrency($currency)) {
            $error = '不支援的幣別。';
        } elseif ($amount === '' || ($foreignCents = parseAmountCents($amount, 10)) === false) {
            $error = '原幣金額格式不正確（請使用整數或至多小數點後兩位，例如 100 或 100.50；不得負數）';
        } elseif ($entryDate === '' || !isValidDate($entryDate)) {
            $error = '請選擇有效的記帳日期';
        } elseif ($category === '') {
            $error = '請輸入類別';
        } elseif (mb_strlen($category, 'UTF-8') > 50) {
            $error = '類別長度超過 50 字元限制，請縮短後再提交。';
        } elseif (!in_array($type, ['income', 'expense', 'transfer'], true)) {
            $error = '類別必須為收入、支出或轉帳';
        } else {
            // 匯率驗證與換算（S-01：非 TWD 時驗證匯率合理性）
            $rateBasisPoints = null;
            if ($currency === 'TWD') {
                $rateBasisPoints = 10000; // 1.0000
                $exchangeRate = '1.0000';
            } else {
                $rateBasisPoints = parseExchangeRateBasisPoints($exchangeRate);
                if ($rateBasisPoints === false || !isValidExchangeRateBasisPoints($rateBasisPoints)) {
                    $error = '匯率格式不正確或超出範圍（0.0001 ~ 10000）。';
                }
            }

            if (!$error) {
                try {
                    $cents = convertToTwdCents($foreignCents, $rateBasisPoints);
                } catch (ValueError $e) {
                    $error = '金額換算超出範圍，請檢查金額與匯率。';
                }
            }

            // S-02：非 TWD 時 original_amount_cents 不得為 0
            if (!$error && $currency !== 'TWD' && $foreignCents === 0) {
                $error = '原幣金額不得為零。';
            }

            // 對象分攤驗證（轉帳不可拆帳；收入／支出若有拆帳須嚴格對齊台幣總金額）
            $validatedSplits = [];
            if (!$error) {
                $splitCheck = parseAndValidateSplits($rawSplitTargets, $rawSplitAmounts, $cents);
                $splitRows  = $splitCheck['formRows'];
                if ($type === 'transfer' && !empty($splitRows)) {
                    $error = '轉帳記錄不支援對象分攤，請清除分攤明細。';
                } elseif ($splitCheck['error'] !== '') {
                    $error = $splitCheck['error'];
                } else {
                    $validatedSplits = $splitCheck['splits'];
                }
            }

            if (!$error) {
                // 處理收據上傳
                $receiptPath = '';
                $receiptUploadFailed = false;
                if (!empty($_FILES['receipt']['name'])) {
                    $receiptUpload = handleReceiptUpload();
                    if ($receiptUpload !== false) {
                        $receiptPath = $receiptUpload;
                    } else {
                        // 上傳失敗：回饋使用者，不靜默繼續；記錄不寫入，保留使用者輸入以便重試
                        $receiptUploadFailed = true;
                        $error = '收據上傳失敗：僅允許 JPEG / PNG / WebP，且檔案大小不得超過 5MB。';
                    }
                }

                if (!$receiptUploadFailed) {
                    // 審計日誌與 DB 寫入須使用同一個 original_amount_cents。
                    // TWD 也寫入原幣分，與編輯頁、重複記錄產生的分錄一致。
                    $dbOriginalAmountCents = $foreignCents;
                    $pdo->beginTransaction();
                    try {
                        $stmt = $pdo->prepare('
                            INSERT INTO entries
                                (ledger_id, user_id, amount_cents, type, category, entry_date, note, receipt_path, deleted,
                                 currency, exchange_rate, original_amount_cents)
                            VALUES
                                (:ledger_id, :user_id, :amount_cents, :type, :category, :entry_date, :note, :receipt_path, 0,
                                 :currency, :exchange_rate, :original_amount_cents)
                        ');
                        $stmt->execute([
                            ':ledger_id'   => $ledgerId,
                            ':user_id'     => $userId,
                            ':amount_cents' => $cents,
                            ':type'        => $type,
                            ':category'    => $category,
                            ':entry_date'  => $entryDate,
                            ':note'        => $note,
                            ':receipt_path' => $receiptPath,
                            ':currency'    => $currency,
                            ':exchange_rate' => $rateBasisPoints,
                            ':original_amount_cents' => $dbOriginalAmountCents,
                        ]);
                        $newId = (int) $pdo->lastInsertId();
                        saveEntrySplits($pdo, $newId, $validatedSplits);
                        $pdo->commit();
                    } catch (Throwable $e) {
                        $pdo->rollBack();
                        throw $e;
                    }
                    logAudit('entry_create', json_encode([
                        'entry_id' => $newId,
                        'ledger_id' => $ledgerId,
                        'type' => $type,
                        'amount_cents' => $cents,
                        'currency' => $currency,
                        'exchange_rate' => $rateBasisPoints,
                        'original_amount_cents' => $dbOriginalAmountCents,
                        'splits_count' => count($validatedSplits),
                    ], JSON_UNESCAPED_UNICODE));
                    $_SESSION['voice_played'] = 1;
                    $_SESSION['voice_text'] = ($type === 'income' ? '收入' : ($type === 'expense' ? '支出' : '轉帳')) . ' ' . formatCents($cents) . ' 元已儲存';
                    redirect('./ledger.php?ledger_id=' . $ledgerId . '&success=1&voucher=' . $newId . '&vtype=' . $type);
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>新增記錄 - 全家人記帳系統</title>
    <link rel="stylesheet" href="./assets/style.css?v=20261203-1">
</head>
<body>
    <div class="app">
        <aside class="side">
            <a class="brand" href="./dashboard.php">
                <span class="brand-kicker">FAMILY VOUCHER</span>
                <b>全家人記帳系統</b>
                <span class="brand-mark" aria-hidden="true"><i class="in"></i><i class="out"></i></span>
            </a>
            <nav class="nav" aria-label="主要導覽">
                <p class="nav-h">帳務</p>
                <a class="nav-item" href="./dashboard.php">儀表板</a>
                <a class="nav-item active" href="./ledgers.php">帳本列表</a>
                <a class="nav-item" href="./calendar.php">行事曆檢視</a>
                <a class="nav-item" href="./search.php">全站搜尋</a>
                <a class="nav-item" href="./change_password.php">變更密碼</a>
                <?php if ($user['role'] === 'admin'): ?>
                    <p class="nav-h">後台</p>
                    <a class="nav-item" href="./admin/users.php">使用者管理</a>
                    <a class="nav-item" href="./admin/ledgers.php">帳本管理</a>
                    <a class="nav-item" href="./admin/audit_log.php">操作紀錄</a>
                <?php endif; ?>
            </nav>
            <div class="rail">
                <p class="nav-h">這本帳 No.<?php echo h(str_pad((string) $ledgerId, 3, '0', STR_PAD_LEFT)); ?></p>
                <div class="rail-name"><?php echo h($ledger['name']); ?></div>
                <ul class="rail-members">
                    <?php foreach ($members as $m): ?>
                        <li><span class="rail-user"><?php echo h($m['username']); ?></span><span class="role-chip small"><?php echo h($m['role']); ?></span></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <div class="side-foot">
                <div class="who"><b><?php echo h($user['username']); ?></b><span class="role-chip"><?php echo h($user['role']); ?></span></div>
                <button type="button" class="font-size-toggle" id="fontSizeToggle" title="切換大字模式">大字 A</button>
                <a class="logout" href="./logout.php">登出</a>
            </div>
        </aside>

        <div class="main">
            <main class="sheet">
                <div class="page-head">
                    <div>
                        <h1>新增記錄</h1>
                        <p class="sub">帳本：<strong><?php echo h($ledger['name']); ?></strong>　·　您的身份：<span class="role-tag <?php echo h($accessRole); ?>"><?php echo h($accessRole); ?></span></p>
                    </div>
                </div>

                <?php if ($error): ?>
                    <p class="alert error" role="alert"><?php echo h($error); ?></p>
                <?php endif; ?>

                <!-- AI 一句話記帳輔助區塊 -->
                <div class="ai-assist" role="region" aria-label="AI 一句話記帳">
                    <div class="ai-head">
                        <button type="button" class="ai-toggle" aria-expanded="false" aria-controls="ai-panel">
                            🤖 AI 一句話記帳
                        </button>
                    </div>
                    <div id="ai-panel" class="ai-panel" hidden>
                        <p class="ai-hint">輸入文字，例如「今天中午吃麵 120 元」，AI 會自動幫你填好金額、分類與日期。</p>
                        <div class="ai-input-group">
                            <textarea id="aiText" class="ai-textarea" rows="2" placeholder="輸入收支內容……"></textarea>
                        </div>
                        <div class="ai-actions">
                            <button type="button" id="aiParseBtn" class="btn primary sm">解析並填入表單</button>
                            <button type="button" id="aiClearBtn" class="btn secondary sm">清除</button>
                            <span id="aiStatus" class="ai-status" role="status"></span>
                        </div>
                    </div>
                </div>

                <?php if (!$canWrite): ?>
                    <p class="alert error" role="alert">您的身份為檢視者，無法對此帳本新增記錄。</p>
                <?php else: ?>
                    <form method="POST" action="./add_entry.php?ledger_id=<?php echo h((string) $ledgerId); ?>" autocomplete="off" class="form" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?php echo h(csrfToken()); ?>">

                        <div class="form-grid">
                            <div class="field field-full">
                                <label for="amount" class="label">原幣金額</label>
                                <input
                                    type="text"
                                    name="amount"
                                    id="amount"
                                    required
                                    inputmode="decimal"
                                    pattern="\d+(\.\d{1,2})?"
                                    class="input mono"
                                    value="<?php echo h($amount); ?>"
                                    placeholder="例如 100 或 100.50"
                                    style="font-size: var(--text-xl);"
                                    autofocus
                                >
                            </div>

                            <div class="field">
                                <label for="currency" class="label">幣別</label>
                                <select name="currency" id="currency" class="select">
                                    <option value="TWD"<?php echo $currency === 'TWD' ? ' selected' : ''; ?>>TWD（台幣）</option>
                                    <option value="USD"<?php echo $currency === 'USD' ? ' selected' : ''; ?>>USD（美金）</option>
                                    <option value="JPY"<?php echo $currency === 'JPY' ? ' selected' : ''; ?>>JPY（日圓）</option>
                                    <option value="CNY"<?php echo $currency === 'CNY' ? ' selected' : ''; ?>>CNY（人民幣）</option>
                                    <option value="EUR"<?php echo $currency === 'EUR' ? ' selected' : ''; ?>>EUR（歐元）</option>
                                    <option value="HKD"<?php echo $currency === 'HKD' ? ' selected' : ''; ?>>HKD（港幣）</option>
                                    <option value="KRW"<?php echo $currency === 'KRW' ? ' selected' : ''; ?>>KRW（韓元）</option>
                                    <option value="GBP"<?php echo $currency === 'GBP' ? ' selected' : ''; ?>>GBP（英鎊）</option>
                                </select>
                            </div>

                            <div class="field" id="exchangeRateField"<?php echo $currency === 'TWD' ? ' style="display:none;"' : ''; ?>>
                                <label for="exchange_rate" class="label">匯率（1 原幣 = 台幣）</label>
                                <input
                                    type="text"
                                    name="exchange_rate"
                                    id="exchange_rate"
                                    required
                                    inputmode="decimal"
                                    pattern="\d+(\.\d{1,4})?"
                                    min="0.0001"
                                    step="0.0001"
                                    class="input mono"
                                    value="<?php echo h($exchangeRate); ?>"
                                    placeholder="例如 32.5000"
                                >
                            </div>

                            <div class="field">
                                <label for="entry_date" class="label">記帳日期</label>
                                <input type="date" name="entry_date" id="entry_date" required class="input mono"
                                       value="<?php echo h($entryDate); ?>"
                                       data-today="<?php echo h($todayDate); ?>">

                                <div class="quick-date-wrapper">
                                    <button type="button" class="quick-date-btn" data-offset="0">今天</button>
                                    <button type="button" class="quick-date-btn" data-offset="-1">昨天</button>
                                </div>
                            </div>

                            <div class="field">
                                <label for="type" class="label">類型</label>
                                <select name="type" id="type" class="select">
                                    <option value="expense" <?php echo $type === 'expense' ? 'selected' : ''; ?>>支出聯（藍）</option>
                                    <option value="income" <?php echo $type === 'income' ? 'selected' : ''; ?>>收入聯（紅）</option>
                                    <option value="transfer"<?php echo $type === 'transfer' ? ' selected' : ''; ?>>轉帳</option>
                                </select>
                            </div>

                            <div class="field field-full">
                                <label for="category" class="label">類別</label>
                                <?php $presetCategories = defaultEntryCategories(); ?>
                                <select name="category_preset" id="category_preset" class="select">
                                    <option value=""<?php echo $category === '' ? ' selected' : ''; ?>>選擇常用分類</option>
                                    <?php foreach ($presetCategories as $presetCategory): ?>
                                        <option value="<?php echo h($presetCategory); ?>"<?php echo $category === $presetCategory ? ' selected' : ''; ?>><?php echo h($presetCategory); ?></option>
                                    <?php endforeach; ?>
                                    <option value="__custom__"<?php echo !in_array($category, array_merge([''], $presetCategories), true) ? ' selected' : ''; ?>>自訂分類</option>
                                </select>
                                <input type="text" name="category" id="category" required class="input" value="<?php echo h($category); ?>" placeholder="例如 餐費、薪資" autocomplete="off">
                                <p class="meta" style="margin-top: var(--space-2);">可從常用分類選擇，或自行輸入分類（最多 50 字元）。</p>
                            </div>

                            <div class="field field-full">
                                <details class="filter-box split-box" data-split-editor data-total-input="#amount" data-currency-select="#currency" data-rate-input="#exchange_rate" data-type-select="#type" data-datalist="split-target-list"<?php echo !empty($splitRows) ? ' open' : ''; ?>>
                                    <summary class="filter-toggle">
                                        <span>對象分攤（選填・例如：爸 500、媽 500、兒子 500、女兒 500）</span>
                                        <span class="role-tag member" data-split-badge<?php echo empty($splitRows) ? ' hidden' : ''; ?>><?php echo !empty($splitRows) ? '已填 ' . h((string) count($splitRows)) . ' 筆' : ''; ?></span>
                                    </summary>
                                    <div class="split-body">
                                        <p class="meta split-hint">點下方對象快速加入分攤列，再點「一鍵均分」或手動填入台幣金額（加總需等於台幣總金額；轉帳不支援分攤）。</p>
                                        <datalist id="split-target-list">
                                            <?php foreach ($suggestedTargets as $t): ?>
                                                <option value="<?php echo h($t); ?>"></option>
                                            <?php endforeach; ?>
                                        </datalist>
                                        <div class="cat-chips split-chips" aria-label="常用對象快選">
                                            <?php foreach ($suggestedTargets as $t): ?>
                                                <button type="button" class="cat-chip" data-split-chip="<?php echo h($t); ?>"><?php echo h($t); ?></button>
                                            <?php endforeach; ?>
                                        </div>

                                        <div class="split-rows" data-split-rows>
                                            <?php foreach ($splitRows as $sr): ?>
                                                <div class="split-row">
                                                    <input type="text" name="split_target[]" class="input split-target-in" maxlength="50" list="split-target-list" aria-label="分攤對象" placeholder="對象（例如：爸）" value="<?php echo h($sr['target']); ?>">
                                                    <input type="text" name="split_amount[]" class="input mono split-amount-in" inputmode="decimal" aria-label="分攤台幣金額" placeholder="台幣金額" value="<?php echo h($sr['amount']); ?>">
                                                    <button type="button" class="btn secondary sm split-rm" aria-label="移除此筆分攤">×</button>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>

                                        <div class="split-tools">
                                            <button type="button" class="btn secondary sm" data-split-add>＋ 新增對象</button>
                                            <button type="button" class="btn sm" data-split-even>一鍵均分</button>
                                            <button type="button" class="btn secondary sm" data-split-clear>清除分攤</button>
                                        </div>

                                        <div class="split-status idle" data-split-status role="status" aria-live="polite">未設定對象分攤（可留空直接儲存）。點選上方對象即可快速拆帳。</div>
                                    </div>
                                </details>
                            </div>

                            <div class="field field-full">
                                <label for="note" class="label">備註（選填）</label>
                                <textarea name="note" id="note" rows="3" class="textarea"><?php echo h($note); ?></textarea>
                            </div>

                            <div class="field field-full">
                                <label for="receipt" class="label">收據 / 發票照片（選填）</label>
                                <input type="file" name="receipt" id="receipt" accept="image/jpeg,image/png,image/webp" class="input">
                                <p class="meta" style="margin-top: var(--space-2);">JPEG / PNG / WebP，最大 5MB。上傳後將與本次記錄關聯。</p>
                            </div>
                        </div>

                        <button type="submit" class="btn primary btn-block">儲存記錄</button>
                    </form>
                <?php endif; ?>

                <p style="margin-top: var(--space-4);"><a href="./ledger.php?ledger_id=<?php echo h((string) $ledgerId); ?>" class="btn secondary">← 返回帳本詳情</a></p>
            </main>
        </div>
    </div>

        <script src="./assets/app.js?v=31"></script>
    <script src="./assets/ai-parse.js?v=31"></script>
    <script src="./assets/splits.js?v=20261203-1"></script>
</body>
</html>