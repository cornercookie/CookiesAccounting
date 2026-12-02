<?php
// 全家人記帳系統 — 編輯對象分攤：為既有收支傳票補填、修改或清除對象分攤明細
declare(strict_types=1);

require_once __DIR__ . '/functions.php';

// 未登入不得存取內頁
requireLogin();

$user   = currentUser();
$pdo    = getPdo();
$userId = (int) $user['id'];

$entryIdRaw  = $_GET['id'] ?? $_POST['id'] ?? null;
$ledgerIdRaw = $_GET['ledger_id'] ?? $_POST['ledger_id'] ?? null;
$entryId     = filter_var($entryIdRaw, FILTER_VALIDATE_INT);
$ledgerId    = filter_var($ledgerIdRaw, FILTER_VALIDATE_INT);

if ($entryId === false || $entryId === null || $ledgerId === false || $ledgerId === null) {
    redirect('./ledgers.php?error=1');
}

// 驗證帳本存取權限（需為 owner 或 member，且帳本未封存）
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
    redirect('./ledgers.php?error=1&msg=' . urlencode('此帳本已封存，無法編輯分攤。'));
}
$accessRole    = $ledger['role'];
$canWrite      = in_array($accessRole, ['owner', 'member'], true);
$isLedgerOwner = ($accessRole === 'owner') ? 1 : 0;

// 查詢指定傳票（權限矩陣與 edit_entry.php 一致：owner 不限；member 僅限自己建立的記錄）
$stmt = $pdo->prepare('
    SELECT e.id, e.entry_date, e.type, e.category, e.amount_cents, e.note,
           e.currency, e.exchange_rate, e.original_amount_cents, u.username
    FROM entries e
    INNER JOIN users u ON u.id = e.user_id
    WHERE e.id = :id
      AND e.ledger_id = :ledger_id
      AND e.deleted = 0
      AND (:is_owner = 1 OR e.user_id = :user_id)
    LIMIT 1
');
$stmt->execute([
    ':id'        => $entryId,
    ':ledger_id' => $ledgerId,
    ':is_owner'  => $isLedgerOwner,
    ':user_id'   => $userId,
]);
$entry = $stmt->fetch();
if ($entry === false) {
    redirect('./ledger.php?ledger_id=' . $ledgerId . '&error=1');
}
if ($entry['type'] === 'transfer') {
    redirect('./ledger.php?ledger_id=' . $ledgerId . '&error=1&msg=' . urlencode('轉帳記錄不支援對象分攤。'));
}

// 保留返回帳本時的月份與篩選參數
$returnParams = ['ledger_id' => $ledgerId];
$ymRaw = inputString($_GET, 'ym') !== '' ? inputString($_GET, 'ym') : (inputString($_POST, 'ym') !== '' ? inputString($_POST, 'ym') : substr((string) $entry['entry_date'], 0, 7));
if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ymRaw)) {
    $returnParams['ym'] = $ymRaw;
}
$typeRaw = inputString($_GET, 'type') !== '' ? inputString($_GET, 'type') : inputString($_POST, 'type');
if (in_array($typeRaw, ['income', 'expense', 'transfer'], true)) {
    $returnParams['type'] = $typeRaw;
}
$catRaw = inputString($_GET, 'category') !== '' ? inputString($_GET, 'category') : inputString($_POST, 'category');
if ($catRaw !== '') {
    $returnParams['category'] = $catRaw;
}
$targetRaw = inputString($_GET, 'target') !== '' ? inputString($_GET, 'target') : inputString($_POST, 'target');
if ($targetRaw !== '') {
    $returnParams['target'] = $targetRaw;
}
$backUrl = './ledger.php?' . http_build_query($returnParams);

// 側欄「這本帳」成員名單
$memberStmt = $pdo->prepare('
    SELECT u.username, la.role
    FROM ledger_access la
    INNER JOIN users u ON u.id = la.user_id
    WHERE la.ledger_id = :ledger_id
    ORDER BY u.username
');
$memberStmt->execute([':ledger_id' => $ledgerId]);
$members = $memberStmt->fetchAll();

$suggestedTargets = getSuggestedSplitTargets($pdo, $ledgerId);
$entryAmountCents = (int) $entry['amount_cents'];
$isIncome         = ($entry['type'] === 'income');
$voucherNo        = ($isIncome ? '收-' : '支-') . str_pad((string) $entry['id'], 3, '0', STR_PAD_LEFT);
$curr             = (string) ($entry['currency'] ?? 'TWD');
$origCents        = displayOriginalCents((int) ($entry['original_amount_cents'] ?? 0), $entryAmountCents, $curr);

$error     = '';
$splitRows = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!checkCsrf(inputString($_POST, 'csrf_token'))) {
        $error = '請求驗證失敗，請重新提交表單。';
    } elseif (!$canWrite) {
        $error = '您的身份為檢視者，無法編輯對象分攤。';
    } else {
        $splitCheck = parseAndValidateSplits(
            $_POST['split_target'] ?? [],
            $_POST['split_amount'] ?? [],
            $entryAmountCents
        );
        $splitRows = $splitCheck['formRows'];
        if ($splitCheck['error'] !== '') {
            $error = $splitCheck['error'];
        } else {
            $pdo->beginTransaction();
            try {
                saveEntrySplits($pdo, $entryId, $splitCheck['splits']);
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            logAudit('entry_splits_update', json_encode([
                'entry_id'     => $entryId,
                'ledger_id'    => $ledgerId,
                'splits_count' => count($splitCheck['splits']),
            ], JSON_UNESCAPED_UNICODE));
            redirect('./ledger.php?' . http_build_query($returnParams + [
                'success' => 1,
                'msg'     => '傳票 ' . $voucherNo . ' 的對象分攤已更新。',
            ]));
        }
    }
} else {
    $existingMap = fetchSplitsByEntryIds($pdo, [$entryId]);
    foreach ($existingMap[$entryId] ?? [] as $sp) {
        $splitRows[] = [
            'target' => $sp['target'],
            'amount' => formatCentsInput($sp['amount_cents']),
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>對象分攤 <?php echo h($voucherNo); ?> - 全家人記帳系統</title>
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
                <a class="nav-item" href="./add_entry.php?ledger_id=<?php echo h((string) $ledgerId); ?>">新增記錄</a>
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
                        <h1>編輯對象分攤</h1>
                        <p class="sub">帳本：<strong><?php echo h($ledger['name']); ?></strong>　·　<a href="<?php echo h($backUrl); ?>">← 返回帳本詳情</a></p>
                    </div>
                </div>

                <div class="voucher-summary <?php echo $isIncome ? 'in' : 'out'; ?>">
                    <div class="voucher-summary-top">
                        <div class="voucher-card-meta">
                            <span class="vno <?php echo $isIncome ? 'in' : 'out'; ?>"><?php echo h($voucherNo); ?></span>
                            <span class="mono"><?php echo h((string) $entry['entry_date']); ?></span>
                            <span>記帳人：<?php echo h((string) $entry['username']); ?></span>
                            <?php if ($curr !== 'TWD'): ?>
                                <span class="currency-tag"><?php echo h($curr); ?> <?php echo h(formatForeignAmount($origCents, $curr)); ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="voucher-summary-amt mono <?php echo $isIncome ? 'amt-in' : 'amt-out'; ?>">
                            <?php echo h($isIncome ? '+' : '-') . h(formatCents($entryAmountCents)); ?>
                        </div>
                    </div>
                    <div class="voucher-summary-cat">
                        <strong><?php echo h((string) $entry['category']); ?></strong>
                        <?php if (trim((string) $entry['note']) !== ''): ?>
                            <span class="meta">　·　<?php echo h(trim((string) $entry['note'])); ?></span>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($error !== ''): ?>
                    <p class="alert error" role="alert"><?php echo h($error); ?></p>
                <?php endif; ?>

                <?php if (!$canWrite): ?>
                    <p class="alert error" role="alert">您的身份為檢視者，無法編輯對象分攤。</p>
                <?php else: ?>
                    <form method="POST" action="./edit_splits.php" autocomplete="off" class="form">
                        <input type="hidden" name="csrf_token" value="<?php echo h(csrfToken()); ?>">
                        <input type="hidden" name="id" value="<?php echo h((string) $entryId); ?>">
                        <input type="hidden" name="ledger_id" value="<?php echo h((string) $ledgerId); ?>">
                        <?php if (isset($returnParams['ym'])): ?>
                            <input type="hidden" name="ym" value="<?php echo h((string) $returnParams['ym']); ?>">
                        <?php endif; ?>
                        <?php if (isset($returnParams['type'])): ?>
                            <input type="hidden" name="type" value="<?php echo h((string) $returnParams['type']); ?>">
                        <?php endif; ?>
                        <?php if (isset($returnParams['category'])): ?>
                            <input type="hidden" name="category" value="<?php echo h((string) $returnParams['category']); ?>">
                        <?php endif; ?>
                        <?php if (isset($returnParams['target'])): ?>
                            <input type="hidden" name="target" value="<?php echo h((string) $returnParams['target']); ?>">
                        <?php endif; ?>

                        <div class="split-panel" data-split-editor data-total-cents="<?php echo h((string) $entryAmountCents); ?>" data-datalist="split-target-list">
                            <p class="meta split-hint">點下方對象快速加入分攤列，再點「一鍵均分」或手動填入台幣金額（加總需等於 <strong class="mono"><?php echo h(formatCents($entryAmountCents)); ?></strong> 元）。若要取消拆帳，點「清除分攤」後儲存即可。</p>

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

                            <div class="split-status idle" data-split-status role="status" aria-live="polite">未設定對象分攤（可留空直接儲存）。</div>
                        </div>

                        <div class="form-actions">
                            <button type="submit" class="btn primary">儲存分攤</button>
                            <a href="<?php echo h($backUrl); ?>" class="btn secondary">取消返回</a>
                        </div>
                    </form>
                <?php endif; ?>
            </main>
        </div>
    </div>
    <script src="./assets/app.js?v=31"></script>
    <script src="./assets/splits.js?v=20261203-1"></script>
</body>
</html>
